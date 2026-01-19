# Task Lifecycle

> Understanding task states, transitions, and the complete execution flow.

---

## Overview

Every task moves through a defined set of states from creation to completion (or failure). Understanding this lifecycle is essential for debugging, monitoring, and extending the system.

---

## Task States

| Status | Code | Description |
|--------|------|-------------|
| `QUEUE` | 0 | Task is waiting to be processed |
| `COMPLETED` | 1 | Task finished successfully |
| `FAILED` | -1 | Task permanently failed (retries exhausted or disabled) |
| `SOLVING` | -2 | Task is currently being processed by a worker |
| `WAIT_FOR_RETRY` | -3 | Task failed and is waiting for retry delay to expire |

**Why these codes?**
- Positive (1) = terminal success
- Zero (0) = initial/ready state
- Negative = in progress or terminal failure
- This makes queries intuitive: `WHERE status <= 0` finds all active tasks

---

## State Machine

```
                              ┌─────────────────────────────────┐
                              │                                 │
                              │         TASK LIFECYCLE          │
                              │                                 │
                              └─────────────────────────────────┘

                                              │
                                              │ Task created
                                              ▼
                                    ┌─────────────────┐
                                    │                 │
                                    │     QUEUE       │
                                    │      (0)        │
                                    │                 │
                                    └────────┬────────┘
                                             │
                                             │ claimForProcessing()
                                             │ (atomic UPDATE succeeds)
                                             ▼
                                    ┌─────────────────┐
                                    │                 │
                                    │    SOLVING      │
                                    │     (-2)        │
                                    │                 │
                                    └────────┬────────┘
                                             │
                           ┌─────────────────┼─────────────────┐
                           │                 │                 │
                           ▼                 ▼                 ▼
                        Success           Failure            Crash
                           │                 │                 │
                           │                 │                 │
                           ▼                 ▼                 ▼
                  ┌────────────────┐  ┌─────────────┐  ┌──────────────┐
                  │                │  │  Retries    │  │   Recovery   │
                  │   COMPLETED    │  │  remaining? │  │   detects    │
                  │      (1)       │  │             │  │   stale task │
                  │                │  └──────┬──────┘  └──────┬───────┘
                  └────────────────┘         │                │
                           │          ┌──────┴──────┐         │
                           │          │             │         │
                           │          ▼             ▼         │
                           │        Yes            No         │
                           │          │             │         │
                           │          ▼             │         │
                           │  ┌──────────────┐      │         │
                           │  │              │      │         │
                           │  │ WAIT_FOR_    │      │         │
                           │  │ RETRY (-3)   │      │         │
                           │  │              │      │         │
                           │  └──────┬───────┘      │         │
                           │         │              │         │
                           │         │ delay        │         │
                           │         │ expires      │         │
                           │         │              │         │
                           │         ▼              │         │
                           │     ┌───────┐          │         │
                           │     │       │          │         │
                           │     │ QUEUE ├──────────┤         │
                           │     │ (0)   │          │         │
                           │     │       │          │         │
                           │     └───────┘          │         │
                           │                        │         │
                           │                        ▼         ▼
                           │               ┌─────────────────────┐
                           │               │                     │
                           │               │       FAILED        │
                           │               │        (-1)         │
                           │               │                     │
                           │               └─────────────────────┘
                           │                        │
                           ▼                        ▼
                    ┌─────────────────────────────────────┐
                    │           TERMINAL STATES           │
                    │   (Task processing is complete)     │
                    └─────────────────────────────────────┘
```

---

## State Transitions

### Normal Flow

| From | To | Trigger | Method |
|------|----|---------|--------|
| — | `QUEUE` | Task created by parent application | (external) |
| `QUEUE` | `SOLVING` | Worker claims task | `WorkingTask::claimForProcessing()` |
| `SOLVING` | `COMPLETED` | Execution succeeds | `WorkingTask::finalize(true)` |

### Retry Flow

| From | To | Trigger | Method |
|------|----|---------|--------|
| `SOLVING` | `WAIT_FOR_RETRY` | Execution fails, retries remaining | `TaskProcessor::handleRetry()` → `WorkingTask::scheduleRetry()` |
| `WAIT_FOR_RETRY` | `QUEUE` | Delay expires, job reserved | `QueueWorker` loop |
| `QUEUE` | `SOLVING` | Worker claims for retry | `WorkingTask::claimForProcessing()` |

### Failure Flow

| From | To | Trigger | Method |
|------|----|---------|--------|
| `SOLVING` | `FAILED` | Execution fails, retries exhausted | `WorkingTask::finalize($isSuccessful=false)` or `WorkingTask::markFailed()` |
| `WAIT_FOR_RETRY` | `FAILED` | Recovery detects exhausted retries | `RecoverStuckTasks` |

### Recovery Flow

| From | To | Trigger | Method |
|------|----|---------|--------|
| `QUEUE` | `QUEUE` | Job lost, recovery re-queues | `RecoverStuckTasks` |
| `SOLVING` | `QUEUE` | Worker crashed, retries remaining | `RecoverStuckTasks` |
| `SOLVING` | `FAILED` | Worker crashed, retries exhausted | `RecoverStuckTasks` |

---

## Key Timestamps

Each task tracks important timestamps:

| Field | Set When | Purpose |
|-------|----------|---------|
| `start_time` | Task created | When task was first queued |
| `solving_at` | Worker claims task | When processing began |
| `end_time` | Task completes or fails | When processing finished |
| `updated_on` | Any save (via `beforeSave()`) | Last modification time |

**How recovery uses timestamps:**

```sql
-- Find tasks that appear stuck
SELECT * FROM working_task
WHERE status IN (0, -2, -3)
  AND updated_on < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
```

---

## Terminal vs. Active States

| State | Type | Can Transition Out? |
|-------|------|---------------------|
| `QUEUE` | Active | Yes — to SOLVING |
| `SOLVING` | Active | Yes — to COMPLETED, FAILED, or WAIT_FOR_RETRY |
| `WAIT_FOR_RETRY` | Active | Yes — to QUEUE or FAILED |
| `COMPLETED` | Terminal | No |
| `FAILED` | Terminal | No |

**Active states** require monitoring — they may need recovery intervention.

**Terminal states** are final — the task lifecycle is complete.

---

## Audit Trail: CompletedTask

When a task finishes successfully, `WorkingTask::finalize($isSuccessful=true)` creates an audit record:

```php
// From WorkingTask::createCompletedTaskRecord()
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
```

After creating the audit record, the working task is deleted. This keeps `working_task` small while preserving history in `completed_task`.

---

## Observability

The lifecycle enables several monitoring capabilities:

| Metric | Query |
|--------|-------|
| **Tasks in queue** | `COUNT(*) WHERE status = 0` |
| **Tasks in progress** | `COUNT(*) WHERE status = -2` |
| **Tasks waiting retry** | `COUNT(*) WHERE status = -3` |
| **Failed today** | `COUNT(*) WHERE status = -1 AND DATE(updated_on) = CURDATE()` |
| **Avg processing time** | `AVG(TIMESTAMPDIFF(SECOND, solving_at, end_time)) WHERE status = 1` |
| **Stuck tasks** | `COUNT(*) WHERE status = -2 AND updated_on < NOW() - INTERVAL 10 MINUTE` |

---

## Code Location

- **[WorkingTask.php](../../src/models/WorkingTask.php)** — Status constants, `claimForProcessing()`, `finalize()`, `scheduleRetry()`, `markFailed()`
- **[CompletedTask.php](../../src/models/CompletedTask.php)** — Audit table model
- **[TaskProcessor.php](../../src/services/TaskProcessor.php)** — `process()`, `handleRetry()`, `handleException()`
- **[RecoverStuckTasks.php](../../src/commands/RecoverStuckTasks.php)** — Recovery transitions

---

## Related Documentation

- [Atomic Task Claiming](./atomic-claiming.md) — How QUEUE → SOLVING transition is protected
- [Retry Policies](./retry-policies.md) — SOLVING → WAIT_FOR_RETRY configuration
- [Crash Recovery](./crash-recovery.md) — Recovery transitions for stuck tasks
