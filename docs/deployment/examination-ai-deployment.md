# AI Tuition Platform
# Examination Files and AI Extraction: Deployment Requirements

Document ID: AIT-DOC-DEP-025
Version: 1.0
Date: 2026-12-15
Applies to: AIT-023/024/025 (private file inspection, malware scanning, tenant AI credentials, AI budgets)
Related: docs/architecture/examination-marking-schemes.md, docs/deployment/backend-initialization.md

This document lists what a Linux VPS deployment needs. Items marked **required** are enforced or fail closed: without them uploads are rejected or AI requests are refused, rather than running unsafely.

## 1. Development database update

The examination, file and AI tables are new migrations. On the development database (after review, by the developer):

```bash
cd backend
php artisan migrate                              # 17 new migrations (2026_12_15_110000 .. 111600)
php artisan db:seed --class=AiCatalogSeeder      # approved Gemini model catalog (idempotent)
```

No permission changes: `AuthorizationSeeder` does not need to be re-run (it remains idempotent if it is). No prices are seeded; use a token budget or add prices (section 6).

## 2. Environment variables

| Variable | Production value | Notes |
|---|---|---|
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | `production`, `false`, `https://…` | Checked |
| `APP_KEY`, `APP_PREVIOUS_KEYS` | secret | Encrypts tenant AI keys. To rotate: move the old key to `APP_PREVIOUS_KEYS`, set a new `APP_KEY`, then ask owners to re-save keys (or re-encrypt in a maintenance script) and remove the old key. Losing `APP_KEY` makes saved keys undecryptable (`AI_CREDENTIAL_INVALID`) |
| `QUEUE_CONNECTION` | `database` or `redis` | Not `sync` (checked) |
| `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` | `600` | Must exceed the longest job timeout (480 s) by more than 30 s (checked) |
| `ACADEMIC_FILES_DISK` | `academic` or a private S3-compatible disk | Never public |
| `ACADEMIC_FILES_SCANNER` / `ACADEMIC_FILES_SCAN_REQUIRED` | `clamav` / `true` | **Required** (checked; uploads are rejected with `SCAN_UNAVAILABLE` otherwise) |
| `ACADEMIC_FILES_CLAMD_ADDRESS` | `unix:///run/clamav/clamd.ctl` or `tcp://127.0.0.1:3310` | Local clamd only |
| `ACADEMIC_FILES_INSPECTOR_PREFIX` | sandbox command (section 4) | **Required** (checked) |
| `ACADEMIC_FILES_INSPECTOR_MEMORY_MB`, `_CPU_SECONDS`, `_TIMEOUT` | 256, 60, 90 | Child PHP limits |
| `ACADEMIC_FILES_INSPECTOR_TEMP_DIR` | private directory readable by the sandbox user | Default `storage/app/private/inspection-tmp` |
| `ACADEMIC_FILES_MAX_PENDING_PER_TENANT`, `_MAX_TENANT_STORAGE_MB` | 10, 2048 | Abuse limits |
| `AI_PROVIDER` | `gemini` | `fake` is refused in production (checked) |
| `AI_FAKE_PROVIDER_ALLOWED`, `AI_ALLOW_PLATFORM_KEY` | `false`, `false` | Checked |
| `GEMINI_API_KEY` | empty | Tenants use their own keys |
| `AI_GEMINI_ALLOWED_MODELS` | `gemini-3.5-flash-lite,…` | Allow-list; also enable rows in `ai_models` |
| `AI_RUBRIC_EXTRACTION_*` | defaults | Request limits, input caps, job timeout 480 |

Validate before going live (non-zero exit on any problem; never prints secrets):

```bash
php artisan academic:check-deployment --probe-scanner
```

## 3. Queue workers and scheduler

Run separate workers so slow AI calls never delay file inspection:

```bash
php artisan queue:work --queue=files --timeout=210 --tries=1 --memory=256 --max-jobs=200
php artisan queue:work --queue=ai,default --timeout=480 --tries=1 --memory=256 --max-jobs=100
```

Example systemd units (resource limits contain native memory that PHP's `memory_limit` does not count):

```ini
[Service]
User=www-data
ExecStart=/usr/bin/php /srv/ai-tuition/backend/artisan queue:work --queue=files --timeout=210 --tries=1
Restart=always
MemoryMax=1G
CPUQuota=100%
TasksMax=64
```

Scheduler (cron, every minute):

```bash
* * * * * cd /srv/ai-tuition/backend && php artisan schedule:run >> /dev/null 2>&1
```

It runs `academic-files:prune-orphans` hourly and `ai:reconcile-reservations` every 15 minutes.

## 4. Document inspector sandbox (required)

PDF parsing and image decoding run in a child PHP process with its own memory, CPU and wall-clock limits and a stripped environment. In production, also isolate it at the OS level so a parser vulnerability cannot read application files, use the network, inherit descriptors or exhaust native memory. Recommended with bubblewrap and a dedicated user:

```bash
# one-time setup
sudo useradd --system --no-create-home --shell /usr/sbin/nologin docinspect
sudo install -d -o www-data -g docinspect -m 0750 /srv/ai-tuition/backend/storage/app/private/inspection-tmp
# allow www-data to run the sandbox as docinspect without a password (sudoers, one command only)
```

```
ACADEMIC_FILES_INSPECTOR_PREFIX="sudo -n -u docinspect prlimit --as=805306368 --cpu=60 --nproc=16 -- bwrap --unshare-all --die-with-parent --new-session --ro-bind /usr /usr --ro-bind /lib /lib --ro-bind /lib64 /lib64 --ro-bind /etc/alternatives /etc/alternatives --ro-bind /srv/ai-tuition/backend/vendor /srv/ai-tuition/backend/vendor --ro-bind /srv/ai-tuition/backend/app/Modules/Files/Inspection /srv/ai-tuition/backend/app/Modules/Files/Inspection --ro-bind /srv/ai-tuition/backend/bin /srv/ai-tuition/backend/bin --ro-bind /srv/ai-tuition/backend/storage/app/private/inspection-tmp /srv/ai-tuition/backend/storage/app/private/inspection-tmp --proc /proc --dev /dev --"
```

This gives the child no network (`--unshare-all`), no access to `.env`, other tenants' files or the database socket, a separate user, an address-space cap and a CPU limit. Temporary copies are created group-readable by `docinspect` (adjust the directory group and umask accordingly). Test the prefix with `academic:check-deployment` and one upload in staging. `systemd-run --pipe --wait -p User=docinspect -p PrivateNetwork=yes -p MemoryMax=768M …` is an alternative.

## 5. ClamAV (required)

```bash
sudo apt-get install clamav-daemon clamav-freshclam
sudo systemctl enable --now clamav-freshclam clamav-daemon
```

In `/etc/clamav/clamd.conf`: `LocalSocket /run/clamav/clamd.ctl` (add `www-data` to the `clamav` group) or `TCPSocket 3310` with `TCPAddr 127.0.0.1`; `StreamMaxLength 15M` (above the 10 MB upload limit); **`AlertExceedsMax yes`** so oversized content is reported rather than passed; `MaxScanSize`/`MaxFileSize` of at least 15M. Then set `ACADEMIC_FILES_SCANNER=clamav` and run `php artisan academic:check-deployment --probe-scanner`. If clamd is down, uploads are retried once and then rejected (`SCAN_FAILED`); nothing becomes available unscanned.

## 6. AI prices and budgets

Prices are entered by the platform operator from the provider's current published price list (estimates, not invoices):

```bash
php artisan ai:price-version gemini-3.5-flash-lite --currency=USD --input=<per-million> --output=<per-million> [--thinking=<per-million>] --source=<price-list-url>
```

Without a price, owners can still use a token budget (`TOKENS`). Uncertain amounts (timeouts, crashed workers) remain counted for the month; review `ai_usage_logs` and `ai_budget_reservations` against the provider console.

## 7. Database privileges

The application account needs SELECT/INSERT/UPDATE/DELETE on application tables, but should not have DDL rights in production (run migrations with a separate account). Approved marking schemes, frozen versions and usage logs are protected by application guards, RESTRICT foreign keys and CHECK constraints, not triggers; restrict direct database access to administrators and audit it. Optionally revoke UPDATE/DELETE on `ai_usage_logs` from the application account.

## 8. Storage and backups

The private disk (`storage/app/private/academic` or the S3 bucket) must not be web-served and should be backed up together with the database (file rows reference objects by key). Restores must keep both in step; the pruner removes objects without rows after the grace period.

## 9. Student submissions (AIT-026/027)

- Development database: `php artisan migrate` applies five more migrations (`2026_12_16_090000` … `090400`). No seeder or permission change.
- Answer papers use the same `files` queue, inspector sandbox and ClamAV scanner. Size the `files` workers for deadline peaks and keep clamd highly available near deadlines: files rejected after the close cannot be replaced by students.
- `config/submissions.php` (env `SUBMISSIONS_*`, values clamped to safe bounds): per-submission files/size/pages, finalization grace (30 minutes, 0–120), pending limits per student (10) and per tenant (300), aggregate uploads per tenant per hour (3000), uploads per student per hour (60), answer-paper storage per tenant (10 GB, separate from the 2 GB staff quota).
- Worker timeouts must match the jobs: `files` worker `--timeout=210` (inspection job 180 s), `ai` worker `--timeout=480`, `retry_after` 600. Never run a worker with the default 60-second timeout.
- AIT-028 must add a durable handoff (recovery sweep over finalized `submitted` revisions or a transactional outbox); the after-commit event alone can be lost.
- The scheduler's `academic-files:prune-orphans` also purges drafts that can no longer be finalized.
- Server clocks must be synchronized (NTP); deadlines use server UTC time.

## 10. Production blockers (until done)

1. ClamAV installed, configured and probed.
2. Inspector sandbox prefix configured and tested.
3. Separate queue workers and the scheduler running; `retry_after` 600.
4. HTTPS and `APP_DEBUG=false`.
5. `academic:check-deployment --probe-scanner` passing.
6. Optional before enabling AI for a tenant: controlled live Gemini verification (architecture document, section 15).
