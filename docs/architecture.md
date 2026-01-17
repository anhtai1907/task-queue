# Architecture

This document provides visual diagrams and detailed component interactions for the Task Queue system.

---

## Platform Context: Where the Task Queue Fits

The Task Queue is one component of a larger **Digital Transformation platform** that runs on a Docker Swarm cluster. Understanding this context helps explain certain design choices.

```
┌─────────────────────────────────────────────────────────────────────────────────┐
│                        DIGITAL TRANSFORMATION PLATFORM                          │
│                           (Docker Swarm Cluster)                                │
├─────────────────────────────────────────────────────────────────────────────────┤
│                                                                                 │
│                           ┌─────────────────────┐                               │
│                           │    LOAD BALANCER    │                               │
│                           │   (HAProxy/Nginx)   │                               │
│                           └──────────┬──────────┘                               │
│                                      │                                          │
│          ┌───────────────────────────┼───────────────────────────┐              │
│          │                           │                           │              │
│          ▼                           ▼                           ▼              │
│   ┌─────────────┐             ┌─────────────┐             ┌─────────────┐       │
│   │   NODE 1    │             │   NODE 2    │             │   NODE 3    │       │
│   │             │             │             │             │             │       │
│   │ ┌─────────┐ │             │ ┌─────────┐ │             │ ┌─────────┐ │       │
│   │ │   Web   │ │             │ │   Web   │ │             │ │   Web   │ │       │
│   │ │  App    │ │             │ │  App    │ │             │ │  App    │ │       │
│   │ └────┬────┘ │             │ └────┬────┘ │             │ └────┬────┘ │       │
│   │      │      │             │      │      │             │      │      │       │
│   │ ┌────▼────┐ │             │ ┌────▼────┐ │             │ ┌────▼────┐ │       │
│   │ │  TASK   │ │             │ │  TASK   │ │             │ │  TASK   │ │       │
│   │ │  QUEUE  │◄┼─────────────┼─┼─────────┼─┼─────────────┼─►  QUEUE  │ │       │
│   │ │ SYSTEM  │ │   Shared    │ │ SYSTEM  │ │   Shared    │ │ SYSTEM  │ │       │
│   │ └────┬────┘ │   Database  │ └────┬────┘ │   Database  │ └────┬────┘ │       │
│   │      │      │             │      │      │             │      │      │       │
│   │ ┌────▼────┐ │             │ ┌────▼────┐ │             │ ┌────▼────┐ │       │
│   │ │Beanstalkd││             │ │Beanstalkd││             │ │Beanstalkd││       │
│   │ └─────────┘ │             │ └─────────┘ │             │ └─────────┘ │       │
│   └─────────────┘             └─────────────┘             └─────────────┘       │
│                                      │                                          │
│                           ┌──────────▼──────────┐                               │
│                           │    SHARED MYSQL     │                               │
│                           │    (Primary DB)     │                               │
│                           └─────────────────────┘                               │
│                                                                                 │
└─────────────────────────────────────────────────────────────────────────────────┘
```

### Design Rationale: Per-Node Task Queues

| Aspect | Design Choice | Rationale |
|--------|---------------|-----------|
| **Queue topology** | One Beanstalkd per node | Isolation, simplicity, no single point of failure |
| **Task routing** | Tasks stay on originating node | Reduces cross-node coordination |
| **Database** | Shared across nodes | Enables cross-node recovery and status visibility |
| **Scaling** | Add workers within each node | Horizontal scaling without queue reconfiguration |
| **Recovery** | Cron runs on admin node, queries shared DB | Can recover tasks from any node |

---

## Task Queue System: Component Overview

```mermaid
flowchart TB
    subgraph QUEUE["Queue Layer"]
        TaskQueue["TaskQueue<br/>(Producer)"]
        Beanstalkd["Beanstalkd"]
        QueueWorker["QueueWorker<br/>(Consumer)"]
    end

    subgraph SERVICE["Service Layer"]
        TaskProcessor["TaskProcessor"]
    end

    subgraph MODELS["Model Layer"]
        WorkingTask["WorkingTask"]
        Worker["Worker"]
        DataCollector["DataCollector"]
    end

    subgraph HELPERS["Helper Layer"]
        TaskHelper["TaskHelper"]
        ScriptExecutor["ScriptExecutor"]
    end

    subgraph RECOVERY["Recovery Layer"]
        RecoverStuckTasks["RecoverStuckTasks<br/>(Cron)"]
    end

    subgraph DB["Database (MySQL)"]
        working_task[("working_task")]
        worker[("worker")]
        data_collector[("data_collector")]
    end

    TaskQueue -->|"put(job)"| Beanstalkd
    Beanstalkd -->|"reserve(job)"| QueueWorker
    QueueWorker -->|"process()"| TaskProcessor
    TaskProcessor --> WorkingTask
    TaskProcessor --> DataCollector
    TaskProcessor --> TaskHelper
    TaskProcessor --> ScriptExecutor
    WorkingTask --> working_task
    Worker --> worker
    DataCollector --> data_collector
    RecoverStuckTasks --> working_task
    RecoverStuckTasks -->|"re-queue"| TaskQueue
```

---

## Sequence Diagrams

### 1. Happy Path: Task Creation and Execution

```mermaid
sequenceDiagram
    participant Trigger as Trigger (Event)
    participant DC as DataCollector
    participant TQ as TaskQueue
    participant BS as Beanstalkd
    participant QW as QueueWorker
    participant TP as TaskProcessor
    participant WT as WorkingTask

    Trigger->>DC: handleTasks(payload)
    DC->>WT: createWorkingTask()
    Note over WT: INSERT to DB<br/>status = QUEUE
    DC->>TQ: dispatch(task_id, tube)
    TQ->>BS: put(job)
    
    loop Consumer Loop
        BS-->>QW: reserve(job)
        QW->>TP: process(task_id)
        TP->>WT: claimForProcessing()
        Note over WT: Atomic UPDATE<br/>status = SOLVING
        TP->>TP: executeTaskOperation()
        TP->>WT: endSolving(success)
        Note over WT: status = COMPLETED
        QW->>BS: delete(job)
    end
```

### 2. Failure Path: Retry with Exponential Backoff

```mermaid
sequenceDiagram
    participant TP as TaskProcessor
    participant TH as TaskHelper
    participant DC as DataCollector
    participant WT as WorkingTask
    participant TQ as TaskQueue
    participant BS as Beanstalkd

    TP->>TP: executeTaskOperation()
    Note over TP: EXCEPTION!
    
    TP->>TH: handleRetry(task, config)
    TH->>DC: getRetryConfig()
    Note over TH: Read max_retries,<br/>base_delay from<br/>collector config
    TH->>TH: calculateRetryParams()
    Note over TH: delay = base × 2^retryCount
    TH->>WT: retry_count++
    TH->>WT: status = WAIT_FOR_RETRY
    TH->>TQ: scheduleRetry(task_id, delay)
    TQ->>BS: put(job, delay)
    
    Note over BS: After delay expires...
    BS-->>TP: Job becomes ready<br/>→ re-processed
```

### 3. Recovery Path: Stuck Task Detection

```mermaid
sequenceDiagram
    participant Cron as RecoverStuckTasks
    participant DB as Database
    participant W as Worker
    participant TQ as TaskQueue

    Cron->>DB: Find stuck tasks<br/>(status IN [...] AND updated_on < cutoff)
    DB-->>Cron: [task1, task2, ...]
    
    loop For each stuck task
        Cron->>DB: Re-fetch task (fresh state)
        
        alt Recently updated (< configured threshold)
            Note over Cron: Skip - another process<br/>may be handling it
        else Stale task
            alt status == SOLVING
                Cron->>DB: retry_count++
            end
            
            alt retry_count >= max (from collector config)
                Cron->>DB: status = FAILED
            else Can retry
                Cron->>W: selectBestWorker()
                W-->>Cron: worker_name
                Cron->>DB: status = QUEUE, worker_name = ...
                Cron->>TQ: dispatch(task_id, tube)
            end
        end
    end
```

---

## Task Status State Machine

```mermaid
stateDiagram-v2
    [*] --> QUEUE: Task created

    QUEUE --> SOLVING: claimForProcessing()<br/>(atomic UPDATE succeeds)
    
    SOLVING --> COMPLETED: Success
    SOLVING --> WAIT_FOR_RETRY: Failure<br/>(if retries remaining)
    SOLVING --> FAILED: Failure<br/>(max retries exceeded)
    SOLVING --> FAILED: Recovery detects crash<br/>(max retries exceeded)
    SOLVING --> QUEUE: Recovery detects crash<br/>(retries remaining)
    
    WAIT_FOR_RETRY --> QUEUE: After delay expires<br/>(re-queued)
    WAIT_FOR_RETRY --> FAILED: Max retries exceeded
    
    COMPLETED --> [*]
    FAILED --> [*]
```

**Status Codes:**
| Status | Code | Description |
|--------|------|-------------|
| QUEUE | 0 | Ready to be processed |
| COMPLETED | 1 | Successfully finished |
| FAILED | -1 | Permanently failed (max retries exceeded) |
| SOLVING | -2 | Currently being processed |
| WAIT_FOR_RETRY | -3 | Awaiting retry after delay |

---

## Key Patterns

### Atomic Task Claiming

Prevents race conditions when multiple workers try to process the same task:

```sql
UPDATE working_task 
SET status = -2,  -- SOLVING
    solving_at = NOW(),
    worker_name = ?
WHERE id = ? 
  AND status IN (0, -3)  -- QUEUE or WAIT_FOR_RETRY

-- Only proceed if affected_rows = 1
```

### Three-Tier Payload Recovery

Ensures task data is available even after node restarts or disk cleanup:

```mermaid
flowchart TD
    A["Load from runtime directory<br/>(runtime/data-collector-tasks/{id}/)"] --> B{Files exist?}
    B -->|Yes| Z[Proceed with execution]
    B -->|No| C["Restore from data directory<br/>(data/data-collector-tasks/{id}/)"]
    C --> D{Archive exists?}
    D -->|Yes| E[Extract to runtime dir]
    E --> Z
    D -->|No| F[Reconstruct from original source]
    F --> G[Re-fetch from triggering event<br/>or form submission data]
    G --> Z
```

### Per-Collector Retry Configuration

Retry policies are **configured per DataCollector**, not hardcoded. Each collector defines its own retry behavior in its `config` JSON column:

```json
{
  "task_retry_enabled": true,
  "task_max_retry_count": 5,
  "task_retry_delay_minutes": 5
}
```

**Retry delay formula:**
```
delay = task_retry_delay_minutes × 2^retry_count × 60 seconds
```

**Example (with default base = 5 minutes):**

| Attempt | Calculation | Delay |
|---------|-------------|-------|
| 1 | 5 × 2⁰ | 5 minutes |
| 2 | 5 × 2¹ | 10 minutes |
| 3 | 5 × 2² | 20 minutes |
| 4 | 5 × 2³ | 40 minutes |
| 5 | 5 × 2⁴ | 80 minutes |

**Why per-collector?**
- Different data sources have different reliability characteristics
- Some collectors need aggressive retries, others need patient backoff
- Allows fine-tuning without code changes
