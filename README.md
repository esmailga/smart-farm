# Smart Farm

A multi-tenant SaaS platform for farm management: from fertilizer effects on each plant down to a single fruit on each tree, with an agricultural doctor workflow, an offline-first worker mobile app, weather and satellite imagery, reports and analytics, and full Arabic/RTL support.

- Plan and architecture: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md)
- Phase 8 offline mobile app & sync spec: [docs/PHASE_8_OFFLINE_MOBILE.md](docs/PHASE_8_OFFLINE_MOBILE.md)
- Backend code layout and rules: [backend/README.md](backend/README.md)

## Status

Phases 0 to 7 are built. Phase 7 (advanced analytics): fertilizer effect, costs and profit, yield and forecast, weather and water, soil and leaf tests, disease spread, farm comparison and saved reports sent by email, with a costs page for wages, water and diesel. Phase 6 (billing): per-farm plans in YER, invoices with PDFs, payments recorded by owners with a receipt photo and approved by the platform admin, renewals and plan changes, a free trial for every farm, reminders, a grace period and read-only farms after that, and billing settings for the platform admin.

Phase 0 (foundations): Laravel 13 + PostgreSQL/PostGIS, single-database multi-tenancy, roles and permissions, Arabic/English with RTL, platform admin and organization panels (Filament 5), packages, add-ons and feature limits, manual subscription approval, full activity log, units of measure, seasons and the reports/analytics groundwork.

## Local development (Docker)

Requirements: Docker with Compose.

```bash
cp backend/.env.example backend/.env
docker compose build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose up -d
docker compose exec app php artisan migrate --seed
docker compose exec app php artisan storage:link
```

`storage:link` makes the uploaded pictures of crops, symptoms and diseases show in the browser. A live server needs it once too: `php artisan storage:link` in `backend/`.

Links for forgotten passwords go out by email, so a live server needs a mail account in the `MAIL_*` settings of `.env`. With `MAIL_MAILER=log`, mail is only written to the log.

Open:

| URL | What |
|---|---|
| http://localhost:8000 | Web app |
| http://localhost:8000/admin | Platform administration |
| http://localhost:8000/org | Organization panel |
| http://localhost:8000/doctor | Doctor panel |
| http://localhost:8000/engineer | Engineer panel |
| http://localhost:8025 | Mailpit (outgoing emails) |

Demo accounts (local only, created by `DemoSeeder`): `admin@example.test` / `password` (platform admin), `owner@example.test` / `password` (owner of the demo organization), `doctor@example.test` / `password` (agricultural doctor) and `engineer@example.test` / `password` (agricultural engineer). The platform provides the doctor and the engineer to the demo organization, so the doctor and engineer panels open for them.

To fill every module with sample data, run `docker compose exec app php artisan db:seed --class=SampleDataSeeder`.

Switch language with the link in the page, or add `?lang=en` / `?lang=ar` to any URL. Arabic is the default.

## Tests

```bash
docker compose exec app php artisan test     # PHP tests (run in Arabic and English)
docker compose exec vite npm run typecheck   # TypeScript
docker compose exec app vendor/bin/pint      # code style
```

The test suite checks, among others: tenant isolation, permissions per organization, package limits, translations (same keys, same placeholders, real Arabic in both PHP and React), and that every admin and organization page renders in both languages without raw translation keys.

## Layout

```
backend/   Laravel app (web app, Filament panels, API)
docs/      architecture and decisions
mobile/    Flutter app (Phase 8, the last phase)
```
