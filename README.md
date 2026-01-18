# Task Queue System

> Reliable background job processing with Beanstalkd dispatch, database-coordinated metadata, and automatic crash recovery.

---

## Quick Navigation

| Document | Purpose |
|----------|---------|
| **[INTERVIEW.md](./INTERVIEW.md)** | Walkthrough guide for live interview sessions |
| **[docs/architecture.md](./docs/architecture.md)** | Visual diagrams, component interactions, sequence flows |
| **[docs/design-decisions.md](./docs/design-decisions.md)** | Trade-offs, rationale, and scaling considerations |

---

## Repository Context

> **This repository is an architectural and code-quality demonstration** extracted from a larger Yii 1.x application that powers a Digital Transformation platform serving SMEs for business operations.
>
> Running the full system requires the parent application context, including database, Beanstalkd, and cluster infrastructure. The focus here is on **design decisions, code structure, and trade-offs** — not on being a standalone executable.

---

## Overview

This task queue system provides **reliable background job processing** for data collection and transformation tasks.

### The Problem

The parent application needed asynchronous processing for several reasons:

- **Data transformation**: The platform moved from pure SQL queries to Elasticsearch-powered search. Background tasks execute SQL, Python, or R scripts to extract, transform, and load data into Elasticsearch indexes.

- **Event-driven execution**: The platform is event-driven — when users submit forms or trigger actions, the system executes corresponding data processing tasks asynchronously.

- **Application responsiveness**: Long-running operations (script execution, API calls, index updates) cannot run synchronously. The task queue decouples submission from execution, keeping the main application responsive.

### The Solution

A **hybrid task queue** combining:

- **Beanstalkd** for fast, reliable job dispatch with native delay and timeout support
- **MySQL** for durable task metadata, retry tracking, and crash recovery coordination
- **Per-node architecture** for isolation and horizontal scaling within a Docker Swarm cluster

---

## Key Features

- [Guaranteed at-least-once task execution](./docs/features/at-least-once-delivery.md)
- [Scheduling of tasks with configurable delays](./docs/features/task-scheduling.md)
- [Automatic retry of failed tasks with exponential backoff](./docs/features/retry-policies.md)
- [Automatic recovery of tasks in the event of a worker crash](./docs/features/crash-recovery.md)
- [Atomic task claiming to prevent duplicate processing](./docs/features/atomic-claiming.md)
- [Three-tier payload recovery for data resilience](./docs/features/payload-recovery.md)
- [Per-collector retry configuration](./docs/features/per-collector-config.md)
- [Multi-language script execution (PHP, Python, R, SQL)](./docs/features/script-execution.md)
- [Worker load balancing across the cluster](./docs/features/load-balancing.md)
- [Task lifecycle tracking with status transitions](./docs/features/task-lifecycle.md)
- [Webhook notifications for task status updates](./docs/features/webhook-notifications.md)
- [Compressed archival of task artifacts](./docs/features/task-archival.md)

---

## High-Level Architecture

```
                           ┌─────────────────────────────────────────┐
                           │          LOAD BALANCER                  │
                           │     (Routes to cluster nodes)           │
                           └──────────────┬──────────────────────────┘
                                          │
            ┌─────────────────────────────┼─────────────────────────────┐
            │                             │                             │
            ▼                             ▼                             ▼
   ┌─────────────────┐           ┌─────────────────┐           ┌─────────────────┐
   │     NODE 1      │           │     NODE 2      │           │     NODE 3      │
   │  (Docker Host)  │           │  (Docker Host)  │           │  (Docker Host)  │
   │                 │           │                 │           │                 │
   │ ┌─────────────┐ │           │ ┌─────────────┐ │           │ ┌─────────────┐ │
   │ │ Beanstalkd  │ │           │ │ Beanstalkd  │ │           │ │ Beanstalkd  │ │
   │ │  (Queue)    │ │           │ │  (Queue)    │ │           │ │  (Queue)    │ │
   │ └──────┬──────┘ │           │ └──────┬──────┘ │           │ └──────┬──────┘ │
   │        │        │           │        │        │           │        │        │
   │ ┌──────▼──────┐ │           │ ┌──────▼──────┐ │           │ ┌──────▼──────┐ │
   │ │  Workers    │ │           │ │  Workers    │ │           │ │  Workers    │ │
   │ │ (1..N)      │ │           │ │ (1..N)      │ │           │ │ (1..N)      │ │
   │ └─────────────┘ │           │ └─────────────┘ │           │ └─────────────┘ │
   └────────┬────────┘           └────────┬────────┘           └────────┬────────┘
            │                             │                             │
            └─────────────────────────────┼─────────────────────────────┘
                                          │
                               ┌──────────▼──────────┐
                               │    SHARED MYSQL     │
                               │   (Task Metadata)   │
                               └─────────────────────┘
```

### How It Works

The Digital Transformation platform is a **distributed application** — not multiple separate web applications, but a single application orchestrated across a Docker Swarm cluster. Here's how a task flows through the system:

1. **Request routing**: A user request (e.g., form submission) arrives at the load balancer and is routed to one of the cluster nodes.

2. **Task creation**: The receiving node creates a task record in the shared database and generates a runtime filesystem directory for task artifacts (payload files, scripts, logs).

3. **Queue dispatch**: The task reference is pushed to the node's local Beanstalkd queue for asynchronous processing.

4. **Worker processing**: A worker on that node reserves the job, atomically claims the task in the database, executes the configured script (SQL, Python, R, or PHP), and updates the task status.

5. **Recovery coordination**: If a worker crashes mid-task, the shared database enables any node's recovery cron to detect and re-queue the stuck task.

**Design choice**: Each node has its own Beanstalkd instance for isolation and fault tolerance. The shared database provides coordination, recovery visibility, and status tracking across the cluster.

→ See [docs/architecture.md](./docs/architecture.md) for component diagrams and sequence flows.

---

## Key Components Overview

The system follows a clear flow: **Producer → Queue → Consumer → Processor → Models**

### Queue Layer

| Component | File | Role |
|-----------|------|------|
| **TaskQueue** | `src/queue/TaskQueue.php` | Producer: dispatches tasks to Beanstalkd |
| **QueueWorker** | `src/queue/QueueWorker.php` | Consumer: reserves jobs, invokes processor |

### Service Layer

| Component | File | Role |
|-----------|------|------|
| **TaskProcessor** | `src/services/TaskProcessor.php` | Orchestrates: validate → claim → execute → finalize |

### Model Layer

| Component | File | Role |
|-----------|------|------|
| **WorkingTask** | `src/models/WorkingTask.php` | Task lifecycle: status transitions, atomic claiming |
| **DataCollector** | `src/models/DataCollector.php` | Collector config: scripts, retry policies |
| **Worker** | `src/models/Worker.php` | Worker registry: load balancing |
| **CompletedTask** | `src/models/CompletedTask.php` | Audit: completed task history |

### Helper Layer

| Component | File | Role |
|-----------|------|------|
| **TaskHelper** | `src/helpers/TaskHelper.php` | Placeholder replacement, logging, webhooks |
| **ScriptExecutor** | `src/helpers/ScriptExecutor.php` | Multi-language script execution |
| **FileUtils** | `src/helpers/FileUtils.php` | Safe JSON and file operations |

### Command Layer

| Component | File | Role |
|-----------|------|------|
| **RecoverStuckTasks** | `src/commands/RecoverStuckTasks.php` | Cron: detects and re-queues stuck tasks |

---

## Guarantees & Non-Guarantees

### ✅ What This System Guarantees

| Guarantee | How It's Achieved |
|-----------|-------------------|
| **At-least-once execution** | Beanstalkd TTR + database status + recovery cron |
| **Delayed execution** | Beanstalkd native delay parameter |
| **Configurable retry** | Per-collector retry policy with exponential backoff |
| **Crash recovery** | `RecoverStuckTasks` detects stale `SOLVING` status |
| **No double-processing** | Atomic `UPDATE ... WHERE status IN (...)` prevents races |

### ❌ What This System Does NOT Guarantee (By Design)

| Non-Guarantee | Why |
|---------------|-----|
| **Exactly-once execution** | Would require distributed transactions; we use idempotent handlers instead |
| **Global ordering** | Tasks may complete out of order across workers |
| **Cross-node task migration** | Each node processes its own queue; shared DB enables recovery visibility |

→ See [docs/design-decisions.md](./docs/design-decisions.md) for detailed trade-off analysis.

---

## Design Philosophy

| Principle | Manifestation |
|-----------|---------------|
| **Reliability over simplicity** | Hybrid DB + queue architecture for durability |
| **Explicit over implicit** | Status constants, atomic claims, logged transitions |
| **Recovery-first** | Assume workers will crash; design for it |
| **Horizontal scaling** | Add workers per node, not complexity |

---

## Repository Structure

```
task-queue/
├── README.md                      # This file — start here
├── INTERVIEW.md                   # Live walkthrough guide for interviewers
│
├── src/
│   ├── queue/                     # Producer and consumer
│   │   ├── TaskQueue.php
│   │   └── QueueWorker.php
│   │
│   ├── services/                  # Execution engine
│   │   └── TaskProcessor.php
│   │
│   ├── models/                    # Data models (Yii ActiveRecord)
│   │   ├── WorkingTask.php
│   │   ├── DataCollector.php
│   │   ├── Worker.php
│   │   └── CompletedTask.php
│   │
│   ├── helpers/                   # Utility classes
│   │   ├── TaskHelper.php
│   │   ├── ScriptExecutor.php
│   │   └── FileUtils.php
│   │
│   └── commands/                  # CLI commands
│       └── RecoverStuckTasks.php
│
├── docs/
│   ├── architecture.md            # Diagrams and component interactions
│   └── design-decisions.md        # Trade-offs and rationale
│
└── schema/                        # Database migrations
    ├── m001_create_working_task.php
    ├── m002_create_completed_task.php
    ├── m003_create_data_collector.php
    └── m004_create_worker.php
```

---

## Scope & Focus

This repository is intentionally focused:

| Aspect | Status | Reason |
|--------|--------|--------|
| **Standalone executable** | Not included | Requires parent application context (Yii, DB, Beanstalkd) |
| **Automated tests** | Not included | Focus is on architecture demonstration |
| **Business handlers** | Not included | Specific data processing logic is out of scope |
| **Distributed queue** | Not implemented | Intentional per-node design for simplicity and isolation |

---

## Implementation Notes

This repository uses `Yii::import()` to reference external dependencies from the parent application:

```php
// External dependencies (not included in this repository)
Yii::import('application.models.SsInstanceStack');      // Form submission storage
Yii::import('application.modules.event.models.ActionStack');  // Event system
Yii::import('application.extensions.utils.DbUtils');    // Database utilities
```

These imports indicate intentional boundaries — the task queue focuses on orchestration while delegating data access to the parent application's models and utilities.
