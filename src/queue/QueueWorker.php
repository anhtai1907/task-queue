<?php

/**
 * QueueWorker - Consumer process for the Task Queue system.
 *
 * Long-running process that reserves jobs from Beanstalkd and dispatches
 * them to TaskProcessor for execution. This worker handles collector tasks
 * which represent the core data collection pipeline.
 *
 * ## Usage
 *
 * ```bash
 * # Start worker for a specific tube
 * php yiic queue consume --tube=worker_1
 *
 * # Start retry worker (handles delayed retries)
 * php yiic queue consumeRetry --tube=worker_retry
 * ```
 *
 * @package TaskQueue\Queue
 */
class QueueWorker extends CConsoleCommand
{
    /** Default reserve timeout in seconds */
    const RESERVE_TIMEOUT = 30;

    /** @var Pheanstalk Beanstalkd client */
    protected $client;

    /**
     * Main consumer loop for collector tasks.
     *
     * Watches the specified tube and processes jobs as they arrive.
     * Each job triggers a TaskProcessor execution.
     *
     * @param string $tube Tube name to watch
     */
    public function actionConsume($tube = null)
    {
        $tube = $tube ?: TaskQueue::DEFAULT_TUBE;

        $this->initializeClient($tube);
        $this->log("Started worker on tube: {$tube}");

        while ($job = $this->client->reserve(self::RESERVE_TIMEOUT)) {
            $this->processCollectorJob($job);
            $this->client->delete($job);
        }
    }

    /**
     * Consumer loop for retry tasks (delayed execution).
     *
     * Jobs on this tube have been delayed due to previous failures.
     * They are processed when their delay expires.
     *
     * @param string $tube Tube name (defaults to worker_retry)
     */
    public function actionConsumeRetry($tube = null)
    {
        $tube = $tube ?: Worker::WORKER_RETRY;

        $this->initializeClient($tube);
        $this->log("Started retry worker on tube: {$tube}");

        while ($job = $this->client->reserve()) {
            $this->processCollectorJob($job);
            $this->client->delete($job);
        }
    }

    /**
     * Processes a collector job.
     *
     * @param object $job Beanstalkd job
     */
    private function processCollectorJob($job)
    {
        $data = $this->decodeJob($job);
        if ($data === null) {
            return;
        }

        $taskId = $data['working_task_id'] ?? null;
        if (!$taskId) {
            $this->log("Invalid job: missing working_task_id");
            return;
        }

        $this->log("Processing task: {$taskId}");

        try {
            $processor = new TaskProcessor($taskId);
            $result = $processor->process();

            $status = $result ? 'SUCCESS' : 'FAILED';
            $this->log("Task {$taskId}: {$status}");
        } catch (Exception $e) {
            $this->log("Task {$taskId} ERROR: " . $e->getMessage());
        }
    }

    /**
     * Decodes job payload from JSON.
     *
     * @param object $job Beanstalkd job
     * @return array|null Decoded data or null on failure
     */
    private function decodeJob($job)
    {
        $json = $job->getData();
        $this->log("Received: {$json}");

        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->log("Invalid JSON: " . json_last_error_msg());
            return null;
        }

        return $data;
    }

    /**
     * Initializes the Beanstalkd client and watches the specified tube.
     *
     * @param string $tube Tube to watch
     */
    private function initializeClient($tube)
    {
        $host = defined('REnv::QUEUE_HOST') ? REnv::QUEUE_HOST : '127.0.0.1';
        $this->client = new Pheanstalk($host);
        $this->client->watch($tube)->ignore('default');
    }

    /**
     * Logs a message with timestamp.
     *
     * @param string $message Message to log
     */
    private function log($message)
    {
        $timestamp = date('Y-m-d H:i:s');
        echo "[{$timestamp}] {$message}\n";
        Yii::log("[queue.worker] {$message}", 'info', 'queue');
    }
}
