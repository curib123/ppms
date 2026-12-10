# PPMS acceptance and verification log

## Modal workflow and navigation refinement (December 10, 2026)

This follow-up builds on the merged initial-editor repair (`843e7b7`). Short tasks now use shared dialogs: choosing a production form, record follow-up, amendment, controlled reversal, template archive, setup help, report exports and audit details. Worksheets, builders, report filters and record history remain on their full pages. The shared interface has a quieter light/dark palette, compact table controls, grouped navigation, desktop Ctrl/Cmd+K page search and a mobile navigation focus trap.

Dialog behavior includes focus entry/return, Escape while idle, preserved input after backdrop clicks, pending-save dismissal/duplicate protection and validation recovery. Account and master-data saves restore the replacement row's Edit link, use the search field if the row leaves the filter, and preserve a user's later focus choice while a response is pending. The archive reason is now required server-side and retained in the existing audit event; no migration is needed.

### Local verification

PHP 8.4.28, MariaDB 11.8.9 and Playwright 1.51.1 Chromium were used with disposable test accounts and a freshly migrated/seeded database.

| Gate | Observed result |
| --- | --- |
| PHP lint; domain, form/schema and 10,000-node graph checks | Passed |
| Application JavaScript and browser-spec syntax; `git diff --check` | Passed |
| Complete Chromium suite | **55 passed, 0 failed** in 3.9 minutes; one worker, no retries |
| Final focus/save regression run after the focus refinement | **10 passed, 0 failed** in 34.6 seconds on a freshly rebuilt database: administration, master data/synchronization, modal navigation and roles |
| New workflow coverage | Ten scenarios cover the searchable chooser, actual filtered exports, safe audit details, keyboard/mobile navigation, dialog busy state, native submission semantics, record-action recovery and audited archive reasons |

The full run also covers existing autosave/recovery, source worksheets, Excel entry, printing, fullscreen zoom/pan, traceability, roles, permissions and reports. Existing tests now open the production chooser before selecting a form. Visual checks covered desktop and 390-pixel mobile layouts, including light/dark dialog styles and scroll bounds.

An initial targeted rerun reused the full run's conflict fixtures: the existing synchronization assertion matched two identical resolution notes. Rebuilding the disposable database removed that fixture collision; the assertion and application behavior were not weakened.

The [follow-up branch's GitHub Actions runs](https://github.com/curib123/ppms/actions?query=branch%3Abuild%2Frefine-modal-workflows) provide the separate PHP 8.3/MySQL 8.4 integration, encrypted backup/restore and complete browser-suite gate. The pull request records the exact final run. Local MariaDB results do not substitute for that MySQL gate.

## Initial modal-editor completion (December 10, 2026)

The supplied [`initial` commit, `03f8184`](https://github.com/curib123/ppms/commit/03f81842dc3123153e1b0a6c88c24b96db95cdb4) moves account, master-data and role editing into dialogs and adds dialogs for synchronization conflict resolution and traceability lot details. This section tracks completion of that change. The older sections below describe earlier revisions and do not establish the result of this repair.

### Supplied commit: observed failure

[GitHub Actions run 48439349740](https://github.com/curib123/ppms/actions/runs/48439349740) ran the supplied commit on PHP 8.3 and MySQL 8.4. Its final result was **failure**:

| Gate | Supplied commit result |
| --- | --- |
| Dependency installation and CodeIgniter scaffold | Passed |
| PHP lint; domain, form and graph-volume tests | Passed |
| JavaScript syntax | Passed |
| Fresh migration, catalog seed and ten MySQL integration commands | Passed |
| Encrypted database backup and isolated restore | Passed |
| Chromium browser acceptance | **42 of 44 passed**; two editor-workflow failures |

Both browser failures concerned lost list context after saving. `administration.spec.cjs` expected the People table to retain the searched account name; `management-tabs.spec.cjs` expected the master-data table to retain the searched supplier name. Both search inputs had become empty. The existing assertions are retained as regression coverage.

### Repair scope and verification

The repair commits any visible search text before refreshing a saved editor's table. This prevents DataTables' delayed search from being overwritten by an older query; an unchanged query retains its current page. Unexpected AJAX errors now keep the JSON/CSRF response contract. An administrator who changes access on one of their own assigned roles is immediately sent through the existing session-revision check; description-only role changes preserve the session. The unfinished commented-out help sketch in `SystemSmoke.php` was removed. Production posting rules, retired modules and source-form mappings are outside this repair's scope.

Local verification used PHP 8.4.28, a fresh disposable MariaDB 11.8.9 database and Playwright 1.51.1 Chromium. This environment supplements, rather than replaces, the MySQL 8.4 CI gate:

| Command or check | Repair result |
| --- | --- |
| `composer install --no-interaction --prefer-dist` | Passed; installed the locked packages and generated the CodeIgniter scaffold |
| `php tools/lint.php` | Passed |
| `composer test` | Passed: domain, form/schema and 10,000-node graph checks |
| `node --check` for application JavaScript and the added browser spec; `git diff --check` | Passed |
| `php spark migrate --all`, `php spark db:seed PpmCatalogSeeder`, test-account provisioning and `php spark ppm:browser-fixture` | Passed on the disposable local database |
| `npx playwright test tests/browser/administration.spec.cjs tests/browser/administration-contract.spec.cjs tests/browser/management-tabs.spec.cjs tests/browser/roles.spec.cjs` | **6 passed, 0 failed** in 28.5 seconds |

The new assigned-role regression uses its own administrator account. It verifies that a metadata edit keeps the session, a permission edit immediately returns to sign-in, and the saved permission is present after signing in again. Existing account/master search assertions remain unchanged. A separate browser reproduction using the actual DataTables and editor assets also confirmed the original empty-search failure and the repaired retained query.

The repair commit [`64f4a59`](https://github.com/curib123/ppms/commit/64f4a591a35c5eee29bc42e88e0a8b4204909b2e) subsequently passed [GitHub Actions run 48441382195](https://github.com/curib123/ppms/actions/runs/48441382195): all ten MySQL 8.4 integration commands, encrypted backup/restore and **45 of 45 Chromium scenarios**, with no retries. [PR #8](https://github.com/curib123/ppms/pull/8) was merged into `master` as `843e7b7`. The supplied commit's results remain baseline evidence. No deployment or plant acceptance is claimed.

## Quality assurance removed (December 9, 2026)

The quality assurance page, its API, permissions, inspection status, dashboard chart and quality report were removed. Tables and rows were kept, and lots already held or rejected stay blocked. The December 7 sections below describe the system **before** this removal; their quality assurance criteria and scenarios no longer apply.

Run locally on a clean, disposable MySQL 8.4 database with PHP 8.4 and Chromium. **Not run through GitHub Actions**; no backup/restore drill, deployment or plant sign-off.

| Gate | Result |
| --- | --- |
| PHP lint, domain, forms and graph-volume tests | Passed |
| JavaScript syntax | Passed |
| Fresh migration and seed | Passed |
| Ten integration commands (`ppm:account-smoke` replaces `ppm:quality-smoke`) | Passed |
| Chromium browser acceptance (40 scenarios) | 39 passed on the full run. *PPM-003 checkmarks drive the totals and only entered releases are printed* failed once on its print assertion, then passed alone and with the rest of its file. |

## Simplification and optional quality assurance (December 7, 2026)

This pass retired the inventory, stock-operation and dispatch/recall modules, rebuilt quality assurance as an optional layer over production records, and re-verified the whole system. See [Simplified architecture](IMPLEMENTATION.md#simplified-architecture) for what changed.

**What this evidence is.** Everything below was run locally on a **clean, disposable MySQL 8.4 database** (migrated from scratch, seeded, then filled by the commands themselves) with PHP 8.4 and Chromium. It has **not yet been run through GitHub Actions**, no backup/restore drill was repeated, nothing has been deployed, and no plant operator or QA officer has signed anything off. The earlier CI evidence further down belongs to the previous architecture.

### Final run

| Gate | Result | What it shows |
| --- | --- | --- |
| `tools/lint.php` and the domain, forms and graph-volume scripts (what `composer lint` and `composer test` run) | Passed | PHP syntax, domain rules, all 26 source schemas and 49 sheets, formulas/conditions/protected fields, a 10,000-node chain traversal and cycle audit. |
| JavaScript syntax | Passed, 9 of 9 scripts | `node --check` on every `public/assets/*.js`. |
| Fresh migration and seed | Passed | Every migration including the additive `OptionalQualityAssurance`, then the catalog seed, on an empty database. |
| `ppm:smoke` | Passed | Posting, rollback, idempotency, genealogy, balances derived from records, enforcement of holds and rejections, reviews, corrections, monthly/native reports. |
| `ppm:form-smoke` | Passed | Multiple tables, generated codes, exact conversions, formula tampering, conditional rollback, protected amendments. |
| `ppm:quality-smoke` | Passed | The optional-QA rules in the table below, plus account administration. |
| `ppm:system-smoke` | Passed | Devices, scoped synchronization/conflicts, review queues, dashboard queries, lot lookups. |
| `ppm:concurrency-smoke` | Passed | Two real connections raced for the same stock: one committed, one was rejected, **4.000000 kg** remained. |
| `ppm:operational-smoke` | Passed | Manila date boundaries, balance reconciliation including movements from before the retirement, material-safe yield, QA and review history, XLSX/PDF output. |
| `ppm:review-regression` | Passed | Version-bound optional reviews, reopened queues, stale posts, legacy history, independence from posting and QA. |
| `ppm:amendment-regression` | Passed | Complete normalized amendment history, no-op rejection, protected stock. |
| `ppm:password-regression` | Passed | Byte limits, ASCII/UTF-8 boundaries, resets, legacy verification, CLI provisioning. |
| `ppm:sync-regression` | Passed | Personnel, warehouse and QA roles, other-department production, cascading QA holds, private event filtering, cursors. |
| Chromium browser acceptance | **46 of 46 passed** in 5.0 minutes (one worker, no retries, none flaky) | See the scenario list below. |

Browser tests assume a freshly built database because they use fixed lot codes. The suite ran against such a database, after a full rebuild.

### Acceptance criteria and evidence

| # | Criterion | Evidence |
| --- | --- | --- |
| **Removed modules** | | |
| R1 | Inventory & quality, Stock operations and Dispatch & recalls are absent from navigation, pages, dialogs, web routes, API routes and permissions. | Browser: no such links for production personnel or administrators; `/inventory`, `/stock`, `/stock/reconcile`, `/distribution` and `/recall` answer 404; `/api/v1/inventory`, `/stock/*`, `/shipments` and `/recalls` answer 404. `AuthGroups` no longer defines `ppm.inventory`, `ppm.adjust`, `ppm.dispatch` or `ppm.recall`. A source search finds no remaining use of the removed services or views outside migrations and the historical-data readers below. |
| R2 | Shared services and historical data needed by records, traceability, reporting and integrity are kept. | A from-scratch migration passes with every table retained. `ppm:operational-smoke` reconciles historical transfers, wastage and adjustments, and `ppm:smoke` confirms balances still reconcile after reversal. The reversal guard that refuses a lot an earlier shipment sent out, and the sync mapping of earlier shipment/recall events to lot refreshes, are retained in the code; nothing can create such data any more, so they are not separately exercised. |
| **Records as the source of truth** | | |
| D1 | Lots, balances and genealogy are derived from submitted records, with no manual stock entry. | Browser: a receipt of 10 and a transformation of 5 leave **5** with produced 10 / consumed 5 / remaining 5; forward and backward traces list the right lots and edges; each lot names its source record. `ppm:smoke`. |
| D2 | A reversal compensates and keeps history. | Browser: reversing a record returns the source quantity (3 → 8 remaining) and retires the lot it made, and both stay traceable. `ppm:amendment-regression`. |
| D3 | Official posting needs only a successful submission and server validation. | Browser: a record is "official" immediately after submit with review enabled and no inspection. `ppm:smoke`, `ppm:review-regression`. |
| **Quality assurance** | | |
| Q1 | Exactly three sections: Specifications, Optional inspections, Corrective actions. | Browser asserts the three tabs in order; QA page tests. |
| Q2 | Specifications carry criteria, limits, units and acceptable values, with revisions and history. | `ppm:quality-smoke` (revision history, scheduled vs current, stale publication refused, inspections bound to their revision). Browser: publish, view and revise a specification through the dialogs. |
| Q3 | QA can inspect any submitted lot; the lot's information is retrieved from its record; results are passed, failed, pending or not inspected; nothing uninspected counts as passed. | `ppm:quality-smoke` ("an uninspected lot must read not inspected, never passed", lot detail retrieved from the record, measured failures fail on the server). Browser: the inspection dialog shows the lot, material, source record and current specification without retyping; the "Not inspected" filter lists only uninspected lots; lot grids read "Not inspected", never "Passed". |
| Q4 | Corrective actions link to records, lots or inspections, have an owner and target date, move open → in progress → resolved → verified and keep full history. | `ppm:quality-smoke` (links, independence of the verifier, stale updates refused, history, scoping to assignees). Browser: a failed inspection → action → resolve → independent verification → re-inspection → release. |
| **Optional inspection and enforceable holds** | | |
| O1 | A missing or pending inspection never blocks consumption; a configured specification does not make inspection compulsory. | `ppm:quality-smoke`: with a specification configured, an uninspected lot and a lot with a pending inspection were both consumed. Browser: uninspected and pending lots stay usable and a passing inspection changes nothing. |
| O2 | Explicit QA holds, holds that followed a failed inspection, and rejections are enforced. | `ppm:quality-smoke` refuses each of the three and leaves the balance unchanged; a failed inspection cannot relax a rejection. Browser: a held lot and a rejected lot are each refused by a real record submission; the held lot is then released by QA and used, and its reason stays in the lot's history. |
| O3 | Lifting a hold is deliberate. | `ppm:quality-smoke`: expired material, unverified corrective actions and an unacknowledged failed inspection each prevent release; releasing does not silently release downstream lots; a cascade hold reaches every lot made from the held lot. |
| O4 | Expiry, quantity and data-integrity checks remain. | `ppm:quality-smoke` (over-consumption and expired lots refused), `ppm:concurrency-smoke`, `ppm:form-smoke`, balance reconciliation in `ppm:smoke` and `ppm:operational-smoke`. |
| **Preserved functions** | | |
| P1 | Dashboard, production records, dynamic form builder, optional document review, traceability, reports and exports, user and role management, system administration, API and synchronization all still work. | Browser: dashboard charts, record entry and submission, visual builder, draft recovery and printing, reports and native exports, account administration and session revocation, API authentication. `ppm:system-smoke`, `ppm:sync-regression`, `ppm:review-regression`, `ppm:password-regression`. |
| P2 | Document review stays independent of quality assurance. | `ppm:review-regression` (posting and QA independent of review). The two have separate permissions: `ppm.review` for Document reviews, and `ppm.qa`, `ppm.specify` or `ppm.corrective` for Quality assurance. |
| **Interface** | | |
| U1 | Obsolete navigation is gone; Quality assurance uses clean tabs in the existing theme. | Browser navigation and QA tests; visual review of the page in both themes. |
| U2 | Light and dark modes and responsive behaviour. | Browser: each QA tab shows no page-level horizontal scrolling at 1440, 1280, 1024, 768 and 390 px, and the page and its inspection dialog render in both themes (screenshots captured; contrast was checked by eye during review, not asserted). The shared interface test covers persistent themes and responsive navigation. |
| U3 | Tables, filters, search, dialogs and buttons are consistent. | The QA page uses the same `PPMS.table` component, filter bar, modal and button styles as Production, Traceability and Reports. |
| **Data safety** | | |
| S1 | No destructive migration. | One migration, additive only; fresh and upgrade paths both run. See [IMPLEMENTATION.md](IMPLEMENTATION.md#upgrading-an-existing-installation). |
| S2 | Permissions are enforced by the server. | Browser and `ppm:quality-smoke`: personnel cannot publish specifications, inspect lots or open actions and see only their own assigned actions; an auditor gets 403 on `/quality`; personnel get 403 on configuration. |

### Browser acceptance scenarios

| Area | Scenarios | What each proves |
| --- | --- | --- |
| Quality assurance (`quality.spec`) | 6 | Specifications are published, viewed and revised through their dialogs. Inspection is optional: uninspected and pending lots stay usable in real record submissions and a passing inspection changes nothing. A failed inspection holds the lot, which stays refused until corrective work is verified by someone else and the lot is re-inspected. Explicit holds and rejections stay enforceable, cascade to downstream lots and can be released. Personnel see and work only their own corrective actions. No tab scrolls the page sideways at 1440, 1280, 1024, 768 or 390 px, and the page and inspection dialog render in light and dark, including on a phone. |
| Lots, genealogy, reports (`operations.spec`) | 2 | Lots, balances and genealogy come from records (produced, consumed, remaining, source record, forward/backward traces); monthly mapping, operational report and XLSX/PDF exports work; a reversed record retires its lots and returns the source quantity. |
| Production, permissions, API (`workflow.spec`) | 2 | Sign-in, record entry, save, submit with review enabled, lot lookup in a picker, genealogy page, reports, lot grid with source record and "Not inspected", restricted pages and the retired pages 404, QA tabs, audit history, mobile navigation; REST login, scoped token, retired API routes 404, logout. |
| Accounts and sessions (`quality-admin.spec`) | 2 | Creating, suspending and protecting accounts; sessions revoked by a password change, role downgrade or suspension. |
| Shared interface and builder (`ui.spec`, `template-worksheet.spec`, `configuration-recovery.spec`) | 9 | Persistent themes, real charts, table filters, responsive navigation, the visual builder, worksheet headings, rejected template and report configuration recovered, stale report-source responses ignored. |
| Paper worksheets and entry (`egg-worksheet.spec`, `spreadsheet-entry.spec`, `document-fullscreen.spec`) | 17 | Source sheets drawn, typed, pasted, saved and printed on their own paper; mobile fit for four forms; spreadsheet ranges entered atomically; fullscreen, touch zoom and pan. |
| Draft recovery (`autosave.spec`) | 8 | Rejected saves, uncertain automatic and manual saves across reload, newer local edits, older receipts, cross-record guards, unavailable storage, stale-token Save and Submit. |

### Form coverage audit

The brief asks to confirm that production forms capture what the removed modules handled, and to report what is missing instead of silently losing it.

| What the removed modules handled | Where it lives now | Gap |
| --- | --- | --- |
| Lot code, material, quantity, expiry, supplier code | Output rows of a mapped production form | None for mapped forms. **The 26 seeded source forms ship as drafts with no material mappings**, so until a document controller verifies and publishes a mapping they record data but create no lots. |
| Which lots a step consumed | Input rows (lot reference and quantity) of a mapped form | Same as above. |
| Quality status, release | Availability and inspection status in Quality assurance | None. |
| Storage location | Optional location field in a mapping; `MAIN` by default | **Transfers between locations are no longer recorded.** Historical transfers remain in reports. |
| Wastage and rejects | About 30 source-form fields (Wastage, Rejected, Damaged and similar) hold them as record data | **They do not reduce a lot's balance** unless a process mapping consumes the quantity; the balance report shows wastage only for history. |
| Manual stock adjustments and counts | Nothing, by design | **A physical-count difference cannot be recorded.** Correct the record by amendment or reversal. |
| Reservations | Nothing | No new reservations. Existing ones still reduce what can be consumed. |
| Customers and shipments | A few source forms hold customer and delivery text ("RIC customer", "WIC customer", "Delivery date", "Delivered") | **No structured link from lot to customer**, so there is no customer-level recall scope. |
| Recall investigation | Forward genealogy plus a QA hold with cascade, and corrective actions | No recall case file and no customer notification. The earlier cases remain in the database. |

If the plant needs customer-level recall scope, it needs a form that records which lots each customer received. Adding that is a configuration and mapping decision, not something to restore as a module.

### Known gaps and decisions

- **`pending` no longer means quarantined.** Under the earlier release a new lot with the `pending` policy could not be used until QA released it; it is now available. Mappings that relied on that must use the explicit `held` policy. Plant QA needs to choose which materials, if any, start held.
- **Seeded forms create no lots** until their mappings are verified (above). This is unchanged from the earlier release but matters more now that nothing else creates lots.
- **Retained, unused structures.** The stock ledger, balances by location, reservations, shipments, recall tables, customers and storage locations stay in the schema for history and reconciliation. Nothing writes new shipments, recalls or manual movements. Removing them would be destructive and needs a retention decision.
- **No API aliases** for the retired routes; clients must move to `lots` and `quality/lots/{id}/status`.
- **Phones.** Wide tables scroll horizontally inside their panel at phone widths instead of collapsing into cards.
- **Not re-run in this pass:** the encrypted backup and isolated restore drill (it needs `age` and the CI database), GitHub Actions, realistic plant volumes and printers. The restore check still compares location and global balances, which the retained tables keep valid.

### Browser scenarios replaced by this pass

The earlier dispatch/recall, stock and inventory scenarios were removed with their modules. Their intent is now covered by: lots, balances and genealogy from records and a reversal (`operations.spec`); retired pages and routes answering 404 (`workflow.spec`); and QA specifications, optional inspection, holds, rejections, cascades, corrective actions, personnel scoping and responsive layout (`quality.spec`).

## Earlier verified history (previous architecture)

These runs verified the release before the simplification. They exercised stock operations, dispatch and recall, which no longer exist; the posting, review, amendment, password, synchronization, draft-recovery and backup behaviour they proved is covered again by the final run above, except the backup drill.

| Date | Runtime commit | CI run | Browser scenarios | Main additions |
| --- | --- | --- | --- | --- |
| December 3, second re-audit | [`4c88bd0`](https://github.com/curib123/ppms/commit/4c88bd03a6c10fb71f2fe7043f7c99ad3178c7fc) | [47026605993](https://github.com/curib123/ppms/actions/runs/47026605993) | 19 of 19 | Complete amendment history, password byte limits, report source ordering, draft recovery across reloads, rejected configuration recovery, personnel reference invalidations ([PR #6](https://github.com/curib123/ppms/pull/6)). |
| December 3, audit | [`f43d262`](https://github.com/curib123/ppms/commit/f43d2623814f9a7abc8743d5c2af6ed7eb05ffd1) | [47018572008](https://github.com/curib123/ppms/actions/runs/47018572008) | 10 of 10 | Live recall containment, version-bound review decisions, restricted inventory invalidations, autosave recovery ([PR #5](https://github.com/curib123/ppms/pull/5)). |
| Earlier | [`dfa9eea`](https://github.com/curib123/ppms/commit/dfa9eea764768a405563bf99a733ad3e9a036761) | [46826054578](https://github.com/curib123/ppms/actions/runs/46826054578) | 7 of 7 | First complete verified implementation: production, visual builder, themes, QA/admin, session revocation, API tokens ([PR #4](https://github.com/curib123/ppms/pull/4)). |

Those runs also covered the encrypted backup and isolated restore (matching record counts, reconciled balances) and the concurrent-consumption race. Their intermediate failures, all fixed before the runs above, were a re-entered submit event, a session-filter alias replaced by Shield, a fixed test date that crossed midnight in Manila, and a clock-pause margin in an autosave test. The review migration still preserves historical actions with a nullable `record_version`; unknown historical approvals do not satisfy the current-version queue.

## Source and manufacturing decisions

| Source issue | Required decision or acceptance evidence |
| --- | --- |
| PI-001 shelf life says eight months; primary-packing coding says six | Authorized QA must select and publish the applicable product/code/expiry policy. No automatic reconciliation is supplied. |
| PI-001 date is `09/01/19` | Confirm intended day/month order and controlled effective date. The literal source value is retained; no effective date is guessed. |
| Vanilla row uses ml; a source total says kilos | Confirm the intended unit and any approved conversion. Labels do not justify a mass/volume conversion. |
| Attendance sheets contain signatures, not absence classifications | Supply an explicit approved attendance rule/source; do not infer AWOL/LOA from missing entries. |
| Egg-white/yolk breaking sheets may describe the same eggs | Approve the authoritative egg-count source and mappings to prevent double counting. |
| Three PR-003 workbooks use Excel serial `44287` | Source extraction resolves this to **1 April 2021**; the earlier 1 May hardcoding is corrected. Verify mapping semantics, monthly totals and native output against plant expectations. |
| Source forms and printed output | Verify the 24 forms in use, and any locally held PI-001, against their source documents, on screen and on paper. PPM-005 and PPM-006 are reserved. Exact print fidelity has not been certified. |

## Remaining plant/deployment acceptance

- [ ] Run the repository's GitHub Actions verification on this change and keep the result with this log.
- [ ] Verify and publish each form's required fields, units, conversion factors, lot codes, expiry rules and input/output material mappings. Seeded forms remain drafts that create no lots.
- [ ] Decide, with plant QA, which materials (if any) must start on hold, which need specifications, and what the corrective-action target dates should be. Inspection is optional; nothing here makes it compulsory.
- [ ] Decide how customer-level recall scope will be captured, if the plant needs it (see the form coverage audit).
- [ ] Resolve the source decisions above and publish authorized material specifications and inspection criteria for the materials that will be inspected.
- [ ] Confirm PR-003 source-version/field mappings with production personnel; treat unconfigured or unobserved metrics as blank, not zero.
- [ ] Validate material-specific yield and any labor-productivity definition; quantities of unlike materials/units cannot be combined into an invented percentage.
- [ ] Confirm real department/role assignments and operator access; optional review remains separate from official posting and from quality assurance.
- [ ] Have plant operators and QA review the configured forms, reports and the Quality assurance page on their actual devices and printers; retain their acceptance record.
- [ ] Measure realistic plant volume/concurrency, graph depth and response times in the intended hosting environment; complete deployment/security configuration review.
- [ ] Complete an encrypted backup and restore drill using the intended infrastructure, keys, retention and recovery objectives.
- [ ] Pilot production-to-traceability with operators and QA, and record a mock trace-and-hold exercise (trace a lot forward, hold it with its downstream lots, release it); obtain documented plant acceptance.
- [ ] Deploy only through an explicitly authorized release process. No production deployment has been performed in this work.

Keep production data and private source documents out of Git and disposable test databases. Passing software tests, merging a branch and approving manufacturing configuration are separate evidence records.
