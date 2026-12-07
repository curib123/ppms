# PPMS web/backend implementation

## Scope and current evidence

This repository implements the PPMTS v1.2 web and REST backend as a **record-driven production monitoring and traceability system**. Flutter is excluded. A valid personnel submission becomes official after successful server validation and atomic commit. Everything else is either derived from those records or is an optional layer over them:

- **Lots, balances and genealogy** come from the production records that made and consumed them. There is no manual stock entry, dispatch or recall workflow.
- **Document review** (evaluation, checking, approval) is optional and never delays posting.
- **Quality assurance** is optional and independent of review. It specifies, inspects, holds and tracks corrective actions, but an uninspected lot is usable. Only an explicit QA hold, a hold that followed a failed inspection, or a rejection stops a lot being consumed.

[ACCEPTANCE.md](ACCEPTANCE.md) records the acceptance criteria and the evidence behind each one, including what has and has not been verified. No production deployment or operator sign-off is claimed.

## Simplified architecture

The earlier release had three modules that repeated information already held by production records. They were retired; their data was kept.

| Retired module | What replaces it |
| --- | --- |
| **Inventory & quality** (`/inventory`) | Lots are browsed beside the genealogy on **Traceability**: remaining balance, the record that made the lot, availability (available, held, rejected) and inspection status. Holds and inspection moved to **Quality assurance**. |
| **Stock operations** (`/stock`: transfers, adjustments, wastage, reservations, storage locations, reconciliation) | Balances change only when a submitted record consumes or makes a lot, or when a controlled reversal compensates it. The reconciliation check (lot balance = location balances = ledger) now runs inside the traceability audit. |
| **Dispatch & recalls** (`/distribution`, `/recall`) | Forward genealogy from any lot lists everything made from it. QA can hold or reject that lot and, with **cascade**, every lot made from it. |

What was removed: the navigation entries, pages, views and dialogs; the web and REST routes; the `ppm.inventory`, `ppm.adjust`, `ppm.dispatch` and `ppm.recall` permissions; `DistributionService`; the recall regression command and its CI step; and the front-end code that only those pages used. `InventoryService` keeps only what posting, reversal and the audit need (moving a balance with its ledger entry, availability, reconciliation, idempotent correction receipts).

What was kept, deliberately: every table that holds history. `stock_ledger`, `location_balances`, `inventory_balances`, `stock_reservations`, `stock_operations`, `shipments`, `shipment_items`, `recall_*`, `customers` and `storage_locations` remain in the schema with their rows. Reports and the reversal checks still read them, so historical balances reconcile and an earlier shipment still blocks reversing the lot it shipped. Nothing writes new shipments, recalls or manual movements.

### Where each concern lives now

| Concern | Source of truth | Derived or optional |
| --- | --- | --- |
| Lot identity, material, code, expiry | Output rows of submitted records (`RecordService::postRow`) | |
| Remaining balance | Posting and reversal, in one transaction with the ledger | Produced and consumed totals are summed from the record events |
| Which record made a lot | `production_event_outputs` → `production_events` → `form_records` | Shown as the document number and date wherever a lot is listed |
| Genealogy | `lot_trace_edges`, written when a row consumes inputs and makes outputs | Forward/backward traces, cascade holds |
| Availability | `material_lots.quality_status` | `pending` and `released` are *available*; `held` and `rejected` are enforced |
| Inspection status | Latest `quality_inspections.result` | `not_inspected` when there is none; never shown as passed |
| Corrective actions | `corrective_actions` and its history | Linked to a record, a lot, an inspection or any combination |
| Review | `review_actions` | Independent of everything above |

## Runtime and setup

Use PHP 8.2+, Composer, MySQL 8/InnoDB and Node/npm for frontend assets and browser tests. Enable PHP `intl`, `mbstring`, `mysqli`, `bcmath`, `gd`, `zip`, `dom`, OpenSSL and the XML extensions required by PhpSpreadsheet and mPDF. CI uses PHP 8.3 and MySQL 8.4. Assets are served locally after installation; the application is designed for LAN use.

1. Create an empty development database and a dedicated application database user.
2. Run `composer install`. Its post-autoload script creates the standard CodeIgniter scaffold while preserving PPMS files. Run `php tools/bootstrap.php` if Composer scripts were disabled.
3. Copy `.env.example` to `.env`; configure database credentials and `app.baseURL`. Keep session CSRF protection enabled and `.env` outside version control.
4. Run `php spark migrate --all`, then `php spark db:seed PpmCatalogSeeder`.
5. Run `npm ci --no-audit --no-fund --ignore-scripts` and `node tools/vendor-assets.mjs`. The locked npm dependencies and Composer lockfile pin the frontend and PHP packages used by CI. Bootstrap, DataTables, Chart.js, Tom Select and Cytoscape assets are copied locally. `php tools/assets.php` is an alternative asset installer.
6. Set `PPMS_USER_PASSWORD` securely, run `php spark ppm:user admin@example.com admin admin`, then remove that environment variable. For a personnel account, supply its department ID: `php spark ppm:user operator@example.com operator personnel 1`. There is no public registration.
7. Use `php spark serve` for development. A deployed server requires HTTPS, production mode, secure session cookies, an isolated `public/` document root and writable-directory permissions appropriate to its service account.
8. Configure active departments, materials and users. Verify and publish the necessary form revisions, process mappings, report mappings and, if the plant wants them, QA specifications before plant use.

The default installation is for one plant. Production records are department-scoped; authorized genealogy and lot access spans the plant. Keep operational documents, production exports, credentials and personnel data out of Git and test fixtures.

### Upgrading an existing installation

Back up the database, then run `php spark migrate --all` before serving the updated application. The one new migration, `2026-12-07-000011_OptionalQualityAssurance`, is **additive** and drops nothing:

- `quality_inspections` gains `result` (`pending`, `passed`, `failed`; existing rows become `passed` or `failed` from their recorded outcome) and `findings`, and `specification_id` becomes optional so QA can inspect without one;
- `corrective_actions` gains `record_id`, and `lot_id` becomes optional; existing actions are linked to the record that made their lot.

Its `down()` removes only the added columns and index. It leaves the two relaxed columns nullable on purpose, so that an inspection without a specification or an action without a lot recorded in the meantime is not lost; rolling back discards the new `result` and `findings` values and the record link.

Things an upgrade changes for people and integrations: the retired pages and API routes answer 404 (see [REST and synchronization contracts](#rest-and-synchronization-contracts)); the four retired permissions no longer exist, so warehouse staff keep read access and their assigned corrective actions; and a controlled reversal needs the new `ppm.reverse` permission as well as `ppm.amend`, which only administrators hold by default. Lots that earlier releases left `pending` become available; lots that were `held` or `rejected` stay that way.

## Centralized interface and application structure

The shared layout uses a black, white and red palette with persistent light/dark modes. Common navigation, search/filter controls, server-side DataTables, searchable reference selectors, feedback messages and action styles are reused across features. Chart.js supplies dashboard visualizations; Cytoscape supplies genealogy visualization alongside a list view. Production documents support grouped tables, responsive entry, zoom, fullscreen, local draft recovery and printing.

Navigation is **Dashboard, Production, Traceability, Reports**, then **Quality assurance** (people with the QA, specification or corrective-action permission), **Synchronization**, **Document reviews** (review roles) and **Audit history** (auditors, administrators). Administrators and document controllers also see **Forms & configuration** and **People & master data**. Wide tables scroll inside their own panel, so the page itself does not scroll sideways at tablet and desktop widths; on phones they scroll horizontally.

| Responsibility | Shared implementation |
| --- | --- |
| Template validation, visibility, defaults and calculations | `app/Modules/Forms/Schema.php`, `Formula.php`, `ConfigurationService.php` |
| Drafts, official posting, corrections and optional reviews | `app/Modules/Production/` |
| Lot balances, genealogy and traceability | `app/Modules/Inventory/` (balance movements, reconciliation), `Traceability/` |
| Optional quality assurance: specifications, inspections, holds, corrective actions | `app/Modules/Quality/` (`QualityService`, `Specification`) |
| Accounts, department assignments, roles and master data | `app/Modules/Administration/` |
| Data queries, controlled summaries, operational reports and native exports | `app/Modules/Reporting/` |
| Device lifecycle, ordered synchronization and conflicts | `app/Modules/Synchronization/` |
| Shared UI, form builder and document runtime | `public/assets/ui.js`, `builder.js`, `document.js`, `ppm.css`; `app/Views/ppm/` |

Web and API controllers call the same domain services. Database constraints, current permissions and server validation remain authoritative; browser calculations and hidden inputs do not authorize material movements.

## Forms, source catalog and production mappings

### Template lifecycle

The source catalog contains **26 draft templates: 25 numbered monitoring forms and the unnumbered special peanut hopia mixing form, with 46 tables, 522 header/table fields and 38 calculations on 49 sheets**. `app/Database/Seeds/source-forms.json` holds the identifiers, controlled metadata and field definitions. Printed signature blocks are not reproduced. The PI-001 product information sheet holds private product data and is kept out of this repository; an installation that uses it keeps its sheet locally.

PPM-005 (peanut blanching) and PPM-006 (pre-roasted sorting) are **reserved numbers that are not in use**: raw peanut sorting (PPM-004) goes directly to final roasting (PPM-007). Their definitions carry `reserved` in the catalog, so the seeder imports them archived. No other form is renumbered.

### Source sheets

A schema may name a `sheet`, stored in `app/Modules/Forms/Sheets/`. A sheet carries the printed grid of its Word original (column widths, merged cells and wording) and says which cell receives which field. `app/Views/ppm/sheet.php` draws it; the same server contract validates and posts it.

- A table's row order is its line number on the sheet. Unused lines between entries are kept so positions hold, unused trailing lines are not stored, and an unused line is neither validated nor posted.
- A sheet is used only while the schema holds exactly the inputs and line counts it draws (`SheetLayout::fits`). A revision that adds or removes a field, drops a printed total or changes a row limit is entered on the standard worksheet instead, so nothing can be hidden by an outdated drawing. Material mappings and review settings do not affect the sheet.
- Printing follows the source paper size. Unused continuation sheets are left out. PPM-003 prints only entered releases and omits its remarks.
- Pasting from a spreadsheet fills printed lines downward, with columns in printed order.

The seeder adds an unseen schema as a draft and leaves existing published revisions and historical records intact. A document controller can create, modify, validate, publish and archive templates through the visual builder. Published revisions remain the reference for records created from them. Material mappings are deliberately empty in the source drafts until verified, so a seeded form records data but creates no lots.

When template or report configuration fails server validation, the editor restores the submitted metadata and definitions so the invalid value can be corrected without recreating other edits. Failed JSON stays available for correction without being treated as a valid published definition.

Schemas support header fields, a legacy `columns` table named `main`, additional `tables`, and summaries. Tables have keys, labels, grouped columns and row limits. Fields support widths, header spans, references, timestamps, scalar/default tokens (`$today`, `$now`, `$user`), conditional visibility and derived values. Legacy single-table schemas and `rows` payloads remain supported.

Arithmetic uses a bounded decimal parser, not evaluated code. Formula dependencies and visibility conditions are validated; circular references, invalid expressions and division by zero are rejected. The server recomputes derived values and summaries, discards values in inactive conditional fields, checks required visible fields and enforces row limits on submission. A document is limited to 500 total rows and a 2 MB payload. Active references are required for new selections; unchanged historical references remain readable.

### Posting rules

Each repeatable row is a separate production event. A mapping identifies its table and fields. Inputs need an existing lot reference and measured quantity; outputs need a measured quantity and either a code field or an approved generated-code rule. An explicit decimal `quantity_factor` converts an approved source unit into the material's base unit; no conversion is inferred from a label. Generated codes use a transactional counter with configured prefix, date format and digit width.

Mappings may use a location reference, otherwise `MAIN` storage is used. Quantities held by reservations made before manual stock operations were retired still reduce what can be consumed; no new reservations can be made. All inputs in one row contribute to each output in that row, so independent allocations belong in separate rows. Supplier lot codes and internal UUIDs are separate identifiers. Rework creates a new lot. Monitoring-only forms may have no material mappings.

Posting validates current balance, expiry, hold and rejection state, active output materials and code uniqueness inside one transaction. `QualityService::assertUsable` is the single rule for consuming a lot: it is refused **only** when the lot is retired, expired, on QA hold or rejected. A missing or pending inspection, a configured specification and unverified corrective actions never block consumption, and a refused row rolls the whole record back. Optional document review does not replace these checks.

Each output mapping has a `release_policy` that decides how a new lot starts:

| Policy | New lot starts | Meaning |
| --- | --- | --- |
| `pending` (default) | Available, not inspected | Usable at once. Inspection is optional. |
| `released` | Available, not inspected | Same as `pending`; kept so existing configurations work unchanged. |
| `held` | On QA hold, with a logged reason | The plant requires QA to release the lot before it is used. The hold is enforced until QA lifts it. |

Configuring a specification for a material does **not** change any of this.

### Corrections and history

Draft updates use optimistic versions. Official non-stock amendments require a reason and current version; stock/genealogy fields and their formula or condition dependencies cannot be edited around the ledger. The server recalculates affected derived values. Reversal needs `ppm.amend` and `ppm.reverse`, an operation ID, the current version and a reason. It is a compensating transaction for eligible intact output lots, with downstream consumption, earlier dispatch, reservations and incompatible movements checked first. Reversed output lot identities are retired; original events, genealogy and audit history remain visible, and the source quantity returns to the lots it was taken from. Cases that cannot be safely reversed require an authorized investigation.

Amendment history is the complete difference between the original record and its final normalized values. It retains dependent fields cleared by visibility rules, recalculated header/row values and before/after summaries. A request that changes no final value is rejected without incrementing the record version or creating a successful operation receipt.

Optional review actions also require the viewed record's current `version`. The server rejects stale reviews and stores `record_version` with each action. The pending queue follows the latest reviewed/approved/correction-requested decision on that version; notes and intermediate evaluations/checks do not clear a correction request. An amendment returns the record to the pending queue. Historical reviews without a recorded version remain visible as history but do not approve current content. Existing API review clients must send `version`.

## Traceability and lots

**Traceability** is the one place lots are browsed. Its lot grid shows the code, material, the **source record** (document number and production date, linked to the record), the remaining quantity, availability and inspection status. It searches by lot, supplier code, material and source document and sorts by any column; the API's `lots` route and the Inspections tab of Quality assurance add availability and inspection-status filters. **Trace** opens the lot's genealogy; people with the QA permission also get an **Inspect** action.

- **Genealogy:** iterative breadth-first traversal with a visited set, bounded node/edge pages, forward/backward traces and Kahn cycle auditing. Default pages contain 100 nodes, with a 500-node maximum. Opaque trace cursors bind to user and graph revision, expire and may only be advanced once; restart after invalidation. Each node carries its balance, source record, availability and inspection status.
- **Audit:** the graph audit checks that the genealogy is acyclic and that lot balances equal their location balances and their ledger. It reports `balances_reconciled`.
- **Containment:** to contain a suspect lot, trace it forward, then hold or reject it from Quality assurance. The **cascade** option holds every lot made from it, found by the same bounded traversal under the plant lock. Releasing a lot never silently releases the lots made from it.

## Quality assurance (optional)

Quality assurance has three sections on one page. It is reached through **Quality assurance** in the navigation by people with `ppm.qa` (everything), `ppm.specify` (specifications) or `ppm.corrective` (only the corrective actions assigned to them). The server enforces this independently of the page.

**Specifications** are immutable, versioned per material: a document number and revision, an effective date, a description and criteria. A criterion is a measured value with optional minimum, maximum and unit, or a choice with its accepted options. Publishing a revision never edits the earlier ones; each is `current`, `scheduled` (effective later) or `superseded`, and the revision list is kept. Inspections bind to the exact revision they used. A specification **never** makes inspection compulsory.

**Optional inspections** let an authorized QA person inspect any lot made by a submitted record. The dialog retrieves everything it can from that record: material, lot code, source record and date, produced, consumed and remaining quantities, expiry, the lot's current hold state, its earlier inspections and holds, and linked corrective actions. QA then records:

- a result: **passed**, **failed** or **pending**, with measurements against the current specification when there is one, findings and remarks;
- a lot disposition: keep as is, hold, reject, or release.

The server, not the browser, judges measurements: a value outside the limits makes the result `failed` whatever was submitted. A failed result always results in a hold and never relaxes a rejection; unless it was measured against a specification, it needs findings or remarks saying what failed. A pending result changes nothing. Only a passing inspection can release a lot from hold. An inspection can be recorded with no specification at all, and a repeated request with the same operation ID returns the original result.

The **inspection status** of a lot is derived from its latest inspection: *passed*, *failed*, *pending*, or *not inspected* when it has none. It is separate from **availability** (*available*, *held*, *rejected*). A lot that nobody inspected is available and reads "Not inspected"; it is never counted as passed.

**Holds and releases** are explicit QA decisions (`POST quality/lots/{id}/status` with `status` of `held`, `rejected` or `released`, a `reason`, and optionally `cascade`). Each is appended to the lot's history. Lifting a hold is checked: expired material cannot be released, every corrective action linked to the lot must be verified, and when the latest inspection failed the release needs a passing re-inspection or an explicit `acknowledge_failed`.

**Corrective actions** are opened by QA against a submitted record, a lot, an inspection, or any combination (at least one). Each has a responsible person, a target date and a description, and moves **open → in progress → resolved → verified** (a resolved action may return to in progress). The person who is assigned or who resolved an action cannot verify it; another QA person must. Verifying an action never releases a lot. Every transition is stored in the action's history with the actor, remarks and a snapshot. QA may choose to hold the lot when opening an action; otherwise an action never blocks production by itself. Anyone assigned an action can see and update only their own.

## Administration and access

- **Accounts and roles:** create and maintain users, department assignments and controlled role groups; deactivate accounts and archive master data through version-checked operations. Historical references are retained, active selectors exclude archived items, and protection prevents removal of the last administrator or of one's own administrator access. Dedicated permissions distinguish evaluation, checking and approval.
- **Roles that matter after the simplification:** *Production personnel* read and submit records and work their assigned corrective actions. *Quality officer* holds `ppm.qa`, `ppm.specify` and `ppm.corrective`. *Warehouse personnel* have read access and their assigned corrective actions. *Auditor* reads and sees audit history. *Administrator* holds everything, including `ppm.reverse`. Review, check and approval roles are separate and optional.
- **Password policy:** new passwords and replacements use one policy shared by administration, the API and CLI provisioning: at least 12 UTF-8 bytes and no more than the configured hasher supports (72 bytes with the shipped bcrypt configuration; the application's 256-byte ceiling remains for other explicitly configured hashers). Invalid UTF-8 and null bytes are rejected. The UI checks bytes without truncating pasted values. Existing credentials retain their original verification behavior; no hash migration is performed. A nonempty replacement that verifies against the existing hash is rejected as the same effective password, including the 72-byte prefix of a legacy long bcrypt credential. Leave an update password empty to retain it, or use a distinct compliant replacement.

## Reporting and exports

Reports enforce the same permissions and department scope as their source records. Native XLSX and PDF exports use PhpSpreadsheet and mPDF; decimal values and identifiers are preserved without treating user text as spreadsheet formulas. The document view also supports browser printing.

### Controlled PR-003 summaries

Egg Preparation, Forming and Baking summaries retain the supplied workbook headings, document/revision/series identifiers and source-document references. All three supplied workbooks identify **1 April 2021** as their effectivity date (Excel serial `44287`); the earlier hardcoded 1 May date has been corrected.

Versioned report mappings identify exact published form revisions, header/table/summary fields, aggregation (`SUM`, `COUNT`, `DISTINCT`, `TEXT`) and any approved conversion factor. Configure and publish verified mappings. Unmapped or unobserved values remain blank, rather than representing a measured zero. Distinct/text columns do not receive invented monthly totals. The original numeric monthly totals are retained where applicable.

The report builder applies field-loading responses only to the revision and section still selected. New sources inherit the metric's aggregation type, and publication waits for the current source fields to finish loading.

### Operational reports

| Report | Measures and interpretation |
| --- | --- |
| Material balances & movements | Opening and closing balance by lot/location/material/unit. Produced/received and consumption come from submitted records and reversals from controlled reversals. Transfers, adjustments/baseline, wastage and dispatch columns show entries made before manual stock operations and dispatch were retired, so earlier balances still reconcile. Current ledger reconciliation is shown separately. |
| Material flows & production yield | Active official events with input/output quantities by material and unit. A yield percentage is calculated only for comparable input/output of the same material; cross-material recipe yield needs an approved definition. |
| Quality inspections, holds & corrective actions | Inspections (with or without a specification, one row per criterion when measured), holds and releases, and corrective-action transitions. A later passing check does not erase an earlier failure, and a lot absent from the report was *not inspected*, which is not the same as passing. Quality roles only. |
| Document review activity | Optional evaluation/check/approval actions and reviewer history, including the record's current status. The activity date is distinct from its production date. Review roles only. |

Operational activity ranges use the Asia/Manila plant calendar and are converted to UTC for timestamp queries. Production yield uses the document's production date. Snapshot-consistent queries are bounded to 10,000 rows; narrow the range when the cap is reached. Different units/materials are not added together. Labor productivity or AWOL/LOA cannot be derived from record counts or blank signatures.

## REST and synchronization contracts

Protected REST routes are under `/api/v1` and require `Authorization: Bearer TOKEN`. `POST auth/login` accepts email/password and returns a 12-hour token; `POST auth/logout` revokes it. Routes cover templates, records, lots, traceability, reports, reviews, quality, administration and synchronization. [Routes.php](../app/Config/Routes.php) is the complete route inventory. Lookups accept `q`, `page` and an optional selected `id`, returning `{options: [{value, label}], has_more}` for searchable controls; the `records` lookup lists submitted, un-reversed records so quality work can be linked to its source.

| Area | Routes |
| --- | --- |
| Records | `GET/POST records`, `GET/PATCH records/{id}`, `POST records/{id}/submit`, `…/amend`, `…/reverse` |
| Lots | `GET lots` (search, `availability` = `available`/`held`/`rejected`, `inspection_status` = `not_inspected`/`pending`/`passed`/`failed`), `GET lots/{id}` (balances, produced/consumed, source record, availability, inspection status) |
| Traceability | `GET traceability/search`, `GET traceability/{lot}/{forward\|backward}` |
| Quality assurance | `GET quality`; `GET/POST quality/specifications`, `GET quality/specifications/{id}`; `GET/POST quality/inspections`; `GET quality/lots/{id}`, `POST quality/lots/{id}/status`; `GET quality/actions`, `GET quality/actions/{id}`, `POST quality/actions`, `POST quality/actions/{id}` |

**Retired routes.** `/api/v1/inventory`, `/api/v1/inventory/transfers`, `/api/v1/stock/*`, `/api/v1/shipments`, `/api/v1/recalls*` and the earlier `POST /api/v1/quality/{status}` return 404; there are no aliases. Use `lots` and `quality/lots/{id}/status` instead. The web pages `/inventory`, `/stock`, `/distribution` and `/recall` also return 404.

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

An inspection supplies `operation_id`, `lot_id`, `result` (`passed`, `failed` or `pending`), optional `specification_id` with `measurements`, `findings`, `notes`, `disposition` (`keep`, `held`, `rejected`, `released`) and `cascade`. A corrective action supplies a new UUID `id`, `title`, `description`, `assigned_to`, `due_on`, at least one of `lot_id`, `record_id` and `inspection_id`, and optionally `hold_lot`; an update supplies the current `version`, the next `status` and `remarks`.

All review POST routes, including approve/reject aliases, require `version`, `position` and `remarks`, plus the applicable action. Read the current record before reviewing it; a stale review returns HTTP 409 without appending history.

Device synchronization is a **permission-scoped invalidation/refetch feed**, not a full offline application:

1. Register a UUID device with `POST sync/devices`. Revocation disables synchronization for that device and removes its cursors. Independent REST tokens remain separate; revoke those tokens or suspend the account when all API access must end.
2. Call `GET sync/pull` with `device_id`, optional `cursor` and `limit` (default 50, maximum 100). Results contain ordered change identifiers, a next cursor, `has_more`, server time and authorized bootstrap/refetch routes. Fetch record contents through those normal endpoints.
3. Cursors bind to user, device and permission/department scope, and expire after seven days. On scope change or expiry, clear the stale cache and resynchronize. Raw audit payloads are not exposed as sync data.
4. `POST sync/push` accepts `device_id` and at most 50 ordered `save_draft`/`submit` operations, each with its UUID operation ID and payload. Each operation is atomic; processing stops at the first rejection. Preserve dependency order in a client queue.
5. Conflict acknowledgment records a reason; it does not overwrite official data. Device/conflict management is available in the web interface and API.

Lot refresh notifications are independent of visibility of the triggering production record. A user authorized to read plant lots receives a generic `lots/*` refresh when a record is submitted or reversed, and when a QA hold or release cascades to other lots, while restricted source identifiers and details remain hidden. An inspection or hold on a single lot, and a corrective action linked to a lot, invalidate that lot for the same readers; only the lot identifier and the event name are exposed, never findings, reasons or the assignee. Specifications, and corrective actions with no lot, reach only people with the QA permission. Events written by earlier releases for shipments, recalls and stock operations remain in the audit log and still invalidate lots for devices that have not synchronized since.

Account creation, updates and CLI provisioning emit a generic `master-data/*` refresh so synchronized personnel references reflect new names and enabled/disabled accounts. These notifications do not expose account audit payloads.

Browser local draft recovery is implemented separately. No Flutter client, mobile SQLite database or background mobile outbox is provided. Run `php spark ppm:maintenance` periodically to remove expired trace and sync cursors.

Web autosave returns refreshed CSRF metadata on handled errors as well as successful saves. A definite validation rejection releases its old pending payload so corrected input can use a new operation. An unknown network/server outcome retains the exact operation and payload for idempotent reconciliation before newer edits are saved. The authenticated `GET /production/draft-token` endpoint refreshes the editor's current token without changing production data; automatic retries and native Save/Submit use it when needed. Local edits remain recoverable while a request is unresolved.

The editor saves an uncertain operation's exact payload to local storage before sending it, for automatic and native draft saves. Restoring after reload replays that operation before saving newer local edits. An older idempotent receipt cannot downgrade the server version already loaded on the page. Recovery cannot switch the record while a save is in flight or replay a different record's operation through an already saved editor. A successful native first-save redirect clears its confirmed local copy. Unchanged pending data is stored once; newer edits retain a separate exact pending payload. Local recovery remains subject to browser storage availability. A storage failure keeps a visible warning until a local write or confirmed server save succeeds; native Save falls back to an in-page request so an uncertain response does not navigate away from the only remaining copy.

## Verification commands

Run smoke commands only with `PPMS_INTEGRATION_TEST=1` against a disposable migrated database named `ppms_test*`. Seed the catalog before the integration suites. The commands deliberately create records and balances. Browser tests assume a freshly migrated and seeded database (they use fixed lot codes), so rebuild the disposable database before each full run.

| Command | Main coverage |
| --- | --- |
| `composer lint` / `composer test` | PHP syntax, domain rules, all source schemas, formulas/conditions/protected fields, bounded graph-volume cases. |
| `node --check public/assets/<file>.js` | JavaScript syntax; CI checks every public asset script. |
| `php spark ppm:smoke` | Official posting, rollback, idempotency, genealogy/cursors, balances derived from records, enforcement of holds and rejections, optional review, corrections and monthly/native reports. |
| `php spark ppm:form-smoke` | Multiple tables, generated codes, exact conversion factors, formula tampering, conditional rollback, protected amendments and reconciliation. |
| `php spark ppm:quality-smoke` | Optional QA end to end: a specification or missing/pending inspection never blocks consumption; uninspected lots read "not inspected"; measured failures hold the lot; explicit holds, failed-inspection holds and rejections are enforced and lifted only by authorized QA with the release checks; cascade holds; the `held` release policy; corrective actions linked to records, lots and inspections with independent verification and full history; specification revisions; account administration. |
| `php spark ppm:system-smoke` | Device lifecycle, scoped synchronization/conflicts, review queues, dashboard queries, lot lookups and the quality state they report. |
| `php spark ppm:concurrency-smoke` | Concurrent consumption without overspending. |
| `php spark ppm:operational-smoke` | Report date boundaries, balance reconciliation including historical movements from before the retirement, material-safe yield, QA/review history, scope and XLSX/PDF signatures. |
| `php spark ppm:review-regression` | Current-version review decisions, correction reopening, amendments/stale pages, legacy history, roles and independent posting/QA. |
| `php spark ppm:amendment-regression` | Complete normalized amendment history, conditional removals, formula cascades, no-op rejection, protected stock and current-version review behavior. |
| `php spark ppm:password-regression` | Configured hash byte limits, ASCII/UTF-8 boundaries, account creation/reset, CLI provisioning and unchanged legacy credential verification. |
| `php spark ppm:sync-regression` | Real personnel, warehouse and QA roles, other-department production, cascading QA holds, personnel reference invalidations, private event filtering and cursor advancement. |
| `npm run test:browser` | Chromium workflows: production, lots and genealogy from records, QA specifications/inspections/corrective actions (including optional inspection, holds that block use, responsive and light/dark layouts), retired pages and routes answering 404, reports and exports, the visual builder, document entry and printing, draft recovery, configuration-error recovery, account administration, session revocation and API authorization. |

`ppm:recall-regression` no longer exists. Install Chromium with `npx playwright install chromium`. Follow [.github/workflows/verify.yml](../.github/workflows/verify.yml) for disposable test users, `ppm:browser-fixture`, the browser password environment variable and the automated backup/restore check. Never use CI credentials or fixture commands in a real plant database. See [ACCEPTANCE.md](ACCEPTANCE.md) for measured outcomes; test existence alone does not mean a test has passed.

## Deployment, backups and recovery

No production deployment has been performed. Before rollout, configure the real LAN/HTTPS host, least-privilege credentials, secure cookies, logs, service monitoring and an agreed recovery process. Test realistic production volumes and operator workflows in the intended environment.

The repository supplies database backup and isolated verification scripts using MySQL client option files and `age` encryption:

```sh
tools/backup.sh /secure/mysql-client.cnf ppms AGE_RECIPIENT /backup/ppms.sql.age
tools/verify-backup.sh /secure/mysql-client.cnf ppms_restore_test_trial /secure/age-identity /backup/ppms.sql.age
```

Use protected credential/key files and a new backup filename. The backup streams an InnoDB snapshot directly into encryption. Restore verification requires an existing empty database whose name begins `ppms_restore_test_`, reports restored counts and fails on location/global balance mismatch. It never selects a production database as its restore target. These scripts cover database content; deployment configuration and any private external files need their own backup policy. The disposable CI restore exercise has passed on earlier releases; an actual plant restore drill remains required.

Take a backup before `php spark migrate --all` on an installation that holds plant data. The original first migration used MySQL's reserved identifier `row_number`; the corrected schema uses `row_index`. Fresh disposable migrations have passed. If a previous failure left partial tables in an existing database, back up and inspect its schema and migration history before repair. MySQL DDL is not fully transactional; do not drop real data or blindly repeat migrations to resolve a partial installation.

## Plant/source decisions still required

The software supports the workflows above, but it cannot authorize manufacturing rules. The original PI-001 shelf life is eight months while primary-packing coding refers to six months; PI-001's literal `09/01/19` date is ambiguous; vanilla appears in millilitres in a row and kilos in a total. No values are inferred to resolve these conflicts. Attendance signatures do not establish AWOL/LOA, and overlapping egg-breaking sheets must not double-count the same eggs.

Verify source fields, required values, units, conversions, code/expiry rules, material mappings and all PR-003 mappings with authorized personnel. Exact reproduction of every printed form/report has not been certified. Decide with plant QA whether any material needs the `held` release policy, and publish specifications only for materials that will actually be inspected. Complete plant operator/QA review, a production-to-traceability pilot and a documented mock trace-and-hold exercise before production acceptance. The actionable checklist is in [ACCEPTANCE.md](ACCEPTANCE.md).
