<?php

/**
 * RecoverStuckTasks - Periodic recovery command for the Task Queue system.
 *
 * This command runs as a cron job to detect and recover tasks that have become
 * stuck due to worker crashes, network issues, or other failures.
 *
 * ## Recovery Strategy
 *
 * 1. **Find stuck tasks**: Query for tasks in recoverable states with stale timestamps
 * 2. **Re-fetch current state**: Prevents acting on outdated information (race safety)
 * 3. **Apply safety margin**: Skip tasks updated recently (another process may be handling)
 * 4. **Increment retry counter**: Only for tasks that were mid-execution when stuck
 * 5. **Re-queue or fail**: Based on remaining retry budget (configured per collector)
 *
 * ## Usage
 *
 * ```bash
 * # Run via cron every 5 minutes
 * php yiic recover recoverStuckTasks --ageMinutes=15 --batchSize=50
 * ```
 *
 * @package TaskQueue\Commands
 */
class RecoverStuckTasks extends CConsoleCommand
{
    const DEFAULT_AGE_MINUTES = 15;
    const DEFAULT_BATCH_SIZE = 50;
    const DEFAULT_MAX_RETRIES = 5;
    const DEFAULT_CHECKPOINT_DAYS = 30;

    /** Safety margin: skip tasks updated within this many seconds */
    const SAFETY_MARGIN_SECONDS = 60;

    /**
     * Main recovery action.
     *
     * @param int $ageMinutes   Tasks older than this are considered stuck
     * @param int $batchSize    Maximum tasks to recover per run
     * @param int $maxRetries   Maximum retry attempts before marking failed
     * @param int $checkpointDays Only recover tasks from the last N days
     * @return int Exit code (0 = success)
     */
    public function actionRecoverStuckTasks(
        $ageMinutes = self::DEFAULT_AGE_MINUTES,
        $batchSize = self::DEFAULT_BATCH_SIZE,
        $maxRetries = self::DEFAULT_MAX_RETRIES,
        $checkpointDays = self::DEFAULT_CHECKPOINT_DAYS
    ) {
        $startTime = microtime(true);
        $cutoffTime = $this->calculateCutoffTime($ageMinutes);
        $checkpointTime = $this->calculateCheckpointTime($checkpointDays);

        $this->log("Starting recovery (age={$ageMinutes}min, batch={$batchSize}, checkpoint={$checkpointDays}d)");

        $stuckTasks = $this->findStuckTasks($cutoffTime, $checkpointTime, $batchSize);
        $taskCount = count($stuckTasks);

        if ($taskCount === 0) {
            $this->log("No stuck tasks found.");
            return 0;
        }

        $this->log("Found {$taskCount} stuck task(s) to recover.");

        $stats = ['recovered' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($stuckTasks as $task) {
            $result = $this->recoverSingleTask($task, $maxRetries);
            $stats[$result]++;
        }

        $duration = round(microtime(true) - $startTime, 2);
        $this->log("Completed in {$duration}s. Recovered: {$stats['recovered']}, Skipped: {$stats['skipped']}, Failed: {$stats['failed']}");

        return 0;
    }

    /**
     * Finds tasks stuck in recoverable states.
     *
     * @param string $cutoffTime     Tasks updated before this are considered stuck
     * @param string $checkpointTime Ignore tasks older than this
     * @param int    $batchSize      Maximum tasks to return
     * @return array Array of WorkingTask models
     */
    private function findStuckTasks($cutoffTime, $checkpointTime, $batchSize)
    {
        $recoverableStatuses = [
            WorkingTask::STATUS_QUEUE,
            WorkingTask::STATUS_SOLVING,
            WorkingTask::STATUS_WAIT_FOR_RETRY,
        ];

        $criteria = new CDbCriteria();
        $criteria->addInCondition('status', $recoverableStatuses);
        $criteria->addCondition('updated_on < :cutoffTime');
        $criteria->addCondition('updated_on >= :checkpointTime');
        $criteria->params[':cutoffTime'] = $cutoffTime;
        $criteria->params[':checkpointTime'] = $checkpointTime;
        $criteria->order = 'updated_on ASC'; // Oldest first
        $criteria->limit = (int) $batchSize;

        return WorkingTask::model()->findAll($criteria);
    }

    /**
     * Recovers a single stuck task.
     *
     * Implements the race-safe recovery pattern:
     * 1. Re-fetch task to get latest state
     * 2. Check if still recoverable
     * 3. Apply safety margin check
     * 4. Increment retry count if was mid-execution
     * 5. Re-queue or mark failed
     *
     * @param WorkingTask $task       Original task reference
     * @param int         $maxRetries Maximum retry attempts
     * @return string 'recovered', 'skipped', or 'failed'
     */
    private function recoverSingleTask($task, $maxRetries)
    {
        $taskId = $task->id;

        // Re-fetch to get latest state (prevents race conditions)
        $freshTask = WorkingTask::model()->findByPk($taskId);
        if (!$freshTask) {
            $this->log("Task {$taskId}: not found, skipping");
            return 'skipped';
        }

        // Check if still in recoverable state
        if (!$freshTask->isRecoverable()) {
            $this->log("Task {$taskId}: already resolved (status={$freshTask->status}), skipping");
            return 'skipped';
        }

        // Safety margin: skip if recently updated
        if ($freshTask->wasUpdatedWithinSeconds(self::SAFETY_MARGIN_SECONDS)) {
            $this->log("Task {$taskId}: recently updated, skipping");
            return 'skipped';
        }

        $originalStatus = $freshTask->status;
        $this->log("Task {$taskId}: status={$originalStatus}, retries={$freshTask->retry_count}");

        // If mid-execution when stuck, increment retry count
        if ($originalStatus == WorkingTask::STATUS_SOLVING) {
            $freshTask->retry_count++;
        }

        // Check if max retries exceeded
        $effectiveMaxRetries = $this->getEffectiveMaxRetries($freshTask, $maxRetries);
        if ($freshTask->retry_count >= $effectiveMaxRetries) {
            $this->log("Task {$taskId}: exceeded max retries ({$effectiveMaxRetries}), marking FAILED");
            $freshTask->markFailed();
            return 'skipped';
        }

        return $this->requeueTask($freshTask);
    }

    /**
     * Gets effective max retries from collector config or default.
     *
     * @param WorkingTask $task       Task being recovered
     * @param int         $defaultMax Default max retries
     * @return int Effective max retry count
     */
    private function getEffectiveMaxRetries($task, $defaultMax)
    {
        $collector = DataCollector::model()->findByPk($task->collector_id);
        if ($collector) {
            return $collector->getMaxRetryCount();
        }

        return $defaultMax;
    }

    /**
     * Re-queues a task for processing.
     *
     * @param WorkingTask $task Task to re-queue
     * @return string 'recovered' or 'failed'
     */
    private function requeueTask($task)
    {
        $workerName = Worker::selectBestWorker();
        if (empty($workerName)) {
            $this->log("Task {$task->id}: no available worker");
            return 'failed';
        }

        // Reset to queue status and assign worker
        $task->status = WorkingTask::STATUS_QUEUE;
        $task->worker_name = $workerName;

        if (!$task->save(false)) {
            $this->log("Task {$task->id}: failed to update DB");
            return 'failed';
        }

        // Push to queue
        TaskQueue::dispatch([
            'type' => 'collector',
            'working_task_id' => $task->id,
        ], $workerName);

        $this->log("Task {$task->id}: recovered -> worker '{$workerName}'");
        return 'recovered';
    }

    /**
     * Calculates the cutoff time for stuck task detection.
     *
     * @param int $ageMinutes Age threshold in minutes
     * @return string Formatted datetime
     */
    private function calculateCutoffTime($ageMinutes)
    {
        return date('Y-m-d H:i:s', strtotime("-{$ageMinutes} minutes"));
    }

    /**
     * Calculates the checkpoint time for task scope.
     *
     * @param int $checkpointDays Days to look back
     * @return string Formatted datetime
     */
    private function calculateCheckpointTime($checkpointDays)
    {
        return date('Y-m-d H:i:s', strtotime("-{$checkpointDays} days"));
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
    }
}
