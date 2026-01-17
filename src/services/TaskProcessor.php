<?php

/**
 * External dependencies (not part of this extracted repository).
 *
 * These imports reference models from the parent application that
 * provide source data for three-tier payload recovery. They are
 * intentionally not included in this repository to maintain focus
 * on the task queue core functionality.
 */
Yii::import('application.models.SsInstanceStack');
Yii::import('application.modules.event.models.ActionStack');

/**
 * JSONPath library for payload navigation.
 * @see https://github.com/SoftCreatR/JSONPath
 */
use Flow\JSONPath\JSONPath;

/**
 * TaskProcessor - Core execution engine for the Task Queue system.
 *
 * This class orchestrates the complete task lifecycle:
 * 1. Validate task and collector exist and are runnable
 * 2. Atomically claim the task (prevent race conditions)
 * 3. Load task data with three-tier recovery
 * 4. Execute the task operation (insert/delete)
 * 5. Handle exceptions with retry logic
 * 6. Finalize by archiving files and updating status
 *
 * ## Three-Tier Payload Recovery
 *
 * Task payloads are loaded with resilience against file loss:
 *
 * ```
 * Tier 1: Load from runtime directory (fast, ephemeral)
 *         runtime/data-collector-tasks/{id}/
 *
 * Tier 2: Restore from data directory (persistent archive)
 *         data/data-collector-tasks/{id}/
 *
 * Tier 3: Reconstruct from original source (database)
 *         Re-fetch from form submission or Action Center event
 * ```
 *
 * @package TaskQueue\Services
 */
class TaskProcessor
{
    /** @var WorkingTask The task being processed */
    private $workingTask;

    /** @var DataCollector The collector configuration */
    private $collector;

    /** @var string Runtime directory path (ephemeral) */
    private $runtimeDir;

    /** @var string Data directory path (persistent) */
    private $dataDir;

    /** @var array Parsed collector configuration */
    private $config;

    /** @var array Original payload data */
    private $payload;

    /** @var array Extracted data payload for processing */
    private $dataPayload;

    /** @var bool Flag indicating successful execution */
    private $isSuccessful = false;

    /** @var array|null Retry parameters if retry was scheduled */
    private $retryParams = null;

    /**
     * Creates a new TaskProcessor for the given task ID.
     *
     * @param int $taskId Task identifier
     */
    public function __construct($taskId)
    {
        $this->runtimeDir = WorkingTask::getRuntimeDir($taskId);
        $this->dataDir = WorkingTask::getDataDir($taskId);
        $this->workingTask = WorkingTask::model()->findByPk($taskId);
    }

    /**
     * Main entry point: processes the task through its complete lifecycle.
     *
     * @return bool True if task completed successfully
     */
    public function process()
    {
        try {
            if (!$this->validateTaskAndCollector()) {
                return false;
            }

            if (!$this->claimTask()) {
                return false;
            }

            $this->executeTaskOperation();
            $this->isSuccessful = true;
        } catch (Exception $exception) {
            $this->handleException($exception);
        } finally {
            $this->finalize();
        }

        return $this->isSuccessful;
    }

    /**
     * Validates that the task and its collector exist and are processable.
     *
     * @return bool True if validation passes
     */
    private function validateTaskAndCollector()
    {
        if (!$this->workingTask || !$this->workingTask->isRunnable()) {
            return false;
        }

        $this->collector = DataCollector::model()->findByPk($this->workingTask->collector_id);
        if (!$this->collector) {
            return false;
        }

        return true;
    }

    /**
     * Claims the task for processing and loads required data.
     *
     * @return bool True if claim succeeded
     */
    private function claimTask()
    {
        $this->loadTaskData();
        $this->config = $this->collector->getConfig();

        return $this->workingTask->claimForProcessing();
    }

    /**
     * Loads task data using three-tier recovery strategy.
     *
     * Attempts in order:
     * 1. Load from runtime directory (fast path)
     * 2. Restore from data directory archive
     * 3. Reconstruct from original source (database)
     */
    private function loadTaskData()
    {
        // Tier 1: Try runtime directory
        $this->loadPayloadsFromDirectory($this->runtimeDir);

        // Tier 2: Restore from data directory if needed
        if ($this->arePayloadsMissing()) {
            $this->restoreFromDataDirectory();
            $this->loadPayloadsFromDirectory($this->runtimeDir);
        }

        // Tier 3: Reconstruct from original source if still missing
        if ($this->arePayloadsMissing()) {
            $this->reconstructFromOriginalSource();
            $this->loadPayloadsFromDirectory($this->runtimeDir);
        }

        $this->initializeEnvironment();
    }

    /**
     * Loads payload files from a directory.
     *
     * @param string $directory Directory to load from
     */
    private function loadPayloadsFromDirectory($directory)
    {
        $this->payload = FileUtils::readJson("{$directory}/payload.json");
        $this->dataPayload = FileUtils::readJson("{$directory}/data.json");
    }

    /**
     * Checks if either required payload is missing.
     *
     * @return bool True if payloads need recovery
     */
    private function arePayloadsMissing()
    {
        return $this->payload === null || $this->dataPayload === null;
    }

    /**
     * Restores payload files from the persistent data directory.
     *
     * Checks for archived ZIP first, then individual files.
     */
    private function restoreFromDataDirectory()
    {
        $this->ensureDirectoryExists($this->runtimeDir);

        // Try ZIP archive first
        $archivePath = "{$this->dataDir}/task_{$this->workingTask->id}.zip";
        if (file_exists($archivePath)) {
            $zip = new ZipArchive();
            if ($zip->open($archivePath) === true) {
                $zip->extractTo($this->runtimeDir);
                $zip->close();
                return;
            }
        }

        // Fall back to individual files
        foreach (['payload.json', 'data.json'] as $filename) {
            $src = "{$this->dataDir}/{$filename}";
            $dst = "{$this->runtimeDir}/{$filename}";
            if (file_exists($src) && !file_exists($dst)) {
                copy($src, $dst);
            }
        }
    }

    /**
     * Reconstructs payloads from the original triggering source.
     *
     * Determines source type from task metadata and fetches from database.
     */
    private function reconstructFromOriginalSource()
    {
        $meta = $this->getTaskMetadata();
        $subPayloadIndex = $meta['sub_payload_index'] ?? null;

        $sourceType = $this->workingTask->getSourceType();
        $sourceId = $this->getSourceId($sourceType);

        if (!$sourceId) {
            return;
        }

        $sourceData = $this->fetchSourceData($sourceType, $sourceId);
        if (!$sourceData) {
            return;
        }

        $this->writeReconstructedPayloads($sourceData, $subPayloadIndex);
    }

    /**
     * Gets the source ID based on source type.
     *
     * @param string|null $sourceType Source type constant
     * @return mixed Source identifier or null
     */
    private function getSourceId($sourceType)
    {
        if ($sourceType === WorkingTask::SOURCE_TYPE_FORM_INSTANCE) {
            return $this->workingTask->instance_id;
        }

        if ($sourceType === WorkingTask::SOURCE_TYPE_ACTION_CENTER) {
            return $this->workingTask->action_stack_id;
        }

        return null;
    }

    /**
     * Fetches source data from the database.
     *
     * @param string $sourceType Source type constant
     * @param mixed  $sourceId   Source identifier
     * @return array|null Source data or null if not found
     */
    private function fetchSourceData($sourceType, $sourceId)
    {
        if ($sourceType === WorkingTask::SOURCE_TYPE_FORM_INSTANCE) {
            // Fetch from Form submission instance
            $instance = SsInstanceStack::model()->findByAttributes(['uuid' => $sourceId]);
            if ($instance && $instance->original_params) {
                return json_decode($instance->original_params, true);
            }
        }

        if ($sourceType === WorkingTask::SOURCE_TYPE_ACTION_CENTER) {
            // Fetch from Action Center event
            $actionStack = ActionStack::model()->findByPk($sourceId);
            if ($actionStack && $actionStack->params) {
                return json_decode($actionStack->params, true);
            }
        }

        return null;
    }

    /**
     * Writes reconstructed payloads to the runtime directory.
     *
     * @param array    $sourceData      Original source data
     * @param int|null $subPayloadIndex Index for sub-payload extraction
     */
    private function writeReconstructedPayloads($sourceData, $subPayloadIndex)
    {
        $this->ensureDirectoryExists($this->runtimeDir);

        // Write full payload
        file_put_contents(
            "{$this->runtimeDir}/payload.json",
            json_encode($sourceData, JSON_PRETTY_PRINT)
        );

        // Extract and write data payload
        $dataPayload = $this->extractDataPayload($sourceData, $subPayloadIndex);
        file_put_contents(
            "{$this->runtimeDir}/data.json",
            json_encode($dataPayload, JSON_PRETTY_PRINT)
        );
    }

    /**
     * Extracts data payload using collector's JSONPath configuration.
     *
     * @param array    $sourceData      Source data
     * @param int|null $subPayloadIndex Sub-payload index
     * @return array Extracted data
     */
    private function extractDataPayload($sourceData, $subPayloadIndex)
    {
        if (!$this->collector || empty($this->collector->data_paths)) {
            return [];
        }

        $jsonPath = new JSONPath($sourceData);
        $allData = $jsonPath->find($this->collector->data_paths)->getData();

        if (!is_array($allData)) {
            return [];
        }

        if ($subPayloadIndex !== null && isset($allData[$subPayloadIndex])) {
            return $allData[$subPayloadIndex];
        }

        return $allData[0] ?? [];
    }

    /**
     * Gets task metadata from the JSON meta column.
     *
     * @return array Metadata array
     */
    private function getTaskMetadata()
    {
        if (empty($this->workingTask->meta)) {
            return [];
        }

        return json_decode($this->workingTask->meta, true) ?: [];
    }

    /**
     * Initializes the processing environment after payloads are loaded.
     */
    private function initializeEnvironment()
    {
        TaskHelper::setGlobalProjectCode($this->payload);
    }

    /**
     * Executes the task operation based on run type.
     *
     * @throws Exception If operation fails or run type is unsupported
     */
    private function executeTaskOperation()
    {
        $runType = strtolower($this->workingTask->run_type);
        $scriptTimeout = $this->getScriptTimeout();

        switch ($runType) {
            case DataCollector::RUN_TYPE_INSERT:
                TaskHelper::handleInsert(
                    $this->collector,
                    $this->runtimeDir,
                    $this->dataPayload,
                    $this->payload,
                    $this->workingTask->index_name,
                    $scriptTimeout
                );
                break;

            case DataCollector::RUN_TYPE_DELETE:
                TaskHelper::handleDelete(
                    $this->collector,
                    $this->runtimeDir,
                    $this->payload,
                    $this->dataPayload,
                    $this->workingTask->index_name
                );
                break;

            default:
                throw new Exception("Unsupported run type: {$runType}");
        }
    }

    /**
     * Gets the script timeout from configuration.
     *
     * @return int Timeout in seconds
     */
    private function getScriptTimeout()
    {
        $default = 300; // 5 minutes

        if (isset($this->config['script_timeout_seconds'])) {
            return (int) $this->config['script_timeout_seconds'];
        }

        return $default;
    }

    /**
     * Handles exceptions during task processing.
     *
     * Logs the error and schedules a retry if allowed.
     *
     * @param Exception $exception The caught exception
     */
    private function handleException($exception)
    {
        TaskHelper::logProcess($this->runtimeDir, $exception->getMessage());

        $this->retryParams = $this->handleRetry();
    }

    /**
     * Handles retry logic with exponential backoff.
     *
     * @return array|null Retry parameters if scheduled, null otherwise
     */
    private function handleRetry()
    {
        if (!$this->collector->canRetry($this->workingTask->retry_count)) {
            TaskHelper::logProcess($this->runtimeDir, 'Max retries exceeded, marking as failed');
            return null;
        }

        $delaySeconds = $this->collector->calculateRetryDelay($this->workingTask->retry_count);
        $nextRetryCount = $this->workingTask->retry_count + 1;
        $maxRetries = $this->collector->getMaxRetryCount();

        TaskHelper::logProcess(
            $this->runtimeDir,
            "Scheduling retry {$nextRetryCount}/{$maxRetries} in {$delaySeconds} seconds"
        );

        $this->workingTask->scheduleRetry($delaySeconds);

        return [
            'retry_count' => $nextRetryCount,
            'delay_seconds' => $delaySeconds,
            'max_retries' => $maxRetries,
        ];
    }

    /**
     * Finalizes task processing.
     *
     * Moves files to persistent storage and updates task status.
     */
    private function finalize()
    {
        if (!$this->workingTask) {
            return;
        }

        // Skip finalization if waiting for retry
        if ($this->workingTask->status === WorkingTask::STATUS_WAIT_FOR_RETRY) {
            $this->reportStatus();
            return;
        }

        $this->moveFilesToDataDirectory();
        $this->workingTask->finalize($this->isSuccessful);
        $this->reportStatus();
    }

    /**
     * Moves files from runtime to data directory for archival.
     */
    private function moveFilesToDataDirectory()
    {
        if (!is_dir($this->runtimeDir)) {
            return;
        }

        $this->ensureDirectoryExists($this->dataDir);

        $files = glob("{$this->runtimeDir}/*");
        foreach ($files as $file) {
            $filename = basename($file);
            $destination = "{$this->dataDir}/{$filename}";
            rename($file, $destination);
        }
    }

    /**
     * Reports task execution status via configured channels.
     */
    private function reportStatus()
    {
        $status = $this->isSuccessful
            ? WorkingTask::MSG_SUCCESS
            : ($this->retryParams ? WorkingTask::MSG_WAIT_FOR_RETRY : WorkingTask::MSG_ERROR);

        TaskHelper::reportExecutionStatus(
            $this->collector,
            $this->workingTask,
            $this->config,
            $status,
            $this->retryParams
        );
    }

    /**
     * Ensures a directory exists, creating it if necessary.
     *
     * @param string $path Directory path
     */
    private function ensureDirectoryExists($path)
    {
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }
    }
}
