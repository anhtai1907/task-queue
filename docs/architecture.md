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

## Task Queue System: Component Diagram

```
┌─────────────────────────────────────────────────────────────────────────────────┐
│                           TASK QUEUE SYSTEM (Per Node)                          │
├─────────────────────────────────────────────────────────────────────────────────┤
│                                                                                 │
│  ┌─────────────────────────────────────────────────────────────────────────┐    │
│  │                            QUEUE LAYER                                  │    │
│  │                                                                         │    │
│  │   ┌─────────────────┐                    ┌─────────────────┐            │    │
│  │   │   TaskQueue     │      push job      │   QueueWorker   │            │    │
│  │   │   (Producer)    │ ──────────────────►│   (Consumer)    │            │    │
│  │   │                 │    Beanstalkd      │                 │            │    │
│  │   │ • dispatch()    │                    │ • consume()     │            │    │
│  │   │ • scheduleRetry │                    │ • reserve/delete│            │    │
│  │   └────────┬────────┘                    └────────┬────────┘            │    │
│  │            │                                      │                     │    │
│  └────────────┼──────────────────────────────────────┼─────────────────────┘    │
│               │ createTask()                         │ invoke                   │
│               ▼                                      ▼                          │
│  ┌─────────────────────────────────────────────────────────────────────────┐    │
│  │                           SERVICE LAYER                                 │    │
│  │                                                                         │    │
│  │   ┌───────────────────────────────────────────────────────────────┐     │    │
│  │   │                      TaskProcessor                            │     │    │
│  │   │                                                               │     │    │
│  │   │   process()                                                   │     │    │
│  │   │   ├── validateTaskAndCollector()                              │     │    │
│  │   │   ├── startTask()                                             │     │    │
│  │   │   │   ├── loadTaskData() ◄─── 3-tier recovery                 │     │    │
│  │   │   │   └── workingTask.claimForProcessing() ◄─── atomic claim  │     │    │
│  │   │   ├── executeTaskOperation()                                  │     │    │
│  │   │   │   └── ScriptExecutor.execute()                            │     │    │
│  │   │   └── finalize()                                              │     │    │
│  │   │       ├── on success: workingTask.endSolving(true)            │     │    │
│  │   │       └── on failure: handleRetry() or markFailed()           │     │    │
│  │   └───────────────────────────────────────────────────────────────┘     │    │
│  │                                                                         │    │
│  └─────────────────────────────────────────────────────────────────────────┘    │
│                                       │                                         │
│                                       ▼                                         │
│  ┌─────────────────────────────────────────────────────────────────────────┐    │
│  │                            MODEL LAYER                                  │    │
│  │                                                                         │    │
│  │   ┌─────────────────┐  ┌─────────────────┐  ┌─────────────────┐         │    │
│  │   │  WorkingTask    │  │     Worker      │  │  DataCollector  │         │    │
│  │   │                 │  │                 │  │                 │         │    │
│  │   │ • status        │  │ • name          │  │ • config        │         │    │
│  │   │ • retry_count   │  │ • running_tasks │  │ • script        │         │    │
│  │   │ • worker_name   │  │                 │  │ • run_types     │         │    │
│  │   │                 │  │ selectBestWorker│  │                 │         │    │
│  │   │ claimForProcess │  │ startWorker()   │  │ handleTasks()   │         │    │
│  │   │ endSolving()    │  │ stopWorker()    │  │ addTaskToQueue()│         │    │
│  │   └────────┬────────┘  └─────────────────┘  └─────────────────┘         │    │
│  │            │                                                            │    │
│  └────────────┼────────────────────────────────────────────────────────────┘    │
│               │                                                                 │
│               ▼                                                                 │
│  ┌─────────────────────────────────────────────────────────────────────────┐    │
│  │                          DATABASE (MySQL)                               │    │
│  │                                                                         │    │
│  │   working_task          worker              data_collector              │    │
│  │   ├─ id                 ├─ id               ├─ id                       │    │
│  │   ├─ collector_id       ├─ name             ├─ collector_name           │    │
│  │   ├─ status             ├─ host             ├─ config                   │    │
│  │   ├─ retry_count        ├─ running_tasks    ├─ collector_script         │    │
│  │   ├─ worker_name        └─ status           └─ run_types                │    │
│  │   ├─ solving_at                                                         │    │
│  │   └─ updated_on                                                         │    │
│  │                                                                         │    │
│  └─────────────────────────────────────────────────────────────────────────┘    │
│                                                                                 │
│  ┌─────────────────────────────────────────────────────────────────────────┐    │
│  │                          HELPER LAYER                                   │    │
│  │                                                                         │    │
│  │   ┌─────────────────┐           ┌─────────────────┐                     │    │
│  │   │   TaskHelper    │           │  ScriptExecutor │                     │    │
│  │   │                 │           │                 │                     │    │
│  │   │ • calculateRetry│           │ • execute()     │                     │    │
│  │   │ • handleRetry() │           │ • executePython │                     │    │
│  │   │ • logProcess()  │           │ • executeR()    │                     │    │
│  │   │ • reportStatus()│           │ • executePhp()  │                     │    │
│  │   └─────────────────┘           └─────────────────┘                     │    │
│  │                                                                         │    │
│  └─────────────────────────────────────────────────────────────────────────┘    │
│                                                                                 │
│  ┌─────────────────────────────────────────────────────────────────────────┐    │
│  │                         RECOVERY (Cron Job)                             │    │
│  │                                                                         │    │
│  │   ┌───────────────────────────────────────────────────────────────┐     │    │
│  │   │               RecoverStuckTasks                               │     │    │
│  │   │                                                               │     │    │
│  │   │   run()                                                       │     │    │
│  │   │   ├── Find tasks in QUEUE/SOLVING/WAIT_FOR_RETRY              │     │    │
│  │   │   │   with updated_on < cutoff time                           │     │    │
│  │   │   │                                                           │     │    │
│  │   │   └── For each stuck task:                                    │     │    │
│  │   │       ├── Re-fetch from DB (prevent race)                     │     │    │
│  │   │       ├── Skip if recently updated (< 60s)                    │     │    │
│  │   │       ├── Increment retry_count if was SOLVING                │     │    │
│  │   │       ├── If retry_count >= max: mark FAILED                  │     │    │
│  │   │       └── Else: re-queue to best available worker             │     │    │
│  │   └───────────────────────────────────────────────────────────────┘     │    │
│  │                                                                         │    │
│  └─────────────────────────────────────────────────────────────────────────┘    │
│                                                                                 │
└─────────────────────────────────────────────────────────────────────────────────┘
```

---

## Sequence Diagrams

### 1. Happy Path: Task Creation and Execution

```
┌─────────┐     ┌──────────────┐     ┌───────────┐     ┌─────────────┐     ┌─────────────┐
│ Trigger │     │DataCollector │     │ TaskQueue │     │ QueueWorker │     │TaskProcessor│
│ (Event) │     │              │     │           │     │  (Consumer) │     │             │
└────┬────┘     └──────┬───────┘     └─────┬─────┘     └──────┬──────┘     └──────┬──────┘
     │                 │                   │                  │                   │
     │ handleTasks()   │                   │                  │                   │
     │────────────────►│                   │                  │                   │
     │                 │                   │                  │                   │
     │                 │ createWorkingTask │                  │                   │
     │                 │ (INSERT to DB)    │                  │                   │
     │                 │───────────────────┤                  │                   │
     │                 │                   │                  │                   │
     │                 │   dispatch()      │                  │                   │
     │                 │──────────────────►│                  │                   │
     │                 │                   │                  │                   │
     │                 │                   │   put(job)       │                   │
     │                 │                   │  ────────────────►                   │
     │                 │                   │   (Beanstalkd)   │                   │
     │                 │                   │                  │                   │
     │                 │                   │                  │ reserve(job)      │
     │                 │                   │                  │◄──────────────    │
     │                 │                   │                  │                   │
     │                 │                   │                  │    process()      │
     │                 │                   │                  │──────────────────►│
     │                 │                   │                  │                   │
     │                 │                   │                  │                   │ claimForProcessing()
     │                 │                   │                  │                   │ (atomic UPDATE)
     │                 │                   │                  │                   │
     │                 │                   │                  │                   │ executeTaskOperation()
     │                 │                   │                  │                   │
     │                 │                   │                  │                   │ endSolving(success)
     │                 │                   │                  │                   │
     │                 │                   │                  │   return success  │
     │                 │                   │                  │◄──────────────────│
     │                 │                   │                  │                   │
     │                 │                   │                  │ delete(job)       │
     │                 │                   │                  │ ───────────────►  │
     │                 │                   │                  │                   │
```

### 2. Failure Path: Retry with Exponential Backoff

```
┌─────────────┐     ┌──────────────┐     ┌───────────┐     ┌─────────────┐
│TaskProcessor│     │  TaskHelper  │     │WorkingTask│     │ TaskQueue   │
│             │     │              │     │           │     │             │
└──────┬──────┘     └──────┬───────┘     └─────┬─────┘     └──────┬──────┘
       │                   │                   │                  │
       │ executeTaskOperation()                │                  │
       │ ─────────────────►                    │                  │
       │                   │                   │                  │
       │   EXCEPTION!      │                   │                  │
       │ ◄─────────────────                    │                  │
       │                   │                   │                  │
       │ handleRetry()     │                   │                  │
       │──────────────────►│                   │                  │
       │                   │                   │                  │
       │                   │ calculateRetryParams()               │
       │                   │ delay = base × 2^retryCount          │
       │                   │                   │                  │
       │                   │ retry_count++     │                  │
       │                   │──────────────────►│                  │
       │                   │                   │                  │
       │                   │ status = WAIT_FOR_RETRY              │
       │                   │──────────────────►│                  │
       │                   │                   │                  │
       │                   │    scheduleRetry(delay)              │
       │                   │─────────────────────────────────────►│
       │                   │                   │                  │
       │                   │                   │   put(job, delay)│
       │                   │                   │                  │ (Beanstalkd)
       │                   │                   │                  │
       │                   │                   │                  │
       │ ─ ─ ─ ─ ─ ─ ─ ─(after delay, job becomes ready)─ ─ ─ ─ ─│
       │                   │                   │                  │
       │ process() ◄───────────────────────────────────(re-consumed)
       │                   │                   │                  │
```

### 3. Recovery Path: Stuck Task Detection

```
┌──────────────────┐     ┌───────────┐     ┌──────────┐     ┌───────────┐
│RecoverStuckTasks │     │WorkingTask│     │  Worker  │     │ TaskQueue │
│    (Cron)        │     │   (DB)    │     │          │     │           │
└────────┬─────────┘     └─────┬─────┘     └────┬─────┘     └─────┬─────┘
         │                     │                │                 │
         │ Find stuck tasks    │                │                 │
         │ (status IN (...) AND updated_on < cutoff)              │
         │────────────────────►│                │                 │
         │                     │                │                 │
         │   [task1, task2]    │                │                 │
         │◄────────────────────│                │                 │
         │                     │                │                 │
         │                     │                │                 │
         │ For each task:      │                │                 │
         │ ──────────────────────────────────────────────────────│
         │                     │                │                 │
         │ Re-fetch (fresh)    │                │                 │
         │────────────────────►│                │                 │
         │                     │                │                 │
         │ Check: was updated < 60s ago?        │                 │
         │ (if yes, skip — someone else handling)                 │
         │                     │                │                 │
         │ If status == SOLVING:               │                 │
         │   retry_count++     │                │                 │
         │────────────────────►│                │                 │
         │                     │                │                 │
         │ If retry_count >= max:              │                 │
         │   status = FAILED   │                │                 │
         │────────────────────►│                │                 │
         │                     │                │                 │
         │ Else:               │                │                 │
         │   selectBestWorker()│                │                 │
         │─────────────────────────────────────►│                 │
         │                     │                │                 │
         │   status = QUEUE    │                │                 │
         │   worker_name = ... │                │                 │
         │────────────────────►│                │                 │
         │                     │                │                 │
         │   dispatch()        │                │                 │
         │────────────────────────────────────────────────────────►
         │                     │                │                 │
```

---

## Task Status State Machine

```
                    ┌─────────────────────────────────────────────────────────┐
                    │                                                         │
                    ▼                                                         │
            ┌───────────────┐                                                 │
            │               │                                                 │
   create   │    QUEUE      │◄──────────────────────────────────────────────┐ │
   ────────►│    (0)        │                                               │ │
            │               │                                               │ │
            └───────┬───────┘                                               │ │
                    │                                                       │ │
                    │ claimForProcessing()                                  │ │
                    │ (atomic UPDATE succeeds)                              │ │
                    ▼                                                       │ │
            ┌───────────────┐                                               │ │
            │               │                                               │ │
            │   SOLVING     │                                               │ │
            │    (-2)       │                                               │ │
            │               │                                               │ │
            └───────┬───────┘                                               │ │
                    │                                                       │ │
        ┌───────────┼───────────┐                                           │ │
        │           │           │                                           │ │
        │ success   │ failure   │ crash                                     │ │
        │           │           │ (worker dies)                             │ │
        ▼           ▼           │                                           │ │
┌───────────┐ ┌─────────────────┴───┐                                       │ │
│           │ │                     │                                       │ │
│ COMPLETED │ │  WAIT_FOR_RETRY     │───────────────────────────────────────┘ │
│   (1)     │ │      (-3)           │    (after delay, re-processed)          │
│           │ │                     │                                         │
└───────────┘ └──────────┬──────────┘                                         │
                         │                                                    │
                         │ max retries exceeded                               │
                         ▼                                                    │
                  ┌───────────────┐                                           │
                  │               │                                           │
                  │    FAILED     │◄──────────────────────────────────────────┘
                  │    (-1)       │    (recovery detects stale SOLVING
                  │               │     + retry_count >= max)
                  └───────────────┘
```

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

```
Tier 1: Load from working directory (runtime/datacollector/{id}/)
    │
    └── Missing? ──► Tier 2: Restore from task directory ZIP (tmp/collector/{id}/)
                         │
                         └── Missing? ──► Tier 3: Reconstruct from original source
                                          (instance_stack or action_stack table)
```

### Exponential Backoff

Prevents retry storms and gives external dependencies time to recover:

```
Retry delay = base_minutes × 2^retry_count × 60 seconds

Example (base = 5 minutes):
  Attempt 1: 5 × 2^0 = 5 minutes
  Attempt 2: 5 × 2^1 = 10 minutes
  Attempt 3: 5 × 2^2 = 20 minutes
```
