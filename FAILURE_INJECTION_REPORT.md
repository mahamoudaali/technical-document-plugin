# Failure-injection report (RC2)

**Result: 53 of 53 checks pass** (`tests/failure/run.py`, last full run logged in `tests/failure/` run output; re-run on the final ZIP — see TEST_REPORT.md).

## Concept: what failure injection proves that ordinary tests cannot

A normal test asks *"does it work when everything is fine?"*. Failure injection asks *"what is the **state of the world** after something goes wrong?"* The interesting property is not that an error message appears, but that a set of **invariants** still holds afterwards. Every scenario below is judged against the same invariants:

| # | Invariant | Why it matters |
|---|---|---|
| I1 | **A published document is byte-for-byte unaffected** | Readers must never see damage from an editor's failed import |
| I2 | **Exactly one `current` version per family and language; no unpublished `current`** | The stable URL must always have a single, valid answer |
| I3 | **No incomplete conversion becomes a draft, let alone published** | A half-converted document looks plausible and is dangerous |
| I4 | **Retries and resource use are bounded** | A permanent fault must not loop forever or fill the disk |
| I5 | **Recovery is idempotent** | Running the recovery twice must give the same result as once (no duplicate drafts) |
| I6 | **Temporary files are cleaned safely** | Abandoned work directories must not accumulate or be deleted while still in use |
| I7 | **Errors are coded, logged and actionable** | An operator must know what to do |
| I8 | **WordPress itself stays functional** | A plugin failure must never become a site outage |

## Method (real faults, no mocks)

* Real WordPress 7.2 on **MariaDB 10.11**, served by a real web server context; real WP-Cron and WP-CLI.
* Real converter process (native engine). Behind it, a **fault-injecting HTTP proxy** (`tests/failure/faulty_converter.py`) that can: drop the connection, answer 500/503/401, return garbage, an HTML login page, a truncated body, a hang, a schema-violating IR, an IR with the wrong source hash, an archive without `ir.json` — or forward the request unchanged (`ok` mode) so recovery can be observed against the real converter.
* **OS-level faults** that need no cooperation from the code under test: `SIGKILL` of the converter process and of PHP mid-job, a 64 KB tmpfs for disk-full, a read-only mount, an address-space limit for low memory.
* A baseline published document is created first; after every scenario the invariants I1–I3, I6 and I8 are re-checked automatically (rows suffixed `-inv`).

## Scenarios and outcome

| ID | Fault injected | Observed behaviour (all PASS) |
|---|---|---|
| FI-0 | baseline | One published current document served over HTTP |
| FI-1 | converter killed mid-request (connection dropped) | Job re-queued `SERVICE_UNREACHABLE`; **retry is scheduled with back-off**, not immediate (FI-1b) |
| FI-2 | invalid response (not a ZIP) | `BAD_RESPONSE`, re-queued |
| FI-3 | an HTML login page instead of a conversion (captive portal / proxy) | `BAD_RESPONSE`, re-queued |
| FI-4 | interrupted network: truncated body | `SERVICE_UNREACHABLE`, re-queued |
| FI-5 | invalid IR (schema violation) | **Failed** `BAD_IR` (not retried: retrying cannot fix it) |
| FI-6 | IR belongs to a different file (hash mismatch) | **Failed** `BAD_IR` |
| FI-7 | archive without `ir.json` | **Failed** `BAD_RESPONSE` |
| FI-8 | authentication failure, expired or replayed signature (HTTP 401) | **Failed** `UNAUTHORIZED` — retrying a bad secret is pointless |
| FI-9 | converter busy (503) | `BUSY`, re-queued |
| FI-10 | converter internal error (500) | `INTERNAL_ERROR`, re-queued |
| FI-11 | converter hangs | The client gives up at its own timeout (8 s in the test); no hung PHP request |
| FI-12 | converter service **process killed** | Job re-queued, WordPress unaffected; **System Health shows the converter FAIL while it is down** (FI-12b) |
| FI-13 | service returns | Queued jobs complete: one draft per job, none duplicated; published document identical (FI-13b) |
| FI-14 | permanent failure | **Retries bounded at `max_attempts` = 3**, then FAILED; no infinite loop |
| FI-15 | disk full on private storage (64 KB tmpfs) | Job fails cleanly; no half-built draft; no leftover temp files |
| FI-16 | read-only filesystem | Import refused/failed cleanly; private storage reported **not ready** (fail closed) |
| FI-17 | low memory (64 MB address space) | Converter reports a **coded error** instead of crashing or hanging |
| FI-18 | **plugin database table missing** | Import and publish **blocked** by System Health; the public page still renders; publish is refused with no partial publication (18b); service resumes when the table returns (18c) |
| FI-19 | Documents CPT missing | Import refused with a clear error; front end unaffected |
| FI-20 | 4 **simultaneous publications** of one family | Exactly **one** current version results; every other is superseded or draft, never two `current` (20b) |
| FI-21 | publication process **SIGKILLed 6 times** mid-flight | At most one current, no unpublished `current` orphan; re-running converges (21b) |
| FI-22 | 3 **simultaneous uploads of the same PDF** | Exactly one job accepted (atomic duplicate lock) |
| FI-23 | WP-Cron disabled | Job stays queued — visible, not lost; Health flags it; can be run manually/by WP-CLI (23b) |
| FI-24..26 | **PHP killed mid-conversion** (a "WordPress restart") | Job left `running` with no draft; the **reaper** detects it and re-queues; after restart it completes **exactly once**; orphaned converter work directories are garbage-collected (26b) |
| FI-27..29 | plugin **deactivated during a running conversion** | No crash; WordPress functional; after reactivation the job is recoverable and the system consistent; recovery idempotent (one job, one draft) |

## Defects the injection found (all fixed in RC2 and re-tested)

| Found by | Defect | Fix |
|---|---|---|
| FI-22 | Three identical uploads sent at the same instant were **all accepted**: the duplicate check was a read-then-write, so two requests could both read "no duplicate" | An atomic primary-key lock on the file hash wraps the whole check-and-insert (`Jobs::with_import_lock`) |
| FI-26b | A PHP process killed mid-conversion left `job-*` work directories in private storage **forever** | `ConverterClient::gc_work_dirs()` runs from the reaper and removes directories older than the job window (never a directory of a running job) |
| FI-18b | The publish gate evaluated "is this a managed document?" before "is the database healthy?", so a missing table produced a misleading error instead of the safe refusal | Health gate is now the first statement of `Lifecycle::publish_version` |
| Test harness | Four test-side defects (cron racing the job, str/int job-id compare, count off by one, attempts as string) | Fixed in the test, not the product; recorded for honesty |

## What this does **not** cover

* **A genuine database write failure** (for example a full or read-only MySQL data volume). FI-18 removes a table, which proves the gate and the front-end isolation, but a failed `INSERT` mid-transaction was not injected. Publication is journalled and reconciled (`Audit`/`Lifecycle::reconcile`), and the OS-level `SIGKILL` scenarios exercise the same recovery path, but this specific fault is **UNVERIFIED**.
* Network partitions between a real WordPress host and a real converter host (only loopback was available), TLS failures, DNS failures.
* Hardware faults, clock jumps (the signature window of ±300 s is tested for expiry, not for a wall-clock step on a live system).
* Behaviour under a persistent object cache, a read replica, or a load balancer.
* The Docker container under fault (the container's own drain and limits are covered separately in the Docker run, `tests/docker/last-run.log`).

## How to re-run

```
# prerequisites: MariaDB site configured as in tests/compat/make_site.sh, converter venv with the native engine
python3 tests/failure/run.py
```
