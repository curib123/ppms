# PPMS web implementation — v1.2 target

## Scope
This is an initial operational web/backend implementation of the PPMTS architecture. No Flutter application or mobile code is included. All records are official immediately after successful server validation and commit. Optional document review never gates posting. Quality releases remain independent.

## Setup (PHP 8.2+, MySQL 8, Composer)
Required PHP extensions: intl, mbstring, mysqli, bcmath, gd, zip, dom and the XML extensions required by PhpSpreadsheet and mPDF; enable OpenSSL and standard PHP extensions. A network connection is required during dependency and asset installation only. The PHP/DB runtime is LAN-first.

1. Clone this branch and create a new empty MySQL database named ppms with an application database user. Do not use a root DB account.
2. Run composer install. Its post-autoload script creates the standard CodeIgniter scaffold from the installed framework release, preserving PPMS-owned source files. Run php tools/bootstrap.php manually if Composer scripts were disabled.
3. Copy .env.example to .env and set the database credentials and app.baseURL. Use production mode, HTTPS, secure session cookies and a public/ document root for deployment. Set security.csrfProtection to session. Do not commit .env.
4. Run php spark migrate --all, then php spark db:seed PpmCatalogSeeder.
5. Run php tools/assets.php to install the pinned Bootstrap, jQuery, DataTables and Cytoscape assets locally.
6. Create an administrator using the CLI. Set PPMS_USER_PASSWORD securely via a local environment variable, then run php spark ppm:user admin@example.com admin admin. Remove the environment variable afterward. Do not use a shared or default password. Create personnel accounts with an assigned department ID: php spark ppm:user operator@example.com operator personnel 1. No public registration.
7. Run php spark serve for local development, or use Apache/Nginx with public/ as the web root.
8. In Forms & configuration, verify document fields and controlled revisions, set up lot-reference columns and process mappings, and publish a verified revision. No draft is usable for production before publication.

## Functional scope
- Shield web sessions, bearer-token REST access, group permissions and department-scoped records.
- Master-data creation, draft template catalog for all 28 PPM forms plus PI-001, editable versioned schemas, simple visual field builder, safe aggregate calculations.
- Save drafts, optimistic version checks, official submission, fixed-point quantities, transactional input/output lots, immutable ledger, graph edges, audit history and idempotent operation IDs.
- Plant-wide authorized lot search, forward/backward iterative BFS, SplQueue, visited hash, 100-node default / 500-node maximum, bounded edge pages, opaque one-time cursors bound to user and graph revision. Kahn audit and BFS cycle validation.
- DataTables server-side record/lot lists, Bootstrap desktop/responsive views, document fullscreen and zoom, Cytoscape graph and accessible list.
- Optional reviews, independent quality release/hold/rejection, active submitted-only date-range reports, CSV, native XLSX and PDF exports.
- Location-aware stock ledger, transfers, reservations, wastage, authorized adjustments, and balance/ledger reconciliation.
- Customer master data, atomic shipment API, single-line dispatch web form and immutable forward-trace recall investigation snapshots.
- Audited non-stock amendments, conditional compensating reversals of intact unused output lots, permanent retirement of reversed lots and audit viewer.
- PR-003 monthly summary catalog (Egg Preparation, Forming, Baking) with controlled column definitions and versioned administrator-approved source mappings; unconfigured metrics remain blank.
- Versioned REST routes and ordered sync push for draft/submit operations. No Flutter, mobile SQLite, full sync pull or device registration.

## Production mapping
Each repeatable row is a separate event. For input mappings select a lot_reference field and a quantity field with the approved material's base unit. For outputs configure measured quantities, a code field or generated unique code, and a release policy (pending by default). Input/output mappings may also identify a location_reference field using location_field; otherwise MAIN storage is used. Reservations reduce available stock and must be released before ordinary consumption. All input lots in a row contribute to each output. Split independent allocations into distinct rows. For a monitoring-only form leave process mapping empty. Never map both transfer and consumption as material consumption; model actual transformations only. Supplier lot codes and UUIDs are preserved separately. A new lot is generated for each output, including rework.

The source-document catalog is draft-only and intentionally does not automatically post stock. It preserves document numbers and known controlled revision/date metadata but uses flattened column approximations, not exact grouped/merged-cell layouts. Document QA must confirm the proposed base units, quantities, actual codes, process mappings, expiry rules and release policies. In particular the primary-packing versus product-information shelf-life discrepancy remains unresolved. Do not publish incomplete or unverified forms.

## API
All protected routes are under /api/v1 and require Authorization: Bearer TOKEN. POST auth/login accepts email/password and returns a 12-hour token; POST auth/logout revokes it. The auth/me, master-data, templates, records, lots, traceability/search, traceability/{uuid}/forward, traceability/{uuid}/backward, reports, quality/{uuid}, reviews/{uuid}, and sync/push endpoints use the same services as web controllers. Trace page query parameters: limit (1–500) and cursor. If a cursor expires or graph revision changes, restart the trace. A cursor may only be advanced once. Run php spark ppm:maintenance periodically to delete expired cursors.

Draft payload: id (UUID, optional on initial save), operation_id (UUID recommended), form_version_id, production_date (YYYY-MM-DD), version (0 for new or current draft revision), header object, rows array. Quantity values must be decimal strings. Submit payload: version and a fresh operation_id. A repeated operation ID with the identical request returns the original response; differing request content is rejected. The sync push endpoint accepts an ordered operations array of up to 50 save_draft or submit entries; each operation has an operation_id and payload. It stops at the first rejected operation. Review action is not needed to submit. Additional routes: POST records/{uuid}/amend, POST records/{uuid}/reverse, POST stock/operations, GET stock/reconcile, POST shipments, POST recalls, GET recalls/{uuid}. The same immutable ledger and authorization checks apply to web and API operations.

## Controlled reports and corrections
The three PR-003 monthly report layouts preserve the supplied workbook's headings, document/revision/series and source document references. A report mapping identifies exact published form version IDs, fields, section (header, rows or summary), aggregation (SUM, COUNT, DISTINCT or TEXT), and an explicit unit conversion factor when needed. Configure and publish only verified mappings. No observation or unmapped field is shown as zero; distinct counts and text do not receive automatic monthly totals. Native exports preserve decimal strings and identifiers without evaluating spreadsheet formulas. Corrections require a reason and current record version; stock/genealogy fields cannot be amended directly. A reversal is allowed only for intact output stock without downstream consumption, shipment, active reservations or incompatible movements. Reversal retires those output lot identities and restores original consumption by location; original events and genealogy remain historical. Dependent or legacy cases require manual authorized investigation.

## Tests
- composer lint
- composer test
- In a disposable MySQL database named ppms_test* with all migrations applied, set PPMS_INTEGRATION_TEST=1 and run php spark ppm:smoke. It exercises receiving, split outputs, atomic rollback, optional review, idempotency, forward and backward traversal, cursor revision invalidation, quality state, transfers, reservations, dispatch, recall, stock reconciliation, amendments, reversals and report exports.
- Browser tests: npm install, node tools/vendor-assets.mjs, npx playwright install chromium. On a disposable migrated/seeded database provision the test accounts as described in .github/workflows/verify.yml; run php spark ppm:browser-fixture with PPMS_INTEGRATION_TEST=1, then npm run test:browser with PPMS_BROWSER_PASSWORD set. Never provision CI test credentials in a real database. The Chromium suite exercises login, scoped forms, draft/submission, genealogy, inventory, reporting, responsive navigation, permissions and bearer-token login/revocation.
- Verified evidence: GitHub Actions run 46819368593, runtime commit f092e94a986d43b3f038856b40d8f12cbec6cb30. All CI steps passed including two Playwright tests. See docs/ACCEPTANCE.md for outstanding requirements.
- The full application still requires runtime, authorization, browser, load, backup/restore and plant-specific acceptance tests. Never run the smoke command against production.

## Remaining implementation / acceptance
This is a verified functional development increment, not a fully implemented or production-certified v1.2 release. Remaining work includes exact grouped/multi-table paper layouts, controlled template/process mappings for every source document, richer formulas/conditional fields, validated product-specific code and expiry rules, QA specification/check/corrective-action workflows, complete web account and department administration, multi-line dispatch web UX, recall follow-up actions, incremental sync pull/device registration (if still desired for future clients), large-volume benchmarks, concurrency/load and recovery tests, verified PR-003 calculations and operator/QA sign-off. Default deployment is a single plant; the plant-wide genealogy access is an explicit permission scope. The local development server is not a production deployment.

## Deployment
Use a LAN server, InnoDB, HTTPS, least-privilege credentials, secure cookies and an isolated public web root. Configure log rotation, encrypted off-site backups and restoration tests before rollout. Keep template drafts and actual company production documents private. Do not commit production exports, credentials or personnel data.

## Recovery from the initial migration failure
The original first migration used the reserved MySQL identifier row_number. The corrected schema uses row_index. Fresh disposable databases migrate cleanly. If a prior failed migration left partially created tables in an existing database, back up and inspect the schema before any repair. Do not blindly rerun or drop tables containing production data. MySQL DDL is not fully transactional.
