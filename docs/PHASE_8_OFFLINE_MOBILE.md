# Phase 8 — Offline-First Mobile App & Peer-to-Peer Sync Specification

Status: **Approved Blueprint** · Date: 2026-12-30

Target environment: **Yemen** (Arabic-first RTL, low/intermittent or zero connectivity in the field, mixed Android & iOS devices).

---

## 1. Users, Roles & Access Boundaries

| User category | Web app & Filament panels | Offline Mobile App (Phase 8) | Notes |
|---|---|---|---|
| **Platform Admin** | Yes (`/admin`, web) | **No** | Platform administration stays web-only. |
| **Platform-vetted Plant Protection Engineers & Agricultural Engineers** | Yes (`/doctor`, `/engineer`) | **No (online-only)** | Serve multiple competing organizations; keeping them online-only prevents multi-org offline data exposure and guarantees instant revocation via `Professionals`. On field visits, the Farm Manager/Owner records cases/photos in the offline app. |
| **Organization Owner & Farm Manager** | Yes (`/org`, web) | **Yes** | Full offline farm operations + can create/download zero-internet worker enrollment bundles while online and deliver/sync them offline. |
| **In-house (Org Staff) Plant Protection & Agricultural Engineers** | Yes (`/org`, web) | **Yes** | Belong to one organization; use the offline app on their assigned farms. |
| **Supervisor / Foreman & Viewer** | Yes (web, optional `/org`) | **Yes** | Supervisors assign, hand off, and review tasks offline; Viewers inspect cached farm data offline. |
| **Worker** | **No (removed)** | **Yes (mobile-app-only)** | Workers cannot sign in to the web app or Filament panels. Their entire workflow runs in the offline mobile app (including zero-internet operation via supervisor relay). |

### Scoped Manager Permission for Worker Onboarding (`workers.manage`)
- `members.manage` and `billing.manage` remain strictly **Owner-only**.
- Phase 8 introduces a scoped permission **`workers.manage`**, granted by default to **Organization Owner** and **Farm Manager**.
- `workers.manage` allows creating/updating/revoking **only** `worker`-role memberships, generating one-time offline worker enrollment bundles, and editing per-member permissions strictly within the **worker permission subset** (no role escalation, no editing non-worker members, no granting permissions outside the worker subset or above the manager's own permissions).

---

## 2. Mobile Stack & Local Storage

- **Framework:** Flutter 3.x (`/mobile`), Riverpod, `dio`, `workmanager`, `maplibre_gl`, Flutter `intl`/ARB (Arabic default, full RTL).
- **Encrypted local DB:** Drift (SQLite) encrypted with **SQLCipher**, unlocked via device biometrics or local PIN.
- **Hardware-bound identity:** Each device generates an **Ed25519 keypair** inside Android Keystore / iOS Secure Enclave (private key never leaves the device).
- **Selective per-farm offline sync:** Multi-farm owners/managers choose which farms are cached offline (active season + assigned/recent records + farm map pack; older historical photos downloaded on demand).
- **Local storage protection:** Photos are compressed to WebP immediately on capture at `ImageUse` dimensions (~80–150 KB). Already-synced media caches prune automatically under low storage; unsynced outbox ops and pending uploads are **never** pruned until server-acknowledged.

---

## 3. True Zero-Internet Worker Onboarding & Live Permission Sync

A worker's phone **never needs an internet connection — not even once** (no SIM or mobile data plan required).

### 3.1 Enrollment Flow (Owner/Manager → Zero-Internet Worker)
1. **Create & download bundle (Owner/Manager while online):**
   - Opens **Add Offline Worker** (requires `members.manage` or `workers.manage`), enters worker name, assigned farm(s)/sections, and initial per-member permissions (`membership_permissions` on top of `worker` defaults).
   - Server creates the user/membership and returns a **server-signed One-Time Enrollment Bundle**:
     - `enrollment_id` (single-use UUIDv7)
     - `user_id`, `organization_id`, `farm_ids`, `role: worker`
     - Signed `policy_version: 1` permission snapshot
     - Signed `farm_lease` (valid through `subscription.ends_at` + grace period)
     - Current `farm_sync_key` (with `key_epoch`) and Farm Pack download reference
     - Protected by a **one-time 6-digit Pairing PIN** (expires unused after 7 days)
   - Owner/Manager downloads the bundle + Farm Pack to their phone before traveling to the farm.
2. **Activate on-site (Zero internet on worker's phone):**
   - Worker installs the app (Play Store or offline APK share from Manager's phone) and taps **Activate Offline Account**.
   - Manager opens the pending worker bundle → displays the **Animated Enrollment QR** and provides the 6-digit PIN.
   - Worker scans the QR, enters the PIN, decrypts the bundle, generates its hardware-bound **Ed25519 device keypair**, and displays a **1-frame Activation Receipt QR** (`enrollment_id`, `device_id`, `device_public_key`, signed with the enrollment secret + device private key).
   - **Manager scans the 1-frame Activation Receipt QR:**
     - Marks `enrollment_id` consumed locally on the Manager's phone (blocking local reuse) and stores the worker's trusted `device_public_key`.
     - On the Manager's next online sync, the Activation Receipt is relayed to the server.
     - Server registers `device_public_key` for that worker and permanently consumes `enrollment_id`.
3. **Anti-replay protection:** If a leaked enrollment QR is ever activated on a second phone, the server rejects any second Activation Receipt for the same `enrollment_id`, adds the rogue device to the signed Revocation List (CRL), and alerts the Owner immediately.

### 3.2 Updating Permissions Later (Synced Offline to Worker)
- Owner/Manager edits the worker's permissions online → server increments `policy_version` and signs a new **Permission Policy Snapshot**.
- On the next nearby QR sync, the supervisor/manager's phone delivers the new signed `policy_version`.
- Worker's phone verifies the server signature + `policy_version > local_policy_version`, immediately updates local UI and allowed actions, and returns a signed `policy_ack`.
- Every op created by the worker records the `policy_version` active at creation time, so pre-change field work is clearly distinguished from post-change actions during sync.

---

## 4. Standardized Cross-Platform Peer-to-Peer Handoff (`"Sync with nearby worker"`)

Works identically across **Android ↔ Android, iOS ↔ iOS, Android ↔ iOS, and iOS ↔ Android** from Day 1, using one universal button (**Sync with nearby worker**).

### 4.1 Two-Stage Standardized Transport
1. **Stage 1 — Animated QR (Fountain Codes / Luby Transform):**
   - Transfers tasks, assignments, completions, observations, prescriptions, permission updates, farm leases, CRLs, and enrollment bundles (~2–5 seconds for up to ~50–100 KB of compressed signed JSON ops).
   - Zero Bluetooth/Wi-Fi pairing friction; works even in airplane mode.
   - **Two-way flow:** Sender displays Animated QR → Receiver scans. If Receiver also has outbound ops (e.g., completed tasks/logs) to return, Receiver immediately taps **Show return QR** and Sender scans back.
2. **Stage 2 — QR-Bootstrapped Local Wi-Fi Hotspot (for heavy media & Farm Packs):**
   - When photos or an initial Farm Pack need to transfer offline, Frame 0 of the exact same QR embeds encrypted temporary **local Wi-Fi hotspot credentials + ephemeral TLS certificate fingerprint** (zero mobile data required).
   - Both phones auto-connect over local HTTPS and transfer megabytes of WebP photos or Farm Packs in seconds, then tear down the hotspot cleanly.

### 4.2 Encryption, Non-User Protection & No-Updates Behavior
- **Payload format:** Compact opaque `SF1:<header>:<ciphertext>` frames (no URL, no plaintext), compressed and AEAD-encrypted (`XChaCha20-Poly1305`) using the **Farm Sync Key** (or Pairing PIN for enrollment bundles).
- **Non-user scans QR (standard phone camera / Google Lens):** Sees opaque gibberish (`SF1:...`), no URL opens, zero farm/user/task metadata leaked.
- **Smart Farm user from another organization or unassigned farm scans QR:** App reads the opaque `farm_key_id` hash in the header, sees no matching key, and immediately stops with *"This sync code does not belong to your farm."*
- **Revoked user from the same farm scans QR:** Farm sync key rotates to a new `key_epoch` on revocation **and** the header carries a signed CRL summary; the revoked phone either cannot decrypt the new epoch or immediately locks itself upon reading its revocation.
- **Valid farm user with NO inbound updates scans QR:** Frame 0 (repeated frequently in the loop) is an encrypted **Manifest Frame** (`op_watermarks`, `target_user_ids`, `lease_version`, `policy_version`, `crl_version`). Within **< 1 second**:
  - Nothing new at all → stops immediately: *"Up to date — no new updates for you."*
  - No new tasks, but newer farm lease / permissions / CRL → applies metadata silently (< 1s): *"Up to date — permissions & farm license refreshed."*
  - No inbound updates, but worker has outbound completed work → prompts: *"No new tasks for you. Tap to show return QR to send N completed tasks."*

---

## 5. Signed Carry-and-Forward Sync Engine & Offline Horizon

### 5.1 Signed Operation Log & Relay Semantics
- Every local write generates an immutable signed operation in the device's outbox:
  - `{op_id (UUIDv7), protocol_version, schema_version, actor_user_id, device_id, policy_version, table, record_id, op: create|update|delete, changed_fields, base_version, depends_on: [op_id...], hlc, client_utc, monotonic_uptime_ms, signature}`.
- **Worker connects before Creator (Carry-and-Forward Relay):**
  - When Supervisor hands Task `X` (`op_1`, signed by Supervisor) to Worker via QR, Worker stores `op_1` (plus Supervisor's server-signed device cert) in its **relay outbox**, and Worker's completion `op_2` declares `depends_on: [op_1]`.
  - If **Worker connects to the internet first**, Worker pushes `[op_1, op_2]` in topological dependency order to `POST /api/v1/sync/push`.
  - Server verifies `op_1`'s signature against Supervisor's registered `device_public_key`, checks Supervisor's live server permissions, applies `op_1` under `actor_id = Supervisor` (recording `relayed_by_device_id = Worker` in `activity_log`), and then validates and applies `op_2` under `actor_id = Worker`.
  - All online users **immediately** see both Task `X` and its Completed status (with *"Photo syncing…"* placeholders until Worker's background photo upload finishes).
  - When Supervisor later connects, `op_1` is deduplicated idempotently by `op_id` (`already_applied`), and `GET /api/v1/sync/pull?since=<cursor>` pulls down `op_2`.
- **Two-lane scheduling:** Lightweight JSON ops always upload first (seconds on 2G/3G); WebP media blobs stream separately via resumable chunked uploads with a dedicated sync rate limit (exempt from the interactive 35/hr web upload limit).
- **Loop & drop prevention:** Every peer sync begins with a compact watermark exchange (`{device_id: max_seq}`) so already-seen ops are never broadcast in circles. Transfers are atomic per op and resume cleanly after interruption.

### 5.2 Offline Horizon & Billing Lease
- Every online sync issues a server-signed **Farm Entitlement Lease** valid through **`subscription.ends_at` (plus grace period)**.
- Trial farms are naturally capped to their trial period; annual paid farms can run offline for their full paid subscription term.
- Past `offline_write_deadline` without any sync, the app switches to **local read-only** (never deletes unsynced ops) until any farm device connects online and brings back a renewed lease (distributable to offline workers via QR).

---

## 6. Our Own Offline Farm Packs (Maps)

To avoid third-party satellite basemap tile-caching license violations (e.g., Esri World Imagery terms), Phase 8 distributes **Smart Farm–owned Farm Packs** per farm (~1–10 MB typical):

- **Vector layers:** Farm outline (`farms.outline`), `map_locked` bounds, `land_units` (fields, blocks, sections, greenhouses, rows), `plants`, `irrigation_components`, labels — crisp at every zoom level down to single trees.
- **Raster layers:** Our own **Sentinel-2 imagery overlays** (already clipped per farm by `imagery-worker/`) + any **user-uploaded drone orthophotos** (`map_layers`).
- Transferred online on initial farm sync, or offline via QR-bootstrapped local Wi-Fi hotspot during worker onboarding.

---

## 7. Failure-Proof 3-Tier Sync, Safety & Conflict Rules

Every offline operation is classified into one of three tiers on the server:

| Tier | Covered actions | On permission loss, revocation, `map_locked`, or expired lease | On concurrent edit conflict (both users still authorized) |
|---|---|---|---|
| **Tier 1: Physical Field Facts** *(already happened physically)* | Task completions & GPS time logs; fertilizer/pesticide/treatment applications & stock deductions; harvests & harvest lots; plant observations/symptoms/photos; health case reports; soil/leaf/water sampling spots; fruit counts & measurements. | **Quarantine — never silently drop.** Stored in `sync_quarantine_items` for Owner/Manager to **Approve & Apply** or **Discard** with full audit trail. | **Preserve both / Merge.** Append-only records never collide. Task cancelled offline after worker completion keeps the completion log and flags `conflict_needs_review`. |
| **Tier 2: Administrative / Structural Edits** *(master data & decisions)* | Map geometry (`farms.outline`, `land_units`, bulk plant delete/move, irrigation layout); fertilization/irrigation plans & crop calendars; health case closure & prescriptions; manual stock adjustments/purchases/sales & sale prices; `farm_costs`; farm settings, weather limits, custom catalogue, recurring task templates, reassigning/cancelling others' tasks. | **Reject & roll back locally.** Server refuses mutation, records the attempt in `activity_log`, and returns a structured AR/EN reason (`permission_revoked`, `farm_map_locked`, `farm_read_only_expired`, `package_limit_exceeded`). Phone reverts optimistic UI and displays a clear *"Change could not be applied"* card. | **Optimistic lock → Conflict Draft.** First synced version stays live; concurrent authorized edit is saved as a **Draft Proposal** so the user can review the diff and choose **Apply my version** or **Keep current** without losing work. |
| **Tier 3: Strictly Online-Only** | Platform Admin, billing/invoices/payments, member role/non-worker permission management, live weather refresh, Sentinel-2 refresh, multi-season analytics & scheduled reports. | Disabled in the offline UI with a clear *"Requires internet connection"* notice. | N/A |

### Specific Safety & Integrity Guarantees (All 12 Failure Domains)
1. **Offline Prescriptions (In-house Staff Engineers):** Signed prescriptions are immutable. If Prescription v1 was already sprayed offline before v2 arrived, **physical reality wins** — v1's application, stock deduction, and PHI/REI stay active, remaining v2 applications pause, and an urgent `superseded_prescription_applied` alert notifies the engineer and manager.
2. **Retroactive PHI / REI Violations:** Phones enforce known PHI/REI locally. If Worker B harvests offline without knowing Worker A sprayed offline, the server **accepts the harvest** (never hides potentially contaminated produce), automatically marks the `harvest_lot` **`QUARANTINED (PHI Violation)`** blocking dispatch/sale, and sends an urgent alert (push + SMS + dashboard banner) to Owner, Farm Manager, and Plant Protection Engineer.
3. **Warehouse Stock Deductions:** Synced as relative deltas (`-7 L`), never absolute balance overwrites. Real usage is always recorded even if calculated stock dips negative, triggering an automatic **Stock Discrepancy Alert** for reconciliation.
4. **Device Revocation & CRL Gossip:** Revoking a member or device increments the signed CRL and rotates `farm_sync_key` (`key_epoch`). Every online sync downloads the CRL and gossips it on every nearby QR handshake. Ops signed after revocation are quarantined; pre-revocation legitimate field work can be reviewed and approved by the Owner/Manager.
5. **Clock Tampering & GPS Spoofing:** Every op records HLC + `monotonic_uptime_ms` (`elapsedRealtime`) + wall-clock UTC. Billing leases and PHI windows never rely solely on client wall-clock. Android `isFromMockProvider`, clock jumps, or out-of-bounds GPS task checks flag the record for supervisor review (never discard the task completion).
6. **Quota & Schema Skew:** Exceeding `limits.max_photo_storage_mb` during sync warns the owner without discarding field evidence. Versioned `protocol_version` / `schema_version` with server-side upcasters guarantees older offline apps can always flush their unsynced outbox even when an app upgrade is recommended.
