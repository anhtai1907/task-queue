<?php

/**
 * External dependencies (not part of this extracted repository).
 */
Yii::import('application.extensions.utils.DbUtils');

/**
 * JSONPath library for payload navigation.
 * @see https://github.com/SoftCreatR/JSONPath
 */
use Flow\JSONPath\JSONPath;

/**
 * TaskHelper - Utility methods for task execution in the Task Queue system.
 *
 * Provides helper functions for:
 * - Script placeholder replacement (%%param%%, ##jsonpath##)
 * - Insert and delete operation handlers
 * - Process logging
 * - Status reporting
 * - Global project code management
 *
 * ## Placeholder Patterns
 *
 * | Pattern        | Source           | Example                    |
 * |----------------|------------------|----------------------------|
 * | `%%param%%`    | Data payload     | `%%customer_id%%`          |
 * | `##jsonpath##` | Full payload     | `##$.data.customer_id##`   |
 *
 * @package TaskQueue\Helpers
 */
class TaskHelper
{
    /**
     * Sets the global project code from payload data.
     *
     * Used for multi-tenant environments where scripts need
     * access to the current project context.
     *
     * @param array|null $payload Payload containing project_code
     */
    public static function setGlobalProjectCode($payload)
    {
        if (empty($payload)) {
            return;
        }

        if (!empty($payload['source_project_code'])) {
            $GLOBALS['project_code'] = $payload['source_project_code'];
        }

        if (!empty($payload['project_code'])) {
            $GLOBALS['project_code'] = $payload['project_code'];
        }
    }

    /**
     * Sets global project code from script execution result.
     *
     * @param array $records Result records from script execution
     */
    public static function setGlobalProjectCodeFromResult($records)
    {
        if (!isset($records[0])) {
            return;
        }

        if (isset($records[0]['project_code'])) {
            $GLOBALS['project_code'] = $records[0]['project_code'];
        } elseif (isset($records[0]['source_project_code'])) {
            $GLOBALS['project_code'] = $records[0]['source_project_code'];
        }
    }

    /**
     * Replaces %%param%% placeholders with values from data payload.
     *
     * @param string $script      Script content (modified in place)
     * @param array  $dataPayload Data payload with replacement values
     */
    public static function replaceDataPlaceholders(&$script, $dataPayload)
    {
        preg_match_all('/%%([^%%]+)%%/', $script, $matches);

        foreach ($matches[1] as $match) {
            $key = trim($match);

            if (isset($dataPayload[$key])) {
                $value = addslashes($dataPayload[$key]);
                $script = str_replace("%%{$match}%%", $value, $script);
            }
        }
    }

    /**
     * Replaces ##jsonpath## placeholders with values from payload.
     *
     * @param string   $script   Script content (modified in place)
     * @param JSONPath $jsonPath JSONPath instance for value extraction
     */
    public static function replaceJsonPathPlaceholders(&$script, $jsonPath)
    {
        preg_match_all('/##([^##]+)##/', $script, $matches);

        foreach ($matches[1] as $path) {
            $value = self::extractJsonPathValue($jsonPath, $path);
            $script = str_replace("##{$path}##", addslashes($value), $script);
        }
    }

    /**
     * Replaces all placeholder types in a script.
     *
     * @param string   $script      Script content (modified in place)
     * @param array    $dataPayload Data payload for %%placeholders%%
     * @param JSONPath $jsonPath    JSONPath instance for ##placeholders##
     */
    public static function replaceScriptPlaceholders(&$script, $dataPayload, $jsonPath)
    {
        self::replaceDataPlaceholders($script, $dataPayload);
        self::replaceJsonPathPlaceholders($script, $jsonPath);
    }

    /**
     * Handles an insert operation for a collector task.
     *
     * Executes the collector script and processes the result.
     *
     * @param DataCollector $collector     Collector configuration
     * @param string        $runtimeDir    Working directory
     * @param array         $dataPayload   Extracted data payload
     * @param array         $fullPayload   Full original payload
     * @param string        $indexName     Target index name(s)
     * @param int           $scriptTimeout Timeout in seconds
     * @throws Exception If script execution fails
     */
    public static function handleInsert(
        $collector,
        $runtimeDir,
        $dataPayload,
        $fullPayload,
        $indexName,
        $scriptTimeout = 300
    ) {
        $script = $collector->collector_script;
        $scriptType = $collector->getScriptType();

        // Prepare script with placeholders
        $jsonPath = new JSONPath($fullPayload);

        if ($scriptType === DataCollector::SCRIPT_TYPE_SQL) {
            self::replaceScriptPlaceholders($script, $dataPayload, $jsonPath);
        }

        // Save script for debugging
        file_put_contents("{$runtimeDir}/script.txt", $script);

        // Execute script
        $records = self::executeScript($scriptType, $script, $runtimeDir, $scriptTimeout);

        if (isset($records['error'])) {
            throw new Exception(json_encode($records));
        }

        // Save SQL result for downstream processing
        if ($scriptType === DataCollector::SCRIPT_TYPE_SQL) {
            FileUtils::writeJson("{$runtimeDir}/result.json", $records);
        }

        self::setGlobalProjectCodeFromResult($records);

        // Index results (placeholder for actual indexing logic)
        self::logProcess($runtimeDir, "Insert completed with " . count($records) . " records");
    }

    /**
     * Handles a delete operation for a collector task.
     *
     * @param DataCollector $collector   Collector configuration
     * @param string        $runtimeDir  Working directory
     * @param array         $fullPayload Full original payload
     * @param array         $dataPayload Extracted data payload
     * @param string        $indexName   Target index name(s)
     * @throws Exception If delete operation fails
     */
    public static function handleDelete(
        $collector,
        $runtimeDir,
        $fullPayload,
        $dataPayload,
        $indexName
    ) {
        $deleteQuery = $collector->delete_query;

        // Extract delete params if provided
        $deleteParams = null;
        if (isset($fullPayload['delete_params'])) {
            $deleteParams = json_decode($fullPayload['delete_params'], true);
        }

        // Replace placeholders
        if ($deleteParams !== null) {
            self::replaceDataPlaceholders($deleteQuery, $deleteParams);
        }

        $jsonPath = new JSONPath($fullPayload);
        self::replaceScriptPlaceholders($deleteQuery, $dataPayload, $jsonPath);

        // Save query for debugging
        file_put_contents("{$runtimeDir}/script.txt", $deleteQuery);

        // Execute delete (placeholder for actual delete logic)
        self::logProcess($runtimeDir, "Delete operation completed");
    }

    /**
     * Executes a script using the appropriate language handler.
     *
     * @param string $scriptType Script type (php, python, r, sql)
     * @param string $script     Script content
     * @param string $runtimeDir Working directory
     * @param int    $timeout    Timeout in seconds
     * @return array Result data
     * @throws Exception If execution fails
     */
    public static function executeScript($scriptType, $script, $runtimeDir, $timeout = 300)
    {
        switch (strtolower($scriptType)) {
            case DataCollector::SCRIPT_TYPE_R:
                return ScriptExecutor::executeR($script, $runtimeDir, $timeout);

            case DataCollector::SCRIPT_TYPE_PHP:
                return ScriptExecutor::executePhp($script, $runtimeDir, $timeout);

            case DataCollector::SCRIPT_TYPE_PYTHON:
                return ScriptExecutor::executePython($script, $runtimeDir, $timeout);

            case DataCollector::SCRIPT_TYPE_SQL:
                // SQL execution returns array of records
                return self::executeSql($script);

            default:
                throw new Exception("Unsupported script type: {$scriptType}");
        }
    }

    /**
     * Executes a SQL query and returns results.
     *
     * Delegates to the framework's database utility for query execution.
     * This is a thin wrapper to maintain consistent interface.
     *
     * @param string $sql SQL query to execute
     * @return array Query results as associative array
     */
    private static function executeSql($sql)
    {
        // DbUtils::querySql is a framework utility that:
        // - Executes the SQL query against the configured database
        // - Returns results as an associative array
        // - Handles connection management and error handling
        return DbUtils::querySql($sql, false);
    }

    /**
     * Extracts a value using JSONPath.
     *
     * @param JSONPath $jsonPath JSONPath instance
     * @param string   $path     Path expression
     * @return string Extracted value as string
     */
    private static function extractJsonPathValue($jsonPath, $path)
    {
        try {
            $value = $jsonPath->find($path)->getData();

            if (!is_array($value)) {
                return '';
            }

            // Filter and clean values
            $value = array_filter(array_map('trim', $value), function ($v) {
                return $v !== '' && $v !== null;
            });

            if (count($value) > 1) {
                return '"' . implode('", "', $value) . '"';
            }

            return $value[0] ?? '';
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Reports task execution status via configured channels.
     *
     * @param DataCollector $collector   Collector configuration
     * @param WorkingTask   $task        Task being reported
     * @param array         $config      Parsed collector config
     * @param string        $status      Status message
     * @param array|null    $retryParams Retry parameters if applicable
     * @return array Status payload
     */
    public static function reportExecutionStatus(
        $collector,
        $task,
        $config,
        $status,
        $retryParams = null
    ) {
        $payload = [
            'task_id'        => $task->id,
            'task_run_type'  => $task->run_type,
            'collector_name' => $collector->collector_name,
            'index_name'     => $task->index_name,
            'status'         => $status,
            'retry_info'     => $retryParams,
        ];

        // Webhook notification if configured
        $webhookEnabled = $config['webhook_enabled'] ?? false;
        $webhookUrl = $config['webhook_url'] ?? null;

        if ($webhookEnabled && !empty($webhookUrl)) {
            self::sendWebhook($webhookUrl, $payload);
        }

        return $payload;
    }

    /**
     * Sends a webhook notification.
     *
     * @param string $url     Webhook URL
     * @param array  $payload Data to send
     * @return bool True if successful
     */
    private static function sendWebhook($url, $payload)
    {
        try {
            $ch = curl_init($url);

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'User-Agent: TaskQueue/1.0',
                ],
                CURLOPT_TIMEOUT        => 10,
            ]);

            curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return $httpCode >= 200 && $httpCode < 300;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Logs a message to the process log file.
     *
     * @param string $runtimeDir Working directory
     * @param mixed  $message    Message to log (string or array)
     * @param bool   $timestamp  Include timestamp (default true)
     */
    public static function logProcess($runtimeDir, $message, $timestamp = true)
    {
        $logFile = "{$runtimeDir}/process.log";

        if (!is_string($message)) {
            $message = json_encode($message, JSON_PRETTY_PRINT);
        }

        if ($timestamp) {
            $message = '[' . date('Y-m-d H:i:s') . '] ' . $message;
        }

        file_put_contents($logFile, $message . "\n", FILE_APPEND);
    }
}
