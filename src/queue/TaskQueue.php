<?php

/**
 * TaskQueue - Producer facade for the Task Queue system.
 *
 * Provides a simple interface for dispatching tasks to Beanstalkd queues.
 * Tasks are dispatched to specific workers (tubes) for processing.
 *
 * ## Usage
 *
 * ```php
 * // Dispatch immediately
 * TaskQueue::dispatch(['type' => 'collector', 'working_task_id' => 123], 'worker_1');
 *
 * // Schedule with delay (for retries)
 * TaskQueue::scheduleRetry(['type' => 'collector', 'working_task_id' => 123], 300, 'worker_retry');
 * ```
 *
 * ## Queue Configuration
 *
 * - Host: Configured via `QUEUE_HOST` environment variable
 * - Default tube: Configured via `QUEUE_TUBE` environment variable
 * - TTR (Time to Run): 300 seconds default
 *
 * @package TaskQueue\Queue
 */
class TaskQueue
{
    /** Default Beanstalkd host */
    const DEFAULT_HOST = '127.0.0.1';

    /** Default Beanstalkd port */
    const DEFAULT_PORT = 11300;

    /** Default tube name */
    const DEFAULT_TUBE = 'default';

    /** Default priority (lower = higher priority) */
    const DEFAULT_PRIORITY = 1024;

    /** @var Pheanstalk Beanstalkd client instance */
    private static $client = null;

    /**
     * Dispatches a task to the queue for immediate processing.
     *
     * @param array  $payload    Task payload (must include 'type' and relevant ID)
     * @param string $workerName Target worker/tube name
     * @return void
     */
    public static function dispatch($payload, $workerName = null)
    {
        $tube = $workerName ?: self::getDefaultTube();
        $json = json_encode($payload);

        self::getClient()
            ->useTube($tube)
            ->put($json);

        self::logDispatch($tube, $json);
    }

    /**
     * Schedules a task for delayed execution (used for retries).
     *
     * @param array  $payload      Task payload
     * @param int    $delaySeconds Seconds to wait before task becomes available
     * @param string $workerName   Target worker/tube name
     * @return void
     */
    public static function scheduleRetry($payload, $delaySeconds, $workerName = null)
    {
        $tube = $workerName ?: Worker::WORKER_RETRY;
        $json = json_encode($payload);

        self::getClient()
            ->useTube($tube)
            ->put($json, self::DEFAULT_PRIORITY, $delaySeconds);

        self::logDispatch($tube, $json, $delaySeconds);
    }

    /**
     * Counts the number of jobs in a tube.
     *
     * @param string $tubeName Tube to count
     * @return int Number of jobs
     */
    public static function countJobs($tubeName)
    {
        try {
            $stats = self::getClient()->statsTube($tubeName);
            return (int) $stats['total-jobs'];
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * Lists all available tubes.
     *
     * @return array Array of tube names
     */
    public static function listTubes()
    {
        return self::getClient()->listTubes();
    }

    /**
     * Gets or creates the Beanstalkd client.
     *
     * @return Pheanstalk Client instance
     */
    private static function getClient()
    {
        if (self::$client === null) {
            $host = self::getHost();
            self::$client = new Pheanstalk($host);
        }

        return self::$client;
    }

    /**
     * Gets the Beanstalkd host from environment or default.
     *
     * @return string Host address
     */
    private static function getHost()
    {
        // Check for environment constant or fall back to default
        if (defined('REnv::QUEUE_HOST')) {
            return REnv::QUEUE_HOST;
        }

        return self::DEFAULT_HOST;
    }

    /**
     * Gets the default tube name from environment or default.
     *
     * @return string Default tube name
     */
    private static function getDefaultTube()
    {
        if (defined('REnv::QUEUE_TUBE')) {
            return REnv::QUEUE_TUBE;
        }

        return self::DEFAULT_TUBE;
    }

    /**
     * Logs a dispatch event.
     *
     * @param string   $tube       Target tube
     * @param string   $json       Payload JSON
     * @param int|null $delay      Delay in seconds (null for immediate)
     */
    private static function logDispatch($tube, $json, $delay = null)
    {
        $message = $delay
            ? "[queue.dispatch] {$tube} (delay={$delay}s): {$json}"
            : "[queue.dispatch] {$tube}: {$json}";

        Yii::log($message, 'info', 'queue');
    }
}
