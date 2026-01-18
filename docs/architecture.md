# Architecture

This document provides visual diagrams and detailed explanations of how the Task Queue system works internally. It is designed to help you understand both the structure and behavior of the system.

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

### Understanding the Diagram

The platform is a **single distributed application** — not three separate applications. Docker Swarm orchestrates the same application code across multiple nodes for availability and load distribution.

**What each component does:**

| Component | Description |
|-----------|-------------|
| **Load Balancer** | Receives incoming HTTP requests and routes them to one of the available nodes using round-robin or health-based routing. |
| **Node (Docker Host)** | A physical or virtual machine running Docker. Each node hosts the same web application, its own Beanstalkd instance, and one or more worker processes. |
| **Web App** | The PHP application that handles user requests. When a request triggers background work (e.g., form submission), the web app creates a task and dispatches it to the local Beanstalkd queue. |
| **Task Queue System** | The focus of this repository. Manages task creation, dispatch, processing, and recovery. |
| **Beanstalkd** | A lightweight message queue. Each node has its own instance. Workers on that node consume jobs from that instance. |
| **Shared MySQL** | A single database shared by all nodes. Stores task metadata, collector configurations, and enables cross-node coordination. |

### How a Request Flows Through the System

Let's trace what happens when a user submits a form that triggers a data collection task:

**Step 1: Request Arrives**
- A user submits a form on the platform.
- The load balancer routes this request to one of the nodes (e.g., Node 2).

**Step 2: Web App Handles the Request**
- Node 2's web application receives the request.
- The application determines that this form submission requires background data processing (based on configured collectors).

**Step 3: Task Creation**
- The web app creates a `WorkingTask` record in the shared database with status `QUEUE`.
- It writes payload files (JSON data) to the node's runtime directory: `runtime/data-collector-tasks/{task_id}/`.

**Step 4: Queue Dispatch**
- The `TaskQueue` component dispatches a job reference (just the task ID) to Node 2's local Beanstalkd queue.
- The HTTP response returns immediately to the user — the work happens asynchronously.

**Step 5: Worker Processing**
- A `QueueWorker` process on Node 2 reserves the job from Beanstalkd.
- The worker passes the task ID to `TaskProcessor` for execution.

**Step 6: Task Execution**
- `TaskProcessor` loads the payload files, executes the configured script (SQL, Python, R, or PHP), and updates the task status.
- On success, the task moves to `COMPLETED`. On failure, it may be scheduled for retry.

**Step 7: Cleanup**
- Payload files are moved from the runtime directory to the data directory for archival.
- The completed task record is preserved for audit purposes.

### Why Per-Node Queues?

A common question is: "Why not use a single centralized queue for all nodes?"

We chose **per-node Beanstalkd instances** for these reasons:

| Benefit | Explanation |
|---------|-------------|
| **Fault isolation** | If Node 1's Beanstalkd crashes, Nodes 2 and 3 continue operating normally. A centralized queue would be a single point of failure. |
| **Simplicity** | No network latency or configuration for cross-node queue access. Each node is self-contained. |
| **Data locality** | Tasks are processed on the same node where payload files were created. No need to transfer files across nodes. |
| **Easy scaling** | To handle more load, we simply add more worker processes within each node. No queue reconfiguration needed. |

### How Cross-Node Recovery Works

The shared database enables recovery even though queues are isolated:

1. A recovery cron job runs periodically (typically on an admin node).
2. It queries the shared database for tasks that have been stuck (status = `SOLVING` for too long).
3. Since all task metadata is in the shared database, the cron can find stuck tasks from any node.
4. For each stuck task, it re-assigns the task to an available worker and re-queues it.

This design gives us the **simplicity of per-node queues** with the **reliability of centralized coordination**.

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
        CompletedTask["CompletedTask"]
        Worker["Worker"]
        DataCollector["DataCollector"]
    end

    subgraph HELPERS["Helper Layer"]
        TaskHelper["TaskHelper"]
        ScriptExecutor["ScriptExecutor"]
        FileUtils["FileUtils"]
    end

    subgraph RECOVERY["Recovery Layer"]
        RecoverStuckTasks["RecoverStuckTasks<br/>(Cron)"]
    end

    subgraph DB["Database (MySQL)"]
        working_task[("working_task")]
        completed_task[("completed_task")]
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
    TaskHelper --> FileUtils
    WorkingTask --> working_task
    WorkingTask -->|"on complete"| CompletedTask
    CompletedTask --> completed_task
    Worker --> worker
    DataCollector --> data_collector
    RecoverStuckTasks --> working_task
    RecoverStuckTasks -->|"re-queue"| TaskQueue
```

### Understanding the Layers

The system is organized into distinct layers, each with a clear responsibility:

**Queue Layer** — Handles job dispatch and consumption
- `TaskQueue` (Producer): Creates jobs and sends them to Beanstalkd. Called by the web app when background work is needed.
- `Beanstalkd`: The message queue. Holds jobs until workers are ready to process them. Supports delays and timeouts.
- `QueueWorker` (Consumer): A long-running process that watches the queue, reserves jobs, and invokes the processor.

**Service Layer** — Contains the core business logic
- `TaskProcessor`: The execution engine. Validates tasks, claims them atomically, loads payloads, executes scripts, handles failures, and finalizes results.

**Model Layer** — Represents data entities
- `WorkingTask`: The active task record. Tracks status, retry count, timestamps, and provides atomic claiming.
- `CompletedTask`: Audit record created when a task completes successfully.
- `DataCollector`: Configuration for what script to run, retry policies, and data paths.
- `Worker`: Registry of available workers for load balancing.

**Helper Layer** — Utility functions
- `TaskHelper`: Placeholder replacement in scripts, webhook notifications, logging.
- `ScriptExecutor`: Runs scripts in different languages (PHP, Python, R, SQL).
- `FileUtils`: Safe JSON reading/writing and file operations.

**Recovery Layer** — Handles failure cases
- `RecoverStuckTasks`: A cron command that finds stuck tasks and re-queues them.

**Database Layer** — Persistent storage
- Tables store task metadata, configurations, and enable cross-node coordination.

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

This section provides quick reference for the core implementation patterns. For detailed explanations, design rationale, and code examples, see the linked feature documentation.

### Atomic Task Claiming

→ **[Full documentation](./features/atomic-claiming.md)**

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

**Key insight**: The database handles atomicity — no distributed locks required.

---

### Three-Tier Payload Recovery

→ **[Full documentation](./features/payload-recovery.md)**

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

**Key insight**: Tasks can retry days after failure without data loss.

---

### Per-Collector Retry Configuration

→ **[Full documentation](./features/retry-policies.md)**

Retry policies are **configured per DataCollector**, not hardcoded:

```json
{
  "task_retry_enabled": true,
  "task_max_retry_count": 5,
  "task_retry_delay_minutes": 5
}
```

**Retry delay formula:** `delay = base × 2^retry_count`

| Attempt | Delay |
|---------|-------|
| 1 | 5 min |
| 2 | 10 min |
| 3 | 20 min |
| 4 | 40 min |
| 5 | 80 min |

**Key insight**: Different data sources need different retry strategies.

---

## Related Documentation

| Document | Focus |
|----------|-------|
| [README.md](../README.md) | High-level architecture, components, features |
| [design-decisions.md](./design-decisions.md) | Trade-offs and alternatives |
| [INTERVIEW.md](../INTERVIEW.md) | Walkthrough guide for presentations |
