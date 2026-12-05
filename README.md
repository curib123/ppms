# PPMS — Production Process Monitoring & Traceability System

PPMS implements the PPMTS v1.2 web application and REST backend for production records, material genealogy, inventory, quality, reporting and administration. **A valid personnel submission becomes official immediately after server validation and atomic commit.** Optional document reviews do not delay posting; material quality controls remain independent.

**Stack:** CodeIgniter 4 · PHP 8.2+ · MySQL 8/InnoDB · Shield · Bootstrap 5 · DataTables · Chart.js · Tom Select · Cytoscape.js.

## Implemented scope

- A shared black, white and red interface with light/dark modes, responsive navigation, searchable tables, filters and reference dropdowns.
- A visual form/process builder, versioned templates, grouped and multiple tables, defaults, conditional fields, safe calculations, draft recovery and document entry/print views.
- A source catalog of **26 forms**, reproduced from the supplied Word documents as **49 paper sheets** with 46 tables, 522 header/table fields and 38 calculations. Each is filled in on screen and printed in its source layout. PPM-005 and PPM-006 are reserved and not in use: raw peanut sorting (PPM-004) goes directly to final roasting (PPM-007).
- Atomic production posting, exact decimal quantities, lot codes, genealogy, inventory movements, reservations, multi-line dispatch, recall investigations and follow-up actions.
- Versioned quality specifications, inspections, corrective actions, controlled review roles, account/department administration and master-data archiving.
- Controlled PR-003 monthly summaries, inventory/yield/quality/review reports, native XLSX/PDF exports, device registration and permission-scoped synchronization.

## Verification status

The web/backend implementation passed the [complete verification run](https://github.com/curib123/ppms/actions/runs/47026605993) at runtime commit `4c88bd0`: PHP/domain checks, all MySQL integration suites, concurrent stock consumption, operational reports, encrypted backup/restore, and **all 19 Chromium browser acceptance scenarios**. [PR #6](https://github.com/curib123/ppms/pull/6) fixes normalized amendment history, password byte limits and equivalent resets, report source ordering, draft recovery across reload/storage failures, rejected configuration recovery and personnel synchronization refreshes. The earlier recall containment, version-bound review and restricted inventory-refresh regressions also passed again.

When upgrading an existing installation, run `php spark migrate --all` before serving the updated application. Review API requests must include the current record `version`; historical reviews remain visible but do not approve unverified current content. This correction pass adds no new migration. With the shipped bcrypt configuration, new passwords use 12–72 UTF-8 bytes; a reset must differ from the effective current credential. Existing login verification remains compatible.

See [acceptance evidence and remaining gates](docs/ACCEPTANCE.md) before treating this as a release. Manufacturing rules still require authorized plant decisions and validation. No Flutter application or production deployment is included.

## Quick start

Use an empty development database and the prerequisites in the [implementation guide](docs/IMPLEMENTATION.md).

```sh
composer install
cp .env.example .env
# Configure database credentials and app.baseURL in .env before continuing.
php spark migrate --all
php spark db:seed PpmCatalogSeeder
npm ci --no-audit --no-fund --ignore-scripts
node tools/vendor-assets.mjs
```

Set `PPMS_USER_PASSWORD` securely for the initial administrator, run `php spark ppm:user admin@example.com admin admin`, then remove that environment variable. Start local development with `php spark serve`. Public registration is disabled.

In **Forms & configuration**, review the relevant source template, fields, units and process mappings, then publish its verified revision. Seeded templates remain drafts and do not automatically post stock. Setup, API contracts, tests and recovery procedures are documented in the [implementation guide](docs/IMPLEMENTATION.md).
