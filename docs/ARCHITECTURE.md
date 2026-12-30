# Smart Farm Management System — Architecture & Data Model Plan

Status: **Draft v6 for approval** · Date: 2026-12-13

Target market: **Yemen** (Arabic-first, low/unstable connectivity, no data residency requirement).

---

## 1. Goals

A multi-tenant SaaS that lets farms track everything, down to a single fruit on a single tree:

- Organisations with one or many farms, many users and roles.
- Interactive farm map: draw fields/blocks/rows, place every tree/plant, click any plant to view/edit it.
- Full agronomic history per plant: fertilizers, irrigation, pruning, symptoms, diseases, diagnoses, treatments, medications, harvests, fruit counts.
- Agricultural doctor (agronomist/plant doctor) role with a clinical workflow: cases, diagnoses, prescriptions, follow-ups.
- Disease/symptom/treatment knowledge base: global (curated by the platform) + per-organisation extensions.
- Offline-first worker mobile app that syncs when connected.
- Weather APIs, photo uploads, satellite imagery (vegetation indices per field).
- Arabic + English, full RTL.
- Billing per farm with feature-based packages; payments handled manually and approved by the platform admin for now.
- **Reports and analytics as a core product pillar**: standard reports in every base package, plus an **Advanced Analytics add-on** for deep analysis and computation on farm data.

## 2. Stack (versions checked 2026-12-13)

| Layer | Choice | Version | Compatibility note |
|---|---|---|---|
| Language / framework | PHP + **Laravel 13** | Laravel 13.46, PHP 8.4 (min 8.3) | Current major. |
| Database | **PostgreSQL 17 + PostGIS 3.5** | | Spatial types for map geometry. |
| PostGIS in Laravel | `clickbar/laravel-magellan` | 2.3 | Supports Laravel 11–13. |
| Multi-tenancy | `stancl/tenancy` | 3.10.1 | Supports Laravel 10–13. v4 not yet stable, so we use v3 for the tenant context and queue bootstrapping, with our own `BelongsToOrganization` scope (fails closed when no organization is set). |
| Roles / permissions | `spatie/laravel-permission` | 8.6 | Laravel 12–13, PHP 8.3+. Teams feature = per-organisation roles. |
| Admin panels | **Filament 5** (on Livewire 4) | 5.12 | Supports Laravel 11.28–13. (Filament 4 is superseded.) |
| Web app | **Inertia.js + React 19 + TypeScript + Tailwind 4** | inertia-laravel 3.8 | Supports Laravel 11.35–13. |
| Map (web) | **MapLibre GL JS** + `terra-draw` for drawing | maplibre-gl 6.22 | Open source, no per-load fees. |
| Queues / cache / realtime | Redis, Laravel Horizon, Laravel Reverb | | First-party. |
| Search | PostgreSQL full-text (+ Meilisearch via Scout later if needed) | | Arabic stemming handled in Meilisearch if adopted. |
| Files | S3-compatible storage (AWS S3 / Cloudflare R2 / MinIO locally) | | Photos, documents, imagery tiles. |
| Billing | Custom manual-payment module (no gateway at launch) | | Gateway can be added later behind a `PaymentGateway` interface. |
| Mobile | **Flutter 3.x + Drift (SQLite)** | drift 2.36 | Offline DB, background sync, `maplibre_gl` Flutter plugin for maps. |
| Mobile state | Riverpod, `dio`, `workmanager` for background sync | | |
| Imagery processing | Python worker (rasterio / GDAL) on free Sentinel-2 data | | Decided: free option (§10). Rust stays an option later for heavy pipelines. |
| Observability | Sentry, Laravel Pulse | | |
| Dev / deploy | Docker (Laravel Sail), GitHub Actions CI, Forge or Kubernetes later | | |

All versions will be re-checked against each other (composer/pub/npm constraints) before each package is installed.

## 3. System overview

```
               ┌──────────────────────────────┐
  Browser ───▶ │ Laravel 13 monolith          │
  (Inertia/    │  • Web app (Inertia+React)   │
   React)      │  • Filament panels (x4)      │──▶ PostgreSQL + PostGIS
               │  • REST API v1 (Sanctum)     │──▶ Redis (queue/cache)
  Flutter ───▶ │  • Sync API                  │──▶ S3 (photos, tiles)
  (offline)    │  • Reverb (websockets)       │
               └──────────────┬───────────────┘
                              │ queued jobs (Horizon)
          ┌───────────────────┼───────────────────────┐
          ▼                   ▼                       ▼
   Weather providers   Satellite imagery worker   Notifications
   (Open-Meteo etc.)   (Sentinel-2 / GEE)          (mail, push FCM, SMS)
```

A modular monolith: one Laravel app split into domain modules (`app/Domains/<Domain>`), each with its own models, actions, policies, API resources and Filament resources. Easy to start, can be split later.

## 4. Tenancy model

- **Decided: single database, shared schema, `organization_id` on every tenant-owned row** (stancl/tenancy single-DB mode with a global scope). Simpler migrations, cross-tenant reporting for the platform, works well with the sync API.
- Hierarchy: **Organization → Farm(s) → Map hierarchy → Plants**.
- A single-farm customer is simply an organisation with one farm; the UI hides the farm switcher.
- Tenant identification: organization slug in the panel URL (`/org/{organization}`) for web, token claims for API/mobile. Subdomains can be added later.
- Billing attaches to the **farm** (per-farm subscription), owned by the organisation.
- PostgreSQL Row-Level Security as a second guard is optional later.

## 5. Users, roles and panels

| Role | Scope | Where they work |
|---|---|---|
| Platform super-admin | Whole platform | **Admin panel** (Filament): tenants, packages, payment approvals, global knowledge base, crop catalogue, imagery quotas, support, and a searchable **activity log of every interaction in the system**. |
| Organisation owner | Organisation | **Org panel**: farms, users, billing, packages. |
| Farm manager | One or more farms | **Web app** (map, plants, tasks, reports) + Org panel. |
| Agricultural doctor | Belongs to one home organisation, or provided as a **vetted consultant** by the platform | **Doctor panel/workspace** (online-only when platform-vetted); staff doctors also use the offline mobile app (Phase 8). |
| Agricultural engineer | Assigned farms with the Agricultural Engineer add-on, in one or more organisations | **Engineer panel/workspace** (online-only when platform-vetted); staff engineers also use the offline mobile app (Phase 8). |
| Supervisor / foreman | Farm or sections | Web app + offline mobile app (Phase 8): assign, hand off (Animated QR), and review tasks. |
| Worker | Assigned sections/tasks | **Offline mobile app only** (web access removed; zero-internet onboarding & peer QR sync in Phase 8). |
| Viewer / auditor | Read-only | Web app + offline mobile app (Phase 8). |

Permissions via `spatie/laravel-permission` with teams = organisation, plus Laravel Policies scoping by farm/section assignment. Custom roles per organisation are allowed on higher packages.

**Per-member permissions.** The owner can add or remove single permissions for one member on top of their role (Organization → Members → Edit, "Permissions"), in every package. Changes are stored per membership (`membership_permissions`), so they never reach the person's other organisations, and a role change clears them. Each module has its own "view" permission (map, tasks, harvests, fruit, fertilization, irrigation, weather, imagery, growth stages, catalogue), and stock transactions are split into purchases, sales, sale prices and adjustments. An added farm permission applies either on the member's assigned farms or on every farm of the organisation (`AccessManager::canOnFarm()`). Manage members and manage billing stay owner-only (in Phase 8, a scoped `workers.manage` permission lets Owners and Farm Managers enroll offline workers and adjust worker-subset permissions). **Costs and profit** have two permissions of their own, see and record (`costs.view`, `costs.manage`), held by the owner and farm managers by default; the other analyses open to everyone who can see reports, and each analysis also follows the module's own view permission (no harvests, no yield figures). The doctor and engineer workspaces offer the same pages, and each page shows only when the person's permissions allow it, so the owner decides how far a doctor's and an engineer's work overlap.

**Doctors and engineers provided by the platform.** Outside doctors and engineers are vetted by the platform admin (Admin → Vetted doctors and engineers), each with a permission limit: the most they may do in any organisation. Owners can't add consultants by email any more. Members with "Request a doctor" or "Request an engineer" (owner and farm managers by default) press the matching button on the farm page or under Organization → Doctor and engineer requests. If no farm has a package or add-on that includes the doctor (or engineer), the owner is sent to the plans on the billing page and anyone else is told the owner was asked. Otherwise the request goes to the admin, who assigns a vetted person of the matching kind; they join the organisation on the requested farms with their vetted role (`organization_user.vetted_professional_id`). For them `AccessManager::can()` applies the platform limit after the owner's changes, so the owner can only narrow it. Only people provided this way open the doctor and engineer workspaces; staff the owner makes doctors or engineers work in the organisation panel. Replacing or releasing someone is asked for by the organisation and done by the admin; withdrawing a vetted person ends their access everywhere (`Professionals` service).

### Agricultural doctor logic

1. **Case opened** by a worker (offline mobile app in Phase 8), a manager/supervisor (web or mobile app), an automated alert (e.g. NDVI drop, weather risk), or the doctor on a field visit.
2. Case targets one plant, many plants, a row, a block or a whole field (polymorphic target, plus a map polygon).
3. **Examination**: doctor records observed symptoms (from catalogue), severity, affected parts, % plants affected, photos, lab samples.
4. **Diagnosis**: one or more diseases/pests/deficiencies with confidence level; can be provisional until lab results arrive.
5. **Prescription**: one or more treatment lines: product/medication, active ingredient, dose per plant / per litre / per hectare, method (spray, drench, injection, fertigation), repetitions and interval, **pre-harvest interval (PHI)** and **re-entry interval (REI)**, safety notes.
6. Prescription approved by the doctor → **generates tasks** for workers, deducts from inventory when executed.
7. Workers execute and log in the offline mobile app (Phase 8), with actual quantity, time, weather at application.
8. **Follow-up** visits scheduled automatically; doctor records outcome (resolved, improving, no change, worse) → close or re-prescribe.
9. **Harvest lock**: plants under an active PHI are flagged and blocked from harvest logging until the interval passes.
10. **Membership**: a doctor has one home organisation (staff doctor). Other organisations can invite them as a **consultant** with an access grant limited to chosen farms and an optional end date. The consultant sees only those farms' plants and cases, and every action is recorded under both the doctor and the client organisation. Prescriptions are signed and versioned (PDF export). A public doctor marketplace can come later.

## 6. Domain model

### 6.1 Core / tenancy
- `organizations`, `farms`, `users`, `organization_user` (membership + role), `farm_user` (assignment), `invitations`.

### 6.2 Map & spatial hierarchy
Flexible, self-referencing hierarchy so any farm layout fits:

- `land_units` — `id, farm_id, parent_id, type (field | block | section | greenhouse | row | bed | pond | building | other), name, code, geometry (Polygon/LineString, SRID 4326), area_m2, soil_type_id, irrigation_system_id, metadata jsonb`.
- `plants` — `id, farm_id, land_unit_id, crop_variety_id, rootstock_id, tag_code (QR/NFC), location (Point), row_no, position_no, planted_at, source (nursery, seed lot), status (healthy | under_treatment | dead | removed | replanted), health_score, height_cm, canopy_diameter_cm, trunk_circumference_cm, metadata jsonb`.
- `plant_groups` — for row crops / vegetables where individual tracking isn't practical (e.g. 5,000 tomato plants in one bed): same history features, tracked at group level, with counts.
- `map_layers` — basemap configs, imported KML/KMZ/GeoJSON/Shapefile, drone orthophotos.
- `points_of_interest` — wells, valves, sensors, stores, gates.

### 6.3 Crop catalogue (global + per organisation)
- `crops` (species: olive, date palm, citrus, tomato…), `crop_varieties`, `rootstocks`, `growth_stages` (BBCH scale codes), `crop_requirements` (water, nutrients per stage).
- Every catalogue table has `organization_id NULL = global` and `is_custom`. Orgs can **override** a global item (copy-on-write) without changing the global one.
- **Launch catalogue: 7 fruits + 9 vegetables + coffee and qat**, fully seeded (varieties, growth stages, common diseases/pests, typical treatments, fertilization guides). More crops are unlocked by package (`package_features.crop_limit` / crop bundles).
- Launch crops (confirmed): fruits: mango, banana, orange, tangerine, date palm, grape, pomegranate; vegetables: tomato, potato, onion, cucumber, sweet pepper, zucchini, chili, carrot, eggplant; cash crops: coffee (Arabica) and qat. Qat is a leaf crop, so it is tracked by harvest cuts and leaf yield instead of fruit counts.

### 6.4 Plant life & observations
- `plant_events` — the timeline. One row per thing that happened to a plant or group: `type (planting | pruning | grafting | thinning | irrigation | fertilization | treatment | observation | measurement | harvest | damage | death | replant), occurred_at, actor_id, task_id, details jsonb`.
- `observations` — symptoms seen, growth stage, vigour, notes, photos.
- `measurements` — numeric readings (height, trunk, fruit size, leaf chlorophyll, soil moisture) as `metric_id, value, unit`.

### 6.5 Fruit-level tracking
Three levels so it scales (a tree can have thousands of fruits):

1. **Count estimates** per plant per season and stage: `fruit_counts (plant_id, season_id, stage (flower | fruit_set | young | mature | ripe), count, method (full | sampled | estimated), counted_at)`.
2. **Sample fruits**: individually tagged fruits on sample trees: `fruits (id, plant_id, tag_code, branch/position, set_at, status)` with `fruit_measurements (diameter, weight, colour, brix, defects, photo)` over time.
3. **Harvest records**: `harvests (plant_id or land_unit_id, harvested_at, quantity, unit, grade, lot_id)` → `harvest_lots` for traceability to sales/packing.

### 6.6 Health: knowledge base
- `symptoms` (with affected part: leaf, fruit, root, trunk, flower…, photos).
- `diseases` / `pests` / `disorders` (one table `health_conditions` with `type: fungal | bacterial | viral | pest | nutrient_deficiency | physiological | weed`), scientific name, description, conditions that favour it, photos.
- `condition_symptoms` (many-to-many, with weighting) → used for a **symptom-checker** suggesting likely conditions.
- `condition_crops` (which crops are susceptible).
- `treatments` (protocols) → `treatment_products` with dose ranges per crop.
- `products` — fertilizers, pesticides, fungicides, biologicals, medications: brand, active ingredients, concentration, formulation, registration number, PHI, REI, toxicity class, manufacturer.
- Global catalogue curated by platform admins; orgs and doctors add private entries. All bilingual (§11).

### 6.7 Health: cases (doctor workflow)
- `health_cases` — `farm_id, target (polymorphic: plant | plant_group | land_unit), area geometry, opened_by, source, status (open | diagnosing | treating | monitoring | closed), severity, priority`.
- `case_examinations`, `case_symptoms`, `diagnoses (condition_id, confidence, status: provisional | confirmed | ruled_out)`, `lab_samples`.
- `prescriptions` (version, signed_by, signed_at) → `prescription_items (product_id, dose, unit, method, repeats, interval_days, phi_days, rei_hours)`.
- `case_followups`.
- Links to `plant_events` so each plant's timeline shows its medical history.

### 6.8 Nutrition: fertilizers and their effects
- `fertilization_plans` per land unit/season/growth stage → `fertilization_plan_items`.
- `applications` (actual executions: product, quantity, method, plants covered, weather snapshot).
- `lab_tests` (soil, irrigation water or leaf) with `lab_test_results`; `measurement_ranges` hold what the platform counts as low and high, and `test_intervals` how many months a test stays current.
- **Effect analysis**: reports correlating applications with later measurements, fruit counts, yields and health cases (per plant, row, block, variety). Starts as SQL/report views; ML later.

### 6.9 Operations
- `tasks` (assigned to user/team, target plants or land units, due, recurring rules, checklist, status), `task_logs`.
- `inventory_items`, `stock_movements`, `warehouses` (products, tools, packing materials, **harvested crops**). Applications and prescriptions deduct stock.
- **Harvested crops are inventory from Phase 2**: logging a harvest (`harvests` → `harvest_lots`, see 6.5) adds an incoming stock movement for the crop/variety and grade into a warehouse; sales, packing, spoilage and transfers move it out. Each lot keeps its link back to the plants and land units it came from.
- `equipment`, `maintenance_logs`.
- **Irrigation assets** (the only asset type beyond equipment; vehicles, buildings and other fixed assets are out of scope): `irrigation_systems` (`farm_id, type (drip | sprinkler | flood | furrow | manual | other), name, water_source_id, installed_on, status, notes`), `irrigation_components` (pumps, tanks, valves, lines, emitters, wells; optional geometry Point/LineString on the farm map), `water_sources` (well, tank, network, rain harvesting; capacity). Components share `maintenance_logs` with equipment. `land_units.irrigation_system_id` links blocks to the system that waters them; `irrigation` plant events can name the system used.
- `workers` labour/time logs (optional module).
- `seasons`, `farm_costs` for cost per kg: wages, water, diesel, rent and other costs typed in by hand, each with a type, date and amount, for one area or the whole farm, and optionally the last day it covers (a year's rent counts in each season for its days there). Everything else comes from stock, treatment and maintenance records.

### 6.10 Environment & integrations
- Weather (built in Phase 5): `weather_locations` (rounded coordinates shared by nearby farms), `weather_hours` (forecast), `weather_days` (measured history and forecast days, with ET0), `farm_weather_settings` (a farm's own alert limits, base temperature and Kc per crop), `weather_alerts` (frost, heat, wind, heavy rain, fungal disease risk), and a `weather` snapshot on fertilizer and treatment records.
- Imagery (built in Phase 5): `imagery_scenes` per farm (Sentinel-2 scene, date, cloud %, usable), `imagery_stats` per area, scene and index (NDVI, NDRE, NDWI, EVI: mean, min, max, p10, p90, std, clear pixels), `imagery_weak_spots` (outlined patches per area, scene and index), `imagery_overlays` (coloured PNG per scene and index with its map corners), `imagery_alerts` (NDVI drops).
- `media` (spatie/laravel-medialibrary): photos linked to any entity, with GPS and capture time.
- **Image uploads** all go through `App\Support\Uploads\ImageUploads`: only JPEG, PNG and WebP (never SVG), written again as WebP at the size set per use in `ImageUse` (which drops GPS and other hidden data), at most 35 images an hour per person, and photos of a farm count towards the package limit `limits.max_photo_storage_mb`. The browser shrinks photos before sending. Every upload is noted in `image_uploads`; the same picture in another place, even saved again or resized, is accepted and shown to the platform admin under Repeated images. New upload places must use this class.
- `sensors` and `sensor_readings` (table design ready; IoT later).

### 6.11 Billing & packages
- `packages` (Basic, Pro, Enterprise…), `addons` (e.g. Advanced Analytics, extra crops, extra imagery), `subscription_addons` per farm, `package_features` (feature flags + limits: max plants, max users, imagery scenes/month, doctor module, fruit-level tracking, API access, custom roles).
- `subscriptions` per **farm**; organisation is the billing account.
- **Manual payments (launch)**, all amounts in **YER only**:
  1. Org owner picks a package, add-ons and monthly/yearly billing for a farm on the **Billing** page and gets an invoice (`invoices` + `invoice_lines`, numbered `INV-2026-00001` within each year). One open invoice per farm.
  2. Owner pays outside the system (bank transfer, exchange/remittance office, cash) and records a `payment_submissions` row on the invoice: amount, method, reference number, date, receipt photo (required except for cash). An invoice can take several payments; it is paid once the approved amounts cover the total.
  3. Platform admin reviews it in the admin panel → **approve** (can correct the amount received; subscription activated or extended, invoice marked paid) or **reject** with a reason. Owner is notified in the app and by email.
  4. **Renewals** extend from the current end date (from the payment date once the farm is read-only). **Plan changes mid-term**: an upgrade or an added add-on costs its share for the days left in the term; a smaller package, removed add-ons or a new billing cycle wait for the next renewal and cost nothing now.
  5. **Reminders** 14, 7 and 1 days before the end date; then a **grace period** (7 days by default) with everything working; then the farm is **read-only**: everything can be viewed, reported on and exported, nothing can be added or changed, nothing is deleted. A banner shows the status on the farm's pages and in the organization panel. Enforced in three layers: the Gate (every non-view ability on a farm or its records), the web app's farm routes, and model saves by signed-in people. Background jobs and billing records are not blocked.
  6. **Free trial**: every new farm gets one trial (30 days by default) with the trial package and every add-on. Only the platform admin can start another trial for a farm.
  7. Platform admin can create manual subscriptions, add a discount to an invoice, record money received directly (also used to settle a free invoice), and edit the **billing settings**: trial length and package, grace period, reminder days and the payment instructions (Arabic and English) shown on the Billing page and on every invoice PDF.
  8. `billing:check` runs hourly: trials for farms that never had a plan, reminders, grace period, read-only.
- Limits per farm are rows in `package_features` the platform admin edits per package: max plants, max crops and max users (people assigned to the farm; owners and farm managers are not counted). The API access and custom roles flags are not enforced yet because those features do not exist yet.
- Feature gating with **Laravel Pennant** (first-party) reading the farm's package; limits enforced in policies and the sync API.

### 6.12 Cross-cutting
- `audit_log` / activity log: **every interaction is recorded** (create/update/delete with before/after values, logins, exports, approvals, sync pushes, API calls), with user, organisation, device, IP and time. Browsable and filterable in the platform admin panel; organisation owners see their own organisation's log. Partitioned by month in Postgres to keep it fast. Built on `spatie/laravel-activitylog` (compatibility to be checked at install) or a custom table shared with sync.
- Soft deletes everywhere; UUIDv7 primary keys (needed for offline creation on mobile).

## 7. Map module

- **Web**: MapLibre GL + terra-draw. Basemap: satellite tiles only (provider per §10). Layers: land units, plants (clustered points; switch to symbols at high zoom), health status heatmap, NDVI overlay, tasks.
- **Interaction**: dropdown/tree to pick Farm → Field → Block → Row; map zooms there. Click a plant → side panel with its full card (timeline, health, fruit counts, photos) and CRUD.
- **Bulk tools**: draw a polygon to select plants; generate a grid of trees from row spacing and tree spacing (auto-plant an orchard from one polygon); import KML/GeoJSON/Shapefile/CSV with coordinates.
- **Serving**: GeoJSON for small farms; vector tiles generated by PostGIS (`ST_AsMVT`) for farms with tens of thousands of plants.
- **Mobile**: Smart Farm–owned offline **Farm Packs** (vector fields/plants/irrigation layers + our own Sentinel-2 imagery overlays + uploaded drone orthophotos), GPS "find my position", scan the tree's QR/NFC tag offline to open its record.

## 8. Offline-first sync

Full specification: [docs/PHASE_8_OFFLINE_MOBILE.md](PHASE_8_OFFLINE_MOBILE.md).

**Model**: for all roles except Platform Admin and platform-vetted engineers (who remain online-only in `/doctor` and `/engineer`). Each device keeps an encrypted local Drift (SQLCipher) database scoped to selected/assigned farms, with hardware-bound Ed25519 device signing.

- **IDs & ordering**: UUIDv7 generated on device + Hybrid Logical Clocks (HLC) and monotonic uptime (`elapsedRealtime`).
- **Pull**: `GET /api/v1/sync/pull?since=<cursor>` returns changed rows per table since the cursor (server-side monotonic `sync_version` from a Postgres sequence on every write), including tombstones for deletes, signed Farm Entitlement Leases (valid through `subscription.ends_at` + grace period), signed permission snapshots (`policy_version`), and signed Revocation Lists (CRL). Paginated.
- **Push & signed relay**: device keeps a **signed outbox + relay outbox** of causally ordered operations (`op_id`, `depends_on`, `signature`). `POST /api/v1/sync/push` is idempotent by `op_id` and accepts relayed ops signed by other devices in the same organization (so a worker connecting first, or a supervisor carrying a zero-internet worker's ops, syncs cleanly).
- **Standardized peer-to-peer handoff (Android ↔ iOS)**: `"Sync with nearby worker"` generates an AEAD-encrypted Fountain-code **Animated QR** (`SF1:...`) for tasks, logs, prescriptions, leases, permissions, CRLs, and true zero-internet worker enrollment bundles, with QR-bootstrapped local Wi-Fi hotspot upgrade for photos and Farm Packs.
- **3-tier conflict & safety rules**: Physical field facts (Tier 1) are never silently dropped — conflicts/revocations go to Manager Quarantine and retroactive PHI collisions auto-quarantine harvest lots; administrative/structural edits (Tier 2) reject & roll back on permission/lock violations or save as Conflict Drafts on authorized concurrent edits; strictly online-only actions (Tier 3) are disabled offline.
- **Media**: compressed to WebP on capture, uploaded separately in the background via resumable chunked uploads; JSON ops sync first with a pending media placeholder.
- **Background**: sync on connectivity change, on app open, periodically via `workmanager`, and via manual "sync now" or nearby QR sync. Reference data synced as versioned bundles in the user's language.

## 9. Weather (free providers only)

Provider abstraction (`WeatherProvider` interface) so providers can be swapped. All three below are free, including for commercial use:

| Use | Provider | Terms |
|---|---|---|
| Forecast (hourly, ~10 days) | **MET Norway Locationforecast API** (primary) | Free incl. commercial, data CC BY 4.0. Requires attribution in the UI, an identifying `User-Agent`, caching (respect `Expires`/`If-Modified-Since`) and staying under ~20 req/s per app. |
| History & agro-climate (daily: temperature, rain, solar radiation, humidity, wind) | **NASA POWER API** | Free, public domain, global, designed for agriculture. |
| Optional later | **Self-hosted Open-Meteo** (open source, Docker) | Free code (AGPL) + open data; only server cost. Used if we outgrow MET Norway limits. The hosted Open-Meteo API is *not* used, because its free tier is non-commercial only. |

- Fetch per farm location (rounded coordinates so nearby farms share a cached response), hourly for forecasts, daily for history.
- Derived: growing degree days, chill hours, evapotranspiration (ET0) for irrigation, spray windows (wind/rain), frost/heat alerts, disease-risk models (e.g. leaf wetness hours for fungal risk).
- Each application/treatment log stores a weather snapshot.
- Attribution ("Weather data from MET Norway / NASA POWER") shown on weather screens.

## 10. Satellite imagery (decided: free Sentinel-2)

Two different needs, with different licensing:

1. **Basemap (pretty satellite picture under the map)** — Google Maps Platform Map Tiles API, Mapbox Satellite, Esri World Imagery or MapTiler. Google's terms do **not** allow extracting/analysing their imagery, only displaying it.
2. **Analysis (NDVI, crop health over time per field)** — needs multispectral data:
   - **Option A: Google Earth Engine** — Sentinel-2/Landsat processing in Google's cloud via API. Commercial use requires a paid Earth Engine plan (Google Cloud billing).
   - **Option B: Sentinel-2 directly** (free, open licence, 10 m resolution, ~5-day revisit) via Copernicus Data Space / AWS Open Data, processed by our own Python worker. Cheaper at scale, more work to build.
   - **Option C: commercial high-res** (Planet, Airbus) for sub-metre imagery as a premium package add-on later.

**Decision: Option B (Sentinel-2, free).** Basemap: Esri World Imagery or MapTiler satellite (display only, both have free tiers; final pick at implementation).

Pipeline: on schedule per field → fetch scenes with < X% cloud → clip to field polygon → compute indices → store stats + Cloud-Optimised GeoTIFF/PNG tiles in S3 → overlay on map, chart over time, alert on sudden drops → optionally open a health case.

**As built in Phase 5:**
- `imagery-worker/` is a small Python service (FastAPI, rasterio, shapely) in Docker. It finds Sentinel-2 L2A scenes with the Earth Search STAC API and reads only the pixels over the farm from the public cloud-optimised GeoTIFFs on AWS Open Data (no account). Copernicus Data Space is the backup source.
- Clouds, cloud shadows and snow are masked per pixel with the scene classification layer. An area with more than 20 % of its pixels masked is skipped for that date.
- Indices: NDVI, NDRE, NDWI (leaf water, Gao: NIR and SWIR) and EVI, for fields, blocks, sections and greenhouses (rows and single plants are smaller than a 10 m pixel).
- The app's `imagery:refresh` command (daily, queued per farm on a queue of its own) sends the farm's areas and outline to the worker. The first run fetches 12 months, in turns of under 10 minutes that each continue where the last one stopped; later runs look back 10 days. Only farms with the Satellite Imagery add-on are processed, with no scene limit.
- Overlays are PNGs clipped to the farm outline, kept on a private disk and served through an authorized route. The map shows them with an index switch and a date slider; the imagery page has a chart per area and a monthly table (the "Vegetation index" report).
- Weak spots: patches inside an area that are well below the rest of that area in the same image, outlined in red on the map for each index. A pixel counts when it is below the area's middle value by a fixed amount (NDVI 0.10, NDRE 0.05, NDWI and EVI 0.08) and by 1.5 times the area's own normal variation. Patches under 4 pixels (400 m²), thin strips along the edge, areas under about 2,000 m² and mostly bare areas are left out, and an area is judged without the areas drawn inside it. The map lists each spot's size, its value against the area's, and in how many of the last 5 clear images (60 days) it was already weak, with a link that opens a health case for the area. The numbers are in `config/imagery.php`. Images from the last 60 days that were stored before this existed are read again on the next refresh.
- Single plants are not detected: that needs pictures of a few centimetres per pixel (a drone). Decided 2026-12-22 to stay with the free images.
- Alert: when an area's NDVI in a new scene is more than 15 % below the average of its clear scenes in the previous 60 days (at least 2 scenes, average at least 0.2), owners, managers and the farm's doctors are notified, with a link that opens a health case for the area.

## 11. Internationalisation & RTL

- Languages: Arabic and English at launch, structure ready for more.
- UI strings: Laravel lang files for everything on the server; the React web app receives its `web` group through Inertia (one source of truth, no separate JS i18n library); Flutter `intl`/ARB (mobile).
- Automated checks: same keys and placeholders in both languages, Arabic values must contain Arabic, every key used in PHP/Blade/React exists in both, every panel page is rendered in both languages and scanned for raw keys, and Filament strings missing upstream are covered by overrides in `lang/vendor`.
- **Content translations** (catalogue, products, diseases) via `spatie/laravel-translatable` (jsonb columns `{ "en": "...", "ar": "..." }`).
- Arabic is always the default; the browser's language is not used (many phones are set to English). Users switch with a link or `?lang=`.
- RTL: `dir="rtl"` + Tailwind logical properties (`ms-`, `me-`, `ps-`…); Filament supports RTL; Flutter `Directionality` automatic.
- **Arabic is the default language** for the Yemen market.
- Currencies: YER and USD.
- Because connectivity is often limited, SMS alerts (in addition to push) and small sync payloads are priorities.
- Almarai, self-hosted in the web app and the admin panels (no font CDN), Hijri date display option, Arabic-Indic numerals option, per-user units (metric/imperial, feddan/dunam/hectare).

## 12. Reports & analytics

Reports and analytics are a main selling point, so data is captured from day one in a shape that can be analysed.

### 12.1 Two tiers

| Tier | Included in | Examples |
|---|---|---|
| **Standard reports** | Every base package | **Fertilizer effect on yield (limited, see 12.3)**; **disease spread (limited to 2 diseases)**; plant/land-unit history; tasks done vs planned; fertilizer & pesticide applications (incl. PHI/REI compliance); inventory stock & consumption; health cases by status/condition; harvest by block/variety/season; costs by activity; weather summary; worker activity. Date/farm/section filters, charts, PDF & Excel export, Arabic & English. |
| **Advanced Analytics add-on** (per farm) | Paid add-on | Everything in standard, with higher limits, plus: full fertilizer **effect analysis** (application → growth, health, fruit count, yield, per plant/row/variety, with control groups); yield per tree and per hectare, variance maps; **cost per kg** and profitability per block/crop; disease spread over time on the map and treatment effectiveness; NDVI vs yield and vs inputs; weather impact (GDD, chill hours, heat/frost) on yield; **yield forecasting**; water use efficiency; cross-farm **benchmarking** within an organisation; custom report builder; scheduled reports by email/WhatsApp-friendly PDF; raw data export / API. |

### 12.2 Architecture (as built in Phase 7)

```
 Farm records (harvests, sales, fertilizer, waterings, cases, costs, stock, weather, imagery)
        ▼
 SeasonFacts: one row per season, area and crop, worked out when a page is opened
        ▼
 One service per analysis (fertilizer effect, costs, yield, conditions, disease, farms, reports)
        ▼
 Web pages with charts · PDF and Excel · scheduled emails
```

- **No separate analytics tables and no Python worker.** The plan had an ETL into a star schema and a Python service. A farm has a few seasons, areas and crops, so the figures are worked out from the farm's own records in SQL and PHP each time. They are never out of date and there is nothing to rebuild or keep running. The empty `analytics` schema stays for a later store if volume asks for it.
- **Areas**: an analysis compares the areas harvests were recorded for. Harvests of trees go to the area the trees stand in. What was recorded for a larger place (fertilizer for a field, a cost of the whole farm) is divided by size, or by trees when a size is missing.
- **Fertilizer effect**: areas with the fertilizer against areas without it in the same season, so a good year does not pass for a good fertilizer. Given after the area's previous harvest (at most a year earlier) and up to the season's last. The add-on shows the likely range (95 %) and whether the difference may be chance, warns when two fertilizers always went to the same areas, and looks at whether more of it helped.
- **Soil and leaf tests**: each harvest is matched with the newest sample of the year before it, from the area itself or the closest place around it. The page compares areas within one season and shows which numbers go with more or less yield, and the yield where a number was low, suitable or high by the platform's ranges. The numbers can also be picked in own reports.
- **Forecast**: from the latest fruit count and measured fruit weight, else from earlier seasons with the newest counting most. The page says how far the same method was off in past seasons.
- **What Phase 7 uses from later changes**: per-member permissions, trees' own ages and sections sown with a crop and date of their own, qat cuts, doctors and engineers provided by the platform (they see only what their limit allows).
- **Exports**: Excel with `openspout`, PDF with mPDF, both in the reader's language.
- **Scheduled reports**: a saved report is emailed as a PDF on Sundays or on the first of the month. Each person gets it in their own language and with only the figures they may see.
- **Tenancy**: the same scoping and policies as the rest of the app.

### 12.3 Gating

- Laravel Pennant features: `reports.standard` (all packages), `analytics.advanced` (add-on), plus limits (fertilizers at a time, seasons back, diseases at a time).
- **Limits are data, not code**: each limit is a row in `package_features` / `addon_features`, so the platform admin can change them per package in the admin panel without a release.

| Feature | Base packages | Advanced Analytics add-on |
|---|---|---|
| Fertilizer effect on yield | Yield only (no growth/health metrics), block level (not per tree/row), current + previous season, up to 3 fertilizer products compared at a time | Yield + growth + health + fruit count, down to single tree/row, full history, unlimited products, control groups, statistical significance |
| Disease spread | Up to **2 diseases** at a time by week, which the farm can switch at any time | Unlimited diseases, the spread on the map week by week, healthy trees close to sick ones, and how cases ended after each treatment |
| Other add-on analyses | Not included (the page says what it would show) | All features in 12.1, except the public API, which comes with API access |

- Without the add-on, advanced pages say what they would show and link to the plans.
- Data is collected for every farm regardless of package, so a farm that buys the add-on later gets analysis on its full history immediately.

### 12.4 Data-quality rules that make analytics possible (enforced from Phase 0)

- Store every quantity in a **canonical unit** (kg, L, m, m², °C) plus the originally entered value and unit.
- All timestamps in UTC with the farm's timezone stored; every record linked to a **season**.
- Every cost-bearing action (application, task, purchase, labour) records its cost, so cost per kg works without re-entry.
- Catalogue-driven inputs (products, symptoms, conditions) instead of free text wherever possible.
- Append-only event history (never overwrite the past), with the audit log.

## 13. API & security

- REST API v1 (JSON:API-style resources), Sanctum tokens for mobile, OpenAPI docs via Scribe.
- Rate limits per tenant; per-package API access.
- Face ID and fingerprint sign-in with passkeys for every account, on the website now; the mobile app can use the same passkeys on the same domain.
- 2FA for owners/doctors, device management (revoke a lost phone), encrypted local DB on mobile (SQLCipher).
- Backups, GDPR-style data export per organisation.

## 14. Repository layout (monorepo)

```
/backend        Laravel 13 app (web app, Filament panels, API, sync)
/mobile         Flutter app
/imagery-worker Python service (only if Option B in §10)
/docs           architecture, ADRs, API docs
/infra          docker-compose, CI, deployment
```

## 15. Phased roadmap

| Phase | Scope |
|---|---|
| **0. Foundations** | Repo, Docker (local dev & testing), CI, Laravel + Postgres/PostGIS, tenancy, auth, roles, i18n/RTL skeleton, Filament admin + org panels. **Analytics groundwork**: canonical units, seasons, UUIDv7, sync_version, activity log, `analytics` schema skeleton, report engine skeleton, packages + add-ons model with Pennant flags. |
| **1. Farm & map** | Farms, land unit hierarchy, map drawing, plant placement (single, grid generator, import), plant cards, QR tags. |
| **2. Catalogue & operations** | Crops/varieties, products, inventory (including harvested crops: basic harvest logging and lots feed stock), equipment & maintenance, irrigation assets, tasks, plant events timeline, fertilization plans & applications. |
| **3. Health & doctor** | Knowledge base, symptom checker, cases, diagnoses, prescriptions, PHI harvest lock, follow-ups, doctor workspace. |
| **4. Fruit & harvest** | Fruit counts, sample fruit tracking, full harvest workflow on top of the Phase 2 harvest logging, yield reports. |
| **5. Weather & imagery** | Weather provider, alerts, GDD/ET0; satellite indices, map overlays, alerts. |
| **6. Billing & packages** | Packages, feature gating, per-farm subscriptions, invoices, manual payment approval. |
| **7. Advanced Analytics add-on** | Farm → Analytics: fertilizer effect, costs and profit, yield and forecast, weather and water, soil and leaf tests, disease, farm comparison, own reports with scheduled emails; PDF and Excel; a costs page in the organization panel; costs permissions. Worked out in the app itself, without the planned Python worker (12.2). |
| **8. Mobile app** | Flutter app for all roles except Platform Admin and platform-vetted engineers: encrypted Drift (SQLCipher) offline DB, signed carry-and-forward sync engine, Smart Farm Farm Packs (offline vector + Sentinel-2/orthophoto maps), standardized Animated QR + QR-bootstrapped local hotspot handoff (Android ↔ iOS), true zero-internet worker onboarding (`workers.manage`), tasks with offline GPS time checks, observations/photos, QR scan. See [PHASE_8_OFFLINE_MOBILE.md](PHASE_8_OFFLINE_MOBILE.md). |

**Standard reports ship with each phase** (e.g. Phase 2 ships inventory (including harvested-crop stock) and application reports, Phase 3 health reports, Phase 4 harvest reports), not all at the end.

**Worker web access removed.** Workers access the system exclusively through the Phase 8 offline mobile app; web login, passkey web login, Filament panels, and web routes are blocked for worker memberships. Non-worker roles (Owners, Managers, Supervisors, in-house Engineers, Viewers) continue using the web app and will also have the offline mobile app in Phase 8. The groundwork Phase 8 needs (UUIDv7 keys, `sync_version` on every write, soft deletes) is already in place.

**Time spent on tasks (planned for Phase 8, not built).** The web app records when each worker marks their part of a task done, but no start time or duration, because a start button alone is easy to inflate. In the mobile app, time spent comes from location checks that work offline:
- At sync the phone downloads the worker's tasks and the shapes of their places (sections, rows, irrigation equipment such as pumps). A task can then link to several places, not only one section.
- Start and Done each take one GPS reading (no all-day tracking) and are checked on the phone: inside a section, within a few metres of a row, within a set distance of a point such as a pump. The allowed distance grows with the reading's accuracy.
- A task with several places needs a reading near each. When a worker starts many tasks at once, each task's clock starts when they are first at one of its places.
- The phone stores the device time and the time since boot (which can't be changed), and Android reports fake-location apps. The server re-checks everything on sync.
- Doubtful records (outside the place, clock mismatch, fake location, weak GPS) are flagged for the supervisor, not rejected. Time spent = Done minus Start, counted only when both readings passed.

(Billing can move earlier if you want paying pilots sooner. The mobile app was moved to the last phase at the owner's request.)

## 16. Decisions so far

| Question | Decision |
|---|---|
| Organisations | Both single farms and multi-farm organisations. |
| Knowledge base | Global + per organisation. |
| Agricultural doctor | One home organisation, can consult for others. |
| Integrations now | Weather, image upload, satellite imagery. |
| Reports & analytics | Standard reports in every package; Advanced Analytics as a per-farm add-on. |
| Hosting | Deferred until launch; development and testing locally with Docker. |
| Weather | Free only: MET Norway (forecast) + NASA POWER (history), self-hosted Open-Meteo as fallback. |
| Satellite analysis | Free Sentinel-2 with own processing worker. |
| Phase 5 weather | Forecast hourly and history daily per rounded location; alerts for frost, heat, wind, heavy rain and fungal risk with per-crop limits a manager can change; GDD per crop from the season start; water need = ET0 × Kc (advice only); spray windows; weather snapshot on fertilizer and treatment records. Weather is in every package. |
| Phase 5 imagery | Sentinel-2 from AWS (Earth Search), Copernicus as backup; NDVI, NDRE, NDWI, EVI per field, block, section and greenhouse; skip an area above 20 % cloud; 12-month backfill; NDVI drop alert above 15 %; behind the Satellite Imagery add-on. |
| Soil, water and leaf tests | In every package; lab name optional and no file uploads; the platform admin sets low and high ranges for everyone, with no defaults. Built in four steps: records and ranges, then sampling tasks and requests between doctor and engineer, then amounts suggested for the fertilizer plan (a person accepts each line), then map and reports. |
| Farm shapes | Farms and areas are freehand polygons of any shape: draw point by point or freehand, round corners with Smooth corners, and draw, edit or import the farm outline. |
| Languages | Arabic (default) + English, RTL. |
| Billing | Per farm, feature packages, manual payments approved by platform admin. Phase 6: YER only; one free trial per farm (length set by the admin, only the admin can grant another); grace period then read-only; reminders 14/7/1 days before the end; prorated upgrades and add-ons, downgrades at renewal; payment instructions, trial length and package limits edited by the platform admin. |
| Crops at launch | 7 fruits + 5 vegetables + coffee and qat, more by package. |
| Tenancy | One shared database for all customers. |
| Repository | `smart-farm`, private, monorepo. |
| Advanced Analytics | All proposed analyses are in the add-on. Wages, water and diesel are typed in on a costs page; no wage calculation. Costs and profit are seen by the owner and farm managers unless the owner changes it for a member. Base packages: fertilizer effect on yield by area for the current and previous season with 3 fertilizers at a time, and 2 diseases at a time that can be switched at any time. |
| Phase 8 offline mobile app | For all roles except Platform Admin and platform-vetted engineers (online-only in `/doctor` and `/engineer`); org staff engineers use the offline app. Workers are offline-mobile-only (web access removed). Offline lease matches paid subscription end date (+ grace). True zero-internet worker onboarding via Owner/Manager (`workers.manage` scoped to worker role/permissions) with one-time signed enrollment bundle + 6-digit PIN + Activation Receipt QR. Standardized cross-platform (Android ↔ iOS from Day 1) Animated QR (`SF1:...`, AEAD encrypted) + QR-bootstrapped local Wi-Fi hotspot for photos/Farm Packs. Smart Farm–owned Farm Packs (vector + Sentinel-2/orthophoto). 3-tier sync rules: physical field facts quarantined on conflict/revocation (PHI violations auto-quarantine harvest lots); administrative/structural edits rejected & rolled back on permission/lock violations or saved as Conflict Drafts on authorized concurrent edits. Full spec in [PHASE_8_OFFLINE_MOBILE.md](PHASE_8_OFFLINE_MOBILE.md). |
| Market / hosting | Yemen, no data residency requirement. |

## 17. Open questions

None at the moment. Phase 8 offline mobile app decisions are finalized in [PHASE_8_OFFLINE_MOBILE.md](PHASE_8_OFFLINE_MOBILE.md).
