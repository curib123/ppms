# PPMS v1.2 acceptance and verification log

## December 3 re-audit corrections

The second correction pass addresses complete amendment history after normalization, password byte limits and effective-password reset checks, report source-response ordering, draft recovery across reloads, preservation of rejected builder input, and personnel reference invalidations. It adds `ppm:amendment-regression` and `ppm:password-regression`, extends `ppm:sync-regression`, and expands browser acceptance from 10 to 19 scenarios.

Runtime commit [`4c88bd03a6c10fb71f2fe7043f7c99ad3178c7fc`](https://github.com/curib123/ppms/commit/4c88bd03a6c10fb71f2fe7043f7c99ad3178c7fc) passed [CI run 47026605993](https://github.com/curib123/ppms/actions/runs/47026605993) with PHP 8.3, MySQL 8.4 and Chromium. **All 19 browser scenarios passed in 1.7 minutes.** All PHP/domain/MySQL suites, concurrent consumption, operational reports and encrypted backup/isolated restore passed. [PR #6](https://github.com/curib123/ppms/pull/6) tracks this correction pass.

| Regression | Observed result | Verified behavior |
| --- | --- | --- |
| `ppm:amendment-regression` | Passed | Conditional field removals and calculated changes appear in normalized history; no-op requests leave versions, audit and operation receipts unchanged; stock protections and current-version review behavior remain enforced. |
| `ppm:password-regression` | Passed | ASCII/UTF-8 byte limits, Shield login, rejected and accepted resets, legacy verification, unchanged state on rejection and actual CLI provisioning. |
| Expanded `ppm:sync-regression` | Passed | Personnel create/rename/suspend/re-enable/provision refresh references for authorized roles without exposing private account events; cursor advancement and restricted inventory refreshes remain correct. |
| Chromium draft recovery | **8 of 8 passed** | Rejected saves, uncertain automatic/native saves across reload, newer local edits, older receipts, cross-record guards, unavailable storage with safe in-page retries and stale-token Save/Submit. |
| Chromium configuration recovery | **4 of 4 passed** | Rejected template/report submissions retain edits, malformed configuration remains safely editable, stale source responses cannot replace current fields and added report sources inherit aggregation. |
| Existing browser workflows | **7 of 7 passed** | Production, operational reports, visual builder, responsive interface, QA/admin, session revocation and API authorization. |

Concurrent consumption again committed one request and rejected the competing request, leaving **4.000000 kg**. The encrypted backup restored into an isolated database with matching record counts and reconciled inventory balances.

The first [run 47025038963](https://github.com/curib123/ppms/actions/runs/47025038963), runtime `539beffb67b8dadb931550e5c97509ec2ff245cb`, passed all backend and backup/restore checks and 17 of 18 browser scenarios. The remaining test stopped before product assertions because its 100 ms clock-pause target expired between browser calls. The pause margin was corrected. The final run also includes compact pending-draft storage, truthful storage-failure warnings, an in-page Save fallback, and the additional unavailable-storage regression.

These changes add no database migration. New credentials follow the configured hasher's byte limit (72 UTF-8 bytes with the shipped bcrypt configuration); a replacement equivalent to the existing password is rejected before any account mutation. Existing login verification remains compatible. Immediate official posting, optional document review, material QA and manufacturing acceptance requirements remain independent.

## December 3 audit corrections

The follow-up implements four source-review findings: live recall containment after interleaved production, version-bound review decisions and reopened queues, authorized inventory invalidations across restricted source events, and autosave recovery after rejected or uncertain requests.

Runtime commit [`f43d2623814f9a7abc8743d5c2af6ed7eb05ffd1`](https://github.com/curib123/ppms/commit/f43d2623814f9a7abc8743d5c2af6ed7eb05ffd1) passed [CI run 47018572008](https://github.com/curib123/ppms/actions/runs/47018572008) with PHP 8.3, MySQL 8.4 and Chromium. **All 10 browser scenarios passed**, including all three new autosave cases. All existing PHP/domain/MySQL suites, concurrent consumption, operational reports and encrypted backup/isolated restore passed again. [PR #5](https://github.com/curib123/ppms/pull/5) tracks these corrections.

| Added regression | Observed result | Verified behavior |
| --- | --- | --- |
| `ppm:recall-regression` | Passed | Descendants and shipments added after investigation are contained; the original snapshot is preserved, evidence samples are bounded, stale versions are rejected, dispatch/consumption are blocked and hold changes roll back atomically. |
| `ppm:review-regression` | Passed | Decisions bind to the current record version, corrections and amendments reopen the queue, notes/checks preserve correction state, stale reviews are rejected and legacy history remains visible. Official posting and material QA stay independent. |
| `ppm:sync-regression` | Passed | Authorized inventory refreshes reach restricted roles after shipment, other-department production and recall events without disclosing the source records; cursors advance and empty replays stay empty. |
| Chromium autosave recovery | **3 of 3 passed** | Corrected input saves after a real validation rejection; a committed response lost in transit is reconciled idempotently before newer edits save; native Save and official Submit work after another request rotates the token. |

Concurrent stock consumption again committed one request and rejected the competing request, leaving **4.000000 kg**. The encrypted backup restored into an isolated database with matching record counts and reconciled inventory balances. The operational browser scenario also verifies the recall containment summary.

The review migration preserves historical actions with a nullable `record_version`; unknown historical approvals no longer satisfy the current-version queue. Review API callers must include the current record version. These corrections do not change immediate official posting or independent material QA gates.

The first follow-up [run 47017909248](https://github.com/curib123/ppms/actions/runs/47017909248), runtime `5315da424c087b30cdf92f11357596c9e08db519`, passed all PHP/MySQL suites, all three new service regressions, encrypted backup/restore and all three autosave regressions. Browser acceptance was 9/10: an existing operations test requested the fixed date December 2 while its ledger movements were posted on December 3. The test now derives its production/monthly and inventory report windows from Asia/Manila time and retains its stock-row and export assertions; it passed in the complete follow-up run above.

## Earlier verified software implementation

Runtime commit: [`dfa9eea764768a405563bf99a733ad3e9a036761`](https://github.com/curib123/ppms/commit/dfa9eea764768a405563bf99a733ad3e9a036761).

[CI run 46826054578](https://github.com/curib123/ppms/actions/runs/46826054578) completed successfully with PHP 8.3, MySQL 8.4 and Chromium. **All 7 browser scenarios passed.** The runtime's Composer and npm dependencies are locked. [PR #4](https://github.com/curib123/ppms/pull/4) tracks the follow-up delivery and merge; the preceding centralized redesign was merged in [PR #3](https://github.com/curib123/ppms/pull/3).

| Gate | Observed result | Verified behavior |
| --- | --- | --- |
| PHP, JavaScript and domain validation | Passed | Syntax, all source schemas, decimal formulas, conditions and protected amendments. |
| Fresh MySQL migration and catalog seeding | Passed | MySQL 8.4 disposable database with all migrations and draft source catalog. |
| Production/inventory integration | Passed | Atomic posting/rollback, idempotency, optional review, genealogy, stock, distribution, corrections and native reports. |
| Multi-table form integration | Passed | Multiple tables, generated codes, conversions, formula protection, conditional validation and reconciliation. |
| QA and administration | Passed | Specification revisions, inspections, corrective actions, release gates, account changes and permissions. |
| Synchronization and follow-up | Passed | Device/cursor scope, conflict resolution, reviews and recall follow-up. |
| Concurrent consumption | Passed | Separate MySQL connections: one stock consumption committed, the competing request was rejected, leaving 4.000000 kg. |
| Graph traversal and cycle audit | Passed | Iterative traversal and cycle checks over a 10,000-node chain; not a production load benchmark. |
| Operational reports | Passed | Manila date boundaries, inventory reconciliation, material-safe yield, QA/review history, scopes and native exports. |
| Encrypted backup and isolated restore | Passed | Encrypted dump, empty test database restore, record-count comparison and reconciled inventory balances. |
| Chromium browser acceptance | **7 of 7 passed** | Production, visual builder, themes/mobile, QA/admin, session revocation, dispatch/recall/report mapping and API authentication. |
| Visual/output review | Completed | Light/dark dashboard, builder, document and 390px mobile captures; generated inventory PDF and Excel content. Original-form print certification remains a plant task. |

### Browser acceptance scenarios

1. Multi-lot dispatch, recall follow-up and visual monthly/operational report mapping.
2. QA inspection failure/hold, corrective action, independent verification, release and account administration.
3. Existing-session revocation after password reset, role downgrade and suspension; old credentials and forbidden access rejected.
4. Persistent themes, Chart.js dashboards, table search/filter reset and responsive navigation.
5. Visual creation, draft saving, publication and immediate submission of a multi-table form; server summary and mobile layout checks.
6. Authenticated production, genealogy, inventory, reporting, department scope and permission enforcement.
7. REST authentication and Shield bearer-token behavior.

### Verification history

- [First redesign run 46823388290](https://github.com/curib123/ppms/actions/runs/46823388290), commit `02b6ab57ee0fe63a80966da02d6dba70fb3e854b`: PHP/MySQL passed; 3/5 browser tests passed. The submit handler confirmed the action but sent no POST because it re-entered a canceled submit event. The handler was repaired and both affected scenarios subsequently passed.
- [Follow-up run 46825070022](https://github.com/curib123/ppms/actions/runs/46825070022), commit `19f8512d5cff5cf70b615e795057ab193e36c3df`: backend/report/backup checks passed; 6/7 browser tests passed. Shield's registrar replaced the application's session-filter alias. The application now uses its own `ppm-session` alias; the unchanged revocation regression passed in the verified run above.
- [Earlier hardening run 46819368593](https://github.com/curib123/ppms/actions/runs/46819368593), runtime commit `f092e94a986d43b3f038856b40d8f12cbec6cb30`: historical PHP/MySQL and two-browser-test acceptance.

Automated acceptance proves the exercised software behavior. Manufacturing configuration, realistic plant workloads, intended infrastructure and operator/QA sign-off have their own evidence requirements below.

## Implemented capability inventory

- Shared light/dark interface, black/white/red design, Chart.js dashboards, server-side searchable tables and reference selectors.
- Visual template/process builder; **29 draft source templates, 45 tables, 472 header/table fields and 27 summaries**; grouped layouts, defaults, conditions and safe server-side calculations.
- Immediate official posting after validation, optional review, exact decimal stock/genealogy, controlled amendments and compensating reversals.
- Versioned QA specifications, inspections, corrective actions, controlled reviewer roles, account/department maintenance and master-data archiving.
- Location stock, reservations, multi-line dispatch, recall history/holds, device registration/revocation, scoped pull/push synchronization and conflict tracking.
- PR-003 monthly mapping and exports; inventory/yield/quality/review operational reports and backup/restore tooling added for the follow-up.

These capabilities are implemented and verified as recorded above. Flutter and production deployment are outside the delivered scope.

## Source and manufacturing decisions

| Source issue | Required decision or acceptance evidence |
| --- | --- |
| PI-001 shelf life says eight months; primary-packing coding says six | Authorized QA must select and publish the applicable product/code/expiry policy. No automatic reconciliation is supplied. |
| PI-001 date is `09/01/19` | Confirm intended day/month order and controlled effective date. The literal source value is retained; no effective date is guessed. |
| Vanilla row uses ml; a source total says kilos | Confirm the intended unit and any approved conversion. Labels do not justify a mass/volume conversion. |
| Attendance sheets contain signatures, not absence classifications | Supply an explicit approved attendance rule/source; do not infer AWOL/LOA from missing entries. |
| Egg-white/yolk breaking sheets may describe the same eggs | Approve the authoritative egg-count source and mappings to prevent double counting. |
| Three PR-003 workbooks use Excel serial `44287` | Source extraction resolves this to **1 April 2021**; the earlier 1 May hardcoding is corrected. Verify mapping semantics, monthly totals and native output against plant expectations. |
| Source forms and printed output | Verify all 28 PPM documents plus PI-001, grouped fields and reference layouts. Exact print fidelity has not been certified. |

## Remaining plant/deployment acceptance

- [ ] Verify and publish each form's required fields, units, conversion factors, lot codes, expiry rules, input/output allocation and material release policy. Seeded forms remain drafts with no automatic stock mappings.
- [ ] Resolve the source decisions above and publish authorized material specifications and inspection criteria.
- [ ] Confirm PR-003 source-version/field mappings with production personnel; treat unconfigured or unobserved metrics as blank, not zero.
- [ ] Validate material-specific yield and any labor-productivity definition; quantities of unlike materials/units cannot be combined into an invented percentage.
- [ ] Confirm real department/role assignments and operator access; optional review remains separate from official posting and material QA release.
- [ ] Have plant operators and QA review the configured source forms and reports on their actual devices and printers; retain their acceptance record.
- [ ] Measure realistic plant volume/concurrency, graph depth and response times in the intended hosting environment; complete deployment/security configuration review.
- [ ] Complete an encrypted backup and restore drill using the intended infrastructure, keys, retention and recovery objectives.
- [ ] Pilot receiving through dispatch and record a mock recall with operators and QA; obtain documented plant acceptance.
- [ ] Deploy only through an explicitly authorized release process. No production deployment has been performed in this work.

Keep production data and private source documents out of Git and disposable test databases. Passing software tests, merging a branch and approving manufacturing configuration are separate evidence records.

## Release-safeguard correction (pending CI)

The next migration adds persistent recall-lot membership, backfills earlier recorded holds and blocks QA release, dispatch and consumption while any associated recall is unresolved. QA must hold the complete live scope, explicitly attest shipment reconciliation where applicable, and verify unchanged containment before closing. Closing never releases a lot automatically; reopening re-holds the current scope. Archived template drafts remain readable but cannot be posted. Automated coverage was extended; this entry does not claim the new tests have passed.

Additional correction work adds a server-side production-report grid, explicit API pagination for report/template/reference lists, mandatory draft/submit operation IDs at REST boundaries and exclusion of active recall holds from usable lot selectors. Reopening a recall invalidates synchronized lot caches. These changes are pending independent CI verification. The optional document-review workflow remains intentionally non-gating; no new approval mandate or manufacturing configuration is inferred.

The verification workflow adds locked Composer and npm security audits and a manual Firefox/WebKit verification option. No new browser-engine or dependency-audit result is claimed until the corresponding workflow completes.
