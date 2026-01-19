# Three-Tier Payload Recovery

> Ensuring task data availability across retries, node restarts, and infrastructure churn.

---

## The Problem

Tasks need input data (payloads) to execute. In our system, payloads are JSON files containing the data to be processed. These files can become unavailable for several reasons:

| Scenario | What Happens |
|----------|--------------|
| **Disk cleanup** | A maintenance cron job removes old files from the runtime directory to free disk space |
| **Node restart** | The Docker container restarts, and ephemeral storage is cleared |
| **Deployment** | A new container image is deployed, replacing the old one with fresh storage |
| **Delayed retry** | A task fails and retries hours or days later — original files may be gone |

Without a recovery mechanism, these tasks would fail permanently with "file not found" errors, even though the original data still exists somewhere in the system.

---

## The Solution

A **three-tier recovery strategy** that attempts to load payload data from progressively more durable sources:

```
┌──────────────────────────────────────────────────────────────────────────┐
│                        THREE-TIER PAYLOAD RECOVERY                       │
├──────────────────────────────────────────────────────────────────────────┤
│                                                                          │
│   TIER 1: Runtime Directory (Fast Path)                                  │
│   ─────────────────────────────────────                                  │
│   Location: runtime/data-collector-tasks/{task_id}/                      │
│   Contents: payload.json, data.json                                      │
│   Durability: Ephemeral (may be cleaned)                                 │
│                                                                          │
│           │                                                              │
│           │ Files missing?                                               │
│           ▼                                                              │
│                                                                          │
│   TIER 2: Data Directory (Archive)                                       │
│   ────────────────────────────────                                       │
│   Location: data/data-collector-tasks/{task_id}/                         │
│   Contents: task_{id}.zip or individual files                            │
│   Durability: Persistent (retained for retries)                          │
│                                                                          │
│           │                                                              │
│           │ Archive missing?                                             │
│           ▼                                                              │
│                                                                          │
│   TIER 3: Original Source (Reconstruction)                               │
│   ─────────────────────────────────────────                              │
│   Location: Database (ActionStack or SsInstanceStack)                    │
│   Contents: Original event payload or form submission data               │
│   Durability: Permanent (source of truth)                                │
│                                                                          │
└──────────────────────────────────────────────────────────────────────────┘
```

---

## How Each Tier Works

### Tier 1: Runtime Directory

The **fast path** for normal execution.

```
runtime/data-collector-tasks/{task_id}/
├── payload.json    # Full original payload
├── data.json       # Extracted data for processing
├── script.txt      # Generated script (for debugging)
└── process.log     # Execution log
```

**Characteristics:**
- Written when the task is first created
- Fastest to access (local filesystem)
- Ephemeral — may be cleaned by cron or lost on restart

**When it works:** First attempt at processing, or retry within minutes.

---

### Tier 2: Data Directory

The **persistent archive** for retry scenarios.

```
data/data-collector-tasks/{task_id}/
├── task_{id}.zip    # Compressed archive of all files
│   ├── payload.json
│   ├── data.json
│   └── process.log
```

**Characteristics:**
- Created during task finalization (on successful completion)
- Files are moved from runtime to data directory and compressed
- Retained longer than runtime files (per operational policy)
- May contain intermediate results, not necessarily final processed data

**When it works:** Retry after hours, node was restarted but archive survived.

**Recovery process:**
1. Check if `task_{id}.zip` exists
2. Extract to runtime directory
3. Proceed with execution

---

### Tier 3: Original Source Reconstruction

The **last resort** when both local copies are gone.

**Sources:**

| Source Type | Model | Field |
|-------------|-------|-------|
| Form submission | `SsInstanceStack` | `original_params` |
| Action Center event | `ActionStack` | `params` |

**Characteristics:**
- Data is always available (stored in database)
- Requires knowing which source the task came from
- May need to re-extract the specific data payload using JSONPath

**When it works:** Task retries days later, node was replaced, all local files are gone.

**Recovery process:**
1. Identify source type from task metadata (`instance_id` or `action_stack_id`)
2. Query the source table for the original payload
3. Re-extract the data payload using the collector's `data_paths` configuration
4. Write reconstructed files to runtime directory
5. Proceed with execution

---

## Implementation

The recovery logic is in `TaskProcessor.loadTaskData()`:

```php
private function loadTaskData()
{
    // Tier 1: Try runtime directory
    $this->loadPayloadsFromDirectory($this->runtimeDir);

    // Tier 2: Restore from data directory if needed
    if ($this->arePayloadsMissing()) {
        $this->restoreFromDataDirectory();
        $this->loadPayloadsFromDirectory($this->runtimeDir);
    }

    // Tier 3: Reconstruct from original source if still missing
    if ($this->arePayloadsMissing()) {
        $this->reconstructFromOriginalSource();
        $this->loadPayloadsFromDirectory($this->runtimeDir);
    }

    $this->initializeEnvironment();
}
```

**Key design decisions:**

1. **Attempt all tiers before giving up**: Each tier is tried in sequence
2. **Restore to runtime directory**: Tiers 2 and 3 extract/reconstruct files back to the runtime directory, so the rest of the code doesn't need to know which tier succeeded
3. **Fail gracefully**: If all tiers fail, the task will fail and potentially retry again later

---

## Directory Naming Convention

| Directory | Purpose | Retention |
|-----------|---------|-----------|
| `runtime/` | Active processing workspace | Short (hours to days) |
| `data/` | Persistent archive | Longer (operational policy, typically days to weeks) |

This separation enables:
- Aggressive cleanup of `runtime/` without losing retry capability
- Disk space management through compression in `data/`
- Clear operational boundaries for maintenance scripts

---

## When Each Tier Is Used

| Scenario | Tier 1 | Tier 2 | Tier 3 |
|----------|--------|--------|--------|
| First execution | ✅ | — | — |
| Retry after 5 minutes | ✅ | — | — |
| Retry after node restart | ❌ | ✅ | — |
| Retry after 3 days | ❌ | ❌ | ✅ |
| Retry after archive expired | ❌ | ❌ | ✅ |

---

## Trade-offs

| Aspect | Benefit | Cost |
|--------|---------|------|
| **Resilience** | Tasks can retry across infrastructure changes | More complex loading logic |
| **Disk space** | Tiered retention allows aggressive cleanup | Requires managing two directories |
| **Reconstruction** | Self-healing capability | Depends on source data still existing |

---

## Code Location

- **[TaskProcessor.php](../../src/services/TaskProcessor.php)** — `loadTaskData()`, `restoreFromDataDirectory()`, `reconstructFromOriginalSource()`
- **[FileUtils.php](../../src/helpers/FileUtils.php)** — JSON reading utilities

---

## Related Documentation

- [Crash Recovery](./crash-recovery.md) — How stuck tasks are detected and re-queued
- [Retry Policies](./retry-policies.md) — Exponential backoff configuration
- [architecture.md](../architecture.md) — Platform context and storage explanation
