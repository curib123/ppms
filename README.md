# PPMS — Production Process Monitoring & Traceability System

PPMS is a record-driven web application and REST backend for production records and material traceability. **A valid personnel submission becomes official immediately after server validation and atomic commit.** Lots, balances and genealogy are derived from those records. Document review and quality assurance are optional, independent layers: neither delays posting, and a lot that nobody inspected is usable. Only an explicit QA hold, a hold that followed a failed inspection, or a rejection stops a lot being consumed.

**Stack:** CodeIgniter 4 · PHP 8.2+ · MySQL 8/InnoDB · Shield · Bootstrap 5 · DataTables · Chart.js · Tom Select · Cytoscape.js.

## What it does

- **Production records.** A visual form/process builder, versioned templates, grouped and multiple tables, defaults, conditional fields, safe calculations, draft recovery and document entry/print views. The source catalog holds **26 forms**, reproduced from the supplied Word documents as **49 paper sheets** with 46 tables, 522 header/table fields and 38 calculations. PPM-005 and PPM-006 are reserved and not in use: raw peanut sorting (PPM-004) goes directly to final roasting (PPM-007).
- **Traceability.** Every lot, its remaining quantity, the record that made it, its availability and its inspection status, with forward and backward genealogy. Balances are never typed in; each is what the submitted records and controlled reversals add up to.
- **Quality assurance (optional).** One page, three sections: **Specifications** (versioned criteria, limits and units), **Optional inspections** (QA inspects any lot made by a submitted record; the record's material information is retrieved, not retyped) and **Corrective actions** (linked to records, lots or inspections, with an owner, a target date and full history). Holds and rejections are enforced; a missing or pending inspection never is.
- **Document review (optional).** Evaluation, checking and approval by their own roles, bound to the record version, independent of quality assurance and of posting.
- **Reports and exports.** Controlled PR-003 monthly summaries; material balance, yield, quality and review reports; native XLSX/PDF exports.
- **Users, roles and system administration.** Accounts, department assignments, controlled role groups, master-data archiving, audit history.
- **API and synchronization.** Bearer-token REST API and a permission-scoped invalidation/refetch feed for registered devices.

All of it shares one black, white and red interface with light and dark modes, responsive navigation, and the same searchable server-side tables, filters and dialogs.

## Simplified from earlier releases

Three modules repeated what production records already hold. They were removed; their data was kept.

| Retired | Now |
| --- | --- |
| Inventory & quality | Lots are browsed on **Traceability**; holds and inspections are in **Quality assurance**. |
| Stock operations (transfers, adjustments, wastage, reservations) | Balances change only through submitted records and controlled reversals. |
| Dispatch & recalls | Trace a lot forward, then hold or reject it, optionally with every lot made from it. |

The retired pages and API routes answer 404. See [Simplified architecture](docs/IMPLEMENTATION.md#simplified-architecture) for what was removed and kept.

## Verification status

The simplified system was verified on a clean disposable MySQL 8.4 database: PHP lint and domain tests, all ten MySQL integration commands (posting, forms, optional quality assurance, synchronization, concurrency, operational reports, reviews, amendments, passwords, scoped sync), JavaScript syntax checks and the Chromium browser acceptance suite (46 of 46 scenarios). [ACCEPTANCE.md](docs/ACCEPTANCE.md) records the criteria, the measured results and the remaining gaps. **This pass has not yet been through GitHub Actions**, and no deployment or plant sign-off is claimed; earlier CI evidence in that file belongs to the previous architecture. Manufacturing rules still require authorized plant decisions and validation. No Flutter application or production deployment is included.

## Upgrading an installation

Back up the database, then run `php spark migrate --all` before serving the updated application. The one new migration is additive: it adds an inspection result and findings, lets an inspection exist without a specification, and lets a corrective action link to a record. Nothing is dropped, and earlier stock, shipment and recall history stays in the database.

Two behaviours change and need a plant decision:

- **A new lot is usable unless QA holds it.** Output mappings with the `pending` or `released` release policy both start available. A plant that relied on `pending` as a quarantine must switch those mappings to the new explicit **`held`** policy.
- **Reversing a record needs `ppm.reverse`** in addition to `ppm.amend`; administrators hold it by default. The permissions for stock, adjustment, dispatch and recall no longer exist.

API clients: `inventory`, `stock/*`, `shipments` and `recalls` are gone; use `lots` and `quality/lots/{id}/status`. Review requests must still include the current record `version`. New passwords use 12–72 UTF-8 bytes with the shipped bcrypt configuration.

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

In **Forms & configuration**, review the relevant source template, fields, units and process mappings, then publish its verified revision. Seeded templates remain drafts and do not create lots until their material mappings are verified. Publish a specification only for a material that QA will actually inspect. Setup, API contracts, tests and recovery procedures are documented in the [implementation guide](docs/IMPLEMENTATION.md).
