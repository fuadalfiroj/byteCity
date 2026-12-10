# Night Watch — Byte City Bank Real-Time Fraud Engine

Pure **PHP 8.2+** and **MySQL / MariaDB** implementation of **Mission 01: Night Watch**.

## Endpoints
- `GET /health` → `200 {"status":"ok"}` (verifies database connectivity)
- `POST /decide` → Accepts JSON event payloads and synchronously returns the exact decision, reason codes, matched rules, actions, balance, facts, and explanation.

## Project Structure
- `public/index.php` & `.htaccess` — Front controller supporting both root-domain hosting (`/health`, `/decide`) and XAMPP subdirectory routing (`/byteCity/health`, `/byteCity/decide`).
- `sql/schema.sql` & `bin/migrate.php` — InnoDB schema (`utf8mb4_bin` case-sensitive collation, 64-bit `BIGINT` amounts/balances/timestamps).
- `src/Validation/EventValidator.php` — Strict JSON object, envelope, schema, type, enum, timestamp (`+06:00`), and account checks (`400` errors without consuming `seq`).
- `src/Sequencer/SessionSequencer.php` — Per-session out-of-order sequencing, `gap_timeout_ms` gap handling, idempotent duplicate responses, `409 PAYLOAD_MISMATCH`, and `409 STALE_SEQ`.
- `src/Compiler/` — **Hybrid pure-PHP rule compiler**: deterministic structural + keyword compiler (`< 2 ms`, covering all `event.*`, 8 built-in facts, 49 `f.*` features, §1.7 groupings/negation/operators, NFC Unicode normalization) **plus optional Gemini API fallback** (`GeminiFallback.php`) via native PHP `curl` with strict AST validation and MySQL `compiled_rule_cache`.
- `src/Engine/` — Feature computation (`FeatureComputer`), rule evaluation (`RuleEvaluator`), 7-step bank decision pipeline (`BankPipeline`), and session lifecycle (`NightProcessor`).

## Setup
1. Copy `.env.example` to `.env` and configure MySQL credentials (`NW_DB_HOST`, `NW_DB_PORT`, `NW_DB_NAME`, `NW_DB_USER`, `NW_DB_PASS`), plus optionally `NW_GEMINI_API_KEY` for hybrid Gemini fallback (`NW_COMPILER_MODE=hybrid`). `.env` is gitignored.
2. Initialize schema:
   ```bash
   php bin/migrate.php
   ```
3. Point your HTTPS web server document root to `public/` (or keep root `.htaccess` on Apache with `mod_rewrite` enabled).

## Production / Hosting Configuration
For 48-hour evaluation bursts (multiple concurrent sessions + up to ~30 concurrent requests with `1500 ms` OOO waits):
- **PHP-FPM**: `pm = dynamic` or `static`, `pm.max_children >= 60`, `opcache.enable=1`, extensions: `pdo_mysql`, `mbstring` (optional `intl`; pure-PHP NFC fallback is built in).
- **Apache WinNT (`mpm_winnt`)**: `ThreadsPerChild >= 100`.
- **MySQL / MariaDB**: `max_connections >= 150`, `innodb_lock_wait_timeout >= 8`.

## Verification
Run the full test suite against the running HTTP server:
```bash
php tests/run_all.php http://127.0.0.1/byteCity
```
