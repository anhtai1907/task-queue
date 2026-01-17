<?php

/**
 * Worker - Worker process model for the Task Queue system.
 *
 * This model represents a worker process that consumes tasks from a Beanstalkd tube.
 * It tracks worker metadata, process status, and provides load balancing logic
 * to distribute tasks across available workers.
 *
 * ## Worker Selection Strategy
 *
 * The `selectBestWorker()` method implements a simple load-balancing algorithm:
 * 1. Check for development workers (for local testing priority)
 * 2. Find workers with zero queued tasks (immediate availability)
 * 3. Fall back to the worker with the minimum queue load
 * 4. Random selection if no queue data is available
 *
 * ## Database Table: worker
 *
 * @property int    $id             Primary key
 * @property string $name           Unique worker name (matches Beanstalkd tube name)
 * @property string $description    Human-readable description
 * @property string $host           Host where worker runs
 * @property int    $process_id     OS process ID when running
 * @property int    $running_status Running state (1 = active, 0 = stopped)
 * @property int    $running_tasks  Count of currently executing tasks
 * @property int    $auto_start     Whether to auto-start on system boot
 * @property string $created_on     Record creation timestamp
 * @property string $updated_on     Record last update timestamp
 * @property int    $created_by     User ID who created the worker
 * @property int    $updated_by     User ID who last updated the worker
 * @property int    $status         Active status (1 = enabled, 0 = disabled)
 *
 * @package TaskQueue\Models
 */
class Worker extends CActiveRecord
{
    /**
     * Special worker name reserved for retry operations.
     * This worker handles delayed task re-execution.
     */
    const WORKER_RETRY = 'worker_retry';

    /**
     * Worker is enabled and available for task assignment.
     */
    const STATUS_ACTIVE = 1;

    /**
     * Worker is disabled and should not receive tasks.
     */
    const STATUS_INACTIVE = 0;

    /**
     * Returns the database table name.
     *
     * @return string
     */
    public function tableName()
    {
        return 'worker';
    }

    /**
     * Returns the static model of the specified AR class.
     *
     * @param string $className Active record class name
     * @return Worker
     */
    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    /**
     * Validation rules for model attributes.
     *
     * @return array
     */
    public function rules()
    {
        return [
            ['name', 'unique'],
            ['name', 'length', 'max' => 255],
            ['description, host', 'length', 'max' => 1024],
            ['process_id, running_status, running_tasks, auto_start, created_by, updated_by, status', 'numerical', 'integerOnly' => true],
            ['created_on, updated_on', 'safe'],
        ];
    }

    /**
     * Relational rules.
     *
     * @return array
     */
    public function relations()
    {
        return [];
    }

    /**
     * Attribute labels for display.
     *
     * @return array
     */
    public function attributeLabels()
    {
        return [
            'id'             => 'ID',
            'name'           => 'Name',
            'description'    => 'Description',
            'host'           => 'Host',
            'process_id'     => 'Process ID',
            'running_status' => 'Running Status',
            'running_tasks'  => 'Running Tasks',
            'auto_start'     => 'Auto Start',
            'status'         => 'Status',
        ];
    }

    /**
     * Selects the best available worker for task assignment.
     *
     * Selection priority:
     * 1. Development workers (for local testing environments)
     * 2. Workers with zero queued tasks (immediate availability)
     * 3. Worker with minimum queue load (load balancing)
     * 4. Random active worker (fallback)
     *
     * @return string Worker name, or empty string if none available
     */
    public static function selectBestWorker()
    {
        $workers = self::model()->findAllByAttributes(['status' => self::STATUS_ACTIVE]);

        $queuedTasksByWorker = [];
        $availableWorkers = [];
        $earlyReturnWorker = '';

        $webroot = self::getWebRoot();
        $yiicPath = self::getYiicPath();

        foreach ($workers as $worker) {
            // Skip the retry worker — it's reserved for delayed retries
            if ($worker->name === self::WORKER_RETRY) {
                continue;
            }

            $availableWorkers[] = $worker;
            $workerName = $worker->name;

            $tasksOnQueue = self::countTasksOnQueue($yiicPath, $workerName);
            $workerPath = self::getWorkerProcessPath($workerName);

            // Priority 1: Development worker gets immediate assignment
            if (self::isDevWorker($webroot, $workerPath)) {
                $earlyReturnWorker = $workerName;
                break;
            }

            // Priority 2: Worker running in correct webroot with empty queue
            if (strpos($workerPath, $webroot) !== false && $tasksOnQueue === 0) {
                $earlyReturnWorker = $workerName;
                break;
            }

            $queuedTasksByWorker[$workerName] = $tasksOnQueue;
        }

        if (!empty($earlyReturnWorker)) {
            return $earlyReturnWorker;
        }

        // Priority 3: Select worker with minimum queue load
        if (!empty($queuedTasksByWorker)) {
            $minimumLoad = min($queuedTasksByWorker);
            $workersWithMinimumLoad = array_keys($queuedTasksByWorker, $minimumLoad);
            return $workersWithMinimumLoad[0];
        }

        // Priority 4: Random fallback
        return !empty($availableWorkers)
            ? $availableWorkers[array_rand($availableWorkers)]->name
            : '';
    }

    /**
     * Checks if the worker process is currently running.
     *
     * @return bool True if worker process is running
     */
    public function isRunning()
    {
        $pid = $this->findProcessId();
        if ($pid !== null) {
            $this->process_id = $pid;
            return true;
        }
        return false;
    }

    /**
     * Attempts to find the worker's process ID by searching running processes.
     *
     * @return int|null Process ID if found, null otherwise
     */
    public function findProcessId()
    {
        $command = "ps aux | grep -i 'tube={$this->name}$' | grep -v grep | head -n 1 | awk {'print $2'}";
        $pid = shell_exec($command);

        if (is_numeric(trim($pid))) {
            return (int) trim($pid);
        }

        return null;
    }

    /**
     * Increments the running task counter for a worker.
     *
     * @param string $workerName Worker name
     * @return void
     */
    public static function incrementRunningTasks($workerName)
    {
        $worker = self::model()->findByAttributes(['name' => $workerName]);
        if ($worker) {
            $worker->running_tasks++;
            $worker->save(false);
        }
    }

    /**
     * Decrements the running task counter for a worker.
     *
     * @param string $workerName Worker name
     * @return void
     */
    public static function decrementRunningTasks($workerName)
    {
        $worker = self::model()->findByAttributes(['name' => $workerName]);
        if ($worker) {
            $worker->running_tasks = max(0, $worker->running_tasks - 1);
            $worker->save(false);
        }
    }

    /**
     * Gets the task count for a worker's queue.
     *
     * @param string $yiicPath   Path to yiic console runner
     * @param string $workerName Worker/tube name
     * @return int Number of tasks in queue
     */
    private static function countTasksOnQueue($yiicPath, $workerName)
    {
        $escapedTubeName = escapeshellarg($workerName);
        $output = shell_exec("php {$yiicPath} queue countTasksOnQueue --tube={$escapedTubeName}");
        return (int) trim($output);
    }

    /**
     * Gets the process path for a running worker.
     *
     * @param string $workerName Worker/tube name
     * @return string Process path from ps output
     */
    private static function getWorkerProcessPath($workerName)
    {
        $grepPattern = escapeshellarg("tube={$workerName}$");
        return trim(shell_exec("ps aux | grep -i {$grepPattern} | grep -v grep | awk {'print $12'}"));
    }

    /**
     * Checks if a worker is running in a development environment.
     *
     * Development workers get priority assignment for local testing.
     *
     * @param string $webroot    Application web root
     * @param string $workerPath Worker process path
     * @return bool True if this is a development worker
     */
    private static function isDevWorker($webroot, $workerPath)
    {
        // Production path pattern — if not matching, it's dev
        $productionPathPattern = '/var/www/html/smartsurvey';

        return strpos($webroot, $productionPathPattern) === false
            && strpos($workerPath, $webroot) !== false;
    }

    /**
     * Gets the application web root path.
     *
     * @return string
     */
    private static function getWebRoot()
    {
        return defined('AppEnv::BASE_PATH') ? AppEnv::BASE_PATH : Yii::getPathOfAlias('webroot');
    }

    /**
     * Gets the path to the Yii console runner.
     *
     * @return string
     */
    private static function getYiicPath()
    {
        return Yii::getPathOfAlias('application.modules.v2') . '/yiic.php';
    }
}
