# PPMS v1.2 acceptance and verification log

## Evidence for the hardening release
Runtime commit: f092e94a986d43b3f038856b40d8f12cbec6cb30
CI: https://github.com/curib123/ppms/actions/runs/46819368593
Result: all CI steps successful, MySQL smoke checks successful, two Playwright tests passed.

- [x] Fresh MySQL 8.4 migrations and draft catalog seeding.
- [x] PHP syntax and domain tests, JavaScript syntax.
- [x] Official submission without optional review; rollback on invalid stock; idempotent requests.
- [x] Graph forward/backward traversal and cursor integrity; Kahn audit.
- [x] Stock ledger, transfers, reservations, dispatch, recall and reconciliation.
- [x] Audited non-stock amendment; reject dependent reversal; compensate unused receipt.
- [x] Configurable monthly report data, XLSX/PDF file-signature checks.
- [x] Chromium browser/API acceptance: login, scoped templates, save, submit, genealogy, inventory, reporting, navigation, unauthorized access, bearer token revocation.
- [x] No Flutter application created.

## Remaining mandatory production acceptance
- [ ] Verify all 28 original PPM documents plus PI-001; exact layouts, required fields, process mappings, unit conversions and existing code rules.
- [ ] Resolve shelf-life discrepancy with authorized QA; configure material specifications, inspection criteria and release policy.
- [ ] Complete QA specification versioning, corrective-action tracking and controlled approval role assignments; review stays optional.
- [ ] Finish grouped/multi-table forms and advanced calculations/conditional inputs; validate original printed form and report output fidelity.
- [ ] Confirm PR-003 Egg Preparation, Forming and Baking metric mappings with production personnel; unmapped metrics remain blank and must not be treated as zero.
- [ ] Complete web account/department administration, richer dispatch and recall follow-up, and remaining master-data workflows.
- [ ] Incremental API synchronization pull/device lifecycle if retained for future mobile clients. Flutter is out of scope.
- [ ] Real production volume, concurrent stock consumption, long graph traversal, security and backup/restore acceptance.
- [ ] Pilot real receiving-to-dispatch workflow and conduct a documented mock recall; operator and QA sign-off.

Merge of the verified hardening increment does not certify full production readiness. Draft templates and unresolved manufacturing rules must not be enabled without authorized review. Keep production data out of Git and test databases.
