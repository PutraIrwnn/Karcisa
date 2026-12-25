# TiketSync Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build TiketSync — a federated 3-service Enterprise Application Integration (EAI) event-ticketing web system on CodeIgniter `3.1.13` with zero-overselling quota holds, HMAC-signed webhook payments, pure-SVG signed QR tickets, atomic single-use gate check-in, live EAI X-Ray telemetry, VPS Nginx/`cloudflared` deployment config, printed X-Banner master, and 11-slide UAS PPT deck.

**Architecture:** One CodeIgniter `3.1.13` codebase and one MySQL/MariaDB database containing three strictly isolated logical services (`core_*`, `syncpay_*`, `gate_*`) plus append-only observability (`eai_*`), with zero cross-prefix SQL `JOIN`s or writes. Inter-service communication flows through `InternalHttpClient` (`INTERNAL_TRANSPORT=auto`: real TCP `curl` on Linux VPS `php8.3-fpm` and multi-port test servers `18081/18082/18083`, with automatic `LocalSignedHttpKernel` signed-envelope dispatch on single-port Windows `php-cgi.exe`/`php -S` to prevent FlyEnv/Laragon self-deadlock), canonical method+path+body `HMAC-SHA256` signatures, idempotency keys, and leased transactional outbox messaging.

**Tech Stack:** CodeIgniter `3.1.13`, PHP `7.4.33` (local FlyEnv) & PHP `8.3.6` (live Expo VPS), MySQL `5.7.44` / MariaDB `10.11.14` (InnoDB, `utf8mb4_unicode_ci`), Apache `2.4.72` (`.htaccess`) & Nginx + `php8.3-fpm` + `cloudflared`, pure-PHP/JS SVG QR generator (zero `ext-gd`), bundled offline `html5-qrcode` + Web Audio API, vanilla CSS 3-layer design tokens (`Inter` + `JetBrains Mono` with system fallbacks), plain PHP CLI unit/integration/concurrency test suite.

**Spec:** [docs/superpowers/specs/2026-12-25-tiketsync-eai-design.md](../specs/2026-12-25-tiketsync-eai-design.md) · **Glossary:** [GLOSSARY.md](../../../GLOSSARY.md) · **ADRs:** [0001](../../adr/0001-federated-eai-services-on-ci3.md) · [0002](../../adr/0002-stateless-hmac-svg-qr-and-atomic-checkin.md) · [0003](../../adr/0003-pessimistic-innodb-quota-hold-with-inline-expiry.md) · [0004](../../adr/0004-cross-runtime-php74-php83-nginx-cloudflared.md)

## Global Constraints

- **Mandatory framework (Rule #4):** CodeIgniter `3.1.13` copied from `C:\Users\satya\Downloads\CI3-Framework-main\CI3-Framework-main`; zero Laravel/CI4/Node runtime requirement in production or BOC `.zip`.
- **Deadlines:** BOC `.zip` (`Sourcecode + database/tiketsync.sql + PPT`) hard deadline **15 Januari 2027** (H-5); printed X-Banner **60×160 cm**; Expo Prodi **20 Januari 2027**.
- **Cross-runtime PHP `7.4.33` + `8.3.6`:** Single-line `#[AllowDynamicProperties]` on CI `3.1.13` core classes (including `CI_Email`), `ENVIRONMENT='production'` (`display_errors=0`) on VPS, `E_DEPRECATED`/`E_USER_DEPRECATED` suppressed from HTTP/JSON output, `csrf_exclude_uris` for signed API/webhook routes, and `csrf_regenerate = FALSE`.
- **Clock & SQL portability:** `date_default_timezone_set('Asia/Jakarta')` AND DB session `SET time_zone = '+07:00'` on connect; all tables `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`; JSON columns stored as `TEXT`/`LONGTEXT`; decrements guarded with `WHERE held_quota >= ?`.
- **Strict EAI isolation:** No `JOIN`, `FOREIGN KEY`, or direct table read/write across prefixes (`core_*`, `syncpay_*`, `gate_*`, `eai_*`). Cross-service reads use signed internal HTTP endpoints. `event_ref` across services is always `core_events.slug` (`VARCHAR(64)`).
- **Global lock ordering:** Every `core_*` writer locks `core_ticket_tiers` `FOR UPDATE` **first**, then `core_orders` `FOR UPDATE` inside the same transaction. External HTTP calls (`SyncPay`, `Gate`) run **outside** DB row locks.
- **Zero `ext-gd` & secret isolation:** Pure-SVG QR rendering only (`TS1.<ticket_public_id>.<hmac_sha256>`). `APP_QR_SECRET` lives exclusively inside `Gate`. Full signed QR tokens are never stored plaintext in any DB table or `eai_wire_logs`.
- **Split HMAC secrets & canonical signing:** Sign `timestamp . "\n" . strtoupper($method) . "\n" . $normalizedPathAndQuery . "\n" . hash('sha256', $rawBody)` with `INTERNAL_EAI_SECRET` (internal REST), `SYNCPAY_WEBHOOK_SECRET` (SyncPay → Core webhook), and `ORDER_ACCESS_SECRET` (stateless `?k=` derivation with `core_orders.access_salt`). Replay window: ±300 seconds.
- **UI & copy craft (`antislop: DURING`, session override):** Follow `Stage Pass` (light `#F8F7F4`, cobalt `#2563EB`, perforated tear-line, pure white `#FFFFFF` QR canvas) & `Mission Control` (dark `#0B0F19`, panel `#111827`, cyan `#06B6D4` REST / amber `#F59E0B` WEBHOOK / violet `#8B5CF6` OUTBOX, emerald `#10B981` VALID / crimson `#EF4444` DITOLAK); 4px grid; 16/18px `1.5`-stroke SVG line icons (zero emoji icons); ≥44×44px tap targets; ≥4.5:1 contrast; `prefers-reduced-motion`; 100% offline assets (no mandatory CDN); sentence-case Indonesian copy with 2–4 word action+object buttons.
- **Explicit exclusions:** NO `"1-Click Reset Stok Demo Expo"` or `"Fast-Expire Hold 10 Detik"` buttons; NO Docker/Redis/Kafka/RabbitMQ/cron daemons required; `_refs/` must be excluded via `.gitignore` and omitted from BOC `.zip`.
- **Local verified binaries:** PHP `C:\Users\satya\AppData\Local\Programs\FlyEnv-Data\app\php-7.4.33\php.exe`, MySQL `C:\Users\satya\AppData\Local\Programs\FlyEnv-Data\app\mysql-5.7.44\mysql-5.7.44-winx64\bin\mysql.exe`.

## Review Focus

1. **Windows single-worker `php-cgi.exe` (`127.0.0.1:9074`) loopback self-deadlock vs Linux/multi-port TCP `curl` parity:** Calling the same `host:port` over `curl` on Windows FlyEnv hangs; `InternalHttpClient` must use `LocalSignedHttpKernel` automatically when `PHP_OS_FAMILY === 'Windows'` and target `host:port` matches `$_SERVER['HTTP_HOST']`, while executing real TCP `curl` on Linux VPS and 3-port tests (`18081/18082/18083`) — pinned to **Task 2** and **Task 8**.
2. **Concurrent flash-sale overselling, double-reclaim stock inflation, & AB-BA InnoDB deadlock (`1213`):** 20 simultaneous checkouts competing for 3 seats (including expired `HELD` orders) must allocate at most 3 seats, never decrement `held_quota` twice, and never leave `held_quota < 0` or `sold_quota + held_quota > total_quota` — pinned to **Task 3** and **Task 8**.
3. **Cross-endpoint `GET`/`POST` HMAC replay, duplicate webhook retries, & `PAID_PENDING_FULFILLMENT` resume:** Replaying a valid `GET` signature against another `GET` route must return `401`; resending the same webhook must return `200 duplicate_ignored` without issuing extra tickets; retrying after a simulated `Gate /issue` `503` must resume from `PAID_PENDING_FULFILLMENT` without double-moving quota — pinned to **Task 2**, **Task 4**, and **Task 5**.
4. **Simultaneous/repeat QR check-in race, 1-byte tampered QR, voided ticket, wrong-event scan, & zero plaintext QR leakage:** Concurrent scans of one QR yield exactly 1 `VALID` and rest `DUPLICATE`; DB scans of `gate_tickets`, `gate_outbox_messages`, `gate_scan_audits`, and `eai_wire_logs` must never contain `TS1.` full tokens — pinned to **Task 5** and **Task 8**.
5. **PHP `8.3.6` `E_DEPRECATED` JSON corruption, `cloudflared` HTTPS detection, & unauthorized order endpoints:** Every JSON/webhook endpoint must parse as pure JSON with zero PHP notices; `HTTP_X_FORWARDED_PROTO=https` / `HTTP_CF_VISITOR` must produce `https://` URLs; `GET /order/{code}/status` and `POST /order/{code}/reconcile` without a valid cookie or `?k=` token must return `403` — pinned to **Task 1**, **Task 2**, and **Task 3**.

---

## File Structure Map

```text
TiketSync/
├── .gitignore                              # Ignores _refs/, tiketsync.local.php, logs, *.zip
├── .htaccess                               # Apache clean URL rewrite (BOC localhost)
├── index.php                               # CI3 entry point (Asia/Jakarta, E_DEPRECATED guard)
├── README.md                               # Dual-env setup, demo staff logins, BOC guide
├── system/                                 # CI 3.1.13 core (patched #[AllowDynamicProperties])
├── database/
│   └── tiketsync.sql                       # Portable InnoDB schema + realistic Jan 2027 seed
├── deploy/
│   ├── nginx-tiketsync.conf                # VPS Nginx vhost + internal route locks + FPM sizing
│   ├── php-fpm-tiketsync.conf              # Reference pm.max_children >= 40 pool snippet
│   ├── x-banner-60x160.html                # Print-ready 60x160 cm X-Banner master
│   └── ppt-uas-tiketsync.html              # 11-slide brand-aligned presentation deck (printable PDF/PPT)
├── assets/
│   ├── css/
│   │   ├── tokens.css                      # 3-layer design tokens (Stage Pass & Mission Control)
│   │   └── app.css                         # Utility & component styles (4px grid, no CDN)
│   ├── js/
│   │   ├── vendor/html5-qrcode.min.js      # Offline bundled browser QR scanner
│   │   ├── icons.js                        # Shared 16/18px 1.5-stroke SVG line icon helpers
│   │   ├── checkout.js                     # Quantity stepper, total, sample-fill client helper
│   │   ├── order-pass.js                   # Order status poller (1.5s) & reconcile button
│   │   ├── scanner.js                      # html5-qrcode + Web Audio beep + manual/USB fallback
│   │   └── xray.js                         # 2s telemetry poller & animated 3-service pipe SVG
│   └── fonts/                              # Optional local woff2 subset (fallback to system stack)
├── application/
│   ├── config/
│   │   ├── autoload.php                    # Autoload database, session, url helper
│   │   ├── config.php                      # Dynamic base_url (CF/Nginx), CSRF settings
│   │   ├── database.php                    # DB config + SET time_zone='+07:00'
│   │   ├── routes.php                      # Clean routes for Core, SyncPay, Gate, Admin, X-Ray
│   │   └── tiketsync.php                   # Central env/local secret, transport, SMTP, WA config
│   ├── core/
│   │   └── MY_Controller.php               # Base JSON/HTML response, CSRF, auth & staff guards
│   ├── libraries/tiketsync/
│   │   ├── HmacSigner.php                  # Canonical signing/verify, timestamp window, order ?k=
│   │   ├── EaiTelemetryModule.php          # Masking sanitizer & append-only eai_wire_logs writer/reader
│   │   ├── InternalHttpClient.php          # Dual-transport: TCP curl + LocalSignedHttpKernel
│   │   ├── LocalSignedHttpKernel.php       # Signed envelope dispatcher for single-worker Windows CGI
│   │   ├── PureSvgQr.php                   # Pure-PHP ISO/IEC 18004 QR matrix -> SVG (zero ext-gd)
│   │   ├── PaymentGatewaySeam.php          # Interface for payment charge & status fetch
│   │   ├── SyncPayLocalAdapter.php         # HTTP adapter targeting /syncpay/api/v1/*
│   │   ├── TicketFulfillmentSeam.php       # Interface for idempotent ticket issuance
│   │   ├── GateHttpFulfillmentAdapter.php  # HTTP adapter targeting /gate/api/v1/issue
│   │   ├── NotificationChannelSeam.php     # Interface for notification delivery
│   │   ├── InAppMailboxAdapter.php         # Always-on DB metadata delivery (dynamic SVG on view)
│   │   ├── SmtpEmailAdapter.php            # Optional VPS SMTP HTML email adapter (3s timeout)
│   │   ├── WhatsAppWebhookAdapter.php      # Optional generic JSON POST webhook adapter (3s timeout)
│   │   ├── InventoryHoldModule.php         # Global-lock TX1 hold/reclaim + TX2 charge/compensate
│   │   ├── SyncPayEngine.php               # Idempotent charge create, atomic transition, webhook fire
│   │   ├── TicketSignerModule.php          # 128-bit ID, TS1 HMAC sign/verify, pure SVG render
│   │   ├── OutboxDispatcherModule.php      # Atomic row-leased outbox dispatcher & backoff
│   │   ├── GateCheckInModule.php           # HMAC -> event_ref -> atomic affected_rows===1 -> audit
│   │   └── WebhookReceiverModule.php       # Replay/HMAC/idempotency/PAID_PENDING_FULFILLMENT resume
│   ├── models/
│   │   ├── Core_model.php                  # STRICT: core_* tables only
│   │   ├── Syncpay_model.php               # STRICT: syncpay_* tables only
│   │   ├── Gate_model.php                  # STRICT: gate_* tables only
│   │   └── Eai_model.php                   # STRICT: eai_* tables only
│   ├── controllers/
│   │   ├── Catalog.php                     # GET /, GET /event/{slug}, POST /checkout
│   │   ├── Orders.php                      # GET /order/{code}, /status, /reconcile
│   │   ├── Core_internal.php               # /api/webhooks/syncpay, /api/internal/events, /summary
│   │   ├── Syncpay.php                     # /syncpay/api/v1/*, /syncpay/pay/*, /syncpay/console
│   │   ├── Gate.php                        # /gate/api/v1/*, /gate/scanner, /gate/outbox/dispatch
│   │   ├── Auth.php                        # /auth/login, /auth/logout
│   │   ├── Admin.php                       # /admin, /admin/events, /admin/mailbox, ticket void
│   │   ├── Xray.php                        # GET /xray, GET /api/xray/stream
│   │   └── Cli.php                         # php index.php cli outbox_dispatch | reclaim_holds
│   └── views/
│       ├── layouts/                        # stage_pass.php (light), mission_control.php (dark)
│       ├── buyer/                          # catalog.php, event_checkout.php, order_pass.php
│       ├── syncpay/                        # pay.php, console.php
│       ├── gate/                           # scanner.php
│       ├── admin/                          # login.php, dashboard.php, events.php, mailbox.php
│       └── xray/                           # monitor.php
└── tests/
    ├── bootstrap.php                       # Test DB setup (tiketsync_test), assert helpers
    ├── run_all.php                         # Runs unit + integration suites cleanly via PHP CLI
    ├── unit/                               # test_env_compat.php, test_hmac_qr.php, test_fsm_guards.php
    ├── integration/                        # test_core_syncpay_gate_e2e.php, test_webhooks_outbox.php
    └── concurrency/                        # stress_3port_demo.php (multi-curl war, webhook dup, double-scan)
```

---

### Task 1: CI `3.1.13` Foundation, PHP 7.4/8.3 Compatibility Patch, Portable SQL Schema/Seed, & CLI Test Runner

**Files:**
- Create: `.gitignore`, `.htaccess`, `index.php`, `database/tiketsync.sql`, `application/config/tiketsync.php`, `application/config/config.php`, `application/config/database.php`, `application/config/autoload.php`, `application/config/routes.php`, `application/core/MY_Controller.php`, `tests/bootstrap.php`, `tests/run_all.php`
- Copy & Patch: `system/` from `C:\Users\satya\Downloads\CI3-Framework-main\CI3-Framework-main\system\`
- Test: `tests/unit/test_env_compat.php`

**Interfaces:**
- Consumes: `C:\Users\satya\Downloads\CI3-Framework-main\CI3-Framework-main\system\` and local MySQL `5.7.44`
- Produces:
  - `tiketsync_config(string $key, $default = null)` (env -> `tiketsync.local.php` -> default)
  - `detect_base_url(array $server): string` (trusts `HTTP_X_FORWARDED_PROTO` & `HTTP_CF_VISITOR`)
  - `is_https_request(array $server): bool`
  - `MY_Controller::jsonResponse(int $status, array $payload): void`, `MY_Controller::requireStaff(array $allowedRoles): array`, `MY_Controller::readRawBody(): string`
  - Seeded tables in `database/tiketsync.sql`: `core_staff_users`, `core_events`, `core_ticket_tiers`, `core_orders`, `core_processed_webhooks`, `syncpay_charges`, `syncpay_webhook_deliveries`, `gate_tickets`, `gate_outbox_messages`, `gate_scan_audits`, `eai_wire_logs`

- [ ] **Step 1: Write `.gitignore`, copy CI `3.1.13` `system/` + `application/errors` base files, and apply single-line `#[AllowDynamicProperties]` patch**

  Add `#[AllowDynamicProperties]` on its own line immediately above class declarations in `system/core/{Controller,Model,URI,Router,Loader,Config,Input,Output,Security,Lang,Benchmark,Hooks,Utf8,Exceptions,Log}.php`, `system/database/{DB_driver,DB_query_builder,DB_result}.php`, and `system/libraries/{Session/Session,Form_validation,Email}.php`. Add `application/views/errors/` and `index.php` (sets `date_default_timezone_set('Asia/Jakarta')` and excludes `E_DEPRECATED | E_USER_DEPRECATED` from output while honoring `CI_ENV=production` with `display_errors=0`). Exclude `_refs/`, `application/config/tiketsync.local.php`, `application/logs/*.php`, and `*.zip` in `.gitignore`.

- [ ] **Step 2: Write the failing unit test in `tests/unit/test_env_compat.php`**

  ```php
  // Assertions:
  // 1. detect_base_url() returns 'https://tiket.example.com/' when HTTP_X_FORWARDED_PROTO='https' & HTTP_HOST='tiket.example.com'
  // 2. detect_base_url() returns 'https://tiket.example.com/' when HTTP_CF_VISITOR='{"scheme":"https"}'
  // 3. detect_base_url() returns 'http://localhost/TiketSync/' for Apache subfolder SCRIPT_NAME='/TiketSync/index.php'
  // 4. is_https_request() returns true for CF_VISITOR https and false for plain HTTP
  // 5. All 21 patched CI3 core classes pass `php -l` syntax check with zero errors on PHP 7.4 (and PHP 8.3 on VPS)
  // 6. tiketsync.sql imports cleanly into `tiketsync_test` with zero FK across prefixes, utf8mb4_unicode_ci, and expected UNIQUE indexes
  ```

- [ ] **Step 3: Run test to verify it fails**

  Run: `php tests/unit/test_env_compat.php`
  Expected: FAIL (`tiketsync.php` / `database/tiketsync.sql` not found)

- [ ] **Step 4: Implement configs, `.htaccess`, `MY_Controller.php`, `database/tiketsync.sql`, `tests/bootstrap.php`, and `tests/run_all.php`**

  - `database/tiketsync.sql`: exact schema from Spec §5 (including `core_orders.access_salt`, `core_orders.issued_ticket_count`, `syncpay_charges.charge_id` 32-char & `UNIQUE(external_order_code)`, `gate_tickets` `UNIQUE(order_code, ticket_index)` & `event_ref`, `gate_outbox_messages` `UNIQUE(order_code, channel)` + `locked_until` + `claim_token`, `eai_wire_logs`), `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`, JSON columns as `LONGTEXT`. Seed 2 events (`soundwave-campus-fest-2027`, `tech-integration-summit-2027`) with 2–3 tiers each, plus `core_staff_users` (`admin` / `gate` using `password_hash(..., PASSWORD_BCRYPT)`).
  - `application/config/database.php`: execute `SET time_zone = '+07:00'` immediately on connection (`$db['default']['stricton'] = TRUE`).
  - `application/config/config.php`: `detect_base_url()`, `index_page = ''`, `csrf_protection = TRUE`, `csrf_regenerate = FALSE`, `csrf_exclude_uris` for `api/webhooks/syncpay`, `api/internal/.*`, `syncpay/api/v1/.*`, `gate/api/v1/.*`, `cookie_secure = is_https_request($_SERVER)`, `cookie_httponly = TRUE`, `cookie_samesite = 'Lax'`.
  - `application/config/tiketsync.php`: `APP_QR_SECRET`, `INTERNAL_EAI_SECRET`, `SYNCPAY_WEBHOOK_SECRET`, `ORDER_ACCESS_SECRET`, `INTERNAL_BASE_URL`, `INTERNAL_TRANSPORT` (`auto`), `HOLD_TTL_MINUTES` (`10`), `SMTP_*`, `WA_WEBHOOK_URL`, `WA_WEBHOOK_BEARER_TOKEN`.

- [ ] **Step 5: Run test & DB import verification**

  Run: `php tests/unit/test_env_compat.php`
  Expected: PASS (all 6 assertions green; `php -l` zero syntax errors across patched `system/` files)

- [ ] **Step 6: Commit**

  ```bash
  git init
  git add .gitignore .htaccess index.php system/ application/config/ application/core/ application/views/errors/ database/tiketsync.sql tests/bootstrap.php tests/run_all.php tests/unit/test_env_compat.php
  git commit -m "chore: bootstrap CI 3.1.13 PHP 7.4/8.3 compat, schema, and test runner"
  ```

---

### Task 2: EAI Core Primitives — `HmacSigner`, `EaiTelemetryModule`, & Dual-Transport `InternalHttpClient`

**Files:**
- Create: `application/models/Eai_model.php`
- Create: `application/libraries/tiketsync/HmacSigner.php`
- Create: `application/libraries/tiketsync/EaiTelemetryModule.php`
- Create: `application/libraries/tiketsync/InternalHttpClient.php`
- Create: `application/libraries/tiketsync/LocalSignedHttpKernel.php`
- Test: `tests/unit/test_hmac_transport.php`

**Interfaces:**
- Consumes: `tiketsync_config()`, `Eai_model`, `eai_wire_logs`
- Produces:
  - `HmacSigner::canonicalString(int $ts, string $method, string $pathAndQuery, string $rawBody): string`
  - `HmacSigner::signRequest(string $method, string $pathAndQuery, string $rawBody, string $secret, ?int $ts = null): array` (`['timestamp' => int, 'signature' => string]`)
  - `HmacSigner::verifyRequest(string $method, string $pathAndQuery, string $rawBody, array $headers, string $secret, int $maxSkewSec = 300): array` (`['ok' => bool, 'reason' => string]`)
  - `HmacSigner::deriveOrderAccessToken(string $orderCode, string $accessSalt, string $secret): string`
  - `HmacSigner::verifyOrderAccessToken(string $orderCode, string $accessSalt, string $provided, string $secret): bool`
  - `EaiTelemetryModule::sanitizePayload(array $data): array` (redacts `qr_token`, `access_token`, `signature`, `secret`, `password`, `authorization`, `k`)
  - `EaiTelemetryModule::recordHop(array $hopData): int`
  - `EaiTelemetryModule::getRecentStream(int $afterId = 0, int $limit = 40): array`
  - `EaiTelemetryModule::getOrderTrace(string $correlationId): array`
  - `InternalHttpClient::request(string $sourceService, string $targetService, string $method, string $pathAndQuery, array $body = [], array $opts = []): array` (`['status' => int, 'body' => string, 'json' => ?array, 'latency_ms' => int, 'error' => ?string, 'transport' => string]`)
  - `LocalSignedHttpKernel::registerRoute(string $method, string $pattern, callable $handler): void`
  - `LocalSignedHttpKernel::dispatch(string $method, string $pathAndQuery, array $headers, string $rawBody): array`

- [ ] **Step 1: Write the failing unit tests in `tests/unit/test_hmac_transport.php`**

  ```php
  // Assertions:
  // 1. Valid POST signature verifies true with hash_equals()
  // 2. GET signature captured for '/api/internal/events' FAILS verification on '/gate/api/v1/orders/ORD-1/tickets' (cross-endpoint replay blocked)
  // 3. Timestamp older than 300s (e.g., time() - 301) fails with reason 'timestamp_expired'
  // 4. 1-byte modified raw body fails with reason 'invalid_signature'
  // 5. deriveOrderAccessToken() is deterministic for (orderCode, accessSalt, secret) and changes when accessSalt changes
  // 6. EaiTelemetryModule::sanitizePayload() masks 'qr_token' containing 'TS1.abc.def', 'access_token', 'buyer_email' (partial), and 'buyer_phone'
  // 7. InternalHttpClient chooses 'local_kernel' on Windows same-host and 'curl' when target host:port differs from HTTP_HOST
  // 8. LocalSignedHttpKernel rejects tampered headers with 401 and logs HMAC:INVALID to eai_wire_logs
  ```

- [ ] **Step 2: Run test to verify it fails**

  Run: `php tests/unit/test_hmac_transport.php`
  Expected: FAIL (`Class HmacSigner not found`)

- [ ] **Step 3: Implement `HmacSigner.php`, `Eai_model.php`, `EaiTelemetryModule.php`, `LocalSignedHttpKernel.php`, and `InternalHttpClient.php`**

  - `InternalHttpClient`: connect timeout `1s`, total timeout `3s`, attaches `X-Correlation-ID`, `X-Service-Timestamp`, `X-Service-Signature` (`INTERNAL_EAI_SECRET` or explicit `$opts['secret']`), optional `X-Idempotency-Key`, forwards `Host` + `X-Forwarded-Proto: https` when calling VPS loopback `http://127.0.0.1:<port>`, and records every hop (status, hmac_status, idempotency_status, latency_ms, sanitized summary) via `EaiTelemetryModule::recordHop()`.
  - Keep `Eai_model` strictly scoped to `eai_wire_logs`.

- [ ] **Step 4: Run test to verify it passes**

  Run: `php tests/unit/test_hmac_transport.php`
  Expected: PASS (all 8 assertions green)

- [ ] **Step 5: Commit**

  ```bash
  git add application/models/Eai_model.php application/libraries/tiketsync/HmacSigner.php application/libraries/tiketsync/EaiTelemetryModule.php application/libraries/tiketsync/InternalHttpClient.php application/libraries/tiketsync/LocalSignedHttpKernel.php tests/unit/test_hmac_transport.php
  git commit -m "feat: add canonical HMAC signer, EAI telemetry log, and dual-transport HTTP client"
  ```

---

### Task 3: Service 1 (`Core & Inventory`) — Catalog, Pessimistic `InventoryHoldModule`, `SyncPayLocalAdapter`, & Order Access Guard

**Files:**
- Create: `application/models/Core_model.php`
- Create: `application/libraries/tiketsync/PaymentGatewaySeam.php`
- Create: `application/libraries/tiketsync/SyncPayLocalAdapter.php`
- Create: `application/libraries/tiketsync/InventoryHoldModule.php`
- Create: `application/controllers/Catalog.php`
- Create: `application/controllers/Orders.php`
- Test: `tests/integration/test_inventory_hold.php`

**Interfaces:**
- Consumes: `Core_model` (`core_*` only), `HmacSigner`, `InternalHttpClient`, `EaiTelemetryModule`, `TicketFulfillmentSeam` (for reconcile hook in Task 5)
- Produces:
  - `PaymentGatewaySeam::createCharge(array $orderPayload, string $corrId): array`
  - `PaymentGatewaySeam::fetchChargeStatus(string $chargeId, string $corrId): array`
  - `InventoryHoldModule::createHoldOrder(int $eventId, int $tierId, int $qty, array $buyer, string $corrId): array` (`['ok' => bool, 'http_status' => int, 'order' => ?array, 'charge' => ?array, 'access_token' => ?string, 'error' => ?string]`)
  - `InventoryHoldModule::reclaimExpiredForTierLocked(int $tierId, string $nowSql): int`
  - `InventoryHoldModule::authorizeOrderAccess(array $order, ?string $cookieToken, ?string $queryToken): bool`
  - Routes: `GET /`, `GET /event/{slug}`, `POST /checkout`, `GET /order/{order_code}`, `GET /order/{order_code}/status`, `POST /order/{order_code}/reconcile`

- [ ] **Step 1: Write the failing integration tests in `tests/integration/test_inventory_hold.php`**

  ```php
  // Use a FakePaymentGatewayAdapter implementing PaymentGatewaySeam:
  // 1. Holding qty=2 on tier with total=5 leaves available=3, held=2, status='HELD', payment_charge_id saved, access_salt non-empty
  // 2. Holding qty=5 or qty=0 returns 422 (enforces 1..4 limit)
  // 3. Reclaiming an expired HELD order (hold_expires_at in past) flips it to EXPIRED and decrements held_quota cleanly; running reclaim TWICE does NOT decrement held_quota twice
  // 4. Attempting to hold qty=3 when remaining=2 returns 409 and never makes held_quota negative
  // 5. When PaymentGatewaySeam::createCharge() throws/returns 500, compensating TX2 marks order CANCELLED and restores held_quota back to original value
  // 6. Calling GET /order/{code}/status or POST /order/{code}/reconcile without valid cookie or ?k= returns 403
  // 7. Valid cookie or HMAC ?k= authorizes access; tampered ?k= returns 403
  ```

- [ ] **Step 2: Run test to verify it fails**

  Run: `php tests/integration/test_inventory_hold.php`
  Expected: FAIL (`Class InventoryHoldModule not found`)

- [ ] **Step 3: Implement `Core_model.php`, `PaymentGatewaySeam.php`, `SyncPayLocalAdapter.php`, `InventoryHoldModule.php`, `Catalog.php`, and `Orders.php`**

  - **Global lock order inside `createHoldOrder()`:** TX1 begins → `SELECT * FROM core_ticket_tiers WHERE id = ? AND event_id = ? FOR UPDATE` → `reclaimExpiredForTierLocked()` (`SELECT id, qty FROM core_orders WHERE tier_id = ? AND status = 'HELD' AND hold_expires_at <= ? FOR UPDATE`, bulk-update those IDs to `EXPIRED`, decrement `held_quota` with `WHERE id = ? AND held_quota >= ?`) → verify `(total_quota - held_quota - sold_quota) >= $qty` → increment `held_quota` → insert `core_orders` (`status='HELD'`, `payment_charge_id=NULL`, `access_salt=bin2hex(random_bytes(16))`) → `COMMIT`.
  - Call `$gateway->createCharge(...)` **outside** TX1 (with `external_order_code = $orderCode` for idempotency and `return_url = base_url("order/{$orderCode}")` with NO `?k=`).
  - TX2 saves `payment_charge_id` on success, OR sets `CANCELLED` + restores `held_quota` (`WHERE id = ? AND held_quota >= ?`) on failure.
  - `POST /checkout` sets `HttpOnly; SameSite=Lax` cookie `ts_order_{order_code}` (24h TTL, `Secure` on HTTPS).

- [ ] **Step 4: Run test to verify it passes**

  Run: `php tests/integration/test_inventory_hold.php`
  Expected: PASS (all 7 assertions green)

- [ ] **Step 5: Commit**

  ```bash
  git add application/models/Core_model.php application/libraries/tiketsync/PaymentGatewaySeam.php application/libraries/tiketsync/SyncPayLocalAdapter.php application/libraries/tiketsync/InventoryHoldModule.php application/controllers/Catalog.php application/controllers/Orders.php tests/integration/test_inventory_hold.php
  git commit -m "feat: implement Core inventory hold, global lock order, and order access guard"
  ```

---

### Task 4: Service 2 (`SyncPay Gateway`) — Idempotent Charge Engine, 1-Tap QRIS Payment Flow, & Sandbox Console

**Files:**
- Create: `application/models/Syncpay_model.php`
- Create: `application/libraries/tiketsync/SyncPayEngine.php`
- Create: `application/controllers/Syncpay.php`
- Test: `tests/integration/test_syncpay_gateway.php`

**Interfaces:**
- Consumes: `Syncpay_model` (`syncpay_*` only), `HmacSigner` (`SYNCPAY_WEBHOOK_SECRET`), `InternalHttpClient`, `EaiTelemetryModule`, `MY_Controller`
- Produces:
  - `SyncPayEngine::createOrGetCharge(array $payload, string $corrId): array` (idempotent on `external_order_code`, generates 32-hex 128-bit `charge_id`)
  - `SyncPayEngine::getCharge(string $chargeId): ?array`
  - `SyncPayEngine::confirmCharge(string $chargeId, string $outcome, string $corrId): array` (`PAID` | `FAILED` | `EXPIRED`, atomic `WHERE charge_id = ? AND status = 'PENDING'`, fires **1x inline webhook** to `callback_url` using `SYNCPAY_WEBHOOK_SECRET` and `X-Idempotency-Key`)
  - `SyncPayEngine::dispatchWebhook(array $charge, string $eventType, bool $tamperSignature = false, int $attempt = 1): array`
  - Routes: `POST /syncpay/api/v1/charges`, `GET /syncpay/api/v1/charges/{charge_id}`, `GET /syncpay/pay/{charge_id}`, `POST /syncpay/pay/{charge_id}/confirm`, `GET /syncpay/console`, `POST /syncpay/console/resend/{charge_id}`, `POST /syncpay/console/tamper/{charge_id}`

- [ ] **Step 1: Write the failing integration tests in `tests/integration/test_syncpay_gateway.php`**

  ```php
  // Assertions:
  // 1. Calling createOrGetCharge() twice with identical external_order_code returns the SAME 32-hex charge_id without duplicating rows
  // 2. charge_id length is 32 lowercase hex chars (128-bit entropy)
  // 3. Confirming PAID flips PENDING->PAID atomically and inserts 1 syncpay_webhook_deliveries row with stable X-Idempotency-Key 'pay_paid_<charge_id>'
  // 4. Attempting a second confirmCharge('FAILED') on an already PAID charge returns 409 and sends ZERO conflicting webhooks
  // 5. dispatchWebhook(..., tamperSignature: true) modifies 1 byte of signature, records is_tampered_test=1, and logs target response (401 in E2E)
  // 6. Unsigned POST to /syncpay/api/v1/charges returns 401
  ```

- [ ] **Step 2: Run test to verify it fails**

  Run: `php tests/integration/test_syncpay_gateway.php`
  Expected: FAIL (`Class SyncPayEngine not found`)

- [ ] **Step 3: Implement `Syncpay_model.php`, `SyncPayEngine.php`, and `Syncpay.php`**

  - Wire `LocalSignedHttpKernel` registration routes for `/syncpay/api/v1/charges` and `/syncpay/api/v1/charges/{charge_id}` so Windows single-worker loopback stays seamless.
  - Sandbox console endpoints (`GET /syncpay/console`, `resend`, `tamper`) require `ADMIN` session role.
  - QRIS payload uses realistic illustrative EMVCo-style string (inspired by `_refs/idnpay-sandbox`); no external network calls.

- [ ] **Step 4: Run test to verify it passes**

  Run: `php tests/integration/test_syncpay_gateway.php`
  Expected: PASS (all 6 assertions green)

- [ ] **Step 5: Commit**

  ```bash
  git add application/models/Syncpay_model.php application/libraries/tiketsync/SyncPayEngine.php application/controllers/Syncpay.php tests/integration/test_syncpay_gateway.php
  git commit -m "feat: implement SyncPay sandbox charge engine and HMAC webhook dispatcher"
  ```

---

### Task 5: Service 3 (`Gate, Ticket & Notification Hub`), Pure-SVG QR, Leased Outbox, Atomic Check-In, & `WebhookReceiverModule`

**Files:**
- Create: `application/models/Gate_model.php`
- Create: `application/libraries/tiketsync/PureSvgQr.php`
- Create: `application/libraries/tiketsync/TicketSignerModule.php`
- Create: `application/libraries/tiketsync/NotificationChannelSeam.php`
- Create: `application/libraries/tiketsync/InAppMailboxAdapter.php`
- Create: `application/libraries/tiketsync/SmtpEmailAdapter.php`
- Create: `application/libraries/tiketsync/WhatsAppWebhookAdapter.php`
- Create: `application/libraries/tiketsync/OutboxDispatcherModule.php`
- Create: `application/libraries/tiketsync/GateCheckInModule.php`
- Create: `application/libraries/tiketsync/TicketFulfillmentSeam.php`
- Create: `application/libraries/tiketsync/GateHttpFulfillmentAdapter.php`
- Create: `application/libraries/tiketsync/WebhookReceiverModule.php`
- Create: `application/controllers/Gate.php`
- Create: `application/controllers/Core_internal.php`
- Create: `application/controllers/Cli.php`
- Test: `tests/unit/test_qr_signer.php`, `tests/integration/test_e2e_webhook_gate.php`

**Interfaces:**
- Consumes: `Gate_model` (`gate_*` only), `Core_model` (inside `WebhookReceiverModule` / `Core_internal` only), `HmacSigner`, `InternalHttpClient`, `EaiTelemetryModule`
- Produces:
  - `PureSvgQr::render(string $text, int $size = 220, int $quietZone = 4): string` (valid inline `<svg>` with white `#FFFFFF` quiet zone, zero `ext-gd`)
  - `TicketSignerModule::signTicket(string $ticketPublicId): string` (`TS1.<32-hex>.<hmac_sha256>`)
  - `TicketSignerModule::verifyToken(string $rawToken): array` (`['ok' => bool, 'ticket_public_id' => ?string, 'reason' => string]`)
  - `TicketSignerModule::issueTicketsForOrder(array $orderPayload, string $corrId): array` (idempotent on `UNIQUE(order_code, ticket_index)` + `UNIQUE(order_code, channel)`, writes metadata-only `gate_outbox_messages`, marks `IN_APP_MAILBOX` = `SENT` synchronously)
  - `OutboxDispatcherModule::dispatchPending(int $limit = 1): array` (atomic row lease via `locked_until` + `claim_token`, exponential backoff `10s -> 30s -> 120s -> FAILED`, max 3 attempts)
  - `GateCheckInModule::checkIn(string $rawToken, string $selectedEventRef, int $staffId, string $corrId): array` (verdicts: `VALID`, `DUPLICATE`, `INVALID_SIGNATURE`, `WRONG_EVENT`, `NOT_FOUND`, `VOIDED`)
  - `GateCheckInModule::voidTicket(string $ticketPublicId, int $staffId, string $corrId): array`
  - `WebhookReceiverModule::handleSyncPayWebhook(string $rawBody, array $headers): array` (handles `PAYMENT_PAID` including `PAID_PENDING_FULFILLMENT` resume and `EXPIRED`/`CANCELLED` late conflict; `PAYMENT_FAILED`/`PAYMENT_EXPIRED` releases `held_quota`)
  - Internal routes: `POST /api/webhooks/syncpay`, `GET /api/internal/events`, `GET /api/internal/summary`, `POST /gate/api/v1/issue`, `GET /gate/api/v1/orders/{order_code}/tickets`, `GET /gate/api/v1/summary`, `POST /gate/api/v1/tickets/{ticket_public_id}/void`, `POST /gate/api/v1/checkin`, `POST /gate/outbox/dispatch`, CLI `outbox_dispatch` & `reclaim_holds`

- [ ] **Step 1: Write the failing unit + E2E integration tests**

  In `tests/unit/test_qr_signer.php`:
  - `PureSvgQr::render('TS1.test.sig')` returns valid XML `<svg` with `<rect` modules and white background without calling `imagecreate*` (`ext-gd`).
  - `TicketSignerModule::verifyToken()` accepts authentic `TS1` token and rejects 1-char tampered token (`INVALID_SIGNATURE`) and malformed string.

  In `tests/integration/test_e2e_webhook_gate.php`:
  - Full automated happy path: `createHoldOrder(qty=2)` → `confirmCharge('PAID')` → `WebhookReceiverModule` → `Gate /issue` → `2` tickets issued, `IN_APP_MAILBOX` `SENT`, `core_orders.status='PAID'`, `issued_ticket_count=2`, `eai_wire_logs` links all hops under one `correlation_id`.
  - Duplicate webhook resend returns `200 duplicate_ignored` and keeps ticket count at `2`.
  - Forged webhook signature returns `401` and does NOT mutate `core_orders`.
  - **Resume path test:** Inject failing `TicketFulfillmentSeam` (`503`) on first webhook → assert `core_orders.status='PAID_PENDING_FULFILLMENT'`, `sold_quota` incremented once, `core_processed_webhooks` empty; switch back to real `Gate` adapter and resend webhook → assert `status='PAID'`, `sold_quota` NOT double-incremented, exactly `2` tickets issued.
  - Late `PAYMENT_PAID` on `EXPIRED`/`CANCELLED` order when stock = 0 sets `PAID_LATE_CONFLICT` without negative stock; when stock sufficient re-allocates and issues tickets.
  - `PAYMENT_FAILED` flips `HELD -> CANCELLED` and restores `held_quota`.
  - Check-in Ticket #1 succeeds (`VALID`), leaves Ticket #2 `ISSUED`; repeat scan of Ticket #1 returns `DUPLICATE` with first `checked_in_at`; wrong `event_ref` returns `WRONG_EVENT`; voided ticket returns `VOIDED`.
  - **Zero plaintext QR token assertion:** Query all columns of `gate_tickets`, `gate_outbox_messages`, `gate_scan_audits`, and `eai_wire_logs` → zero occurrences of the full `TS1.<id>.<hmac>` token!
  - Outbox leasing test: claiming a row sets `locked_until` + `claim_token`; second concurrent `dispatchPending(1)` skips the leased row (zero duplicate send).

- [ ] **Step 2: Run tests to verify they fail**

  Run: `php tests/unit/test_qr_signer.php` ; `php tests/integration/test_e2e_webhook_gate.php`
  Expected: FAIL (`Class PureSvgQr not found`, `Class GateCheckInModule not found`)

- [ ] **Step 3: Implement `PureSvgQr.php`, `Gate_model.php`, Gate/Outbox/Notification modules, `WebhookReceiverModule.php`, `Gate.php`, `Core_internal.php`, and `Cli.php`**

  - For `PureSvgQr.php`, use a clean, self-contained pure-PHP ISO/IEC 18004 QR generator (Error Correction Level M, byte mode, versions 1–10 — easily fits `TS1.<32>.<64>` = 101 bytes!) emitting crisp `<svg>` `<path>`/`<rect>` elements with `#FFFFFF` quiet zone.
  - Ensure `Core_internal::webhook_syncpay()` enforces `SYNCPAY_WEBHOOK_SECRET`, while `/api/internal/*` and `/gate/api/v1/{issue,orders,summary,void}` enforce `INTERNAL_EAI_SECRET`.
  - In `GateCheckInModule::checkIn()`, execute the exact column-aligned query from ADR 0002:
    `UPDATE gate_tickets SET status='CHECKED_IN', checked_in_at=NOW(), checked_in_by_staff_id=? WHERE ticket_public_id=? AND event_ref=? AND status='ISSUED'`.
  - `SmtpEmailAdapter` sends HTML e-ticket (recomputing SVG QR dynamically on send) with 3s connect timeout when `SMTP_HOST` is configured; `WhatsAppWebhookAdapter` sends generic JSON POST (`{to, message, order_code, ticket_url, correlation_id}`) with 3s timeout when `WA_WEBHOOK_URL` is configured.
  - Register `Gate` and `Core` internal routes with `LocalSignedHttpKernel`.

- [ ] **Step 4: Run tests to verify they pass**

  Run: `php tests/unit/test_qr_signer.php` ; `php tests/integration/test_e2e_webhook_gate.php`
  Expected: PASS (all assertions green)

- [ ] **Step 5: Commit**

  ```bash
  git add application/models/Gate_model.php application/libraries/tiketsync/PureSvgQr.php application/libraries/tiketsync/TicketSignerModule.php application/libraries/tiketsync/NotificationChannelSeam.php application/libraries/tiketsync/InAppMailboxAdapter.php application/libraries/tiketsync/SmtpEmailAdapter.php application/libraries/tiketsync/WhatsAppWebhookAdapter.php application/libraries/tiketsync/OutboxDispatcherModule.php application/libraries/tiketsync/GateCheckInModule.php application/libraries/tiketsync/TicketFulfillmentSeam.php application/libraries/tiketsync/GateHttpFulfillmentAdapter.php application/libraries/tiketsync/WebhookReceiverModule.php application/controllers/Gate.php application/controllers/Core_internal.php application/controllers/Cli.php tests/unit/test_qr_signer.php tests/integration/test_e2e_webhook_gate.php
  git commit -m "feat: implement Gate QR hub, pure-SVG QR, leased outbox, and webhook receiver"
  ```

---

### Task 6: Design System Tokens & *Stage Pass* Buyer / SyncPay UI (`antislop: DURING`, Zero-CDN Offline)

**Files:**
- Create: `assets/css/tokens.css`, `assets/css/app.css`, `assets/js/icons.js`, `assets/js/checkout.js`, `assets/js/order-pass.js`
- Create: `application/views/layouts/stage_pass.php`
- Create: `application/views/buyer/catalog.php`, `application/views/buyer/event_checkout.php`, `application/views/buyer/order_pass.php`
- Create: `application/views/syncpay/pay.php`
- Test: `tests/integration/test_ui_stage_pass.php`

**Interfaces:**
- Consumes: `Catalog`, `Orders`, `Syncpay::pay`, `PureSvgQr`, Spec §7.1–7.2 3-layer tokens & `unslop` 5-line direction
- Produces: Complete mobile-first *Stage Pass* buyer flow (`/` → `/event/{slug}` → `/syncpay/pay/{charge_id}` → `/order/{order_code}`) operable in 30–60 seconds on a phone

- [ ] **Step 1: Write the failing HTML/UX smoke test in `tests/integration/test_ui_stage_pass.php`**

  ```php
  // Assertions via rendered view / HTTP response checks:
  // 1. GET / renders both seeded events, prices, remaining quota, and links to /event/{slug} with zero external CDN `<script>`/`<link>` tags
  // 2. GET /event/soundwave-campus-fest-2027 renders qty stepper (max 4), visible labels, "Maks. 4 tiket per pesanan" beside control, client "Isi data contoh" button, and CSRF hidden field
  // 3. No decorative emoji icons in rendered buyer/syncpay HTML; all icons use inline <svg> (stroke-width 1.5)
  // 4. GET /syncpay/pay/{charge_id} renders SVG QRIS illustration, hold countdown, channel tabs (QRIS/VA BCA/E-Wallet), and "Konfirmasi bayar" primary button
  // 5. GET /order/{order_code} renders 1 perforated card per ticket with inline <svg> QR inside #FFFFFF quiet-zone wrapper and live status badge
  // 6. Zero PHP Warning / Deprecated / Notice strings anywhere in HTML output
  ```

- [ ] **Step 2: Run test to verify it fails**

  Run: `php tests/integration/test_ui_stage_pass.php`
  Expected: FAIL (views/CSS missing)

- [ ] **Step 3: Build `tokens.css`, `app.css`, `icons.js`, `checkout.js`, `order-pass.js`, and *Stage Pass* views**

  - Implement exact 3-layer tokens (`--color-bg: #F8F7F4`, `--color-surface: #FFFFFF`, `--color-border: #E4E2DC`, `--color-text: #111318`, `--color-text-muted: #525866`, `--color-primary: #2563EB`, `--color-webhook: #D97706`, `--color-valid: #16A34A`, `--color-invalid: #DC2626`, `--qr-canvas-bg: #FFFFFF`).
  - `checkout.js`: pure client-side stepper (1..4), live total, and *"Isi data contoh"* helper (only populates form fields, never touches DB).
  - `order-pass.js`: polls `GET /order/{order_code}/status` every `1500ms` while `HELD` or `PAID_PENDING_FULFILLMENT` and reloads automatically once `PAID` so tickets appear in <1s.
  - Strict `antislop: DURING`: 4px spacing grid, ≥44×44px tap targets, visible keyboard focus rings, sentence-case Indonesian copy, 2–4 word button labels, zero exclamation marks, zero hype badges, `prefers-reduced-motion`.

- [ ] **Step 4: Run test to verify it passes**

  Run: `php tests/integration/test_ui_stage_pass.php`
  Expected: PASS (all 6 assertions green)

- [ ] **Step 5: Commit**

  ```bash
  git add assets/css/ assets/js/icons.js assets/js/checkout.js assets/js/order-pass.js application/views/layouts/stage_pass.php application/views/buyer/ application/views/syncpay/pay.php tests/integration/test_ui_stage_pass.php
  git commit -m "feat: build Stage Pass offline buyer checkout, SyncPay QRIS, and E-Ticket UI"
  ```

---

### Task 7: *Mission Control* Staff Auth, Gate Scanner, Live EAI X-Ray, Admin CRUD, Mailbox & SyncPay Console

**Files:**
- Download/Bundle: `assets/js/vendor/html5-qrcode.min.js` (offline copy from npm/CDN once during build so runtime is 100% offline)
- Create: `assets/js/scanner.js`, `assets/js/xray.js`
- Create: `application/controllers/Auth.php`, `application/controllers/Admin.php`, `application/controllers/Xray.php`
- Create: `application/views/layouts/mission_control.php`
- Create: `application/views/admin/login.php`, `application/views/admin/dashboard.php`, `application/views/admin/events.php`, `application/views/admin/mailbox.php`
- Create: `application/views/syncpay/console.php`
- Create: `application/views/gate/scanner.php`
- Create: `application/views/xray/monitor.php`
- Test: `tests/integration/test_ui_mission_control.php`

**Interfaces:**
- Consumes: `Core_model`, `Syncpay_model`, `Gate_model`, `EaiTelemetryModule`, internal signed read APIs (`/api/internal/events`, `/api/internal/summary`, `/gate/api/v1/summary`, `/gate/api/v1/orders/{code}/tickets`, `/gate/api/v1/tickets/{id}/void`), `OutboxDispatcherModule`
- Produces: Complete *Mission Control* surfaces for staff (`ADMIN` / `GATE`) and public read-only PII-masked `/xray` booth monitor

- [ ] **Step 1: Write the failing auth & surface tests in `tests/integration/test_ui_mission_control.php`**

  ```php
  // Assertions:
  // 1. Unauthenticated GET /admin, /syncpay/console, and /gate/scanner redirect to /auth/login (302)
  // 2. GATE role can access /gate/scanner and POST /gate/api/v1/checkin, and gets 403 on /admin and /syncpay/console
  // 3. ADMIN login succeeds with bcrypt password_verify() and invalid password fails cleanly
  // 4. GET /xray and GET /api/xray/stream?after_id=0 are publicly readable JSON/HTML, expose ZERO raw emails/phones/TS1 tokens, and do NOT trigger outbox dispatch
  // 5. GET /admin/mailbox renders dynamic SVG QR from metadata-only payload_json
  // 6. Admin CRUD creates a new Event + Tier cleanly and appears on GET / and Gate Scanner dropdown; NO "reset stock" or "fast-expire" buttons exist anywhere
  // 7. Admin "Void tiket" calls POST /gate/api/v1/tickets/{id}/void and subsequent gate scan returns VOIDED
  ```

- [ ] **Step 2: Run test to verify it fails**

  Run: `php tests/integration/test_ui_mission_control.php`
  Expected: FAIL (`Auth`/`Admin`/`Xray` controllers missing)

- [ ] **Step 3: Bundle offline `html5-qrcode.min.js` and implement `Auth`, `Admin`, `Xray`, `scanner.js`, `xray.js`, and *Mission Control* views**

  - `scanner.js`: initializes `html5-qrcode` camera scanner (`facingMode: "environment"`), Web Audio API distinct tones (pleasant chord for `VALID`, low double-buzz for `DUPLICATE`/`INVALID_SIGNATURE`), debounces rapid repeats (`2s`), displays giant readable verdict banner (`#10B981` vs `#EF4444`) with first `checked_in_at`, and keeps manual/USB barcode input active at all times as localhost fallback.
  - `xray.js`: polls `GET /api/xray/stream?after_id={id}` every `2000ms`, animates SVG data pulses along the exact 3-service pipe diagram matching the printed X-Banner (`REST` `#06B6D4`, `WEBHOOK` `#F59E0B`, `OUTBOX` `#8B5CF6`), updates KPI counters (`Hold`, `Terjual`, `Check-in`), and lists PII-masked trace rows.
  - `admin/dashboard.php`: KPIs aggregated via internal signed summary APIs, `PAID_LATE_CONFLICT` alert badge, and ticket list with **Void tiket** button.
  - `admin/mailbox.php`: renders HTML e-ticket preview dynamically with `PureSvgQr` + manual **Kirim ulang outbox** button (`POST /gate/outbox/dispatch`).
  - `syncpay/console.php`: transaction table, delivery audit history, **Kirim ulang webhook** (idempotency test), and **Uji signature palsu** (security test).

- [ ] **Step 4: Run test to verify it passes**

  Run: `php tests/integration/test_ui_mission_control.php`
  Expected: PASS (all 7 assertions green)

- [ ] **Step 5: Commit**

  ```bash
  git add assets/js/vendor/html5-qrcode.min.js assets/js/scanner.js assets/js/xray.js application/controllers/Auth.php application/controllers/Admin.php application/controllers/Xray.php application/views/layouts/mission_control.php application/views/admin/ application/views/syncpay/console.php application/views/gate/scanner.php application/views/xray/monitor.php tests/integration/test_ui_mission_control.php
  git commit -m "feat: add Mission Control scanner, Live EAI X-Ray, admin CRUD, and mailbox views"
  ```

---

### Task 8: 3-Port Concurrency & Security Stress Suite, VPS Nginx/`cloudflared` Deploy Kit, X-Banner Master, 11-Slide PPT, & BOC Packaging

**Files:**
- Create: `tests/concurrency/stress_3port_demo.php`
- Create: `deploy/nginx-tiketsync.conf`, `deploy/php-fpm-tiketsync.conf`
- Create: `deploy/x-banner-60x160.html` (designed via `banner-design` rules: 60×160 cm ratio, safe zones, 3-service diagram matching `/xray`, permanent HTTPS QR slot ≥15×15 cm)
- Create: `deploy/ppt-uas-tiketsync.html` (11-slide deck following `slides` skill & Spec §8.3 outline, printable to PDF/PPTX, using exact `Stage Pass & Mission Control` tokens)
- Create: `README.md` (setup for VPS PHP 8.3/Nginx/`cloudflared` + BOC Windows XAMPP/Laragon `localhost`, demo staff credentials, test commands, and exact BOC `.zip` checklist)

**Interfaces:**
- Consumes: Full working TiketSync application from Tasks 1–7
- Produces: Verified concurrency/security proof numbers (for PPT slide 9 & Expo defense), ready-to-copy VPS Nginx config, print-ready X-Banner master, 11-slide deck, and clean BOC submission guide

- [ ] **Step 1: Write `tests/concurrency/stress_3port_demo.php`**

  Spawns 3 independent local PHP built-in servers (`127.0.0.1:18081` Core, `18082` SyncPay, `18083` Gate — triggering **real TCP `curl` transport**!) against `tiketsync_test`, then runs `curl_multi`:
  1. **War Tiket test:** Reset test tier quota to `3` (strictly inside test harness DB, NOT in app UI) → fire **20 parallel `POST /checkout`** → assert **exact `3` succeeded (`200/302`), `17` rejected (`409`), `held_quota == 3`, `sold_quota == 0`, zero InnoDB deadlocks unhandled**.
  2. **Webhook attack test:** Fire **5 parallel duplicate `PAYMENT_PAID` webhooks** with identical `X-Idempotency-Key` + **1 tampered signature webhook** → assert tampered = `401`, duplicates = `200 duplicate_ignored`, exact tickets issued == qty ordered.
  3. **Double-scan race test:** Fire **10 parallel `POST /gate/api/v1/checkin`** with the exact same authentic QR token → assert **EXACT `1` `VALID`, `9` `DUPLICATE`, zero double check-ins**.
  4. Cleanly stops the 3 spawned PHP servers in `finally`.

- [ ] **Step 2: Run full test & stress suite**

  Run: `php tests/run_all.php` ; `php tests/concurrency/stress_3port_demo.php`
  Expected: All unit + integration + 3-port real-HTTP concurrency stress tests PASS with printed metrics (`War tiket: 3/20 OK`, `Double-scan: 1/10 VALID`, `Avg hop latency: <XX>ms`).

- [ ] **Step 3: Create `deploy/nginx-tiketsync.conf`, `deploy/php-fpm-tiketsync.conf`, `deploy/x-banner-60x160.html`, `deploy/ppt-uas-tiketsync.html`, and `README.md`**

  - `deploy/nginx-tiketsync.conf`:
    - Public server block (Cloudflare Tunnel upstream, `try_files $uri $uri/ /index.php?$query_string;`, `php8.3-fpm.sock`, `fastcgi_read_timeout 15s`, denies `application|system|database|deploy`, restricts `/api/internal/*`, `/syncpay/api/v1/*`, `/gate/api/v1/issue`, `/gate/api/v1/orders/*`, `/gate/api/v1/tickets/*/void` to `allow 127.0.0.1; deny all;`).
    - Local HTTP loopback server block on `127.0.0.1:8088` (no `301` redirect to HTTPS) for `INTERNAL_BASE_URL`.
  - `deploy/php-fpm-tiketsync.conf`: `pm = dynamic`, `pm.max_children = 40`, `pm.start_servers = 10`, plus RAM sizing note (`~30-45 MB/worker`).
  - `deploy/x-banner-60x160.html`: Aspect ratio `600×1600`, bold header (`TiketSync` + official extracted title), *Mission Control* 3-service diagram mirroring `/xray`, crisp ≥15×15 cm QR container with clear 1-2-3 steps, 3 technical proof badges (`HMAC-SHA256 Webhook` · `InnoDB Row Lock` · `Atomic Single-Use QR`).
  - `deploy/ppt-uas-tiketsync.html`: 11 crisp slides covering Spec §8.3, incorporating real test numbers from Step 2.
  - `README.md`: Step-by-step VPS deployment (PHP 8.3 + MariaDB 10.11 + Nginx + `cloudflared` + env vars), BOC `localhost` XAMPP/Laragon quick-start, demo staff credentials, test instructions, and explicit reminder to omit `_refs/` and `tiketsync.local.php` when zipping for BOC by **15 Januari**.

- [ ] **Step 4: Re-verify browser layout, mobile responsiveness, and offline readiness**

  Run `php tests/run_all.php`, inspect rendered HTML pages at `375px`, `768px`, `1024px`, and `1440px` (verifying contrast, ≥44px tap targets, SVG QR legibility, zero console/network errors, zero external CDN dependencies), and run `php -l` across all created PHP files.

- [ ] **Step 5: Commit**

  ```bash
  git add tests/concurrency/ deploy/ README.md
  git commit -m "chore: add 3-port stress suite, VPS Nginx/FPM kit, X-Banner, PPT, and README"
  ```

---

## Execution Verification & BOC Dry-Run Checklist (Before 15 Januari)

- [ ] Verify identical codebase passes `php -l` & `php tests/run_all.php` on **both** local `PHP 7.4.33 + MySQL 5.7.44` **and** VPS `PHP 8.3.6 + MariaDB 10.11.14`.
- [ ] Verify live VPS HTTPS (`cloudflared`) camera scanner (`html5-qrcode`) opens cleanly on real Android & iOS phones.
- [ ] Verify `POST /syncpay/pay/{id}/confirm` works smoothly over real `127.0.0.1:8088` loopback with zero `301`/`403` Cloudflare blocks.
- [ ] Test **fresh clean unzip** (without `_refs/` and without `tiketsync.local.php`) on a clean `localhost` Apache/MySQL folder simulating the lecturer opening the BOC `.zip`.
- [ ] Print **X-Banner 60×160 cm**, test scanning the physical QR code from 1 meter away under room lighting, and upload final `.zip` (`Sourcecode + tiketsync.sql + PPT`) to **BOC** no later than **15 Januari 2027**.
