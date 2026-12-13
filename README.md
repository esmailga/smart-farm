# Smart Farm

A multi-tenant SaaS platform for farm management: from fertilizer effects on each plant down to a single fruit on each tree, with an agricultural doctor workflow, an offline-first worker mobile app, weather and satellite imagery, and full Arabic/RTL support.

Status: planning. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Planned layout

```
/backend         Laravel 13 app (web app, Filament panels, API, sync)
/mobile          Flutter app
/imagery-worker  Python Sentinel-2 processing service
/docs            architecture, decisions, API docs
/infra           docker-compose, CI, deployment
```
