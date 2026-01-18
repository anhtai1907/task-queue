# Data Model

This document describes the database schema that supports the task queue. It focuses on how data is structured to enable reliability, retry behavior, and auditability.

---

## At a Glance

The model separates **active tasks** from **completed tasks**, keeps **collector configuration** in a dedicated table, and tracks **workers** for load balancing. This separation keeps the active table small for recovery queries while preserving history.

```mermaid
erDiagram
    DATA_COLLECTOR ||--o{ WORKING_TASK : "configures"
    DATA_COLLECTOR ||--o{ COMPLETED_TASK : "configured"
    WORKER ||--o{ WORKING_TASK : "assigned"

    DATA_COLLECTOR {
      int id PK
      varchar collector_name
      varchar index_name
      text collector_script
      varchar collector_script_type
      varchar run_types
      varchar data_paths
      text delete_query
      text config
      tinyint status
      datetime created_on
      datetime updated_on
    }

    WORKING_TASK {
      int id PK
      int collector_id FK
      varchar worker_name
      varchar instance_id
      varchar action_stack_id
      varchar form_family
      varchar index_name
      varchar run_type
      int retry_count
      text meta
      datetime start_time
      datetime solving_at
      datetime end_time
      tinyint status
      datetime created_on
      datetime updated_on
    }

    COMPLETED_TASK {
      int id PK
      int collector_id FK
      varchar worker_name
      varchar instance_id
      varchar action_stack_id
      varchar form_family
      varchar index_name
      varchar run_type
      int retry_count
      datetime start_time
      datetime solving_at
      datetime end_time
      tinyint status
      datetime created_on
      datetime updated_on
    }

    WORKER {
      int id PK
      varchar name
      varchar description
      varchar host
      int process_id
      int running_status
      int running_tasks
      tinyint auto_start
      tinyint status
      datetime created_on
      datetime updated_on
    }
```

---

## Table Summaries

### `working_task` (active task ledger)
- **Purpose**: Tracks tasks currently in the pipeline (queued, running, waiting for retry, failed).
- **Why it matters**: Recovery queries operate on this table; keeping it small improves responsiveness.
- **Key columns**:
  - `status`: task state (`QUEUE`, `SOLVING`, `WAIT_FOR_RETRY`, `FAILED`).
  - `retry_count`: retry budget tracking.
  - `solving_at`, `updated_on`: used by recovery to detect stuck tasks.
  - `meta`: JSON metadata (e.g., sub-payload index, source type).

Schema source: `schema/m001_create_working_task.php`

### `completed_task` (audit history)
- **Purpose**: Permanent record of successful tasks.
- **Why it matters**: Preserves a history trail after `working_task` is deleted.
- **Key columns**: mirror of `working_task` with final status and timestamps.

Schema source: `schema/m002_create_completed_task.php`

### `data_collector` (configuration)
- **Purpose**: Defines what to execute and how to retry.
- **Key columns**:
  - `collector_script` + `collector_script_type`: executable definition.
  - `run_types`: allowed operations (`insert`, `delete`).
  - `data_paths`: JSONPath for extracting sub-payloads.
  - `config`: JSON with retry + webhook configuration.

Schema source: `schema/m003_create_data_collector.php`

### `worker` (worker registry)
- **Purpose**: Tracks worker availability and load-balancing signals.
- **Key columns**:
  - `name`: maps to Beanstalkd tube.
  - `running_tasks`: used by selection logic.
  - `status`: active/inactive.

Schema source: `schema/m004_create_worker.php`

---

## Relationships and Data Flow

```mermaid
flowchart LR
    DC[DataCollector] -->|configures| WT[WorkingTask]
    WT -->|on success| CT[CompletedTask]
    W[Worker] -->|assigned to| WT
```

- A **DataCollector** can spawn many **WorkingTask** rows.
- On successful completion, a **WorkingTask** is moved to **CompletedTask** and removed from the active table.
- A **Worker** is assigned by name (tube) to each active task.

---

## Indexing and Query Patterns

### Recovery scan
Used by the recovery cron to detect stuck tasks:

```sql
SELECT *
FROM working_task
WHERE status IN (0, -2, -3)
  AND updated_on < ?
ORDER BY updated_on ASC
```

Index: `idx_working_task_recovery` on (`status`, `updated_on`).

### Worker load query
Used to estimate load per worker:

```sql
SELECT COUNT(*)
FROM working_task
WHERE worker_name = ?
  AND status = -2
```

Index: `idx_working_task_worker_load` on (`worker_name`, `status`).

---

## Data Lifecycle (Why Two Tables)

```mermaid
stateDiagram-v2
    [*] --> QUEUE
    QUEUE --> SOLVING
    SOLVING --> COMPLETED
    SOLVING --> WAIT_FOR_RETRY
    WAIT_FOR_RETRY --> QUEUE
    SOLVING --> FAILED
    WAIT_FOR_RETRY --> FAILED
    COMPLETED --> [*]
    FAILED --> [*]
```

- **WorkingTask** holds mutable, in-flight state.
- **CompletedTask** is immutable audit history.
- This keeps recovery queries fast while preserving execution history.

---

## JSON Fields and Configuration

### `working_task.meta`
Stores task-specific metadata that doesn’t need normalized columns.
Typical fields:
- `sub_payload_index`
- `source` (e.g., form instance vs action trigger)

### `data_collector.config`
Configuration blob for retry and webhook behavior. Example:

```json
{
  "task_retry_enabled": true,
  "task_max_retry_count": 5,
  "task_retry_delay_minutes": 5,
  "webhook_enabled": false,
  "webhook_url": null
}
```

---

## Design Decisions (Why This Shape)

- **Active vs completed split**: keeps operational queries fast and predictable.
- **JSON config**: reduces schema churn for policy changes.
- **Status codes as integers**: efficient indexing and compact storage.

---

## Where to Look in Code

- `src/models/WorkingTask.php`: state transitions, atomic claim logic, retry scheduling.
- `src/models/CompletedTask.php`: audit record definition.
- `src/models/DataCollector.php`: retry config and script metadata.
- `src/models/Worker.php`: worker selection metadata.
