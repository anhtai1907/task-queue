# At-Least-Once Delivery

> Guaranteeing that every task executes at least once, or is explicitly marked as failed after exhausting retries.

---

## Delivery Semantics

| Guarantee | Definition | Implication |
|-----------|------------|-------------|
| **At-most-once** | Task may be lost if something fails | Simple, but unreliable |
| **At-least-once** | Task will execute, possibly more than once | Reliable, handlers must be idempotent |
| **Exactly-once** | Task executes exactly one time | Requires distributed transactions |

This system provides **at-least-once** delivery: every task is guaranteed to execute successfully at least once, or be marked as permanently failed after exhausting retries.

---

## How It Works

Three mechanisms work together to ensure no task is permanently lost:

```
┌─────────────────────────────────────────────────────────────────────────┐
│                     AT-LEAST-ONCE DELIVERY                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│   MECHANISM 1: Beanstalkd TTR (Time-to-Run)                             │
│   ──────────────────────────────────────────                            │
│   Worker reserves job → TTR countdown starts (default: 60s)             │
│   If worker doesn't delete job within TTR → job released to queue       │
│                                                                         │
│   MECHANISM 2: Database Status Tracking                                 │
│   ──────────────────────────────────────                                │
│   Task status persisted in MySQL (QUEUE → SOLVING → COMPLETED)          │
│   updated_on timestamp provides heartbeat for stuck detection           │
│                                                                         │
│   MECHANISM 3: Recovery Cron                                            │
│   ─────────────────────────                                             │
│   Periodic job queries for tasks not updated in 10 minutes              │
│   Re-queues stuck tasks, works even if Beanstalkd job was lost          │
│                                                                         │
│   Together: No single failure can permanently lose a task               │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 1. Beanstalkd TTR (Time-to-Run)

When a worker reserves a job, Beanstalkd starts a countdown. If the worker doesn't delete the job within TTR, Beanstalkd automatically releases it back to the ready queue.

```php
$pheanstalk->put($payload, $priority, $delay, $ttr);
```

**Current configuration**: Using Pheanstalk's default TTR of 60 seconds.

| Outcome | What Happens |
|---------|--------------|
| Worker completes | Worker deletes job — done |
| Worker crashes | TTR expires → job released to ready queue |
| Worker too slow | TTR expires → job released (original may still be running) |

### 2. Database Status Tracking

Task status is persisted in MySQL independently of Beanstalkd:

- `QUEUE (0)` — waiting for processing
- `SOLVING (-2)` — claimed by a worker
- `WAIT_FOR_RETRY (-3)` — scheduled for retry
- `COMPLETED (1)` / `FAILED (-1)` — terminal states

The `updated_on` timestamp changes with every status transition, providing a heartbeat.

### 3. Recovery Cron

A periodic cron job queries for stuck tasks:

```sql
SELECT * FROM working_task
WHERE status IN (0, -2, -3)
  AND updated_on < NOW() - INTERVAL 10 MINUTE
```

This catches tasks where:
- The Beanstalkd job was lost (node crash, queue cleared)
- TTR expired but the job wasn't re-reserved
- Any state inconsistency persists beyond the threshold

---

## Why Not Exactly-Once?

Exactly-once delivery requires distributed transactions or global coordination. For our workload—data transformation to Elasticsearch—this complexity is unnecessary:

- Elasticsearch upserts by document ID are naturally idempotent
- Reprocessing the same payload produces identical results
- The cost of occasional duplicate execution is negligible compared to coordination overhead

---

## Writing Idempotent Handlers

Since tasks may execute more than once, handlers must produce the same result regardless of execution count.

**Upsert operations:**
```sql
INSERT INTO index_data (id, data) VALUES (?, ?)
ON DUPLICATE KEY UPDATE data = VALUES(data);
```

**Deterministic IDs:**
```php
$record->id = hash('sha256', json_encode($payload));
```

**Conditional side effects:**
```php
if (!SideEffectLog::exists($taskId)) {
    $this->performSideEffect();
    SideEffectLog::create($taskId);
}
```

---

## Trade-offs

### TTR Duration

**Decision**: Use default TTR (60 seconds) without per-task configuration.

**Rationale**: Most data transformation tasks complete within 60 seconds. For tasks that exceed this, the recovery cron provides backup rather than tuning TTR per collector.

**Consequence**: Tasks running longer than 60 seconds may be released mid-execution, causing duplicate processing. This is acceptable because handlers are idempotent.

**Alternative considered**: Per-collector TTR configuration. Deferred in favor of relying on recovery cron for simplicity.

---

### Recovery Threshold vs. TTR

**Decision**: Recovery threshold (10 minutes) is significantly longer than TTR (60 seconds).

**Rationale**: TTR handles fast failures (worker crash → job released in 60s). The recovery cron is a fallback for edge cases—queue loss, TTR-released jobs that weren't picked up, or network partitions.

**Alternatives considered**: (1) Threshold equal to TTR — redundant with Beanstalkd's native behavior. (2) Shorter threshold (2 min) — increases false positives on slow tasks.

---

### Duplicate Tolerance

**Decision**: Accept possible duplicate execution, require idempotent handlers.

**Rationale**: Our workload is data indexing. Reprocessing produces identical Elasticsearch documents. The cost of occasional duplicates is lower than the complexity of deduplication infrastructure.

**Alternatives considered**: (1) Idempotency keys with Redis deduplication — adds Redis dependency and key storage overhead. (2) Exactly-once via two-phase commit — not supported by Beanstalkd.

---

### Per-Node Queues

**Decision**: Each cluster node runs its own Beanstalkd instance.

**Rationale**: Simplifies deployment, provides data locality, and isolates failures per node.

**Implication for delivery guarantee**: If a node dies, its queue is lost. The shared database preserves task metadata, and the recovery cron ensures stuck tasks are retried.

**Alternatives considered**: (1) Centralized Beanstalkd — single point of failure, cross-node latency. (2) Redis queues — adds dependency, similar trade-offs. (3) Managed queue (SQS) — external dependency, cost, latency.

---

## Code Location

- **[TaskQueue.php](../../src/queue/TaskQueue.php)** — Job dispatch with TTR parameter
- **[QueueWorker.php](../../src/queue/QueueWorker.php)** — Job reservation and deletion
- **[WorkingTask.php](../../src/models/WorkingTask.php)** — Status tracking, atomic claiming
- **[RecoverStuckTasks.php](../../src/commands/RecoverStuckTasks.php)** — Stuck task detection

---

## Related Documentation

- [Atomic Task Claiming](./atomic-claiming.md) — Prevents duplicate processing at the database level
- [Crash Recovery](./crash-recovery.md) — How stuck tasks are detected and re-queued
- [Retry Policies](./retry-policies.md) — Exponential backoff configuration
