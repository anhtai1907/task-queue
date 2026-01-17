# Task Queue Implementation

> A Beanstalkd-backed task queue with database-coordinated metadata, at-least-once delivery, and automatic crash recovery.

---

## ⚠️ Repository Context

> **This repository is an architectural and code-quality demonstration** extracted from a larger Yii 1.x application that powers a Digital Transformation platform.
>
> Running the full system requires the parent application context, including database, Beanstalkd, and cluster infrastructure. The focus here is on **design decisions, code structure, and trade-offs** — not on being a standalone executable.

---

## Overview

This task queue system provides **reliable background job processing** for data collection and transformation tasks. It is designed to:

- Execute tasks even when workers crash mid-processing (automatic recovery)
- Retry failed tasks with exponential backoff
- Prevent duplicate execution through atomic database claims
- Scale horizontally by adding workers within each node

The system runs across a **Docker Swarm cluster** with multiple nodes, where each node maintains its own task queue instance. This per-node architecture provides isolation and simplifies operations while enabling horizontal scaling.

---

## Core Concepts

| Term | Definition |
|------|------------|
| **Task** | A unit of work with payload, status, and retry metadata stored in the database |
| **Producer** | Code that creates tasks, persists metadata to DB, and pushes job references to the queue |
| **Consumer (Worker)** | Long-running process that reserves jobs from Beanstalkd and invokes the task processor |
| **Queue (Tube)** | A Beanstalkd channel for task dispatch; workers watch specific tubes |
| **Recovery** | A cron job that detects orphaned or stuck tasks and re-queues them |
| **Collector** | Configuration defining what script to run and how to process data |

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
   │ └──────┬──────┘ │           │ └──────┬──────┘ │           │ └──────┬──────┘ │
   │        │        │           │        │        │           │        │        │
   │ ┌──────▼──────┐ │           │ ┌──────▼──────┐ │           │ ┌──────▼──────┐ │
   │ │   MySQL     │ │           │ │   MySQL     │ │           │ │   MySQL     │ │
   │ │  (Shared)   │◄┼───────────┼─┼─────────────┼─┼───────────┼─┤  (Shared)   │ │
   │ └─────────────┘ │           │ └─────────────┘ │           │ └─────────────┘ │
   └─────────────────┘           └─────────────────┘           └─────────────────┘

   Note: Each node has its own Beanstalkd instance. The database is shared
   across nodes for task metadata coordination and recovery.
```

**Design Choice**: This is a **per-node task queue pattern**, not a single distributed queue. Each node operates independently with its own Beanstalkd instance. The shared database enables cross-node recovery and status visibility.

→ See [docs/architecture.md](./docs/architecture.md) for detailed component diagrams and sequence flows.

---

## Key Components

| Component | File | Responsibility |
|-----------|------|----------------|
| **TaskQueue** | `src/queue/TaskQueue.php` | Producer: dispatches tasks to Beanstalkd |
| **QueueWorker** | `src/queue/QueueWorker.php` | Consumer: reserves jobs, invokes processor |
| **TaskProcessor** | `src/services/TaskProcessor.php` | Execution engine: validate → claim → execute → finalize |
| **WorkingTask** | `src/models/WorkingTask.php` | Task lifecycle: status transitions, atomic claiming |
| **Worker** | `src/models/Worker.php` | Worker metadata, load balancing |
| **DataCollector** | `src/models/DataCollector.php` | Collector config, task creation, retry policies |
| **TaskHelper** | `src/helpers/TaskHelper.php` | Retry logic, exponential backoff, logging |
| **ScriptExecutor** | `src/helpers/ScriptExecutor.php` | Multi-language execution (PHP, Python, R, SQL) |
| **RecoverStuckTasks** | `src/commands/RecoverStuckTasks.php` | Cron: detects and re-queues orphaned tasks |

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

---

## Design Philosophy

| Principle | Manifestation |
|-----------|---------------|
| **Reliability over simplicity** | Hybrid DB + queue architecture for durability |
| **Explicit over implicit** | Status constants, atomic claims, logged transitions |
| **Recovery-first** | Assume workers will crash; design for it |
| **Horizontal scaling** | Add workers per node, not complexity |

→ See [docs/design-decisions.md](./docs/design-decisions.md) for detailed trade-off analysis.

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
│   ├── models/                    # Data models (Yii ActiveRecord)
│   │   ├── WorkingTask.php
│   │   ├── Worker.php
│   │   └── DataCollector.php
│   │
│   ├── services/                  # Business logic
│   │   └── TaskProcessor.php
│   │
│   ├── helpers/                   # Utility classes
│   │   ├── TaskHelper.php
│   │   └── ScriptExecutor.php
│   │
│   └── commands/                  # CLI commands
│       └── RecoverStuckTasks.php
│
├── docs/
│   ├── architecture.md            # Diagrams and component interactions
│   └── design-decisions.md        # Trade-offs and rationale
│
└── schema/
    └── migrations.sql             # Database DDL
```

---

## Limitations & Out of Scope

| Item | Reason |
|------|--------|
| **Not standalone executable** | Requires parent application context (Yii, DB, Beanstalkd) |
| **No automated tests** | Focus is on architecture demonstration |
| **Single-node queue instances** | Intentional per-node design; not a distributed queue |
| **Business handlers removed** | Specific data processing logic is out of scope |

---

## Navigation

| Document | Purpose |
|----------|---------|
| [INTERVIEW.md](./INTERVIEW.md) | Walkthrough guide for live interview session |
| [docs/architecture.md](./docs/architecture.md) | Visual diagrams, component interactions, sequence flows |
| [docs/design-decisions.md](./docs/design-decisions.md) | Trade-offs, rationale, scaling considerations |
| [schema/migrations.sql](./schema/migrations.sql) | Database schema definitions |
