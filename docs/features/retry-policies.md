# Retry Policies

> Configurable per-collector retry strategies with exponential backoff.

---

## The Problem

Tasks fail for various reasons:

| Failure Type | Example | Recovery Approach |
|--------------|---------|-------------------|
| **Transient** | Network timeout, API rate limit | Wait and retry — likely to succeed |
| **Temporary** | External service down | Wait longer, retry a few times |
| **Permanent** | Invalid data, script bug | Don't retry — will never succeed |

A one-size-fits-all retry policy doesn't work:
- Too aggressive: Hammers failing services, wastes resources
- Too conservative: Delays recovery for transient issues
- Fixed interval: Doesn't adapt to failure patterns

---

## The Solution

**Per-collector configuration** with **exponential backoff**:

1. Each collector defines its own retry policy
2. Retry delays grow exponentially with each attempt
3. A maximum retry count prevents infinite loops

```json
{
  "task_retry_enabled": true,
  "task_max_retry_count": 5,
  "task_retry_delay_minutes": 5
}
```

---

## How Exponential Backoff Works

The delay before each retry attempt grows exponentially:

```
delay = base_delay × 2^retry_count
```

**Example with base_delay = 5 minutes:**

| Attempt | Calculation | Delay | Total Wait |
|---------|-------------|-------|------------|
| 1 | 5 × 2⁰ | 5 min | 5 min |
| 2 | 5 × 2¹ | 10 min | 15 min |
| 3 | 5 × 2² | 20 min | 35 min |
| 4 | 5 × 2³ | 40 min | 75 min |
| 5 | 5 × 2⁴ | 80 min | ~2.5 hours |

**Why exponential?**
- First retry is fast (handles transient blips)
- Subsequent retries back off (avoids hammering failing services)
- Total time span allows for longer outages to resolve

---

## Configuration Options

Retry behavior is stored in the collector's `config` JSON column:

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| `task_retry_enabled` | boolean | `true` | Whether retries are enabled |
| `task_max_retry_count` | integer | `3` | Maximum number of retry attempts |
| `task_retry_delay_minutes` | integer | `5` | Base delay for exponential backoff |

```php
// In DataCollector model
$enabled = $collector->isRetryEnabled();
$maxRetries = $collector->getMaxRetryCount();
$baseDelayMinutes = $collector->getRetryDelayMinutes();
```

---

## Retry Flow

When a task fails during execution:

```
┌─────────────────────────────────────────────────────────────────┐
│                         RETRY FLOW                              │
├─────────────────────────────────────────────────────────────────┤
│                                                                 │
│   Task Execution Fails                                          │
│          │                                                      │
│          ▼                                                      │
│   ┌──────────────────┐                                          │
│   │ Check: Retry     │                                          │
│   │ enabled?         │                                          │
│   └────────┬─────────┘                                          │
│            │                                                    │
│      ┌─────┴─────┐                                              │
│      │           │                                              │
│      ▼           ▼                                              │
│   Disabled    Enabled                                           │
│      │           │                                              │
│      │           ▼                                              │
│      │   ┌──────────────────┐                                   │
│      │   │ Check: Retries   │                                   │
│      │   │ remaining?       │                                   │
│      │   └────────┬─────────┘                                   │
│      │            │                                             │
│      │      ┌─────┴─────┐                                       │
│      │      │           │                                       │
│      │      ▼           ▼                                       │
│      │   Exhausted   Remaining                                  │
│      │      │           │                                       │
│      │      │           ▼                                       │
│      │      │   Calculate delay                                 │
│      │      │   delay = base × 2^retry_count                    │
│      │      │           │                                       │
│      │      │           ▼                                       │
│      │      │   Increment retry_count                           │
│      │      │   Set status = WAIT_FOR_RETRY                     │
│      │      │           │                                       │
│      │      │           ▼                                       │
│      │      │   Schedule delayed job                            │
│      │      │   TaskQueue::dispatch(..., delay)                 │
│      │      │           │                                       │
│      ▼      ▼           ▼                                       │
│   FAILED  FAILED     SCHEDULED                                  │
│                      (will retry)                               │
│                                                                 │
└─────────────────────────────────────────────────────────────────┘
```

---

## Implementation

Retry handling is driven by `TaskProcessor` and `WorkingTask`:

```php
// In TaskProcessor::handleRetry()
if (!$collector->canRetry($task->retry_count)) {
    // Mark failed (max retries exceeded or disabled)
    return;
}

$delaySeconds = $collector->calculateRetryDelay($task->retry_count);
$task->scheduleRetry($delaySeconds);
```

```php
// In WorkingTask::scheduleRetry()
$this->status = WorkingTask::STATUS_WAIT_FOR_RETRY;
$this->retry_count++;
$this->save();

TaskQueue::scheduleRetry(
    ['type' => 'collector', 'working_task_id' => $this->id],
    $delaySeconds,
    $this->worker_name
);
```

---

## Why Per-Collector Configuration?

Different data sources have different reliability characteristics:

| Collector Type | Typical Config | Rationale |
|----------------|----------------|-----------|
| **Internal database** | 2 retries, 1 min base | Fast, reliable — brief retry |
| **External API** | 5 retries, 10 min base | May have outages — patient retry |
| **Third-party webhook** | 3 retries, 5 min base | Moderate reliability |
| **One-shot import** | Retries disabled | Manual re-trigger preferred |

This flexibility allows tuning without code changes.

---

## Beanstalkd Native Delay

We use Beanstalkd's native delay parameter through `TaskQueue::scheduleRetry()`.

Under the hood, Beanstalkd stores the job in a delayed state until the delay expires, then moves it back to the ready queue.

```php
$pheanstalk->put(
    json_encode(['task_id' => $task->id]),
    Pheanstalk::DEFAULT_PRIORITY,
    $delaySeconds,  // Job becomes ready after this many seconds
    Pheanstalk::DEFAULT_TTR
);
```

**Benefits:**
- No polling required — Beanstalkd handles the timing
- Efficient — job sits in "delayed" state until ready
- Accurate — delay is handled by the queue server, not application code

---

## Relationship with Crash Recovery

Retry policies and [crash recovery](./crash-recovery.md) work together:

| Scenario | Handler | Retry Count Impact |
|----------|---------|-------------------|
| Task fails with exception | Retry policy | Incremented |
| Worker crashes mid-task | Crash recovery | Incremented |
| Job lost from queue | Crash recovery | Not incremented |

Both mechanisms respect the same `max_retry_count` limit, ensuring consistent behavior regardless of failure type.

---

## Trade-offs

| Aspect | Benefit | Cost |
|--------|---------|------|
| **Per-collector config** | Tuned for each use case | Distributed configuration |
| **Exponential backoff** | Adapts to failure patterns | Long waits on later retries |
| **Fixed max retries** | Prevents infinite loops | May give up on recoverable issues |

---

## Code Location

- **[TaskHelper.php](../../src/helpers/TaskHelper.php)** — `handleRetry()`, `calculateRetryDelay()`
- **[DataCollector.php](../../src/models/DataCollector.php)** — `getRetryConfig()`
- **[TaskQueue.php](../../src/queue/TaskQueue.php)** — `dispatch()` with delay parameter

---

## Related Documentation

- [Crash Recovery](./crash-recovery.md) — How crashed tasks are detected and re-queued
- [Task Lifecycle](./task-lifecycle.md) — Status transitions including WAIT_FOR_RETRY
- [At-Least-Once Delivery](./at-least-once-delivery.md) — Delivery guarantees
