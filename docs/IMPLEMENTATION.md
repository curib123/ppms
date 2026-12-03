# PPMS web/backend implementation

## Scope and current evidence

This repository implements the PPMTS v1.2 web and REST backend. Flutter is excluded. A valid personnel submission becomes official after successful server validation and atomic commit; optional document evaluation, checking and approval are follow-up actions. Independent material inspections, holds and release rules still govern stock use.

The [complete CI run](https://github.com/curib123/ppms/actions/runs/47026605993) for runtime commit `4c88bd03a6c10fb71f2fe7043f7c99ad3178c7fc` passed PHP/domain checks, all MySQL suites, encrypted backup/restore and all 19 browser acceptance scenarios. Earlier visual/output checks covered the desktop light/dark dashboard, document builder, mobile document entry and native PDF/Excel samples. [ACCEPTANCE.md](ACCEPTANCE.md) records the exact evidence and remaining plant configuration decisions. No production deployment or operator sign-off is claimed.

## Runtime and setup

Use PHP 8.2+, Composer, MySQL 8/InnoDB and Node/npm for frontend assets and browser tests. Enable PHP `intl`, `mbstring`, `mysqli`, `bcmath`, `gd`, `zip`, `dom`, OpenSSL and the XML extensions required by PhpSpreadsheet and mPDF. CI uses PHP 8.3 and MySQL 8.4. Assets are served locally after installation; the application is designed for LAN use.

1. Create an empty development database and a dedicated application database user.
2. Run `composer install`. Its post-autoload script creates the standard CodeIgniter scaffold while preserving PPMS files. Run `php tools/bootstrap.php` if Composer scripts were disabled.
3. Copy `.env.example` to `.env`; configure database credentials and `app.baseURL`. Keep session CSRF protection enabled and `.env` outside version control.
4. Run `php spark migrate --all`, then `php spark db:seed PpmCatalogSeeder`.
5. Run `npm ci --no-audit --no-fund --ignore-scripts` and `node tools/vendor-assets.mjs`. The locked npm dependencies and Composer lockfile pin the frontend and PHP packages used by CI. Bootstrap, DataTables, Chart.js, Tom Select and Cytoscape assets are copied locally. `php tools/assets.php` is an alternative asset installer.
6. Set `PPMS_USER_PASSWORD` securely, run `php spark ppm:user admin@example.com admin admin`, then remove that environment variable. For a personnel account, supply its department ID: `php spark ppm:user operator@example.com operator personnel 1`. There is no public registration.
7. Use `php spark serve` for development. A deployed server requires HTTPS, production mode, secure session cookies, an isolated `public/` document root and writable-directory permissions appropriate to its service account.
8. Configure active departments, materials, locations and users. Verify and publish the necessary form revisions, process mappings, report mappings and QA specifications before plant use.

The default installation is for one plant. Production records are department-scoped; authorized genealogy and inventory access spans the plant. Keep operational documents, production exports, credentials and personnel data out of Git and test fixtures.

## Centralized interface and application structure

The shared layout uses a black, white and red palette with persistent light/dark modes. Common navigation, search/filter controls, server-side DataTables, searchable reference selectors, feedback messages and action styles are reused across features. Chart.js supplies dashboard visualizations; Cytoscape supplies genealogy visualization alongside a list view. Production documents support grouped tables, responsive entry, zoom, fullscreen, local draft recovery and printing.

| Responsibility | Shared implementation |
| --- | --- |
| Template validation, visibility, defaults and calculations | `app/Modules/Forms/Schema.php`, `Formula.php`, `ConfigurationService.php` |
| Drafts, official posting, corrections and optional reviews | `app/Modules/Production/` |
| Stock, genealogy, shipments and recall follow-up | `app/Modules/Inventory/`, `Traceability/`, `Distribution/` |
| Specifications, inspections, corrective actions and account/master administration | `app/Modules/Quality/`, `Administration/` |
| Data queries, controlled summaries, operational reports and native exports | `app/Modules/Reporting/` |
| Device lifecycle, ordered synchronization and conflicts | `app/Modules/Synchronization/` |
| Shared UI, form builder and document runtime | `public/assets/ui.js`, `builder.js`, `document.js`, `ppm.css`; `app/Views/ppm/` |

Web and API controllers call the same domain services. Database constraints, current permissions and server validation remain authoritative; browser calculations and hidden inputs do not authorize stock movements.

## Forms, source catalog and production mappings

### Template lifecycle

The extracted source catalog contains **29 draft templates: 28 PPM documents and PI-001, with 45 repeatable tables, 472 header/table fields and 27 summaries**. `app/Database/Seeds/source-forms.json` preserves source identifiers, controlled metadata, grouped headings and a condensed merged-cell reference layout. Repeated blank paper rows are compressed. Private filled-in product/personnel content is not a manufacturing configuration supplied by the seed.

The seeder adds an unseen schema as a draft and leaves existing published revisions and historical records intact. A document controller can create, modify, validate, publish and archive templates through the visual builder. Published revisions remain the reference for records created from them. Stock mappings are deliberately empty in the source drafts until verified.

When template or report configuration fails server validation, the editor restores the submitted metadata and definitions so the invalid value can be corrected without recreating other edits. Failed JSON stays available for correction without being treated as a valid published definition.

Schemas support header fields, a legacy `columns` table named `main`, additional `tables`, and summaries. Tables have keys, labels, grouped columns and row limits. Fields support widths, header spans, references, timestamps, scalar/default tokens (`$today`, `$now`, `$user`), conditional visibility and derived values. Legacy single-table schemas and `rows` payloads remain supported.

Arithmetic uses a bounded decimal parser, not evaluated code. Formula dependencies and visibility conditions are validated; circular references, invalid expressions and division by zero are rejected. The server recomputes derived values and summaries, discards values in inactive conditional fields, checks required visible fields and enforces row limits on submission. A document is limited to 500 total rows and a 2 MB payload. Active references are required for new selections; unchanged historical references remain readable.

### Posting rules

Each repeatable row is a separate production event. A mapping identifies its table and fields. Inputs need an existing lot reference and measured quantity; outputs need a measured quantity and either a code field or an approved generated-code rule. An explicit decimal `quantity_factor` converts an approved source unit into the material's base unit; no conversion is inferred from a label. Generated codes use a transactional counter with configured prefix, date format and digit width.

Mappings may use a location reference, otherwise `MAIN` storage is used. Reservations reduce usable stock. All inputs in one row contribute to each output in that row, so independent allocations belong in separate rows. Supplier lot codes and internal UUIDs are separate identifiers. Rework creates a new lot. Monitoring-only forms may have no stock mappings.

Posting validates current stock, release/expiry status, current QA requirements, active output materials and code uniqueness inside one transaction. A current specification requiring inspection forces a new output lot to pending QA even if a mapping requested immediate release. Consumption requires the current applicable inspection and corrective-action rules to permit release. Optional document review does not replace these checks.

### Corrections and history

Draft updates use optimistic versions. Official non-stock amendments require a reason and current version; stock/genealogy fields and their formula or condition dependencies cannot be edited around the ledger. The server recalculates affected derived values. Reversal is a compensating transaction for eligible intact output stock, with downstream consumption, shipment, reservations and incompatible movements checked first. Reversed output lot identities are retired; original events, genealogy and audit history remain visible. Cases that cannot be safely reversed require an authorized investigation.

Amendment history is the complete difference between the original record and its final normalized values. It retains dependent fields cleared by visibility rules, recalculated header/row values and before/after summaries. A request that changes no final value is rejected without incrementing the record version or creating a successful operation receipt.

Optional review actions also require the viewed record's current `version`. The server rejects stale reviews and stores `record_version` with each action. The pending queue follows the latest reviewed/approved/correction-requested decision on that version; notes and intermediate evaluations/checks do not clear a correction request. An amendment returns the record to the pending queue. Historical reviews without a recorded version remain visible as history but do not approve current content. Apply migrations with `php spark migrate --all` before deploying this contract change; existing API review clients must send `version`.

## Quality, administration, distribution and traceability

- **Quality:** publish immutable, effective specification revisions with numeric limits or accepted choices; inspections bind to their exact specification revision. Failed checks hold material. Corrective actions move through assigned, resolved and independently verified stages; open actions block release/consumption. Verifying an action does not automatically release a lot. Manufacturing limits and shelf-life policies must be configured from authorized sources.
- **Administration:** create and maintain users, department assignments and controlled role groups; deactivate accounts and archive master data through version-checked operations. Historical references are retained, active selectors exclude archived items, and protection prevents removal of the last administrator. Dedicated permissions distinguish evaluation, checking and approval.
- **Inventory and distribution:** location balances, immutable movements, transfers, reservations, wastage, authorized adjustments, multi-line shipments and reconciliation. Recall investigations preserve descendant/customer snapshots, case history and explicit hold/follow-up actions. The application does not send customer communications automatically.

A recall hold traverses the current descendant graph under the plant lock and holds all eligible affected lots, including lots created since the original investigation. The original lot/shipment snapshot stays unchanged. Each hold records its graph revision, affected membership, changed-lot count, and exact additional-lot/shipment counts; additional ID samples are limited to 200, while the complete affected-lot set retains the existing 100,000-lot traversal limit. The recall screen identifies scope added since the snapshot so QA can investigate newly affected distribution before recording containment.
- **Genealogy:** iterative breadth-first traversal with a visited set, bounded node/edge pages, forward/backward traces and Kahn cycle auditing. Default pages contain 100 nodes, with a 500-node maximum. Opaque trace cursors bind to user and graph revision, expire and may only be advanced once; restart after invalidation.

New passwords and replacements use one policy shared by administration, the API and CLI provisioning: at least 12 UTF-8 bytes and no more than the configured hasher supports (72 bytes with the shipped bcrypt configuration; the application's 256-byte ceiling remains for other explicitly configured hashers). Invalid UTF-8 and null bytes are rejected. The UI checks bytes without truncating pasted values. Existing credentials retain their original verification behavior; no hash migration is performed. A nonempty replacement that verifies against the existing hash is rejected as the same effective password, including the 72-byte prefix of a legacy long bcrypt credential. Leave an update password empty to retain it, or use a distinct compliant replacement.

## Reporting and exports

Reports enforce the same permissions and department scope as their source records. Native XLSX and PDF exports use PhpSpreadsheet and mPDF; decimal values and identifiers are preserved without treating user text as spreadsheet formulas. The document view also supports browser printing.

### Controlled PR-003 summaries

Egg Preparation, Forming and Baking summaries retain the supplied workbook headings, document/revision/series identifiers and source-document references. All three supplied workbooks identify **1 April 2021** as their effectivity date (Excel serial `44287`); the earlier hardcoded 1 May date has been corrected.

Versioned report mappings identify exact published form revisions, header/table/summary fields, aggregation (`SUM`, `COUNT`, `DISTINCT`, `TEXT`) and any approved conversion factor. Configure and publish verified mappings. Unmapped or unobserved values remain blank, rather than representing a measured zero. Distinct/text columns do not receive invented monthly totals. The original numeric monthly totals are retained where applicable.

The report builder applies field-loading responses only to the revision and section still selected. New sources inherit the metric's aggregation type, and publication waits for the current source fields to finish loading.

### Operational reports

| Report | Measures and interpretation |
| --- | --- |
| Inventory movements & balances | Opening and closing balance by lot/location/material/unit, production receipts and consumption, transfers, adjustments/opening entries, wastage, dispatch and reversals; current ledger reconciliation. |
| Material flows & production yield | Active official events with input/output quantities by material and unit. A yield percentage is calculated only for comparable input/output of the same material; cross-material recipe yield needs an approved definition. |
| Quality checks & deviations | Specification revision, criterion, measurement, outcome, disposition, quality changes and corrective-action history. A later passing check does not erase earlier failures. |
| Document review activity | Optional evaluation/check/approval actions and reviewer history, including the record's current status. The activity date is distinct from its production date. |

Operational activity ranges use the Asia/Manila plant calendar and are converted to UTC for timestamp queries. Production yield uses the document's production date. Snapshot-consistent queries are bounded to 10,000 rows; narrow the range when the cap is reached. Different units/materials are not added together. Labor productivity or AWOL/LOA cannot be derived from record counts or blank signatures. The operational MySQL/export suite and browser report workflows passed in the verified CI run.

## REST and synchronization contracts

Protected REST routes are under `/api/v1` and require `Authorization: Bearer TOKEN`. `POST auth/login` accepts email/password and returns a 12-hour token; `POST auth/logout` revokes it. Routes cover templates, records, lots, traceability, stock, reports, reviews, quality, administration, shipments, recalls and synchronization. [Routes.php](../app/Config/Routes.php) is the complete route inventory. Lookups accept `q`, `page` and an optional selected `id`, returning `{options: [{value, label}], has_more}` for searchable controls.

A draft payload includes `id` (optional on first save), `operation_id`, `form_version_id`, `production_date`, `version`, `header` and either legacy `rows` or a keyed `tables` object. Quantities use decimal strings. For example, a published template with table `batches` can receive:

```json
{
  "form_version_id": 123,
  "production_date": "2026-12-02",
  "version": 0,
  "header": {},
  "tables": {
    "batches": [{"quantity": "12.500000"}]
  }
}
```

Use the actual published template's IDs, fields and required values, and a fresh UUID `operation_id` for a mutation. Submission supplies the current draft `version` and a fresh operation ID. Repeating the same operation ID with identical content returns the original result; different content is rejected. Draft saving and official submission are separate requests. Optional review is not a prerequisite.

All review POST routes, including approve/reject aliases, require `version`, `position` and `remarks`, plus the applicable action. Read the current record before reviewing it; a stale review returns HTTP 409 without appending history.

Device synchronization is a **permission-scoped invalidation/refetch feed**, not a full offline application:

1. Register a UUID device with `POST sync/devices`. Revocation disables synchronization for that device and removes its cursors. Independent REST tokens remain separate; revoke those tokens or suspend the account when all API access must end.
2. Call `GET sync/pull` with `device_id`, optional `cursor` and `limit` (default 50, maximum 100). Results contain ordered change identifiers, a next cursor, `has_more`, server time and authorized bootstrap/refetch routes. Fetch record contents through those normal endpoints.
3. Cursors bind to user, device and permission/department scope, and expire after seven days. On scope change or expiry, clear the stale cache and resynchronize. Raw audit payloads are not exposed as sync data.
4. `POST sync/push` accepts `device_id` and at most 50 ordered `save_draft`/`submit` operations, each with its UUID operation ID and payload. Each operation is atomic; processing stops at the first rejection. Preserve dependency order in a client queue.
5. Conflict acknowledgment records a reason; it does not overwrite official data. Device/conflict management is available in the web interface and API.

Inventory refresh notifications are independent of visibility of the triggering production record, shipment or recall. A user authorized to read plant lots receives a generic `lots/*` refresh for those stock/quality changes, while restricted source identifiers and details remain hidden.

Account creation, updates and CLI provisioning emit a generic `master-data/*` refresh so synchronized personnel references reflect new names and enabled/disabled accounts. These notifications do not expose account audit payloads.

Browser local draft recovery is implemented separately. No Flutter client, mobile SQLite database or background mobile outbox is provided. Run `php spark ppm:maintenance` periodically to remove expired trace and sync cursors.

Web autosave returns refreshed CSRF metadata on handled errors as well as successful saves. A definite validation rejection releases its old pending payload so corrected input can use a new operation. An unknown network/server outcome retains the exact operation and payload for idempotent reconciliation before newer edits are saved. The authenticated `GET /production/draft-token` endpoint refreshes the editor's current token without changing production data; automatic retries and native Save/Submit use it when needed. Local edits remain recoverable while a request is unresolved.

The editor saves an uncertain operation's exact payload to local storage before sending it, for automatic and native draft saves. Restoring after reload replays that operation before saving newer local edits. An older idempotent receipt cannot downgrade the server version already loaded on the page. Recovery cannot switch the record while a save is in flight or replay a different record's operation through an already saved editor. A successful native first-save redirect clears its confirmed local copy. Unchanged pending data is stored once; newer edits retain a separate exact pending payload. Local recovery remains subject to browser storage availability. A storage failure keeps a visible warning until a local write or confirmed server save succeeds; native Save falls back to an in-page request so an uncertain response does not navigate away from the only remaining copy.

## Verification commands

Run smoke commands only with `PPMS_INTEGRATION_TEST=1` against a disposable migrated database named `ppms_test*`. Seed the catalog before the integration suites. The commands deliberately create records and stock movements.

| Command | Main coverage |
| --- | --- |
| `composer lint` / `composer test` | PHP syntax, domain rules, all source schemas, formulas/conditions/protected fields, bounded graph-volume cases. |
| `node --check public/assets/<file>.js` | JavaScript syntax; CI checks every public asset script. |
| `php spark ppm:smoke` | Official posting, rollback, idempotency, genealogy/cursors, stock, optional review, distribution, corrections and monthly/native reports. |
| `php spark ppm:form-smoke` | Multiple tables, generated codes, exact conversion factors, formula tampering, conditional rollback, protected amendments and reconciliation. |
| `php spark ppm:quality-smoke` | Specification/inspection/corrective-action workflows and authorization. |
| `php spark ppm:system-smoke` | Device lifecycle, scoped synchronization/conflicts and administration behavior. |
| `php spark ppm:concurrency-smoke` | Concurrent stock consumption without overspending. |
| `php spark ppm:operational-smoke` | Report date boundaries, stock reconciliation, material-safe yield, QA/review history, scope and XLSX/PDF signatures. |
| `php spark ppm:recall-regression` | Interleaved descendants/shipments, live holds, immutable investigation snapshots, bounded evidence, rollback and rejected use of held stock. |
| `php spark ppm:review-regression` | Current-version review decisions, correction reopening, amendments/stale pages, legacy history, roles and independent posting/QA. |
| `php spark ppm:amendment-regression` | Complete normalized amendment history, conditional removals, formula cascades, no-op rejection, protected stock and current-version review behavior. |
| `php spark ppm:password-regression` | Configured hash byte limits, ASCII/UTF-8 boundaries, account creation/reset, CLI provisioning and unchanged legacy credential verification. |
| `php spark ppm:sync-regression` | Real personnel/warehouse roles, shipment and other-department stock changes, recall holds, personnel reference invalidations, private event filtering and cursor advancement. |
| `npm run test:browser` | Chromium workflows, visual builder/document entry, navigation, dark/light mode, QA/admin, permissions, reports, configuration-error recovery, report source races, rejected autosave recovery, lost committed responses across reload, unavailable recovery storage and stale-token Save/Submit. |

Install Chromium with `npx playwright install chromium`. Follow [.github/workflows/verify.yml](../.github/workflows/verify.yml) for disposable test users, `ppm:browser-fixture`, the browser password environment variable and the automated backup/restore check. Never use CI credentials or fixture commands in a real plant database. See [ACCEPTANCE.md](ACCEPTANCE.md) for measured outcomes; test existence alone does not mean a test has passed.

## Deployment, backups and recovery

No production deployment has been performed. Before rollout, configure the real LAN/HTTPS host, least-privilege credentials, secure cookies, logs, service monitoring and an agreed recovery process. Test realistic production volumes and operator workflows in the intended environment.

The repository supplies database backup and isolated verification scripts using MySQL client option files and `age` encryption:

```sh
tools/backup.sh /secure/mysql-client.cnf ppms AGE_RECIPIENT /backup/ppms.sql.age
tools/verify-backup.sh /secure/mysql-client.cnf ppms_restore_test_trial /secure/age-identity /backup/ppms.sql.age
```

Use protected credential/key files and a new backup filename. The backup streams an InnoDB snapshot directly into encryption. Restore verification requires an existing empty database whose name begins `ppms_restore_test_`, reports restored counts and fails on location/global balance mismatch. It never selects a production database as its restore target. These scripts cover database content; deployment configuration and any private external files need their own backup policy. The disposable CI restore exercise has passed; an actual plant restore drill remains required.

The original first migration used MySQL's reserved identifier `row_number`; the corrected schema uses `row_index`. Fresh disposable migrations have passed. If a previous failure left partial tables in an existing database, back up and inspect its schema and migration history before repair. MySQL DDL is not fully transactional; do not drop real data or blindly repeat migrations to resolve a partial installation.

## Plant/source decisions still required

The software supports the workflows above, but it cannot authorize manufacturing rules. The original PI-001 shelf life is eight months while primary-packing coding refers to six months; PI-001's literal `09/01/19` date is ambiguous; vanilla appears in millilitres in a row and kilos in a total. No values are inferred to resolve these conflicts. Attendance signatures do not establish AWOL/LOA, and overlapping egg-breaking sheets must not double-count the same eggs.

Verify source fields, required values, units, conversions, code/expiry rules, stock allocations and all PR-003 mappings with authorized personnel. Exact reproduction of every printed form/report has not been certified. Complete plant operator/QA review, a receiving-to-dispatch pilot and a documented mock recall before production acceptance. The actionable checklist is in [ACCEPTANCE.md](ACCEPTANCE.md).

### Recall release safeguards and obsolete forms

Before upgrading, back up the database and apply all migrations with the web server stopped. Existing recorded recall holds are backfilled from snapshots, audit membership and current descendants for unresolved cases. Re-run Hold affected material lots for any legacy unresolved recall to generate current evidence before containment or closure. A persistent restriction is independent of the quality status; QA release and stock usage require every associated investigation to be closed. QA closure leaves existing quality status unchanged and does not constitute a material release. Reopening reapplies containment. For a recall with shipments, `contained` requires `shipments_verified: true` and documented reconciliation notes. Additional shipment lines are available through paginated recall details (`shipment_page`). Physical customer reconciliation remains an authorized human decision.

Explicitly archived form versions cannot be used to save or submit drafts, including pre-existing drafts. Historical records remain readable; use a new draft from a currently published revision instead. Older versions that remain explicitly published retain their existing behavior.

### Bounded API and report queries

Production report browsing uses the shared server-side DataTables grid. Existing unpaged REST responses remain compatible when below their limits; requests exceeding 1,000 templates/reference entries or 10,000 report rows return a conflict instead of silently truncating. Use `GET /api/v1/templates?page=1&limit=100`, `GET /api/v1/master-data?collection=materials&page=1&limit=100` (one of departments, materials, suppliers, equipment, storage_locations, customers, personnel), or `GET /api/v1/reports?from=2026-12-01&to=2026-12-31&page=1&limit=100`. Paged responses contain items, page, limit, total and has_more; fetch all pages for a complete listing; concurrent changes can shift offset-based pages. Browser builder preload lists remain bounded; searchable reference lookups are separately paginated. Draft save, patch and submit REST requests now require a UUID operation_id. Do not reuse it for different requests.

For deployment, schedule `php spark ppm:maintenance` at least hourly using the application service account, with logs and failure alerting. Establish an authorized retention policy for browser recovery before using shared workstations; do not silently delete unsynced production data. Use HTTPS and secure cookies. Validate concurrency and backup retention on actual plant infrastructure.

### Security and browser verification

The verification workflow includes a separate locked PHP/JavaScript dependency audit. Treat security advisories as release blockers; evaluate and update dependencies in a separately verified change rather than bypassing the audit. The workflow can be manually dispatched with Chromium, Firefox or WebKit, each using a fresh disposable MySQL database. Browser-engine coverage is not equivalent to testing actual plant devices or physical Safari installations.
