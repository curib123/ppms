# PPMS web/backend implementation

## Scope and current evidence

This repository implements the PPMTS v1.2 web and REST backend as a **record-driven production monitoring and traceability system**. A valid personnel submission becomes official after successful server validation and atomic commit. Everything else is either derived from those records or is an optional layer over them:

- **Lots, balances and genealogy** come from the production records that made and consumed them. There is no manual stock entry, dispatch or recall workflow.
- **Document review** (evaluation, checking, approval) is optional and never delays posting.

[ACCEPTANCE.md](ACCEPTANCE.md) records the acceptance criteria and the evidence behind each one, including what has and has not been verified. No production deployment or operator sign-off is claimed.

## Simplified architecture

Earlier releases had modules that repeated information already held by production records, and a quality assurance module. They were retired; their data was kept.

| Retired module | What replaces it |
| --- | --- |
| **Inventory** (`/inventory`) | Lots are browsed beside the genealogy on **Traceability**: remaining balance, the record that made the lot and availability (available, held, rejected). |
| **Stock operations** (`/stock`: transfers, adjustments, wastage, reservations, storage locations, reconciliation) | Balances change only when a submitted record consumes or makes a lot, or when a controlled reversal compensates it. The reconciliation check (lot balance = location balances = ledger) now runs inside the traceability audit. |
| **Dispatch & recalls** (`/distribution`, `/recall`) | Forward genealogy from any lot lists everything made from it. |
| **Quality assurance** (`/quality`: specifications, inspections, holds and releases, corrective actions, the quality report) | Nothing. `LotState` keeps refusing lots that are already held or rejected. |

What was removed: the navigation entries, pages, views and dialogs; the web and REST routes; the `ppm.inventory`, `ppm.adjust`, `ppm.dispatch` and `ppm.recall` permissions; `DistributionService`; the quality services, their `ppm.qa`, `ppm.specify` and `ppm.corrective` permissions and the quality smoke command; the recall regression command and its CI step; and the front-end code that only those pages used. `InventoryService` keeps only what posting, reversal and the audit need (moving a balance with its ledger entry, availability, reconciliation, idempotent correction receipts).

What was kept, deliberately: every table that holds history. `stock_ledger`, `location_balances`, `inventory_balances`, `stock_reservations`, `stock_operations`, `shipments`, `shipment_items`, `recall_*`, `customers`, `storage_locations`, `quality_specifications`, `quality_inspections`, `quality_checks`, `corrective_actions` and `corrective_action_history` remain in the schema with their rows. Reports and the reversal checks still read them, so historical balances reconcile and an earlier shipment still blocks reversing the lot it shipped. Nothing writes new shipments, recalls, manual movements, inspections or corrective actions; a controlled reversal still logs the lots it retires in `quality_checks`.

### Where each concern lives now

| Concern | Source of truth | Derived or optional |
| --- | --- | --- |
| Lot identity, material, code, expiry | Output rows of submitted records (`RecordService::postRow`) | |
| Remaining balance | Posting and reversal, in one transaction with the ledger | Produced and consumed totals are summed from the record events |
| Which record made a lot | `production_event_outputs` → `production_events` → `form_records` | Shown as the document number and date wherever a lot is listed |
| Genealogy | `lot_trace_edges`, written when a row consumes inputs and makes outputs | Forward/backward traces |
| Availability | `material_lots.quality_status` | `pending` and `released` are *available*; `held` and `rejected` are enforced |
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
8. Configure active departments, materials and users. Verify and publish the necessary form revisions, process mappings, report mappings before plant use.

The default installation is for one plant. Production records are department-scoped; authorized genealogy and lot access spans the plant. Keep operational documents, production exports, credentials and personnel data out of Git and test fixtures.

### Upgrading an existing installation

Back up the database, then run `php spark migrate --all` before serving the updated application. No migration drops anything. `2026-12-07-000011_OptionalQualityAssurance` stays in the sequence although quality assurance has since been removed; its columns are unused. Its `down()` removes only the added columns and index.

Things an upgrade changes for people and integrations: the retired pages and API routes answer 404 (see [REST and synchronization contracts](#rest-and-synchronization-contracts)); the retired permissions no longer exist; and a controlled reversal needs `ppm.reverse` as well as `ppm.amend`, which only administrators hold by default. Every new lot is available, including outputs whose published mapping used the `held` policy. Lots that are already `held` or `rejected` stay that way and **the application cannot release them**, so check for them before upgrading:

```sql
SELECT code, quality_status FROM material_lots WHERE retired_at IS NULL AND quality_status IN ('held','rejected');
```

## Centralized interface and application structure

The shared layout uses a black, white and red palette with persistent light/dark modes. Common navigation, search/filter controls, server-side DataTables, searchable reference selectors, feedback messages and action styles are reused across features. Chart.js supplies dashboard visualizations; Cytoscape supplies genealogy visualization alongside a list view. Production documents support grouped tables, responsive entry, zoom, fullscreen, local draft recovery and printing.

Navigation is **Dashboard, Production, Traceability, Reports**, then **Synchronization**, **Document reviews** (review roles) and **Audit history** (auditors, administrators). Administrators and document controllers also see **Forms & configuration** and **People & master data**. Wide tables scroll inside their own panel, so the page itself does not scroll sideways at tablet and desktop widths; on phones they scroll horizontally.

| Responsibility | Shared implementation |
| --- | --- |
| Template validation, visibility, defaults and calculations | `app/Modules/Forms/Schema.php`, `Formula.php`, `ConfigurationService.php` |
| Drafts, official posting, corrections and optional reviews | `app/Modules/Production/` |
| Lot balances, genealogy and traceability | `app/Modules/Inventory/` (balance movements, reconciliation, `LotState`), `Traceability/` |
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

The seeder adds an unseen schema as a draft and leaves existing published revisions and historical records intact. A document controller can create, modify, validate, publish and archive templates through the visual builder. New records start on the latest published revision of an active form. Saved drafts and submitted records retain the revision they were created on. Material mappings are deliberately empty in the source drafts until verified, so a seeded form records data but creates no lots.

When template or report configuration fails server validation, the editor restores the submitted metadata and definitions so the invalid value can be corrected without recreating other edits. Failed JSON stays available for correction without being treated as a valid published definition.

Schemas support header fields, a legacy `columns` table named `main`, additional `tables`, and summaries. Tables have keys, labels, grouped columns and row limits. Fields support widths, header spans, references, timestamps, scalar/default tokens (`$today`, `$now`, `$user`), conditional visibility and derived values. Legacy single-table schemas and `rows` payloads remain supported.

Arithmetic uses a bounded decimal parser, not evaluated code. Formula dependencies and visibility conditions are validated; circular references, invalid expressions and division by zero are rejected. The server recomputes derived values and summaries, discards values in inactive conditional fields, checks required visible fields and enforces row limits on submission. A document is limited to 500 total rows and a 2 MB payload. Active references are required for new selections; unchanged historical references remain readable.

### Posting rules

Each repeatable row is a separate production event. A mapping identifies its table and fields. Inputs need an existing lot reference and measured quantity; outputs need a measured quantity and either a code field or an approved generated-code rule. An explicit decimal `quantity_factor` converts an approved source unit into the material's base unit; no conversion is inferred from a label. Generated codes use a transactional counter with configured prefix, date format and digit width.

Mappings may use a location reference, otherwise `MAIN` storage is used. Quantities held by reservations made before manual stock operations were retired still reduce what can be consumed; no new reservations can be made. All inputs in one row contribute to each output in that row, so independent allocations belong in separate rows. Supplier lot codes and internal UUIDs are separate identifiers. Rework creates a new lot. Monitoring-only forms may have no material mappings.

Posting validates current balance, expiry, hold and rejection state, active output materials and code uniqueness inside one transaction. `LotState::assertUsable` is the single rule for consuming a lot: it is refused when the lot is retired, expired, on hold or rejected, and a refused row rolls the whole record back. Optional document review does not replace these checks.

Every new lot starts available. Published mappings carry a `release_policy` of `pending` (default) or `released`, which behave the same. The retired `held` value is still accepted from earlier revisions and is treated as `pending`.

### Corrections and history

Draft updates use optimistic versions. Official non-stock amendments require a reason and current version; stock/genealogy fields and their formula or condition dependencies cannot be edited around the ledger. The server recalculates affected derived values. Reversal needs `ppm.amend` and `ppm.reverse`, an operation ID, the current version and a reason. It is a compensating transaction for eligible intact output lots, with downstream consumption, earlier dispatch, reservations and incompatible movements checked first. Reversed output lot identities are retired; original events, genealogy and audit history remain visible, and the source quantity returns to the lots it was taken from. Cases that cannot be safely reversed require an authorized investigation.

Amendment history is the complete difference between the original record and its final normalized values. It retains dependent fields cleared by visibility rules, recalculated header/row values and before/after summaries. A request that changes no final value is rejected without incrementing the record version or creating a successful operation receipt.

Optional review actions also require the viewed record's current `version`. The server rejects stale reviews and stores `record_version` with each action. The pending queue follows the latest reviewed/approved/correction-requested decision on that version; notes and intermediate evaluations/checks do not clear a correction request. An amendment returns the record to the pending queue. Historical reviews without a recorded version remain visible as history but do not approve current content. Existing API review clients must send `version`.

A new publication inherits the review workflow from the current published revision. If every published revision has been archived, it uses the most recent archived revision with a saved workflow. A workflow whose steps were explicitly removed stays empty.

## Traceability and lots

**Traceability** guides users through finding a lot, choosing sources or outputs, and reviewing the trace. Search by exact lot code, supplier code or ID, or open **Browse lots** to search and filter the lot grid. The grid shows the source record, remaining quantity and availability. Choose **Trace** on a row to select the direction. Links from production records and reports open a source trace for the selected lot.

The result groups lots by their distance from the starting lot. Select a lot to see its balance, availability, expiry and production record. **Connections and production records** shows individual source-to-output links. **View network map** opens the graphical view.

- **Genealogy:** iterative breadth-first traversal with a visited set, bounded node/edge pages, forward/backward traces and Kahn cycle auditing. Default pages contain 100 nodes, with a 500-node maximum. Opaque trace cursors bind to user and graph revision, expire and may only be advanced once; restart after invalidation. Each node carries its balance, source record and availability.
- **Audit:** the graph audit checks that the genealogy is acyclic and that lot balances equal their location balances and their ledger. It reports `balances_reconciled`.
## Administration and access

- **Roles & permissions.** An administrator can create a role, choose its permissions and set department scope to **Assigned departments** or **All departments**. Each permission follows the scope of the role that grants it. Sign-in requires read access. Plant-wide configuration and audit permissions require all-department scope. **Manage document review workflows** can be granted by department. It lets the user configure forms’ review steps and reassign a record’s current step. Reviewers still need the review and action permissions for that department. The Administrator role is protected and controls account and role management.
- **Accounts.** Assign roles and departments from **People & master data** or provide a role key to `php spark ppm:user`. A role key stays fixed after creation so saved assignments remain valid. Account safeguards prevent administrators from removing their own access or disabling the last administrator. Permission or scope edits invalidate assigned accounts' browser sessions and API tokens. Renaming a role or updating its description keeps those sessions active.
- **Production Personnel defaults.** Production Personnel have Dashboard and Production, with access to their assigned departments. They can use lot references in production forms. Traceability, Reports, and Synchronization are separate permissions that administrators can grant through other roles. Inventory reports require plant-wide read and report access.
- **Upgrading roles.** Run `php spark migrate --all` to create the role catalog before serving the new code. The migration preserves built-in keys, current account assignments, permissions and department scope. The permission catalog remains in `Config\AuthGroups`. Shield reads the role definitions from `access_roles` and continues to use its existing user-role assignments. Department scope applies to department-scoped records, templates and reports. The Traceability permission grants plant-wide genealogy and lot browsing. It requires an all-departments role.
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
| Document review activity | Optional evaluation/check/approval actions and reviewer history, including the record's current status. The activity date is distinct from its production date. Review roles only. |

Operational activity ranges use the Asia/Manila plant calendar and are converted to UTC for timestamp queries. Production yield uses the document's production date. Snapshot-consistent queries are bounded to 10,000 rows; narrow the range when the cap is reached. Different units/materials are not added together. Labor productivity or AWOL/LOA cannot be derived from record counts or blank signatures.

## REST and synchronization contracts

Protected REST routes are under `/api/v1` and require `Authorization: Bearer TOKEN`. `POST auth/login` accepts email/password and returns a 12-hour token; `POST auth/logout` revokes it. Routes cover templates, records, lots, traceability, reports, reviews, administration and synchronization. [Routes.php](../app/Config/Routes.php) is the complete route inventory. Lookups accept `q`, `page` and an optional selected `id`, returning `{options: [{value, label}], has_more}` for searchable controls; the `records` lookup lists submitted, un-reversed records.

| Area | Routes |
| --- | --- |
| Records | `GET/POST records`, `GET/PATCH records/{id}`, `POST records/{id}/submit`, `…/amend`, `…/reverse` |
| Lots | `GET lots` (search, `availability` = `available`/`held`/`rejected`), `GET lots/{id}` (balances, produced/consumed, source record, availability) |
| Traceability | `GET traceability/search`, `GET traceability/{lot}/{forward\|backward}` |

**Retired routes.** `/api/v1/inventory`, `/api/v1/inventory/transfers`, `/api/v1/stock/*`, `/api/v1/shipments`, `/api/v1/recalls*` and `/api/v1/quality*` return 404; there are no aliases. Use `lots` instead. The web pages `/inventory`, `/stock`, `/distribution`, `/recall` and `/quality` also return 404.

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

Device synchronization is a permission-scoped invalidation and refetch feed:

1. Register a UUID device with `POST sync/devices`. Revocation disables synchronization for that device and removes its cursors. Independent REST tokens remain separate; revoke those tokens or suspend the account when all API access must end.
2. Call `GET sync/pull` with `device_id`, optional `cursor` and `limit` (default 50, maximum 100). Results contain ordered change identifiers, a next cursor, `has_more`, server time and authorized bootstrap/refetch routes. Fetch record contents through those normal endpoints.
3. Cursors bind to the feed version, user, device and permission/department scope, and expire after seven days. On a feed upgrade, scope change or expiry, clear the stale cache and resynchronize. Raw audit payloads are not exposed as sync data.
4. `POST sync/push` accepts `device_id` and at most 50 ordered `save_draft`/`submit` operations, each with its UUID operation ID and payload. Each operation is atomic; processing stops at the first rejection. Preserve dependency order in a client queue.
5. Conflict acknowledgment records a reason; it does not overwrite official data. Device/conflict management is available in the web interface and API.

Lot refresh notifications are independent of visibility of the triggering production record. Synchronization clients with Traceability permission receive a generic `lots/*` refresh when a record is submitted or reversed, while restricted source identifiers and details remain hidden. Events written by earlier releases for shipments, recalls, stock operations, inspections, holds and corrective actions remain in the audit log and still invalidate lots for devices that have not synchronized since; only the lot identifier and the event name are exposed.

Saving a workflow sends a `records/*` refresh to readers of the affected form. Invalidate cached record details and refetch open records to get the current review state.

Account creation, updates and CLI provisioning emit a generic `master-data/*` refresh so synchronized personnel references reflect new names and enabled/disabled accounts. These notifications do not expose account audit payloads.

The [Flutter app](../mobile/README.md) uses the bearer-protected `production/offline-pack` and `production/offline-replay` routes for the `personnel` role. The routes reuse the offline production service and enforce account, department, worksheet revision and offline authorization. The mobile queue stores each submission locally until PPMS confirms the atomic transaction. The general device synchronization feed is available separately. Run `php spark ppm:maintenance` periodically to remove expired trace and sync cursors.

Web autosave returns refreshed CSRF metadata on handled errors as well as successful saves. A definite validation rejection releases its old pending payload so corrected input can use a new operation. An unknown network/server outcome retains the exact operation and payload for idempotent reconciliation before newer edits are saved. The authenticated `GET /production/draft-token` endpoint refreshes the editor's current token without changing production data; automatic retries and native Save/Submit use it when needed. Local edits remain recoverable while a request is unresolved.

### Offline production

Open **Production → Offline production** while signed in and choose **Prepare this device**. PPMS downloads the current published worksheets the account can submit and is allowed to use offline. Set an offline passphrase to protect the cached forms and records on that browser. The workspace requires a browser with service workers and Web Crypto, served over HTTPS or localhost.

During an outage, open the PPMS address in the prepared browser, unlock the workspace, and choose an assigned form. **Save on this device** preserves a draft. **Queue for submission** saves it for upload. The workspace shows when the forms were downloaded. Offline reference lists reflect the last preparation or refresh, including up to 1,000 usable lots. New lots produced on another device become available after a refresh.

With the workspace open and the originating PPMS account signed in, queued records upload automatically when the connection returns. If the online session has expired, use **Sign in to PPMS** and return to the offline tab to resume uploads. **Sync now** checks for an available server on demand. The server rechecks account and department permissions, the current form revision, required values, and lot usability before posting. A record stays in the queue until the server confirms it. A record needing correction remains available in the device list. Calculations are finalized by the server.

Use **Download encrypted records** to keep a recovery copy on a separate device. After a server restore, prepare the browser with the same PPMS account, then import the recovery file with its original offline passphrase. The restored PPMS database must retain the account and relevant form definitions. The offline file recovers locally captured production records. The regular PPMS database backup remains necessary for server history and configuration.

The editor saves an uncertain operation's exact payload to local storage before sending it, for automatic and native draft saves. Restoring after reload replays that operation before saving newer local edits. An older idempotent receipt cannot downgrade the server version already loaded on the page. Recovery cannot switch the record while a save is in flight or replay a different record's operation through an already saved editor. A successful native first-save redirect clears its confirmed local copy. Unchanged pending data is stored once; newer edits retain a separate exact pending payload. Local recovery remains subject to browser storage availability. A storage failure keeps a visible warning until a local write or confirmed server save succeeds; native Save falls back to an in-page request so an uncertain response does not navigate away from the only remaining copy.

## Workspace navigation and dialogs

The shared black, white and red theme supports light and dark modes. The sidebar separates daily work, review tools and administration, with navigation limited by current permissions. Desktop users can press Ctrl/Cmd+K to find a page. On mobile, opening navigation moves focus into the menu, keeps it within the menu and makes the underlying workspace inactive until the menu closes.

Use dialogs for bounded tasks and keep document work on its normal page:

| Task | Interaction |
| --- | --- |
| Start production | **New record** opens a searchable chooser containing only the published forms available to the user. Selecting a form opens the complete worksheet. |
| Account, master-data and role changes | Shared add/edit dialogs preserve the table's search and pagination after a successful save. |
| Record follow-up, amendment and controlled reversal | Separate dialogs keep the official document and its history visible on the underlying page. Amendment choices use readable field labels and follow the selected section and row. |
| Template archive | **Archive this revision** asks for a required reason, validates it on the server and saves it in the `template.archive` audit event. |
| Form setup help | **Setup guide** opens the instructions without displacing the form builder. |
| Report downloads | **Export** offers the formats for the current report, retaining its applied dates, month, report mapping or operational mode. |
| Audit detail, lot detail and sync conflict | Focused dialogs show the selected entry or action. Audit payloads render as literal text. |

Production worksheets, the form builder, the monthly mapping builder, report filters and record history remain full-page workflows. The modal work does not change posting, review, reversal or department-scoping rules.

`dialogs.js` provides `PPMS.openDialog`, `PPMS.closeDialog` and `PPMS.setDialogBusy`, plus declarative `data-dialog-open` and `data-dialog-close` hooks. Native dialogs keep keyboard focus inside, allow Escape when idle and return focus to their opener. Backdrop clicks retain entered values. Pending saves block duplicate submission and dismissal; native POST forms retain their submitter's name/value. Record-action and archive validation failures restore submitted values and reopen the matching dialog with its error focused. No extra permission is conferred by a dialog or hidden field; the existing service authorization and concurrency checks remain authoritative.

## Verification commands

Run smoke commands only with `PPMS_INTEGRATION_TEST=1` against a disposable migrated database named `ppms_test*`. Seed the catalog before the integration suites. The commands deliberately create records and balances. Browser tests assume a freshly migrated and seeded database (they use fixed lot codes), so rebuild the disposable database before each full run.

| Command | Main coverage |
| --- | --- |
| `composer lint` / `composer test` | PHP syntax, domain rules, all source schemas, formulas/conditions/protected fields, bounded graph-volume cases. |
| `node --check public/assets/<file>.js` | JavaScript syntax; CI checks every public asset script. |
| `php spark ppm:smoke` | Official posting, rollback, idempotency, genealogy/cursors, balances derived from records, enforcement of holds and rejections, optional review, corrections and monthly/native reports. |
| `php spark ppm:form-smoke` | Multiple tables, generated codes, exact conversion factors, formula tampering, conditional rollback, protected amendments and reconciliation. |
| `php spark ppm:account-smoke` | Account administration and role permissions; enforcement of existing holds and rejections, balance and expiry; the retired `held` policy making an available lot. |
| `php spark ppm:system-smoke` | Device lifecycle, scoped synchronization/conflicts, review queues, dashboard queries, lot lookups and the availability they report. |
| `php spark ppm:concurrency-smoke` | Concurrent consumption without overspending. |
| `php spark ppm:operational-smoke` | Report date boundaries, balance reconciliation including historical movements from before the retirement, material-safe yield, review history, scope and XLSX/PDF signatures. |
| `php spark ppm:review-regression` | Current-version review decisions, correction reopening, amendments/stale pages, legacy history, roles and independent posting. |
| `php spark ppm:amendment-regression` | Complete normalized amendment history, conditional removals, formula cascades, no-op rejection, protected stock and current-version review behavior. |
| `php spark ppm:password-regression` | Configured hash byte limits, ASCII/UTF-8 boundaries, account creation/reset, CLI provisioning and unchanged legacy credential verification. |
| `php spark ppm:sync-regression` | Real personnel, warehouse and quality officer roles, other-department production, earlier quality events, personnel reference invalidations, private event filtering and cursor advancement. |
| `npm run test:browser` | Chromium workflows: production, lots and genealogy from records, retired pages and routes answering 404, reports and exports, the visual builder, document entry and printing, draft recovery, configuration-error recovery, account administration, session revocation and API authorization. |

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

Verify source fields, required values, units, conversions, code/expiry rules, material mappings and all PR-003 mappings with authorized personnel. Exact reproduction of every printed form/report has not been certified. Decide how the plant will control material that must not be used before it is cleared, because PPMS no longer places holds. Complete plant operator review, a production-to-traceability pilot and a documented mock trace exercise before production acceptance. The actionable checklist is in [ACCEPTANCE.md](ACCEPTANCE.md).
