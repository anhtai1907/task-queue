# Crash Recovery

> Detecting and recovering orphaned tasks when workers crash mid-execution.

---

## The Problem

Workers can crash at any point during task processing:

| Failure Point | What Happens |
|---------------|--------------|
| **During script execution** | The script is killed mid-run; task remains in `SOLVING` status |
| **During database update** | Connection drops before status can be updated |
| **Node restart** | Docker container is replaced; all worker processes terminate |
| **OOM kill** | Operating system kills the process due to memory exhaustion |

In all these cases, the task is left in an inconsistent state:
- The **database** shows `status = SOLVING` (in progress)
- The **queue** job may or may not still exist
- The **worker** that was processing it is gone

Without intervention, these tasks would remain stuck forever.

---

## The Solution

A **periodic recovery cron** that:
1. Finds tasks that appear stuck (in progress but not updated recently)
2. Safely re-queues them for another worker to process
3. Respects retry limits to avoid infinite loops

```
┌─────────────────────────────────────────────────────────────────────────┐
│                        CRASH RECOVERY FLOW                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│     RecoverStuckTasks (Cron)                                            │
│            │                                                            │
│            │  1. Query: Find tasks with stale timestamps                │
│            │     WHERE status IN (QUEUE, SOLVING, WAIT_FOR_RETRY)       │ 
│            │     AND updated_on < (NOW - threshold)                     │
│            ▼                                                            │
│   ┌─────────────────┐                                                   │
│   │ Candidate Tasks │                                                   │
│   └────────┬────────┘                                                   │
│            │                                                            │
│            │  2. For each task: Re-fetch fresh state                    │
│            ▼                                                            │
│   ┌─────────────────┐                                                   │
│   │ Fresh Task Data │                                                   │
│   └────────┬────────┘                                                   │
│            │                                                            │
│            │  3. Check: Was it updated recently?                        │
│            │     (Another process may be handling it)                   │
│            ▼                                                            │
│      ┌─────┴─────┐                                                      │
│      │           │                                                      │
│      ▼           ▼                                                      │
│   Recently     Stale                                                    │
│   Updated      Task                                                     │
│      │           │                                                      │
│      │           │  4. If status was SOLVING: increment retry_count     │
│      ▼           ▼                                                      │
│    SKIP     ┌────┴────┐                                                 │
│             │         │                                                 │
│             ▼         ▼                                                 │
│         Retries    Retries                                              │
│         Remaining  Exhausted                                            │
│             │         │                                                 │
│             │         │  5. Mark as FAILED                              │
│             ▼         ▼                                                 │
│         RE-QUEUE   FAILED                                               │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## Why Re-Fetch Before Acting?

The recovery cron reads a batch of potentially stuck tasks, but by the time it processes each one, the situation may have changed:

```
Time     Recovery Cron                    Original Worker
─────    ─────────────                    ───────────────
T1       Reads task (status=SOLVING)
T2                                        Completes task (status=COMPLETED)
T3       Acts on stale data → DUPLICATE!
```

**The fix:** Re-fetch the task immediately before acting:

```php
// Dangerous: Acting on stale data
foreach ($stuckTasks as $task) {
    $this->requeue($task);  // May duplicate!
}

// Safe: Re-fetch before acting
foreach ($stuckTasks as $task) {
    $freshTask = WorkingTask::model()->findByPk($task->id);
    if ($this->isStillStuck($freshTask)) {
        $this->requeue($freshTask);
    }
}
```

This pattern prevents race conditions between recovery and normal processing.

---

## The Safety Margin

Even after re-fetching, we apply a **safety margin** before acting:

```php
private function isStillStuck($task)
{
    $updatedAt = strtotime($task->updated_on);
    $threshold = time() - self::SAFETY_MARGIN_SECONDS;
    
    // Only consider stuck if not updated within safety margin
    return $updatedAt < $threshold;
}
```

**Why?**
- A task might have just started processing
- Network latency might delay our view of updates
- The safety margin (e.g., 60 seconds) provides a buffer

---

## Handling Different Stuck States

The recovery logic treats different statuses differently:

| Found Status | Interpretation | Action |
|--------------|----------------|--------|
| `QUEUE (0)` | Job is missing or not being processed | Re-queue without incrementing retry |
| `SOLVING (-2)` | Worker crashed mid-execution | Increment retry, then re-queue or fail |
| `WAIT_FOR_RETRY (-3)` | Retry delay expired but job was lost | Re-queue without incrementing retry |

**Why increment retry only for SOLVING?**

- `QUEUE` and `WAIT_FOR_RETRY`: The task never started executing; the job just got lost from the queue
- `SOLVING`: The task was actually being processed when the crash occurred; this counts as a failed attempt

---

## Retry Exhaustion

When `retry_count` reaches the collector's `max_retry_count`, the task is marked as permanently failed:

```php
if ($task->retry_count >= $collector->getMaxRetryCount()) {
    $task->status = WorkingTask::STATUS_FAILED;
    $task->save();
    $this->logFailure($task, 'Max retries exceeded');
    return;
}
```

This prevents infinite retry loops for genuinely broken tasks.

---

## Worker Selection for Re-Queue

When re-queuing a task, we select the best available worker:

```php
$workerName = Worker::selectBestWorker();
$task->worker_name = $workerName;
$task->status = WorkingTask::STATUS_QUEUE;
$task->save();

TaskQueue::dispatch($task->id, $workerName);
```

**Selection criteria:**
- Worker must be active (`status = 1`)
- Prefer workers with fewer running tasks (load balancing)
- The task may end up on a different node than originally

---

## Cron Configuration

The recovery command runs periodically:

```bash
# Run every 5 minutes
*/5 * * * * php yiic recoverStuckTasks
```

**Tuning considerations:**

| Parameter | Typical Value | Trade-off |
|-----------|---------------|-----------|
| **Cron frequency** | 5 minutes | More frequent = faster recovery, but more DB queries |
| **Safety margin** | 60 seconds | Shorter = faster recovery, but higher risk of false positives |
| **Batch size** | 100 tasks | Larger = fewer queries, but longer lock time |

---

## Integration with Atomic Claiming

Recovery works safely because of [atomic task claiming](./atomic-claiming.md):

1. Recovery re-queues a task
2. Original worker (if still alive) also tries to process
3. Both call `claimForProcessing()`
4. Database ensures only one succeeds
5. The loser gracefully aborts

This means recovery can be aggressive without causing duplicates.

---

## Relationship with Beanstalkd TTR

TTR (Time-to-Run) and the recovery cron provide layered protection:

| Layer | Trigger | Latency |
|-------|---------|---------|
| **TTR** | Job not deleted within 60s | ~60 seconds |
| **Recovery cron** | Task stuck beyond threshold | ~10 minutes |

TTR handles fast failures—worker crashes, OOM kills. The recovery cron catches edge cases: queue loss, network partitions, jobs that expire but aren't re-reserved.

The 10-minute threshold is intentionally longer than TTR. This ensures TTR handles most failures without redundant cron intervention.

---

## Trade-offs

### Recovery Threshold

**Decision**: 10-minute threshold, independent of TTR.

**Rationale**: A shorter threshold increases false positives for slow tasks. A threshold equal to TTR would be redundant with Beanstalkd's native behavior.

**Consequence**: Genuinely stuck tasks wait up to 15 minutes for recovery (10 min threshold + 5 min cron interval). This is acceptable given TTR handles fast failures.

**Alternatives considered**: (1) TTR-aligned threshold (60s) — redundant, doubles load. (2) Dynamic threshold per collector — complexity not justified for current workload.

---

### Retry Count Semantics

**Decision**: Increment `retry_count` only for tasks found in `SOLVING` status.

**Rationale**: `QUEUE` and `WAIT_FOR_RETRY` indicate the task never executed—these are infrastructure failures (lost jobs), not execution failures.

**Consequence**: A task can be re-queued indefinitely due to repeated queue loss. Retry limits apply only to execution failures.

**Alternatives considered**: (1) Increment for all recoveries — penalizes infrastructure failures, exhausts retries unfairly. (2) Separate counters for execution vs. infrastructure failures — adds complexity without clear operational benefit.

---

### Worker Re-assignment

**Decision**: Assign recovered tasks to the least-loaded worker, not the original.

**Rationale**: The original node may be unhealthy. Load-based selection distributes work and avoids hot-spotting.

**Consequence**: The new node may not have payload files locally. This is handled by [three-tier payload recovery](./payload-recovery.md).

**Alternatives considered**: (1) Sticky assignment to original node — risks repeated failures if node is unhealthy. (2) Round-robin — ignores current load, may overload busy workers.

---

## Code Location

- **[RecoverStuckTasks.php](../../src/commands/RecoverStuckTasks.php)** — Cron command
- **[WorkingTask.php](../../src/models/WorkingTask.php)** — `claimForProcessing()`, status transitions
- **[Worker.php](../../src/models/Worker.php)** — `selectBestWorker()`

---

## Related Documentation

- [At-Least-Once Delivery](./at-least-once-delivery.md) — How recovery contributes to the delivery guarantee
- [Atomic Task Claiming](./atomic-claiming.md) — How duplicate execution is prevented
- [Retry Policies](./retry-policies.md) — Exponential backoff configuration
- [Task Lifecycle](./task-lifecycle.md) — Status transitions and state machine
