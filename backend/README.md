# Smart Farm backend

Laravel 13 application: web app (Inertia + React), Filament admin panels, API and (later) the mobile sync API.
See the [root README](../README.md) for setup and [docs/ARCHITECTURE.md](../docs/ARCHITECTURE.md) for the design.

## Code layout

```
app/Domains/
  Access/      roles, permissions, AccessManager, base policies
  Billing/     features, packages, add-ons, subscriptions, Entitlements, manual approval
  Farms/       farms, seasons, policies
  Reference/   units of measure and UnitConverter
  Reports/     report engine (Report, ReportRegistry, ReportRunner) and report definitions
  Tenancy/     Organization (tenant), Membership, BelongsToOrganization scoping
app/Filament/
  Admin/       platform administration panel (/admin)
  Org/         organization panel (/org/{organization})
resources/js/  React web app (Inertia)
lang/{ar,en}/  every user-facing string, in both languages
lang/vendor/   Arabic strings Filament is missing upstream
```

## Rules that keep data safe and reports possible

- Tenant-owned models use `BelongsToOrganization`: scoped to the current organization, stamped on create, and creating without an organization throws.
- Synced / reported models use `HasSyncVersion` (global `sync_version_seq`) and `LogsAllActivity`.
- Quantities are stored with `UnitConverter`: the value and unit as entered, plus the value in the canonical unit.
- New UI text goes in **both** `lang/ar` and `lang/en`. The test suite fails on any missing key, placeholder mismatch, untranslated Arabic, or raw key visible on a page.
