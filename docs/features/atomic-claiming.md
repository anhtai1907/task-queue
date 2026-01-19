# Atomic Task Claiming

> Preventing duplicate task execution in a distributed environment using conditional database updates.

---

## The Problem

In the original implementation, claiming a task for processing looked like this:

```php
public function startSolving() {
    $this->status     = self::STATUS_SOLVING;
    $this->solving_at = $this->getCurrentFormattedTime();
    return $this->save(false);
}
```

This approach worked in a single-node environment but introduced serious issues as the system scaled:

### What Could Go Wrong

Consider this scenario in a 3-node Docker Swarm cluster:

1. **Task created on Node 1**: A user submits a form. The request is handled by Node 1, which creates a task and pushes a job to Node 1's Beanstalkd.

2. **Worker on Node 1 crashes**: Before the worker can process the job, the node restarts. The job in Beanstalkd is lost (Beanstalkd is not persistent by default).

3. **Task is orphaned**: The task record remains in the shared MySQL database with `status = QUEUE (0)`, but no job exists in any queue to trigger its processing.

4. **Recovery mechanism kicks in**: The periodic recovery cron detects this stuck task and attempts to re-queue it.

5. **Race condition occurs**: If the original worker recovers at the same moment, both the recovery cron and the original worker may try to claim and process the same task.

**Result**: The task executes twice, potentially causing duplicate data in Elasticsearch or other side effects.

---

## The Solution

Replace the naive `save()` call with a **conditional UPDATE** that only succeeds if the task is still in a claimable state:

```php
public function claimForProcessing(): bool
{
    $affectedRows = Yii::app()->db->createCommand()->update(
        self::tableName(),
        [
            'status'     => self::STATUS_SOLVING,
            'solving_at' => $this->getCurrentFormattedTime(),
            'worker_name' => $this->worker_name,
        ],
        'id = :id AND status IN (:statusQueue, :statusRetry)',
        [
            ':id'          => $this->id,
            ':statusQueue' => self::STATUS_QUEUE,
            ':statusRetry' => self::STATUS_WAIT_FOR_RETRY,
        ]
    );

    if ($affectedRows === 1) {
        // We successfully claimed the task
        $this->status = self::STATUS_SOLVING;
        return true;
    }

    // Another process already claimed it
    return false;
}
```

### Why This Works

The key insight is that database row-level locking makes this operation atomic:

| Step | What Happens |
|------|--------------|
| 1 | Worker A and Worker B both receive the same task ID (from recovery + original queue) |
| 2 | Worker A executes the UPDATE first |
| 3 | The database locks the row, checks the WHERE clause, updates the row, returns `affected_rows = 1` |
| 4 | Worker B executes the UPDATE |
| 5 | The database checks the WHERE clause — status is now `SOLVING`, not `QUEUE` |
| 6 | The WHERE clause doesn't match, returns `affected_rows = 0` |
| 7 | Worker B sees `affected_rows = 0` and gracefully aborts |

**Only one worker proceeds. No distributed lock service required.**

---

## The Conditional WHERE Clause

The critical part is the WHERE clause:

```sql
WHERE id = :id AND status IN (:statusQueue, :statusRetry)
```

This ensures the UPDATE only succeeds if the task is in a **claimable state**:

| Status | Code | Claimable? | Meaning |
|--------|------|------------|---------|
| QUEUE | 0 | ✅ Yes | Task is waiting to be processed |
| WAIT_FOR_RETRY | -3 | ✅ Yes | Task failed and is ready for retry after delay |
| SOLVING | -2 | ❌ No | Another worker is already processing |
| COMPLETED | 1 | ❌ No | Task finished successfully |
| FAILED | -1 | ❌ No | Task permanently failed |

If the task is already being processed (`SOLVING`) or has finished (`COMPLETED`/`FAILED`), the WHERE clause won't match, and the UPDATE returns 0 rows affected.

---

## Integration with Recovery

This pattern works hand-in-hand with the **Periodic Task Recovery** mechanism:

```
┌─────────────────────────────────────────────────────────────────┐
│                     RECOVERY + CLAIMING FLOW                    │
├─────────────────────────────────────────────────────────────────┤
│                                                                 │
│   Recovery Cron                          Original Worker        │
│        │                                       │                │
│        │  Finds stuck task                     │                │
│        │  (status=QUEUE, stale timestamp)      │                │
│        │                                       │                │
│        ▼                                       ▼                │
│   Re-queues task                         Receives job           │
│        │                                       │                │
│        │                                       │                │
│        └───────────────┬───────────────────────┘                │
│                        │                                        │
│                        ▼                                        │
│              ┌─────────────────┐                                │
│              │ claimForProcessing()                             │
│              │ UPDATE ... WHERE status IN (0, -3)               │
│              └─────────────────┘                                │
│                        │                                        │
│            ┌───────────┴───────────┐                            │
│            │                       │                            │
│            ▼                       ▼                            │
│     affected_rows = 1       affected_rows = 0                   │
│     (Winner: proceed)       (Loser: abort gracefully)           │
│                                                                 │
└─────────────────────────────────────────────────────────────────┘
```

The recovery cron doesn't need to know if the original worker is still alive. Both can safely attempt to claim the task — the database ensures only one succeeds.

---

## Before vs. After

| Aspect | Before | After |
|--------|--------|-------|
| **Claim logic** | Load → modify → save | Single conditional UPDATE |
| **Race condition** | Possible duplicate execution | Guaranteed single execution |
| **Distributed lock** | Would be needed | Not needed |
| **Recovery safety** | Risky — could cause duplicates | Safe — atomic claiming |
| **Code complexity** | Simple but broken | Slightly more complex but correct |

---

## Code Location

The implementation can be found in:

- **[WorkingTask.php](../../src/models/WorkingTask.php)** — `claimForProcessing()` method
- **[TaskProcessor.php](../../src/services/TaskProcessor.php)** — Calls `claimForProcessing()` before execution

---

## Related Documentation

- [Crash Recovery](./crash-recovery.md) — How stuck tasks are detected and re-queued
- [Task Lifecycle](./task-lifecycle.md) — Status transitions and state machine
- [design-decisions.md](../design-decisions.md) — Trade-off analysis for at-least-once delivery
