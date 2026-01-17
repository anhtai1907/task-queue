<?php

/**
 * DataCollector - Collector configuration model for the Task Queue system.
 *
 * This model represents a data collection pipeline configuration. It defines
 * what script to run, how to process data, and retry behavior for failed tasks.
 *
 * ## Retry Configuration
 *
 * Each collector can define custom retry behavior via the `config` JSON column:
 *
 * ```json
 * {
 *   "task_retry_enabled": true,
 *   "task_max_retry_count": 5,
 *   "task_retry_delay_minutes": 5
 * }
 * ```
 *
 * Retry delay uses exponential backoff: `base_delay × 2^retry_count`
 *
 * ## Database Table: data_collector
 *
 * @property int    $id                        Primary key
 * @property string $collector_name            Unique identifier for this collector
 * @property string $index_name                Target index for processed data
 * @property string $collector_script          Script to execute for data collection
 * @property string $collector_script_type     Script type: 'php', 'python', 'r', 'sql'
 * @property string $run_types                 Supported operations: 'insert', 'delete'
 * @property string $data_paths                JSONPath expression for payload extraction
 * @property string $delete_query              SQL query for delete operations
 * @property string $config                    JSON configuration (retry settings, webhooks)
 * @property int    $status                    Active status (1 = enabled, 0 = disabled)
 * @property string $created_on                Record creation timestamp
 * @property string $updated_on                Record last update timestamp
 * @property int    $created_by                User ID who created the collector
 * @property int    $updated_by                User ID who last updated the collector
 *
 * @package TaskQueue\Models
 */
class DataCollector extends CActiveRecord
{
    const SCRIPT_TYPE_PHP = 'php';
    const SCRIPT_TYPE_PYTHON = 'python';
    const SCRIPT_TYPE_R = 'r';
    const SCRIPT_TYPE_SQL = 'sql';

    const RUN_TYPE_INSERT = 'insert';
    const RUN_TYPE_DELETE = 'delete';

    const STATUS_ACTIVE = 1;
    const STATUS_INACTIVE = 0;

    /** Default: retry is enabled */
    const DEFAULT_RETRY_ENABLED = true;

    /** Default: 5 minute base delay for retries */
    const DEFAULT_RETRY_DELAY_MINUTES = 5;

    /** Default: maximum 3 retry attempts */
    const DEFAULT_MAX_RETRY_COUNT = 3;

    /**
     * Returns the database table name.
     *
     * @return string
     */
    public function tableName()
    {
        return 'data_collector';
    }

    /**
     * Returns the static model of the specified AR class.
     *
     * @param string $className Active record class name
     * @return DataCollector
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
            ['collector_name, index_name', 'required'],
            ['collector_name', 'unique'],
            ['created_by, updated_by, status', 'numerical', 'integerOnly' => true],
            ['index_name, data_paths', 'length', 'max' => 255],
            ['collector_script_type, run_types', 'length', 'max' => 20],
            ['collector_script, delete_query, config, created_on, updated_on', 'safe'],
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
            'workingTasks' => [self::HAS_MANY, 'WorkingTask', 'collector_id'],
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
            'id'                    => 'ID',
            'collector_name'        => 'Collector Name',
            'index_name'            => 'Index Name',
            'collector_script'      => 'Collector Script',
            'collector_script_type' => 'Script Type',
            'run_types'             => 'Run Types',
            'data_paths'            => 'Data Paths',
            'config'                => 'Configuration',
            'status'                => 'Status',
        ];
    }

    /**
     * Parses the JSON config column into an associative array.
     *
     * @return array Configuration values with defaults applied
     */
    public function getConfig()
    {
        $config = [];

        if (!empty($this->config)) {
            $decoded = json_decode($this->config, true);
            if (is_array($decoded)) {
                $config = $decoded;
            }
        }

        return $config;
    }

    /**
     * Checks if retry is enabled for this collector.
     *
     * @return bool True if retry is enabled
     */
    public function isRetryEnabled()
    {
        $config = $this->getConfig();
        return $config['task_retry_enabled'] ?? self::DEFAULT_RETRY_ENABLED;
    }

    /**
     * Gets the maximum retry count for this collector.
     *
     * @return int Maximum retry attempts
     */
    public function getMaxRetryCount()
    {
        $config = $this->getConfig();
        return (int) ($config['task_max_retry_count'] ?? self::DEFAULT_MAX_RETRY_COUNT);
    }

    /**
     * Gets the base retry delay in minutes for this collector.
     *
     * @return int Base delay in minutes (before exponential backoff)
     */
    public function getRetryDelayMinutes()
    {
        $config = $this->getConfig();
        return (int) ($config['task_retry_delay_minutes'] ?? self::DEFAULT_RETRY_DELAY_MINUTES);
    }

    /**
     * Calculates the retry delay in seconds for a given attempt.
     *
     * Uses exponential backoff: base_delay × 2^retry_count × 60 seconds
     *
     * @param int $retryCount Current retry attempt (0-based)
     * @return int Delay in seconds
     */
    public function calculateRetryDelay($retryCount)
    {
        $baseDelayMinutes = $this->getRetryDelayMinutes();
        $multiplier = pow(2, $retryCount);

        return $baseDelayMinutes * $multiplier * 60;
    }

    /**
     * Checks if a task can be retried based on current retry count.
     *
     * @param int $currentRetryCount Current retry attempts
     * @return bool True if retry is allowed
     */
    public function canRetry($currentRetryCount)
    {
        if (!$this->isRetryEnabled()) {
            return false;
        }

        return $currentRetryCount < $this->getMaxRetryCount();
    }

    /**
     * Gets the list of supported run types for this collector.
     *
     * @return array Array of run type strings
     */
    public function getRunTypes()
    {
        if (empty($this->run_types)) {
            return [self::RUN_TYPE_INSERT];
        }

        return array_map('trim', explode(',', $this->run_types));
    }

    /**
     * Checks if a specific run type is supported.
     *
     * @param string $runType Run type to check
     * @return bool True if supported
     */
    public function supportsRunType($runType)
    {
        return in_array($runType, $this->getRunTypes());
    }

    /**
     * Gets the script type constant.
     *
     * @return string Script type
     */
    public function getScriptType()
    {
        return strtolower($this->collector_script_type);
    }

    /**
     * Checks if the script type is valid.
     *
     * @return bool True if valid script type
     */
    public function hasValidScriptType()
    {
        $validTypes = [
            self::SCRIPT_TYPE_PHP,
            self::SCRIPT_TYPE_PYTHON,
            self::SCRIPT_TYPE_R,
            self::SCRIPT_TYPE_SQL,
        ];

        return in_array($this->getScriptType(), $validTypes);
    }
}
