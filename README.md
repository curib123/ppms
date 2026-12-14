# PK-PPMTS - Peanut Kisses Production Process Monitoring & Traceability System

PPMS is a record-driven web application and REST backend for production records and material traceability. **A valid personnel submission becomes official immediately after server validation and atomic commit.** Lots, balances and genealogy are derived from those records. Document review is an optional, independent layer that never delays posting. A new lot is usable at once.

**Stack:** CodeIgniter 4 · PHP 8.2+ · MySQL 8/InnoDB · Shield · Bootstrap 5 · DataTables · Chart.js · Tom Select · Cytoscape.js.

## What it does

- **Production records.** A visual form/process builder, versioned templates, grouped and multiple tables, defaults, conditional fields, safe calculations, draft recovery and document entry/print views. The source catalog holds **26 forms**, reproduced from the supplied Word documents as **49 paper sheets** with 46 tables, 522 header/table fields and 38 calculations. PPM-005 and PPM-006 are reserved and not in use: raw peanut sorting (PPM-004) goes directly to final roasting (PPM-007).
- **Traceability.** Every lot, its remaining quantity, the record that made it and its availability, with forward and backward genealogy. Balances are never typed in; each is what the submitted records and controlled reversals add up to.
- **Document review (optional).** Evaluation, checking and approval by their own roles, bound to the record version, independent of posting.
- **Reports and exports.** Controlled PR-003 monthly summaries; material balance, yield and review reports; native XLSX/PDF exports.
- **Users, roles and system administration.** Administrators manage accounts, department assignments and database-backed roles. Role changes and master-data updates are recorded in audit history.
- **API and synchronization.** Bearer-token REST API and a permission-scoped invalidation/refetch feed for registered devices.

All of it shares one black, white and red interface with light and dark modes, responsive navigation, and consistent tables, filters and dialogs. **New record** opens a searchable form chooser. Reviews, amendments, controlled reversals, archive reasons, report exports and audit details open in focused dialogs. Worksheets and builders keep their full-page workspace. Desktop page search supports Ctrl/Cmd+K; mobile navigation and dialogs support keyboard focus and Escape.

## Simplified from earlier releases

Modules that repeated production records, and quality assurance, were removed; their data was kept.

| Retired | Now |
| --- | --- |
| Inventory | Lots are browsed on **Traceability**. |
| Stock operations (transfers, adjustments, wastage, reservations) | Balances change only through submitted records and controlled reversals. |
| Dispatch & recalls | Trace a lot forward to list everything made from it. |
| Quality assurance (specifications, inspections, holds, corrective actions) | Nothing replaces it. Lots already held or rejected stay blocked. |

The retired pages and API routes answer 404. See [Simplified architecture](docs/IMPLEMENTATION.md#simplified-architecture) for what was removed and kept.

## Verification status

The supplied `initial` commit (`03f8184`) introduced modal editors for accounts, master data and roles, plus dialogs for synchronization conflicts and lot details. Its [GitHub Actions run](https://github.com/curib123/ppms/actions/runs/48439349740) passed installation, PHP lint, domain tests, JavaScript syntax, all ten MySQL integration commands and encrypted backup/restore. Browser acceptance passed **42 of 44 scenarios**; two failures showed that editing a person or master record lost the table's search filter.

The initial editor repair (`64f4a59`) preserves table search and pagination after editor saves, keeps AJAX errors recoverable and asks administrators to sign in again when they change an assigned role's access. Its [full GitHub Actions run](https://github.com/curib123/ppms/actions/runs/48441382195) passed PHP/domain/form/graph checks, JavaScript syntax, all ten MySQL 8.4 integration commands, encrypted backup/restore and **45 of 45 browser scenarios**. See [ACCEPTANCE.md](docs/ACCEPTANCE.md) for the subsequent modal/navigation refinement and its measured verification. Earlier acceptance results remain dated historical evidence. No production deployment or plant sign-off is claimed; manufacturing rules still require authorized plant decisions and validation.

## Mobile app

The [Flutter app](mobile/README.md) lets Production Personnel prepare worksheets, save drafts offline, queue submissions and browse production records on Android and iOS.

## Upgrading an installation

Back up the database, then run `php spark migrate --all` before serving the updated application. No migration drops anything: earlier stock, shipment, recall, inspection and corrective-action history stays in the database.

These behaviours change and need a plant decision:

- **Every new lot is usable.** Nothing in the application can place or release a hold. Output mappings that used `held` now make available lots. A plant that must clear material before use needs a control outside PPMS.
- **Existing holds and rejections are permanent.** Production still refuses those lots. Check for them before upgrading and release the ones that should be usable.
- **Reversing a record needs `ppm.reverse`** in addition to `ppm.amend`; administrators hold it by default. The permissions for stock, adjustment, dispatch and recall no longer exist.

API clients: `inventory`, `stock/*`, `shipments`, `recalls` and `quality/*` are gone; use `lots`. Lot responses no longer carry `inspection_status`. Review requests must still include the current record `version`. New passwords use 12–72 UTF-8 bytes with the shipped bcrypt configuration.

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

In **Forms & configuration**, review the relevant source template, fields, units and process mappings, then publish its verified revision. Seeded templates remain drafts and do not create lots until their material mappings are verified. Setup, API contracts, tests and recovery procedures are documented in the [implementation guide](docs/IMPLEMENTATION.md).
