<?php

/**
 * WorkingTask - Task lifecycle model for the Task Queue system.
 *
 * This model represents an active task being processed by the queue system.
 * It tracks task status, retry counts, execution timestamps, and provides
 * methods for atomic claiming and state transitions.
 *
 * ## Data Storage Locations
 *
 * Tasks use two directory types with different lifespans:
 *
 * 1. **Runtime Directory** (ephemeral)
 *    Path: `runtime/data-collector-tasks/{task_id}/`
 *    Purpose: Fast access during active execution
 *    Lifespan: Cleaned regularly by maintenance cron
 *
 * 2. **Data Directory** (persistent)
 *    Path: `data/data-collector-tasks/{task_id}/`
 *    Purpose: Durable storage for retry and recovery scenarios
 *    Lifespan: Retained until task completes or is archived
 *
 * ## Database Table: working_task
 *
 * @property int    $id              Primary key
 * @property int    $collector_id    FK to data_collector table
 * @property string $worker_name     Name of the worker processing this task
 * @property string $output_path     Path to output files (if any)
 * @property string $start_time      When task was queued
 * @property string $solving_at      When processing began (null if not started)
 * @property string $end_time        When processing completed (null if not done)
 * @property int    $status          Current status (see STATUS_* constants)
 * @property string $instance_id     Form instance identifier (for form-triggered tasks)
 * @property string $action_stack_id Action center identifier (for event-triggered tasks)
 * @property string $form_family     Form type identifier (optional)
 * @property string $index_name      Target index for processed data
 * @property string $created_on      Record creation timestamp
 * @property string $updated_on      Record last update timestamp
 * @property int    $created_by      User ID who created the task
 * @property int    $updated_by      User ID who last updated the task
 * @property string $run_type        Operation type: 'insert', 'update', 'delete'
 * @property int    $retry_count     Number of retry attempts made
 * @property string $meta            JSON metadata for task-specific data
 *
 * @package TaskQueue\Models
 */
class WorkingTask extends CActiveRecord
{
    /** Task is queued and ready to be processed. */
    const STATUS_QUEUE = 0;

    /** Task is currently being processed by a worker. */
    const STATUS_SOLVING = -2;

    /** Task has permanently failed (max retries exceeded). */
    const STATUS_FAILED = -1;

    /** Task completed successfully. */
    const STATUS_COMPLETED = 1;

    /** Task is waiting for a scheduled retry. */
    const STATUS_WAIT_FOR_RETRY = -3;

    /** Task originated from a form submission. */
    const SOURCE_TYPE_FORM_INSTANCE = 'form_instance';

    /** Task originated from the Action Center (event-driven). */
    const SOURCE_TYPE_ACTION_CENTER = 'action_center';

    /** Result message key for successful execution. */
    const MSG_SUCCESS = 'success';

    /** Result message key for an error outcome. */
    const MSG_ERROR = 'error';

    /** Result message key indicating a retry has been scheduled. */
    const MSG_WAIT_FOR_RETRY = 'wait_for_retry';

    /** Datetime format used for DB timestamps in this model. */
    const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Base path for runtime (ephemeral) task data.
     * @var string
     */
    const RUNTIME_DIR = 'runtime/data-collector-tasks';

    /**
     * Base path for persistent task data.
     * @var string
     */
    const DATA_DIR = 'data/data-collector-tasks';

    /**
     * Collector name for search filtering (transient, not persisted).
     * @var string
     */
    public $collector_name = '';

    /**
     * Returns the database table name.
     *
     * @return string
     */
    public function tableName()
    {
        return 'working_task';
    }

    /**
     * Returns the static model of the specified AR class.
     *
     * @param string $className Active record class name
     * @return WorkingTask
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
            ['collector_id, worker_name', 'required'],
            ['collector_id, status, created_by, updated_by, retry_count', 'numerical', 'integerOnly' => true],
            ['worker_name, output_path, instance_id, form_family, index_name', 'length', 'max' => 255],
            ['run_type', 'length', 'max' => 20],
            ['start_time, solving_at, end_time, created_on, updated_on, meta, action_stack_id', 'safe'],
        ];
    }

    /**
     * Relational rules.
     *
     * @return array
     */
    public function relations()
    {
        return [
            'collector' => [self::BELONGS_TO, 'DataCollector', 'collector_id'],
        ];
    }

    /**
     * Attribute labels for display.
     *
     * @return array
     */
    public function attributeLabels()
    {
        return [
            'id'              => 'ID',
            'collector_id'    => 'Collector',
            'worker_name'     => 'Worker Name',
            'status'          => 'Status',
            'retry_count'     => 'Retry Count',
            'start_time'      => 'Start Time',
            'solving_at'      => 'Solving At',
            'end_time'        => 'End Time',
            'instance_id'     => 'Form Instance ID',
            'action_stack_id' => 'Action Stack ID',
            'run_type'        => 'Run Type',
        ];
    }

    /**
     * Automatically sets timestamps before saving.
     *
     * @return bool
     */
    public function beforeSave()
    {
        $userId = isset(Yii::app()->user) ? Yii::app()->user->id : null;
        $now = $this->getCurrentFormattedTime();

        $this->updated_by = $userId;
        $this->updated_on = $now;

        if ($this->isNewRecord) {
            $this->created_by = $userId;
            $this->created_on = $now;
        }

        return parent::beforeSave();
    }

    /**
     * Gets the runtime (ephemeral) directory for a task.
     *
     * Used during active task execution for fast file access.
     * Cleaned regularly by maintenance cron jobs.
     *
     * @param int $taskId Task identifier
     * @return string Absolute path to runtime directory
     */
    public static function getRuntimeDir($taskId)
    {
        $basePath = Yii::getPathOfAlias('application') . '/../';
        $runtimeDir = $basePath . self::RUNTIME_DIR . DIRECTORY_SEPARATOR . $taskId;

        if (!is_dir($runtimeDir)) {
            mkdir($runtimeDir, 0755, true);
        }

        return realpath($runtimeDir);
    }

    /**
     * Gets the persistent data directory for a task.
     *
     * Stores durable task data that survives cleanup cycles.
     * Contains archived files needed for retry and recovery.
     *
     * @param int $taskId Task identifier
     * @return string|false Absolute path, or false if creation failed
     */
    public static function getDataDir($taskId)
    {
        $basePath = Yii::getPathOfAlias('application') . '/../';
        $dataDir = $basePath . self::DATA_DIR . DIRECTORY_SEPARATOR . $taskId;

        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }

        return realpath($dataDir);
    }

    /**
     * Checks if the task is in a runnable state.
     *
     * A task is runnable if it's either newly queued or waiting for a retry.
     *
     * @return bool True if task can be executed
     */
    public function isRunnable()
    {
        return in_array($this->status, [
            self::STATUS_QUEUE,
            self::STATUS_WAIT_FOR_RETRY,
        ]);
    }

    /**
     * Checks if the task is in a recoverable state.
     *
     * Recovery applies to tasks that are stuck in active states but haven't
     * been updated recently (indicating a crashed worker).
     *
     * @return bool True if task can be recovered by the recovery cron
     */
    public function isRecoverable()
    {
        return in_array($this->status, [
            self::STATUS_QUEUE,
            self::STATUS_SOLVING,
            self::STATUS_WAIT_FOR_RETRY,
        ]);
    }

    /**
     * Checks if the task was updated within a given time window.
     *
     * Used by recovery logic to avoid processing tasks that may be
     * actively handled by another process.
     *
     * @param int $seconds Time window in seconds
     * @return bool True if updated within the window
     */
    public function wasUpdatedWithinSeconds($seconds)
    {
        $updatedTime = strtotime($this->updated_on);
        $threshold = time() - $seconds;

        return $updatedTime > $threshold;
    }

    /**
     * Returns a human-readable status label.
     *
     * @return string Status label
     */
    public function getStatusLabel()
    {
        $labels = [
            self::STATUS_QUEUE          => 'Queued',
            self::STATUS_SOLVING        => 'Processing',
            self::STATUS_COMPLETED      => 'Completed',
            self::STATUS_FAILED         => 'Failed',
            self::STATUS_WAIT_FOR_RETRY => 'Waiting for Retry',
        ];

        return $labels[$this->status] ?? 'Unknown';
    }

    /**
     * Determines the source type based on populated identifiers.
     *
     * @return string|null Source type constant, or null if no source identified
     */
    public function getSourceType()
    {
        if (!empty($this->action_stack_id)) {
            return self::SOURCE_TYPE_ACTION_CENTER;
        }

        if (!empty($this->instance_id)) {
            return self::SOURCE_TYPE_FORM_INSTANCE;
        }

        return null;
    }

    /**
     * Atomically claims the task for processing.
     *
     * Uses a conditional UPDATE to ensure only one worker can claim the task.
     * This prevents race conditions when multiple processes try to process
     * the same task simultaneously.
     *
     * @return bool True if this process successfully claimed the task
     */
    public function claimForProcessing()
    {
        $solvingAt = $this->getCurrentFormattedTime();

        // Atomic update: only succeeds if task is still in a runnable state
        $affectedRows = Yii::app()->db->createCommand()->update(
            $this->tableName(),
            [
                'status'     => self::STATUS_SOLVING,
                'solving_at' => $solvingAt,
            ],
            'id = :id AND status IN (:statusQueue, :statusRetry)',
            [
                ':id'          => $this->id,
                ':statusQueue' => self::STATUS_QUEUE,
                ':statusRetry' => self::STATUS_WAIT_FOR_RETRY,
            ]
        );

        if ($affectedRows > 0) {
            // Update local model to reflect DB state
            $this->status = self::STATUS_SOLVING;
            $this->solving_at = $solvingAt;
            return true;
        }

        // Task was already claimed by another process
        return false;
    }

    /**
     * Completes task processing and transitions to final state.
     *
     * On success: Archives runtime files, creates completed task record, deletes working task.
     * On failure: Marks task as failed and preserves for debugging.
     *
     * @param bool $isSuccessful Whether the task completed successfully
     * @return void
     */
    public function finalize($isSuccessful)
    {
        // Always archive runtime files for debugging/audit
        $this->archiveRuntimeFiles();

        if ($isSuccessful) {
            $this->handleSuccessfulCompletion();
        } else {
            $this->handleFailedCompletion();
        }
    }

    /**
     * Schedules a retry for the failed task.
     *
     * Increments retry counter, updates status, and queues for delayed execution.
     *
     * @param int         $delaySeconds Seconds to wait before retry
     * @param string|null $workerName   Target worker (null for auto-select)
     * @return void
     */
    public function scheduleRetry($delaySeconds, $workerName = null)
    {
        $workerName = $workerName ?: Worker::selectBestWorker();

        $this->status = self::STATUS_WAIT_FOR_RETRY;
        $this->retry_count++;
        $this->worker_name = $workerName;
        $this->save(false);

        $payload = [
            'type' => 'collector',
            'working_task_id' => $this->id,
        ];

        TaskQueue::scheduleRetry($payload, $delaySeconds, $workerName);
    }

    /**
     * Marks the task as permanently failed.
     *
     * @return bool True if save succeeded
     */
    public function markFailed()
    {
        $this->status = self::STATUS_FAILED;
        $this->end_time = $this->getCurrentFormattedTime();
        return $this->save(false);
    }

    /**
     * Handles successful task completion.
     *
     * @return void
     */
    private function handleSuccessfulCompletion()
    {
        $this->createCompletedTaskRecord();
        $this->cleanupActionCenterPayload();
        $this->delete();
    }

    /**
     * Handles failed task completion.
     *
     * @return void
     */
    private function handleFailedCompletion()
    {
        $this->status = self::STATUS_FAILED;
        $this->end_time = $this->getCurrentFormattedTime();
        $this->save(false);
    }

    /**
     * Creates a completed task record for audit/history.
     *
     * @return CompletedTask
     */
    private function createCompletedTaskRecord()
    {
        $completed = new CompletedTask();

        $completed->attributes = [
            'id'              => $this->id,
            'collector_id'    => $this->collector_id,
            'worker_name'     => $this->worker_name,
            'form_family'     => $this->form_family,
            'instance_id'     => $this->instance_id,
            'action_stack_id' => $this->action_stack_id,
            'index_name'      => $this->index_name,
            'run_type'        => $this->run_type,
            'start_time'      => $this->start_time,
            'solving_at'      => $this->solving_at,
            'end_time'        => $this->getCurrentFormattedTime(),
            'retry_count'     => $this->retry_count,
            'status'          => self::STATUS_COMPLETED,
        ];

        $completed->save(false);
        return $completed;
    }

    /**
     * Cleans up Action Center payload after successful completion.
     *
     * For tasks triggered by the Action Center, truncates the original
     * payload data to save storage space while preserving audit references.
     */
    private function cleanupActionCenterPayload()
    {
        if (empty($this->action_stack_id)) {
            return;
        }

        $actionStack = ActionStack::model()->findByPk($this->action_stack_id);
        if (!$actionStack) {
            return;
        }

        $params = json_decode($actionStack->params, true);
        if (!isset($params['collector_names'])) {
            return;
        }

        // Truncate payload, keeping only essential references
        $actionStack->params = json_encode([
            'collector_task_id' => $this->id,
            'collector_names'   => $params['collector_names'],
        ]);
        $actionStack->save(false);
    }

    /**
     * Archives runtime files to the persistent data directory.
     *
     * Compresses all files in the runtime directory into a ZIP archive
     * for potential recovery during retries.
     */
    private function archiveRuntimeFiles()
    {
        $dataDir = self::getDataDir($this->id);

        if (!$dataDir || !is_dir($dataDir)) {
            return;
        }

        $archiveFile = $dataDir . DIRECTORY_SEPARATOR . "task_{$this->id}.zip";

        try {
            $filesToArchive = $this->collectFilesForArchive($dataDir, $archiveFile);

            if (empty($filesToArchive)) {
                return;
            }

            // Remove existing archive before creating a new one
            if (file_exists($archiveFile)) {
                unlink($archiveFile);
            }

            $zip = new ZipArchive();
            if ($zip->open($archiveFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return;
            }

            foreach ($filesToArchive as $fileInfo) {
                $zip->addFile($fileInfo['realPath'], $fileInfo['relativePath']);
            }

            $zip->close();

            $this->deleteArchivedFiles($filesToArchive);
        } catch (Exception $e) {
            // Silently skip archiving on error — not critical for task completion
            Yii::log("Failed to archive task files: " . $e->getMessage(), 'warning');
        }
    }

    /**
     * Collects files for archiving, excluding the archive itself.
     *
     * @param string $dataDir     Data directory path
     * @param string $archiveFile Archive file path (excluded)
     * @return array File information for archiving
     */
    private function collectFilesForArchive($dataDir, $archiveFile)
    {
        $filesToArchive = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $dataDir,
                RecursiveDirectoryIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }

            $filePath = $file->getPathname();

            // Exclude the archive file itself
            if (realpath($filePath) === realpath($archiveFile)) {
                continue;
            }

            $realFilePath = realpath($filePath);
            if ($realFilePath === false) {
                continue;
            }

            $filesToArchive[] = [
                'realPath'     => $realFilePath,
                'relativePath' => str_replace($dataDir . DIRECTORY_SEPARATOR, '', $filePath),
            ];
        }

        return $filesToArchive;
    }

    /**
     * Deletes original files after archiving while preserving process.log
     * for debugging purposes.
     *
     * @param array $filesToArchive Files that were archived
     * @return void
     */
    private function deleteArchivedFiles($filesToArchive)
    {
        foreach ($filesToArchive as $fileInfo) {
            if (basename($fileInfo['realPath']) === 'process.log') {
                continue;
            }

            if (file_exists($fileInfo['realPath'])) {
                unlink($fileInfo['realPath']);
            }
        }
    }

    /**
     * Gets the current time formatted for database storage.
     *
     * @return string Formatted datetime
     */
    private function getCurrentFormattedTime()
    {
        return date(self::DATETIME_FORMAT, time());
    }
}
