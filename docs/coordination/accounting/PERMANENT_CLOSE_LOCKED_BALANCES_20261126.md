# Permanent close — locked balances (2026-11-26)

**Status: NOT APPROVED.** PR #202 has been merged to main, but no permanent-close approval, production migration, data mutation, or deployment is authorized by this record.

## Approved ancestry

- Fixed base: #175 at `9c7b5eca59559d12439ec164dc64f78df278344a`.
- Accepted continuation: #191 and accepted #195–#201 only.
- The accepted #175-to-#201 ancestry was verified as exactly 40 commits, ending at `e150d285512cbf94854a80b6ad466fee1bd6959c`.
- Excluded: #176–#190, #192–#194, and the foundation branch.
- Integration change: PR #202 was merged into `main` as `bb32a7f52891b63faeb9b8e3c6a4e12987eb4a1b` from tested head `77ff4e96069de0ecd3a6620ab9cbd1d365a77e1a`. This merge does not approve permanent close or production deployment; the gates below remain mandatory.

## Latest repository observation

The PR head before the file-boundary change was `70b84f1e89b23a91ee44915878fcfe0a3e8a4236`, 1,074 commits ahead of accepted #201 with no divergence. The file-boundary change is at `e5681c5c1d92d28f624c00f6e2a2a36e379f7e28`; the current head is `8aac5de1a58462116439b8b3c072459c46be4fd7`, 1,076 commits ahead with no divergence. PR #202 remains open, draft and mergeable; mergeability is not acceptance.

The detailed chronology is maintained in [FINANCIAL_EXCLUSIVITY_DELIVERY_PLAN_20261130.md](../FINANCIAL_EXCLUSIVITY_DELIVERY_PLAN_20261130.md). Four workflows completed successfully on exactly `70b84f1e89b23a91ee44915878fcfe0a3e8a4236`:

- Full-schema MySQL restricted workers, signed three-role close CLI flow and closed-fixture restore: [46922709853](https://github.com/iitij/water/actions/runs/46922709853).
- Review and close grant isolation: [46922710078](https://github.com/iitij/water/actions/runs/46922710078).
- Integrated SQLite and MySQL accounting cycle: [46922710075](https://github.com/iitij/water/actions/runs/46922710075).
- Isolated MySQL restore and populated legacy meter-impact fixture: [46922709890](https://github.com/iitij/water/actions/runs/46922709890).

All four runs and all listed jobs/steps concluded successfully. The candidate then advanced to `e5681c5c1d92d28f624c00f6e2a2a36e379f7e28`, which adds protected external evidence-file checks. No Actions run was attached to `e5681c5` at the time of this update; the `70b84f1` green runs are not validation of that change.

## Four required acceptance gates

1. **Shortage and commitments:** retain actual source documents, recovery proposals/approvals, loss decisions, carry terms, transit/custody/held liabilities, dated destination evidence, and adjacent-period roll-forward. Do not infer opening balances or create receivables/liabilities to force equality. CI fixtures are synthetic; staging evidence is still required.
2. **Actual posting-path coverage:** inventory every live API, Filament, CLI, queue and raw SQL entrypoint and the exact runtime/review/close grants. Zero direct DML alone is not end-to-end exclusivity. Current diagnostic flags remain false until observed proof supports them.
3. **Integrated accounting:** SQLite and MySQL targeted cycle tests passed on ancestor `e538f4a`. Re-run only affected acceptance on the current head; do not repeat unrelated accepted suites.
4. **Independent permanent close:** the candidate has a MySQL close CLI and three-role signed privilege challenge, but the green test creates disposable keys and a file-backed SQLite journal in the same CI process. The target must prove separately protected verifier/journal ownership, distinct worker identities and connections, trusted public keys, two-person approval, immutable snapshots, rollback, replay rejection and consecutive-close continuity. No partial proof may authorize a transition.

## Deployment and data safety

- The hosting target is Namecheap cPanel with MySQL. Owner previously confirmed PHP 8.4; verify actual staging configuration before deployment.
- Do not change production or merge an unaccepted candidate.
- Do not require an empty database, delete/reset subscriber or reading data, or invent historical/opening balances.
- Legacy meter and retired-billing migrations must preserve existing rows; inspect actual staging migration status and impact before running any migration.
- Staging must prove runtime routing, per-process credentials, TLS, backup schedule/retention, and a full restore of database rows, routines, triggers and reading attachments before production approval.

## Current blockers

- The requested historical permanent-close file was absent from the candidate tree; this file now records the current gate state.
- Actual staging access and deployment evidence have not been established in this run.
- The independent verifier/journal is not yet proven separate from the application host/process.
- Strict raw SQL and complete entrypoint exclusivity remain unverified by design.
- Held-cash release and signed-refund restricted execution remain target-unverified.
- Current-head CI is pending; ancestor green runs are not substitutes.
- Production remains unchanged and closure is not certified.

## Staging availability and current boundary

The repository's Namecheap remote/database/backup workflows are manually dispatched from `main`; the remote workflow includes both read-only audits and mutating operations. The PDF stage workflow is only a synthetic PDF-browser trial, not a full Water staging deployment. No full application staging run appears in the recent Actions history. No hosting workflow was dispatched in this run, and no production configuration was changed.

The current close file checks do not prove the verifier's OS identity, external journal ownership, or remote durability. The independent verifier and real staging gates remain unresolved.


## Strict close authorization gate correction (2026-12-02)

The code checkpoint is `c48e0e60b3ce25e29cff1dcfb91a291337fefed2` (implementation `ffc6b46b19498d4ee96e69bb4c2c7be47c401ee0`, QA harness isolation `c48e0e60b3ce25e29cff1dcfb91a291337fefed2`). It closes a fail-open gap: the readiness adapter previously ignored the diagnostic-only `complete_writer_coverage_unverified` blocker while the diagnostic deliberately returned all strict certification flags as false. Signed role observations alone could therefore reach the close coordinator without a proven complete writer boundary.

The new `FinancialCloseReadinessProofSource::assertWriterCoverageCertified` requires, before freeze/prepare/approve:
- `raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `runtime_privileges_verified`, `complete_writer_coverage_verified`, and `closure_authorized` all explicitly true;
- observed operation write surface, no unclassified writes and zero direct financial DML;
- every writer-family and direct-writer entrypoint explicitly verified; and
- every known operational gap explicitly accepted.

`FinancialClosePrivilegeIntent` applies this gate before constructing an intent/challenge, and the readiness proof recomputes it again under the locked transaction before a non-abort transition. Emergency abort and read-only approval replay remain separate. The current diagnostic still reports these flags false, so the real staging close now fails closed rather than appearing certified.

The full-schema QA fixture first proves that the default configuration rejects intent before challenge issuance. It then sets `allow_synthetic_close_certification` only in the disposable `testing` process to retain its signed lifecycle-mechanics scenario, and restores the prior value in `finally`. This is synthetic CI plumbing, not staging or production evidence; the override is ignored outside `testing`.

## Current head and CI status (2026-12-02)

PR #202 remains open, draft and unmerged on `release/resume-175-final-accounting-integration`; base `main` remains `0681c12f47d6b542c35d6d487a2bb810762bfb16`. The fixed #175-to-accepted-#201 ancestry remains 40 commits, and #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` to code head `c48e0e6` is 1,081 commits ahead with zero behind and the merge base exactly #201. Excluded PR ranges and the foundation branch were not used.

No Actions workflow run is attached to `ffc6b46` or `c48e0e6`; the current head has zero workflow runs and zero commit statuses. The only check run observed on the head is the unrelated `reject-removed-feature` check, successful at [46933940184](https://github.com/iitij/water/actions/runs/46933940184). It is not close acceptance. The last relevant green full-schema/review/integration/restore workflows remain attached to ancestor `70b84f1` only (46922709853, 46922710078, 46922710075, 46922709890); they do not validate this gate correction. The affected full-schema workflow must execute on the new code before any acceptance claim.

No Namecheap workflow was dispatched. The deployment guide requires a separately authorized cPanel-to-Actions SSH key and `NAMECHEAP_SSH_PRIVATE_KEY` secret before its read-only audit can run. The repository still has no full Water staging deployment workflow; the stage-browser workflow is only a synthetic PDF trial. No production data, settings, migrations, or deployment were changed. Permanent close and production delivery remain NOT APPROVED.

## Two-phase close authorization correction (2026-12-02)

The challenge path previously called the final writer certification gate before issuing the privilege challenge. That gate required `runtime_privileges_verified`, although the three-role challenge is the mechanism that obtains that evidence. The ordering was circular.

Candidate commits:
- `15384a5aef1e5d700e547cae393e13bd0b3770ca`: split pre-challenge writer inventory certification from final transition certification.
- `e8bbc410d2ad61e8a844b7956ad0e7d1a0580863`: challenge intent now requires only the pre-challenge inventory gate.
- `a6d465a9df1f59e1b0deb9bc274b148f0215de7a`: add five focused unit tests for the two phases and rejection of incomplete evidence.

The pre-challenge gate still requires independently established raw-SQL exclusivity, complete entrypoint coverage, complete writer inventory, an observed write surface with zero direct financial DML and no unclassified rights, every writer/direct-writer entrypoint verified, and every known operational gap accepted. It deliberately does not claim runtime privilege verification or authorize a close.

After the coordinator consumes the one-use signed challenge from the distinct runtime, review and close identities, the final gate derives `runtime_privileges_verified` from that successful verification. The final `closure_authorized` flag is supplied only after the action-specific period evidence, predecessor, cutoff manifest, snapshot/carry continuity and required guard checks have passed inside the locked close transaction. Abort recovery and read-only approval replay remain separate.

**This corrects gate ordering; it does not certify the candidate.** The current diagnostic still reports raw-SQL exclusivity, entrypoint exclusivity and complete writer coverage as false, and held-cash release/signed-refund operational gaps as unaccepted. Therefore the pre-challenge gate still blocks the real candidate. The five new unit tests have been committed but no CI run or commit status is available for the new head; they are not reported as passed.

At head `a6d465a9df1f59e1b0deb9bc274b148f0215de7a`, the approved #201 ancestry remains exact: 1,086 commits ahead, zero behind, merge base `e150d285512cbf94854a80b6ad466fee1bd6959c`. The branch remains the existing PR #202 branch. No excluded PR range or foundation branch was introduced. No production or staging database, deployment, migration or data was changed.

## Collection-evidence entrypoint and legacy fallback hardening (2026-12-02)

Current candidate source review confirms the earlier PR discussion about evidence paths has since been addressed in the service flow: `NonCashClaimService::submit/reject`, `LateReceiptReviewService::submit` and its rejection branch in `decideInternal`, and `ProspectiveSettlementEntry::decide` route evidence-only writes through `CollectionEvidenceGate`. The gate uses the current server event date in `Asia/Aden` as the effective period date; instrument/payment dates remain provenance. Monetary approvals remain with the gated posting writers.

One remaining fail-open edge was found: if `financial_scopes.water` did not exist and no candidate/verifier flag was enabled, the gate used an ordinary transaction for the legacy path regardless of environment. The candidate now permits that legacy fallback only in `testing` or `local`, with no candidate and no scope row. Missing scope in staging/production now returns `financial_scope_not_configured`; no unbounded evidence write is attempted. The gate still rejects this path outside testing/staging even when a scope exists, so production operation is intentionally not enabled before staging acceptance.

Commits:
- `956eba7e0dba71d66370f96e06d48bfd216c920d`: restrict legacy fallback.
- `ca9b6daa1be7b6a7aa5a8f7f6abdc6a234ffc2ad`: add two policy unit tests.
- `2b3faeddf7ecb227a72695dafd8287c08219f5e0` and `a57afbdd09b7cd99f8736d254cb1da3fa70ae004`: include the close-gate and collection-fallback tests in the targeted full-schema workflow and its path filters.

The five two-phase close-gate unit tests and two collection-fallback policy tests are committed. The affected full-schema workflow now lints the changed services/tests and runs both unit suites before the existing MySQL full-schema scenario. No workflow run or commit status is currently available for head `a57afbdd09b7cd99f8736d254cb1da3fa70ae004`; none of these new tests is reported as passed.

PR #202 remains open, draft and unmerged; current head `a57afbdd09b7cd99f8736d254cb1da3fa70ae004` is 1,093 commits ahead of accepted #201, zero behind, with merge base exactly `e150d285512cbf94854a80b6ad466fee1bd6959c`. Base `main` is `0681c12f47d6b542c35d6d487a2bb810762bfb16`. No excluded PR range or foundation branch was introduced. No staging/production command, migration, data write or deployment was performed.

## Shared legacy-fallback closure across financial entrypoints (2026-12-02)

A broader route audit found the same missing-scope fallback in candidate entry methods: when the feature flag was off and `financial_scopes.water` was absent, several `enabled()` methods returned false, allowing controllers/actions to call legacy `PaymentService` implementations. This was not acceptable outside isolated development/test environments.

Added `FinancialCandidateEntryPolicy` and applied it to `CollectionEvidenceGate`, `ProspectiveSettlementEntry`, `ProspectiveCashReceiptEntry`, `ProspectiveInvoiceEntry`, `ProspectiveRefundEntry`, `ProspectiveSubscriberTransferEntry`, `ProspectiveHandoverEntry`, and `PaymentController::prospectiveVoidApi`. Legacy fallback is now allowed only when environment is `testing` or `local`, candidate mode is off, and the water financial scope is absent. If the scope is absent in staging/production, the call rejects with `financial_scope_not_configured`; if a scope exists, the existing candidate gate is required. The existing testing/staging-only environment guards remain; this does not enable production.

Actual API routes reviewed: `POST /payments`, `POST /subscribers/{id}/collect-payment`, `POST /invoices/pay`, `POST /invoices/{id}/pay`, `POST /payments/{id}/void`, `POST /payments/{id}/void-decision`, `POST /payments/{id}/refund`, `POST /payments/{id}/transfer-account`, plus claim/late-receipt submit, reject, clear and decide routes. The collection/invoice/refund/transfer/void routes now reach the shared candidate entry policy before any legacy fallback. Payment model guards reject delete/restore and financial-field changes; locked invoice model guards reject financial mutation/deletion.

Key commits: `83b7bcde0dcde4d76f6b3505569035d651d899f6` (shared policy), `d5fe16a2277d3b45ef55027233dc0c71065325fc` (evidence gate), `aac279b5fdae0691e5b8e35e7a0ea70d8d5780f6`, `97248410ce764c8bc3ffea07192e7588455d21ad`, `00f4d15f1a72be29e21c4ccee896640e233f03d1`, `5a7a5d83006d5e3bacde8d9747f324a27213d227`, `e1be7693cb1254a8c4c4d6f39565a7c1f23cfa19`, `025069e9a514b876e451e5991e6b5fc3c509c21b`, and `959f5bbca2483ef77cbac5d04f6bd1c14a053f34` (receipt void API). Workflow commit `ca532e17de0a43cb148f85f04911c45ce8aa57a6` adds the void controller to lint/path filters.

The shared policy unit suite remains committed but unexecuted because no Actions run or commit status is available for the current code head. This is a targeted guard improvement, not proof of full writer coverage. The diagnostic still reports raw-SQL/entrypoint/complete-writer certification false, and held-cash release/signed-refund restricted execution unaccepted. No staging or production database, deployment, migration or user data was changed.

## Automatic-only invoice mutation boundary (2026-12-02)

A targeted API/Filament audit found manual invoice mutations still exposed despite the approved automatic-reading invoice path. Closed the server-side entrypoints on this candidate:

- POST /api/invoices, PUT/PATCH /api/invoices/{id}, POST /api/invoices/generate-meter, POST /api/invoices/{id}/correct-historical, and the single/bulk manual recalculate endpoints now reject with HTTP 403.
- ReadingController::bulkInvoice is restricted to APP_ENV=testing; staging and production reject it. The automatic reading-invoice service path was not changed.
- Filament InvoiceResource is read-only for create/edit: only the index page remains, the create header action and manual generation action are removed, and the historical-correction action is removed. Cancellation remains a reversal workflow.

Commits:
- 05636234194f3e34c7c6a1adadb2c8defa24ed96 — API/Filament mutation guards, affected tests, and workflow path/lint/test wiring.
- 32645430d03d1a42a8bd58ce05e8f2aeff5b3a3c — scope the synthetic predecessor-proof override to the single test assertion.
- 8e2354a4bff44109e4568ac7fd9869f6c3b174a6 — verify bulk invoice issuance is unavailable outside testing.

ReadingPeriodInvoiceConsistencyTest now expects manual edit/recalculation to be rejected and verifies that invoice/reading rows remain unchanged; it also covers manual create/generate, historical correction, Filament page exposure, and the staging bulk-invoice denial. The full-schema workflow path filters, lint list and targeted test step were extended for these files.

CI status is still UNVERIFIED on current head. The last observed full-schema run, 46941927307, was on predecessor 9b42a1b22bf3a9c9c01bd9f380aa81e582795091 and failed after 2,137 assertions at FinancialFullSchemaIsolationTest.php:4195: it expected close_privilege_intent_prepared_snapshot_mismatch but the new writer gate correctly failed earlier with close_readiness_unverified:writer_exclusivity_unverified. The test-only synthetic certification override is now scoped around that one predecessor-continuity assertion and restored before the actual coordinator path. No Actions run/check status is available for 8e2354a4bff44109e4568ac7fd9869f6c3b174a6; none of these changed tests is reported as passed.

This closes only the Laravel API and Filament manual invoice add/edit/correction paths. Flutter still contains manual issue/edit/recalculate affordances that must be removed or replaced; invoice draft delete endpoints/actions were not changed and remain a separate retention review item. The automatic-on-reading setting and actor eligibility still require confirmation on staging. Do not claim full invoice-entry exclusivity from this targeted closure.

PR #202 remains open, draft and unmerged. The accepted ancestry is unchanged: merge base exactly #201 e150d285512cbf94854a80b6ad466fee1bd6959c, 1,113 commits ahead and zero behind; from #175 9c7b5eca59559d12439ec164dc64f78df278344a, 1,153 commits ahead and zero behind. No excluded PR range or foundation branch was used as a base. main remains 0681c12f47d6b542c35d6d487a2bb810762bfb16.

The four release blockers remain:
1. Shortage and commitments: synthetic evidence exists; actual source documents and adjacent-period evidence on staging are absent.
2. Posting-path exhaustiveness: API invoice create/edit/correction is now blocked, but Flutter surfaces, other Filament actions, CLI/queue writers and raw SQL are not certified. raw_sql_exclusivity_verified, exclusive_entrypoints_verified, complete_writer_coverage_verified and closure_authorized remain false.
3. Integrated cycle: prior SQLite/MySQL runs are ancestor evidence only; no affected current-head regression run is available.
4. Independent close: test-only signed challenge flow exists, but separate target verifier/journal ownership and actual staging identity separation remain unproven. The close gate must remain fail-closed.

No staging/production command, migration, database write, backup/restore drill or deployment was performed. No subscriber/reading data was repaired, deleted or reset. Production remains unchanged.


## Latest run checkpoint — 2026-12-02

The current code checkpoint is `b0742b82b6df0e13581d286f8806259774646fc6`; the PR branch's latest tip may include coordination-only commits after that code checkpoint. PR #202 remains open/draft/unmerged on `release/resume-175-final-accounting-integration`, based on `main` `0681c12f47d6b542c35d6d487a2bb810762bfb16`.

The exact authorized lineage was rechecked:
- #175 `9c7b5eca59559d12439ec164dc64f78df278344a` → accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c`: 40 commits, no divergence.
- #201 → code checkpoint `b0742b8`: 1,115 commits ahead, zero behind, merge base exactly #201.
- No excluded #176–#190, #192–#194, or foundation branch was used.

On prior code head `c8aa106fb1597a4688c2aae8a6c72cc8d37bc359`, review isolation [46950116317](https://github.com/iitij/water/actions/runs/46950116317) and isolated MySQL restore [46950116351](https://github.com/iitij/water/actions/runs/46950116351) succeeded. Full-schema [46950116333](https://github.com/iitij/water/actions/runs/46950116333) failed before its schema/close scenario: 18 errors, zero assertions in the invoice feature test, all caused by MySQL 1419 when the `protect_user_identity_delete` trigger was created by `2026_11_25_010000_protect_user_identity.php:25`. The workflow set `log_bin_trust_function_creators=1` only after that test. Commit `b0742b8` moves the same setting to an early step on the disposable MySQL service before database-backed tests. This does not grant SUPER to QA or change any application migration.

No Actions run/status was visible for `b0742b8` at the last check; the correction remains unverified. Do not infer success from the ancestor runs. Re-run only the affected full-schema workflow after the new commit is picked up; the review and restore suites passed on the prior head and are unaffected by this workflow-ordering change.

**Approval remains NOT APPROVED.** Actual shortage/recovery/carry documents and adjacent-period evidence on staging are absent; exhaustive Flutter/Filament/CLI/queue/raw-SQL writer coverage and restricted release/refund execution remain uncertified; no current-head integrated SQLite/MySQL cycle is recorded; the independent staging verifier/journal and real two-person close remain unproven. Namecheap staging, backup scheduling, full restore and G2–G6 remain open. No production or staging data/configuration was changed; no subscriber/reading data was repaired, deleted or reset.


## Current execution checkpoint — 2026-12-03

The live PR metadata was re-read before continuing:
- PR #202 remains open, draft and unmerged; branch `release/resume-175-final-accounting-integration`, base `main` at `0681c12f47d6b542c35d6d487a2bb810762bfb16`.
- Current code/test head after the targeted fixture correction: `9149aa0e992cda0d8759ffc86e4740c2cf4a8655`.
- Accepted #201 is `e150d285512cbf94854a80b6ad466fee1bd6959c`. Comparison confirms #201 → current head is 1,122 commits ahead, zero behind, merge base exactly #201. The approved #175 → #201 segment remains exactly 40 commits. No excluded #176–#190, #192–#194, or foundation branch was introduced.
- GitHub currently reports the PR as not mergeable; do not merge. The branch remains the only active candidate.

### Current-head CI observation before the latest test-only correction

On prior head `b87ba421a42f76d2e165fc0303cdddb8cb260406`:
- Review worker isolation [46971623709](https://github.com/iitij/water/actions/runs/46971623709) — success.
- Isolated MySQL backup/restore [46971623715](https://github.com/iitij/water/actions/runs/46971623715) — success.
- Financial full-schema worker isolation [46971623763](https://github.com/iitij/water/actions/runs/46971623763) — still in progress at last observation. Close-gate, collection fallback, automatic-only invoice, refund signature tests, schema migration and restricted grant provisioning steps passed; the real-schema/close-worker step was still running, and the closed-fixture/reading-attachment restore step had not started.
- Final accounting integration [46971623823](https://github.com/iitij/water/actions/runs/46971623823) — failed on both SQLite and MySQL in `CashSessionApiTest::test_late_receipt_review_requires_independent_verified_handover_and_posts_once`: 15 tests, 205 assertions, one failure per engine. The failing request returned 422 with the validation that the cash receipt date must not precede the approved original till close or treasury opening.

### Root cause and narrow correction

The failing test used Laravel `today()` (default UTC) for payment date, treasury opening date, and receipt date. The production service correctly compares the close timestamp after conversion to the business timezone `Asia/Aden`. The CI run occurred at 21:12 UTC, already after midnight in Aden; the test therefore supplied the previous Aden business date and violated the intended cutoff. This is a test-fixture timezone mismatch, not a reason to weaken the financial date guard.

Commit `9149aa0e992cda0d8759ffc86e4740c2cf4a8655` changes only the four date expressions inside that one test to use `today('Asia/Aden')`, including the negative prior-day case. No application service, database migration, production setting, or user data was changed.

No workflow run or commit status was attached to `9149aa0` at the last check. The correction is not yet validated. The next required run is the affected accounting integration workflow on this head; do not rerun the already-green review-isolation or restore workflows solely to refresh badges. The full-schema workflow on `b87ba42` is separate and must be observed to completion before its result is recorded.

### Release gates remain NOT APPROVED

1. Shortage/commitments: synthetic source and carry scenarios exist, but actual dated source documents, approvals, recoverability/loss decisions, owner/due-date evidence and adjacent-period roll-forward have not been demonstrated on staging. Do not invent balances or liabilities.
2. Writer exclusivity: the actual API/Filament paths have targeted guards, but exhaustive Flutter, remaining Filament, CLI, queue, scheduled task and raw-SQL inventory plus effective runtime/review/close grants are not independently certified. The strict flags `raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `complete_writer_coverage_verified`, and `closure_authorized` remain false. Flutter invoice affordances and retained legacy endpoints remain explicit audit items.
3. Integrated cycle: the current-head SQLite/MySQL run failed only at the Aden-date fixture described above; rerun that affected workflow on `9149aa0` and record its actual result.
4. Independent close: synthetic signed three-role CI flow is not proof of a separately owned staging verifier/journal, distinct OS/service identities, trusted external public keys, durable one-use challenge storage, or a real two-person close. The real close must remain fail-closed.
5. Hosting: no full Water staging deployment/verification has been established. Namecheap cPanel SSH authorization, staging routing/credentials/TLS, actual migration-impact inspection, scheduled backup/retention and full restore of MySQL rows/routines/triggers plus reading attachments remain open. G2–G6 and production handover remain open.

No staging or production workflow was dispatched, no migration or database write was performed, and no production setting changed. No subscriber/reading data was repaired, deleted, reset, or used to infer historical/opening balances.


## Execution checkpoint — 2026-12-03 00:25 Asia/Aden

### Authorized lineage and live candidate
- Re-read this close record, the delivery plan and PR #202's delivery objective before continuing.
- PR #202 remains open, draft and unmerged on `release/resume-175-final-accounting-integration`; base `main` is `0681c12f47d6b542c35d6d487a2bb810762bfb16`.
- Current branch head: `2d31187638673834a6b4abe40f4324ebf19eaf1a`. Functional test/client changes are present by `13ece72a21a50e2f92dd4593a0ebb6febad86e39`; later commits only format those methods/tests and add interface documentation, with no behavior change.
- Accepted #201: `e150d285512cbf94854a80b6ad466fee1bd6959c`. Comparison confirms #201 → current head is 1,142 commits ahead, zero behind, with merge base exactly #201. #175 → #201 remains 40 commits. No excluded #176–#190, #192–#194, or foundation branch was used.
- GitHub's mergeability field varied between reads; keep the PR draft and do not merge regardless. No production operation is authorized.

### Integration test failures and corrections
The earlier accounting integration run [46974861440](https://github.com/iitij/water/actions/runs/46974861440) confirmed:
- `CashSessionApiTest` passed after the Aden business-date fixture correction: 15 tests / 223 assertions.
- `SingleCurrentMeterTest` passed after being aligned to automatic reading-based issuance: 31 tests / 195 assertions.
- `PostedFinancialDocumentTest` then failed because its legacy fixtures still expected manual invoice create/update endpoints to return 201/200; the actual API correctly returned 403 under the current policy.

The following affected fixtures were updated on this same branch, without weakening API guards:
- `PostedFinancialDocumentTest`: create invoices through the reading endpoint with automatic issuance enabled; assert manual issue, edit, draft edit and recalculation return 403 without changing the document or ledger.
- `HistoricalTariffTest`: issue from the reading endpoint and verify the historical tariff line/period; a second manual invoice request must return 403 and create no duplicate.
- `MobileConnectivityFixesTest`: its invoice helper now uses automatic issuance from the reading endpoint rather than `/invoices/generate-meter`.
- `SingleCurrentMeterTest`: verifies automatic issue against the sole current meter, rejects manual API issue, verifies the Filament invoice resource is read-only, and preserves an old invoice/receipt through meter replacement using an automatically issued source invoice.
- The Aden-date correction in `CashSessionApiTest` uses `today('Asia/Aden')` only within the affected test; the service's business-date fence was not weakened.

The corrected integration run [46975757720](https://github.com/iitij/water/actions/runs/46975757720) was queued with SQLite and MySQL jobs still queued at the last observation. It has not yet proved the revised suites.

### Flutter write boundary
- `InvoicesRemoteDataSource` now fails locally with `UnexpectedFailure` for manual create, meter invoice generation, update, single recalculation and bulk recalculation. It sends no request for these operations.
- `ReadingsRemoteDataSource.bulkIssueInvoices` likewise fails locally; invoice creation is expected from the source reading flow.
- The Flutter API-contract test now asserts those methods fail without network requests while invoice cancellation retains its operation UUID.
- The `InvoicesRepository` contract comments describe the disabled manual operations.
- No Flutter test/analyzer workflow result is available in the observed CI set. The data-source boundary is implemented, but visible UI affordance removal across all Flutter screens is not yet certified; do not claim full client-surface closure.

### Server entrypoints and financial close
- `InvoiceController::store`, `update`, `generateMeterInvoice`, `recalculate`, and `bulkRecalculate` abort with 403. `ReadingController::bulkInvoice` is available only in the disposable testing environment and returns 403 elsewhere.
- `InvoiceResource` exposes only its index page and reports `canCreate=false` / `canEdit=false`.
- `FinancialCloseCoordinator` requires active database guards and a server-side privilege verification for every non-abort transition. `FinancialCloseReadinessProofSource` additionally requires the MySQL close-worker identity, accepted grants, all candidate switches, complete source evidence, verified predecessor opening, adjacent carry, cutoff manifest, stored snapshot/carry equality and final writer certification.
- `FinancialWriterCoverageDiagnostic` still deliberately reports `raw_sql_exclusivity_verified=false`, `exclusive_entrypoints_verified=false`, `complete_writer_coverage_verified=false`, and `closure_authorized=false`. Held-cash release/reinstatement and signed cash refund remain `target_restricted_execution_unverified`. These are hard blockers, not cosmetic warnings.
- `FinancialSettlementCoverageDiagnostic` emits `shortage_settlement_pending` when unresolved shortage settlement documents remain. The cutoff manifest cannot be hashed/accepted while shortage documents are pending or unmatched.
- `FinancialOutstandingPeriodEvidence` keeps transit, physical custody, held liabilities, pending payout subsets and variance exposure distinct; no historical balance is inferred or netted.

### Current CI state at last observation
- Financial review worker isolation [46975757748](https://github.com/iitij/water/actions/runs/46975757748) — success.
- Isolated MySQL backup/restore [46975757868](https://github.com/iitij/water/actions/runs/46975757868) — success.
- Financial full-schema worker isolation [46975757879](https://github.com/iitij/water/actions/runs/46975757879) — in progress during locked dependency installation; not yet accepted.
- Final accounting integration [46975757720](https://github.com/iitij/water/actions/runs/46975757720) — queued for both engines; not yet accepted.
- The above runs are on functional code head `13ece72`; later branch changes are formatting/interface-documentation only. Do not represent queued or in-progress jobs as passed.

### Remaining release blockers — unchanged
1. Actual dated source documents and independent approvals for shortages, recoverable amounts, loss decisions, held obligations, owner/due-date evidence and adjacent-period roll-forward have not been verified on staging. Synthetic tests do not satisfy this requirement.
2. Exhaustive writer inventory and effective grants remain unverified across API, Filament, Flutter UI, CLI, queue workers, scheduled tasks and raw SQL. Flutter data-source methods now fail closed, but UI affordances and the complete client inventory still need review.
3. The independent close verifier and append-only challenge journal have not been proven on staging with distinct service/OS identities, externally trusted public keys, durable one-use challenge storage and two-person approval.
4. No full Water staging deployment/acceptance is evidenced. cPanel SSH authorization, staging routing/TLS, real migration-impact inspection, scheduled backup/retention and full MySQL plus reading-attachment restoration remain open.
5. G2–G6, final operations/security review and production handover remain open.

No staging or production workflow was dispatched. No migration, database write, data repair, deletion, reset, or historical/opening-balance reconstruction was performed. Subscriber and reading records remain untouched.


## Execution checkpoint — 2026-12-03 02:33 Asia/Aden

### Live candidate and authorized ancestry
- Re-read the delivery objective and this permanent-close record from the active PR branch before continuing.
- PR #202 remains OPEN, DRAFT and UNMERGED on `release/resume-175-final-accounting-integration`, base `main` at `0681c12f47d6b542c35d6d487a2bb810762bfb16`. Live head: `4bb8f6b76bd79f3004b1cc6fdd0f63600ca24218`.
- Accepted #201 is `e150d285512cbf94854a80b6ad466fee1bd6959c`. GitHub compare confirms #201 → head: 1,168 ahead, 0 behind; merge base exactly #201. #175 `9c7b5eca59559d12439ec164dc64f78df278344a` → head: 1,208 ahead, 0 behind. The approved #175 → #201 segment remains 40 commits. No excluded #176–#190, #192–#194, or foundation branch is in the selected ancestry. Do not merge this draft.

### Current-head CI — all five observed successful
The workflows below are attached to the exact live head `4bb8f6b76bd79f3004b1cc6fdd0f63600ca24218`; all are completed with conclusion SUCCESS, and their jobs are completed successfully:
- Final accounting integration [46983595564](https://github.com/iitij/water/actions/runs/46983595564): SQLite job success and MySQL job success.
- Financial full-schema worker isolation [46983595453](https://github.com/iitij/water/actions/runs/46983595453): full-schema MySQL job success.
- Financial review worker isolation [46983595471](https://github.com/iitij/water/actions/runs/46983595471): restricted MySQL job success.
- Isolated MySQL backup/restore [46983595521](https://github.com/iitij/water/actions/runs/46983595521): restore job success.
- Flutter invoice write boundary [46983595446](https://github.com/iitij/water/actions/runs/46983595446): contract job success.

These are meaningful current-head CI passes, including the SQLite/MySQL integrated accounting suite and schema/close-worker isolation. They do NOT constitute staging or production evidence, do not certify every write entrypoint or effective privilege, and do not authorize final close.

### Release gates — still NOT APPROVED
1. **Shortage and commitments:** current CI exercises synthetic scenarios and code paths, but dated original source documents, independent approvals, actual recoverability/loss decisions, owner/due-date evidence, and adjacent-period roll-forward have not been demonstrated against real staging operations. Do not infer opening balances or create unsupported liabilities.
2. **Posting-path exhaustiveness:** targeted Laravel API/Filament and Flutter invoice write-boundary tests pass, and the Flutter screen surfaces have been modified, but exhaustive independent certification across every Flutter affordance, remaining Filament actions, API, CLI, queue, scheduler, imports and raw SQL plus effective runtime/review/close grants remains open. The strict flags `raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `complete_writer_coverage_verified`, and `closure_authorized` remain false. Held-cash release and signed-refund restricted execution still require target-restricted proof.
3. **Integrated accounting cycle:** the current-head SQLite and MySQL workflow passed. Preserve this as CI acceptance; rerun only if a relevant regression is introduced.
4. **Independent permanent close:** CI validates the synthetic three-role flow and worker isolation, not an independently owned staging verifier and append-only challenge journal with separate OS/service identities, externally trusted public keys, durable one-use challenge storage, real effective grants, and an actual two-person close. Keep the coordinator fail-closed.
5. **Hosting and G2–G6:** full Water staging deployment/acceptance, cPanel SSH authorization, staging routing/TLS and secret provisioning, migration-impact inspection on a protected staging copy, scheduled backup/retention and complete MySQL plus reading-attachment restore remain unverified. G2–G6, operational/security acceptance and production handover remain open.

### Safety and next action
No staging or production command, migration, database write, deployment, or configuration change was performed in this run. No subscriber/reading data was repaired, deleted, reset, or used to infer historical/opening balances. Production remains unchanged.

Next: preserve the green current-head CI as accepted evidence; continue the source-level writer/privilege inventory and prepare the protected staging proof package. Do not rerun the five green workflows without a relevant code/workflow regression. Keep PR #202 draft and unmerged until all release gates have independent evidence.


## Post-merge safety clarification — 2026-12-03 04:34 Asia/Aden

PR #202 was merged into `main` by the repository owner while the scheduled verification run was in progress. Merge commit: `bb32a7f52891b63faeb9b8e3c6a4e12987eb4a1b`. This was not performed by this run. The merge incorporates the candidate code; it does not certify permanent close, stage the application, or deploy production.

**Controlling data-safety instruction:** the latest owner instruction explicitly prohibits an empty-database requirement, deletion, truncation, reset or zeroing of current subscriber/reading data. This supersedes any older empty-schema sequence text carried in PR #202's historical body or prior coordination notes. Do not execute the PR body's fresh-schema/drop-table step. Any staging/production preparation must preserve the existing populated MySQL schema and records, first create an independent encrypted backup and restore it to a separate temporary database, compare schema/data/routines/triggers and attachments, and inspect each pending migration's impact before any non-destructive forward migration. No destructive database operation is authorized.

The five candidate workflows were green on the exact pre-merge head `77ff4e96069de0ecd3a6620ab9cbd1d365a77e1a` (runs 47010747062, 47010747046, 47010747040, 47010747189, 47010747024). They are CI evidence for that code head, not proof of a production deployment or independent real-world close. The four strict close flags remain false until externally evidenced. Actual staging shortage/commitment documents, exhaustive writer/grant coverage, separately owned verifier and durable challenge journal, real two-person close, full staging acceptance, G2–G6 and operational handover remain open.

No staging or production workflow, migration, backup against the live host, database write, deletion, reset or deployment was performed in this run. Subscriber and reading records remain untouched. Continue from the merged `main` commit only for safe, non-destructive work; do not deploy or close until all independent gates pass.

## Post-merge verification and current blockers (2026-12-03)

PR #202 was merged to main by repository activity; merge commit `bb32a7f52891b63faeb9b8e3c6a4e12987eb4a1b`, with tested PR head `77ff4e96069de0ecd3a6620ab9cbd1d365a77e1a`. This was not a deployment authorization. The approved ancestry comparison from #201 (`e150d285512cbf94854a80b6ad466fee1bd6959c`) to main reports 1,174 commits ahead, zero behind, merge base exactly #201. The fixed #175-to-#201 segment remains 40 commits. Excluded PR ranges and the foundation branch were not used as the accepted base.

Five candidate acceptance workflows were recorded successful on the tested PR head: accounting integration SQLite/MySQL (47010747062), full-schema MySQL (47010747046), review isolation (47010747040), MySQL backup/restore (47010747189), and Flutter invoice boundary (47010747024). These prove their disposable CI scenarios only; they do not prove Namecheap staging or permanent-close independence.

The subsequent push-to-main workflow sweep exposed separate outstanding CI failures that must be corrected before declaring the repository's wider acceptance green:
- ACC-07 (47012779933), ACC-08 (47012780027), and ACC-06 (47012779877): MySQL migration job fails creating `protect_user_identity_delete` with MySQL 1419 because binary logging is enabled and the CI service variable `log_bin_trust_function_creators` was not enabled before `migrate:fresh`. This is a CI service configuration issue; do not grant SUPER to the application/test account and do not weaken the trigger.
- The SQLite focused regression in those accounting workflows has three stale assertions in `FinancialReversalTest`: historical correction endpoints intentionally return 403 now, while old tests still expect validation 422. Update those tests to assert 403 and unchanged financial rows; do not reopen historical correction.
- Single-meter acceptance (47012779840) fails in `MobileApiIntegrationTest::test_meters_readings_sync_uuid_invoices_and_payments_flow` because it still calls manual `POST /api/invoices/generate-meter` and expects 201. The endpoint is intentionally disabled (403); revise the integration test to assert manual issuance is rejected and verify invoice creation through the approved reading-approval automatic path instead.

The failures above are targeted acceptance regressions, not evidence that financial data was mutated. Flutter collection jobs passed in the affected workflows. The unrelated UI acceptance, icon audit, subscription-removal and legacy UI audit jobs also passed.

The four permanent delivery gates remain open: (1) source-document-backed shortage/commitment and adjacent-period roll-forward on staging; (2) complete live entrypoint and exact runtime/review/close grant inventory including CLI, queue, scheduler and raw SQL; (3) targeted integrated accounting acceptance after the above test/CI corrections; (4) independently hosted verifier and durable journal with distinct identities/connections, trusted keys, two-person approval, immutable snapshots, rollback, replay rejection and consecutive-close continuity. Strict flags remain false until observed proof exists. No Namecheap staging workflow or production deployment was performed in this run. No migration, deletion, reset, empty-database prerequisite, or subscriber/reading data mutation was performed.

Next action: correct the three affected CI workflow configurations and obsolete test expectations in a bounded main-based follow-up PR; rerun only ACC-06/07/08, single-meter, and any directly affected financial acceptance. Then proceed to staging evidence and G2–G6. Production and permanent close remain NOT APPROVED.


## Mainline operations update and targeted CI repair (2026-12-03)

PR #203 was merged by the repository owner as `a193b58b5f12cb200c88e55d1f3313a71280f359` from `0ac4e2be78c18c021ca2cfa05c9c992fdcf9331f`. Its Namecheap refresh workflow now stages Filament assets before publishing, pins the public `index.php` to the repository path, verifies the local HTTP kernel, and increments the service-worker cache key. This is a workflow/code change, not evidence that the full Water application was deployed or accepted on staging.

The owner also dispatched [Initialize first administrator on Namecheap](https://github.com/iitij/water/actions/runs/47020609031), which completed successfully. Its job reports successful SSH host identity verification, upload of a credential-free helper to the private hosting directory, and first-administrator creation/verification without demo data. This run was initiated by the repository owner, not by this continuation. It does not prove full application staging, database migration safety, financial grants, or production readiness.

At `main` head `a193b58b5f12cb200c88e55d1f3313a71280f359`, the fixed accepted #201 commit `e150d285512cbf94854a80b6ad466fee1bd6959c` remains the exact merge base: 1,179 commits ahead, zero behind. No excluded PR range or foundation branch was introduced.

Fresh main-push acceptance runs on this head show:
- ACC-06 [47027512466](https://github.com/iitij/water/actions/runs/47027512466), ACC-07 [47027512536](https://github.com/iitij/water/actions/runs/47027512536), ACC-08 [47027512550](https://github.com/iitij/water/actions/runs/47027512550): MySQL migration fails at `2026_11_25_010000_protect_user_identity` with error 1419 because the disposable MySQL service has binary logging enabled but does not set `log_bin_trust_function_creators`. SQLite also exposes three stale `FinancialReversalTest` assertions expecting 422 where historical-correction routes correctly return 403. Flutter collection jobs passed in these runs.
- ACC-01/02/03/04/05 and reading-period jobs were still in progress at observation time; do not infer their outcome.
- The failure is confined to disposable CI setup and obsolete assertions. Do not grant SUPER to the application user or weaken the identity trigger.

A bounded follow-up branch `fix/post-merge-accounting-acceptance` applies `SET GLOBAL log_bin_trust_function_creators = 1` using the disposable CI MySQL root connection before migrations, never the application identity. It updates the three historical-correction tests to assert 403 and unchanged financial rows, preserving the prohibition on historical corrections. The affected ACC-01–08, reading-period and MySQL single-meter workflows are configured to run on pull requests so this correction can be validated before merge. These changes are not yet accepted; await their exact-head CI results.

No Namecheap deployment, production migration, database mutation, deletion, reset, or subscriber/reading repair was performed by this continuation. The owner-triggered administrator initialization is the only newly observed hosting-side action. The four financial close gates remain open; strict exclusivity flags remain false. Full staging, independent verifier/journal, real shortage/commitment evidence, effective grants, complete writer inventory, G2–G6 and production handover remain unapproved.


The follow-up also corrects the single-meter mobile API integration scenario: it now enables the existing automatic-on-reading setting, verifies the approved reading returns with an invoice, resolves that invoice from the reading record, and asserts the manual meter-invoice endpoint returns 403 without creating a duplicate. The single-current-meter acceptance workflow now runs on pull requests. This is a test alignment change; automatic invoice issuance remains the approved application behavior.


## Exact-head full-regression findings — 2026-12-03

The PR head tested by the targeted workflows is `5a0134b007832a409db29d9868e65bac730374b1`. The PR branch is based directly on current main `a193b58b5f12cb200c88e55d1f3313a71280f359` (compare: 27 ahead, 0 behind; exact merge base main). It does not include the excluded PR ranges as a base.

The focused ACC/reading-period/MySQL single-meter runs at this head are not green: run 47028542112 reports SQLite full Laravel regression failures and MySQL parallel-write timeout. Detailed job findings:
- SQLite job 143987409497: 113 failures, 99 passes, 27,217 assertions. The dominant failures are in older treasury/custody feature tests that still seed or mutate financial state through direct `TreasuryRegisterService` paths after `financial_scopes` exists. The current service correctly rejects ungated opening writes with `gated_treasury_opening_writer_required`; tests also attempt direct mutations now blocked by append-only audit/close/registry triggers. Do not relax these guards. Migrate test setup and operations to the intended gated writer/permit flows, and keep explicit negative tests for direct-write rejection. Also inspect the two retired-billing test failures separately; do not reintroduce retired fields or destructive cleanup.
- MySQL job 143987410016: schema migration and live collection regression passed; `FinancialConcurrencyTest.php` step `Real parallel MySQL financial writes` exceeded its five-minute step timeout. This is not a pass and requires focused diagnosis of lock contention/test harness behavior before changing timeout or production locking semantics.
- Flutter collection job 143987410165 passed.

This full-regression run proves the PR's targeted fixes are insufficient for the broader suite. Keep PR #204 unmerged. Next: inventory all failing direct treasury test entrypoints, convert test fixtures to supported gated operations without weakening runtime fences, isolate the parallel-write timeout, then rerun the affected suites. Preserve the already-green candidate evidence and do not rerun unrelated accepted workflows.

No production/staging action or database mutation occurred. All failures are in disposable CI. The four release gates remain unapproved; no shortage/commitment source evidence, exhaustive effective-grant certification, independent external close verifier/journal, or full staging restore/deployment acceptance has been demonstrated.


## Scheduled verification checkpoint — 2026-12-03 14:26 Asia/Aden

Revalidated PR #204 and exact-head Actions during this continuation.

- PR #204 remains OPEN and unmerged, based on `main`; candidate head is `47daa9da7e434b4d9a563d486b303a0ca477d411`, base head `a193b58b5f12cb200c88e55d1f3313a71280f359`. The PR remains the sole active candidate; no competing branch was created.
- The controlling approved ancestry remains #175 `9c7b5eca59559d12439ec164dc64f78df278344a`, followed by #191 and accepted #195–#201 only. The approved #175→#201 segment is 40 commits; #201 is the accepted ancestry anchor. No excluded range or foundation branch was selected.
- Exact-head workflow listing confirms ACC-01–08 and reading-period acceptance failed, both single-meter workflows failed, and final accounting integration was skipped. Flutter collection passed. The skipped integration workflow is not a pass.
- Job-log inspection confirms SQLite full regression failed with 113 failures / 99 passes / 27,217 assertions. Representative causes remain positive legacy treasury fixtures invoking ungated `TreasuryRegisterService` after `financial_scopes` exists, and a registry test inserting a posting event for nonexistent `treasury_posting` id 99999. The DB source-identity trigger correctly rejects the latter. Fix positive fixtures through the authorized gated writer and valid registered sources; preserve explicit negative direct-DML rejection tests. Do not weaken service guards or triggers.
- MySQL 8.0.46 schema/migration jobs passed their fresh-schema path, but `FinancialConcurrencyTest.php` real parallel-write step exceeded its five-minute limit. The log proves timeout only, not a specific deadlock. Capture worker/connection progress and lock-wait diagnostics before changing lock semantics or timeout.
- MySQL populated legacy meter scenarios failed closed at the explicit duplicate-current-row guard. The fixture contains ambiguous duplicate current rows; no data was changed. Keep this as a migration blocker requiring a non-mutating impact report and owner-reviewed reconciliation policy. Do not select/delete a meter or require an empty database.
- Retired-billing compatibility migrations are preservation markers; acceptance must prove retained invoice/fee records, linked evidence and schema objects, not cleanup.

No code, staging, production, hosting configuration, or database was changed in this checkpoint. No migration, deletion, reset, empty-database prerequisite, subscriber/reading repair, or historical/opening balance inference was performed.

### Required next implementation

1. Convert positive treasury/custody test setup to the authorized gated writer and valid source identity; retain negative direct-write tests.
2. Correct the isolated MySQL smoke harness into distinct positive and fail-closed negative fixtures, and assert unchanged rows/schema/migration ledger on rejection.
3. Verify retired invoice/fee evidence preservation across compatibility migrations.
4. Instrument the MySQL concurrency test to identify the blocked worker/statement and lock wait before making any behavioral change.
5. Rerun only the affected tests, then run the consolidated SQLite/MySQL acceptance package on the new exact head.
6. Keep shortage/commitment staging evidence, exhaustive effective grants/entrypoints, independently owned verifier and durable challenge journal, two-person real close, and full staging/backup/restore/G2–G6 open. The strict flags remain false and production remains NOT APPROVED.


## Scheduled verification checkpoint — 2026-12-03 15:25 Asia/Aden

Re-read the delivery record and exact-head PR workflow results. PR #204 remains open and unmerged; no competing branch was created. The candidate's code remains unaccepted.

### Exact-head CI evidence
- Candidate documentation checkpoint: `398ebec22fe98bbcf74bd11738643966aac98fb2`; its recorded tested code head remains `47daa9da7e434b4d9a563d486b303a0ca477d411`. Do not treat a documentation-only checkpoint as a code fix.
- ACC-01 [47096167051]: MySQL job passed its migration and live-collection regression; SQLite focused collection passed, but full Laravel regression failed. Flutter collection passed.
- ACC-08 [47096167005]: Flutter suite passed; MySQL real parallel financial writes failed at its bounded five-minute step; SQLite full regression failed.
- Single-meter MySQL [47096167065]: fresh-schema scenario passed, while both populated legacy scenarios failed closed before subsequent checks with `single_current_meter_migration_blocked:duplicate_current_rows`. No data was changed. The skipped follow-on steps are not passes.
- Final accounting integration [47096167106] was skipped on both engines; skipped is not accepted.
- Other ACC-02–07 and reading-period runs on this checkpoint also concluded failure. Exact job listings show the trigger-creator setting and migrations now succeed on MySQL; this removes the prior 1419 setup blocker but does not make the suite green.

### Confirmed failure detail
- SQLite full regression remains 113 failed / 99 passed / 27,217 assertions, with 800 warnings and one risky test. Logs identify positive treasury fixtures still calling `TreasuryRegisterService` without its gated writer after `financial_scopes` exists. `TreasuryRegistryVerificationTest` also attempts to register a `treasury_posting` source id 99999 that does not exist; the source-identity trigger correctly rejects it. Update only positive fixture setup to use the authorized writer and real registered source rows; preserve negative rejection assertions and the trigger.
- MySQL concurrency job reaches `Real parallel MySQL financial writes` and fails there. The job summary proves a bounded-step failure, not a specific deadlock. Capture per-worker progress, connection IDs, current statements and InnoDB lock waits before changing production lock order or timeout.
- Legacy meter smoke: fresh schema succeeds; populated synthetic legacy data is deliberately ambiguous (duplicate current rows), so migration aborts with no data changed. Keep a read-only impact report and fail-closed behavior. Do not delete, choose, repair or reset meters/readings.

### Execution boundary and next work
No application code, database, staging, production, hosting configuration, or migration was changed in this checkpoint. The only work was read-only CI/job-log inspection and this coordination update. No empty-database prerequisite, deletion, reset, subscriber/reading repair or inferred historical/opening balance was introduced.

Next implementation must remain on PR #204: (1) correct positive treasury/custody fixtures through gated writers and valid registered source identities; (2) split migration smoke into clean success and populated fail-closed cases with before/after row, schema and migration-ledger fingerprints; (3) prove retired invoice/fee and linked-evidence preservation; (4) instrument MySQL parallel workers/lock waits; (5) rerun affected tests only, then the consolidated SQLite/MySQL package. Shortage/commitment source evidence on staging, exhaustive live entrypoint/effective-grant certification, independently owned verifier and durable challenge journal, actual two-person close, full Water staging and backup/restore, G2–G6 remain open. Strict flags remain false and production remains NOT APPROVED.


## Scheduled verification checkpoint — 2026-12-03 16:32 Asia/Aden

Read-only verification against the live PR and exact-head workflow records:

- PR #204 is OPEN, unmerged, based on `main`. Its API-reported head is `231eb1c2a4ff6b03f1a0e9982de4ebe4c980343a`; base is `a193b58b5f12cb200c88e55d1f3313a71280f359`. The candidate remains the only active PR; no competing branch was created.
- The PR body confirms the scope remains CI/test alignment only: disposable MySQL trigger initialization and tests for historical correction denial. No production/staging DB action is authorized.
- Exact-head workflow listing for `231eb1c`: ACC-01 through ACC-08 and reading-period acceptance concluded failure; both single-meter workflows concluded failure; final accounting integration was skipped. Flutter collection jobs succeeded within the observed runs. Skipped integration is not a pass.
- Job-level inspection: ACC-06 and ACC-08 both failed in the SQLite full Laravel regression and in `Real parallel MySQL financial writes`. The available job summary does not prove a specific deadlock; instrument worker progress, connection IDs, active statements and InnoDB lock waits before changing lock order or timeout.
- MySQL single-meter: `fresh` migration job succeeded, while `legacy-clean` and `legacy-financial` failed at the explicit scenario-success assertion. Preserve fail-closed behavior and capture before/after row/schema/migration-ledger fingerprints in isolated fixtures; do not delete or repair subscriber/meter/reading records.
- Final accounting integration jobs for this head were skipped. No integrated SQLite/MySQL acceptance can be claimed from this run.
- Approved ancestry comparison remains exact: accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` is the merge base, candidate is 1,209 ahead / 0 behind; #175 fixed base is likewise retained. No excluded PR range or foundation branch was selected.

No application code, database, staging, production, hosting configuration, migration, backup, reset, deletion, or data repair was performed in this checkpoint. This entry records evidence only. The four release gates remain open; strict writer/close flags remain false and production remains NOT APPROVED.

Next implementation remains: repair positive treasury/custody fixtures using authorized gated writers and valid registered source identities; separate clean-success from populated fail-closed migration fixtures; prove retired invoice/fee evidence preservation; instrument MySQL concurrency; then run only affected tests followed by consolidated SQLite/MySQL acceptance. Actual dated shortage/commitment evidence, exhaustive live entrypoint/effective grants, independently owned verifier and durable challenge journal, actual two-person close, full staging/backup/restore and G2–G6 remain outstanding.


## Scheduled continuation — exact-head verification (2026-12-03 17:26 Asia/Aden)

Re-read the live PR, this permanent-close record, approved ancestry comparison, and workflow runs attached to the actual PR head.

- PR #204 is OPEN, non-draft, mergeable, and unmerged. Actual head: `cc3fb50ed91321097bdcd4028d37921aefd6f8b2`; base `main` at `a193b58b5f12cb200c88e55d1f3313a71280f359`.
- Compare accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` → head: 1,210 ahead / 0 behind, exact merge base #201. Compare current main → head: 31 ahead / 0 behind. The fixed #175 base remains ancestral; no excluded PR range or foundation branch was selected.
- Exact-head Actions for `cc3fb50`: ACC-01–08 and Reading Period completed with failures; both single-meter acceptance/MySQL workflows failed; Final Accounting Integration was skipped. Flutter collection sub-jobs passed where present. Skipped integration is not acceptance.
- ACC-08 exact run [47116859988](https://github.com/iitij/water/actions/runs/47116859988): SQLite focused live collection passed, but full Laravel regression failed; MySQL migrations and live collection passed, but `Real parallel MySQL financial writes` failed at the bounded five-minute step; Flutter analysis and collection tests passed. This confirms the MySQL trigger-creator CI setup repair is effective, but does not establish the concurrency cycle.
- The permanent-close file itself confirms the four gates remain open: source-document-backed shortage/commitment and adjacent-period roll-forward on staging; exhaustive live API/Filament/CLI/queue/scheduler/raw-SQL entrypoint and exact grant inventory; integrated SQLite/MySQL acceptance on the corrected head; independently hosted verifier and durable journal with distinct identities/connections, trusted keys, two-person approval, immutable snapshots, rollback, replay rejection and consecutive-close continuity.
- The exact-head branch history still records the SQLite regression at 113 failures / 99 passes / 27,217 assertions, including positive treasury fixtures bypassing the gated writer and invalid source identity fixture `treasury_posting` id 99999. Keep the source-identity trigger and direct-DML rejection tests; fix only positive fixtures through authorized writers and valid persisted sources.
- The MySQL timeout is evidence of a timeout only, not a proven deadlock. Instrument worker progress, connection IDs, active statements and InnoDB lock waits before changing lock order or transaction semantics.
- Populated legacy meter fixtures remain ambiguous and fail closed. Preserve all rows and migration ledger on rejection; no selection/deletion/reconciliation of subscriber or reading data is authorized. Retired-billing compatibility migrations must preserve old invoices, fees, linked evidence and schema.

No application code or test was changed in this run. No staging/production action, migration, database write, deletion, reset, subscriber/reading repair, or historical/opening-balance inference was performed. No unrelated green tests were rerun. The only write in this run is this coordination checkpoint.

Next implementation: repair positive treasury fixtures and valid source setup; split single-meter smoke into clean positive and fail-closed populated cases with before/after row/schema/ledger fingerprints; prove retired billing evidence preservation; instrument MySQL concurrency; then rerun only affected tests followed by integrated SQLite/MySQL acceptance. The strict close flags remain false; permanent close, full staging, backup/restore and production remain NOT APPROVED.


## Scheduled continuation — 2026-12-03 18:25 Asia/Aden

Read-only revalidation of the delivery plan, permanent-close record, PR #204 and exact-head Actions evidence.

- PR #204 remains OPEN and unmerged on the sole continuation branch `fix/post-merge-accounting-acceptance`. Its purpose remains limited to restoring post-merge acceptance; it does not authorize application deployment or financial data changes.
- The last exact code head documented and tested in the permanent-close record is `cc3fb50ed91321097bdcd4028d37921aefd6f8b2`. Compare accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` to that head: 1,210 ahead / 0 behind, exact merge base #201. Compare main `a193b58b5f12cb200c88e55d1f3313a71280f359` to that head: 31 ahead / 0 behind, exact merge base main. The branch search confirms the existing continuation branch; no competing branch was created. Do not infer a newer tested code head from documentation-only history.
- Exact-head workflow runs attached to `cc3fb50`: ACC-01–08 and Reading Period concluded failure; Single Meter MySQL and Single Meter Acceptance concluded failure; Final Accounting Integration was skipped. Flutter collection jobs passed where present. Skipped integration is not a pass.
- ACC-08 run [47116859988](https://github.com/iitij/water/actions/runs/47116859988): SQLite focused collection regression passed, but full Laravel regression failed (113 failed, 99 passed, 27,217 assertions; 800 warnings and one risky test). The trace confirms repeated positive treasury/custody test paths call `TreasuryRegisterService` after the financial scope exists and are rejected by `gated_treasury_opening_writer_required`. The registry identity trigger also correctly rejects a test event referencing nonexistent `treasury_posting` id 99999. Repair positive fixtures using the authorized gated writer and real persisted source identity; retain explicit negative direct-DML and invalid-source rejection tests. Do not relax service guards or database triggers.
- The same ACC-08 run: MySQL 8.0.46 migration and live-collection regression passed. The `FinancialConcurrencyTest.php` step `Real parallel MySQL financial writes` exceeded its five-minute action timeout. The log proves timeout only; it does not prove a deadlock. Instrument worker progress, connection IDs, active statements and InnoDB lock waits before changing transaction/lock semantics or timeout.
- Single Meter run [47116859867](https://github.com/iitij/water/actions/runs/47116859867): fresh-schema migration, audit and retired-billing preservation scenario passed. Both populated `legacy-clean` and `legacy-financial` scenarios failed at the explicit scenario-success assertion before subsequent audit steps. Preserve fail-closed behavior and capture before/after row, schema and migration-ledger fingerprints in isolated fixtures; do not delete, select, repair or reset subscriber, meter or reading records.
- The delivery plan confirms the architecture is an end-to-end operation boundary, not per-table procedure wrappers. Its remaining strict requirements include complete live API/Filament/CLI/queue/raw-SQL entrypoint and effective-grant inventory, separate posting/review/close identities, independent verifier and durable challenge journal, actual shortage/commitment source documents and adjacent-period roll-forward, and integrated SQLite/MySQL acceptance.
- No newer Actions run was found for the documentation-only checkpoint beyond the exact tested code head above. No code, staging, production, hosting configuration, database, migration, backup, reset, deletion or data repair was performed in this run. No accepted unrelated suite was rerun.

### Next implementation boundary

1. Convert positive treasury/custody fixtures to the intended gated writer and valid registered source rows; keep negative direct-write and source-identity tests.
2. Split populated legacy meter tests into an explicit non-mutating impact/rejection assertion (including row/schema/migration-ledger fingerprints); separately retain the clean-schema success and retired-billing evidence-preservation proof.
3. Add bounded diagnostics to the MySQL concurrency test for per-worker progress, connection identity, active SQL and InnoDB lock waits; do not infer a deadlock from timeout alone.
4. Rerun only the affected suites, then the consolidated SQLite/MySQL acceptance workflows on the resulting exact code head.
5. Keep staging shortage/commitment evidence, exhaustive effective-grant certification, independent verifier/journal ownership, real two-person close, full Water staging and full backup/restore/G2–G6 open. Strict flags remain false; permanent close and production remain NOT APPROVED.


## Scheduled continuation — 2026-12-03 19:26 Asia/Aden

Revalidated the live continuation branch, approved ancestry, delivery plan, permanent-close record and Actions attached to the current documentation checkpoint.

- The sole continuation branch remains `fix/post-merge-accounting-acceptance`; comparison against `main` reports 33 ahead / 0 behind, with exact merge base `a193b58b5f12cb200c88e55d1f3313a71280f359`. The latest verified checkpoint is `25d369533eaf2a7ab21fe1bf3d84d65370fca31e`. Comparison from accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` to that checkpoint is 1,212 ahead / 0 behind, exact merge base #201; from fixed #175 `9c7b5eca59559d12439ec164dc64f78df278344a` it is 1,252 ahead / 0 behind, exact merge base #175. No excluded PR range or foundation branch was used.
- PR #204 remains open and unmerged. Its current description scopes it to post-merge CI/test alignment (disposable MySQL trigger-creator initialization and assertions for forbidden historical invoice corrections); it does not authorize application deployment or financial data changes.
- Exact-checkpoint Actions for `25d3695`: ACC-01 [47138457987], ACC-02 [47138457813], ACC-03 [47138457939], ACC-04 [47138457981], ACC-05 [47138457967], ACC-06 [47138457819], ACC-07 [47138457889], ACC-08 [47138457989], Reading Period [47138457943], Single Meter Acceptance [47138457908] and Single Meter MySQL [47138458015] all concluded failure. Final Accounting Integration [47138458061] was skipped. Flutter collection subjobs passed where present; this does not offset PHP/DB failures or make integration green.
- ACC-01 SQLite job [144367004970] confirms the full Laravel regression remains 113 failed / 99 passed / 27,217 assertions, with 800 warnings and one risky test. Positive treasury/custody fixtures still hit `gated_treasury_opening_writer_required`; affected suites include `TreasuryCollectionEvidenceTest`, `TreasuryCustodyEvidenceTest`, `TreasuryOpeningFundingEvidenceTest`, `TreasuryRegistryVerificationTest` and `TreasuryTransferEvidenceTest`. Keep the gate and identity trigger. Positive fixture setup must use the authorized gated writer and real persisted source identities; retain explicit negative direct-DML/invalid-source tests.
- ACC-08 MySQL job [144367006395] passed its bounded financial reconciliation assertions (772 assertions, warnings only) but the separate `Real parallel MySQL financial writes` step timed out at five minutes. This is a timeout, not proof of a deadlock. Instrument worker progress, connection IDs, active SQL and InnoDB lock waits before changing lock order, transaction semantics or timeout.
- Single-meter MySQL jobs [144367005563] (`legacy-clean`) and [144367005592] (`legacy-financial`) both fail closed with `single_current_meter_migration_blocked:duplicate_current_rows; no data was changed.` The fresh-schema job passed. Preserve this fail-closed behavior and add explicit non-mutating before/after row, schema and migration-ledger fingerprints; do not delete, select, repair or reset subscriber/meter/reading records.
- The delivery plan still requires actual dated shortage/recovery/commitment source documents, independent approvals, due-date/owner evidence and adjacent-period roll-forward on staging; complete live API/Filament/Flutter UI/CLI/queue/scheduler/raw-SQL entrypoint and effective-grant inventory; separately owned verifier and append-only one-use challenge journal with trusted keys and two-person close; integrated SQLite/MySQL acceptance; and full staging plus encrypted backup/restore and G2–G6. Synthetic fixtures alone do not satisfy operational evidence.

No application code or test was changed in this run. No staging/production action, hosting change, migration, database write, deletion, reset, subscriber/reading repair or historical/opening-balance inference was performed. No unrelated accepted suite was rerun. This checkpoint records live evidence only; it is not an application fix or release approval.

### Next execution boundary

1. Fix only the positive treasury/custody test setup through gated writers and valid persisted sources; preserve all negative guard tests.
2. Split single-meter smoke into clean success and populated fail-closed tests with explicit unchanged-state fingerprints.
3. Prove retired invoice/fee and linked-evidence preservation across compatibility migrations.
4. Add bounded diagnostics to the MySQL concurrency harness before altering production locking behavior.
5. Rerun only affected suites, then consolidated SQLite/MySQL acceptance on the resulting exact code head.
6. Keep actual staging shortage/commitment evidence, exhaustive entrypoint/grant proof, independent verifier/journal/two-person close, full staging and backup/restore, G2–G6, permanent close and production approval open. Strict flags remain false.


## Scheduled continuation — 2026-12-03 21:26 Asia/Aden

Fresh GitHub verification of the live PR #204 continuation branch, permanent-close record, delivery plan and Actions attached to the last candidate code checkpoint.

- The sole continuation branch is `fix/post-merge-accounting-acceptance`; PR #204 remains open and unmerged. Current documentation head is `23a9f5540bdff704a9a84146630c7ab18ffb9d38` (commit message: `docs(accounting): record scheduled exact-head acceptance findings`). It changes this coordination record only; it is not a code fix.
- Exact ancestry comparisons: accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` → branch: 1,213 ahead / 0 behind, merge base exactly #201; fixed #175 `9c7b5eca59559d12439ec164dc64f78df278344a` → branch: 1,253 ahead / 0 behind, merge base exactly #175; current main `a193b58b5f12cb200c88e55d1f3313a71280f359` → branch: 34 ahead / 0 behind, merge base exactly main. No excluded PR range (#176–#190 or #192–#194) or foundation branch was selected.
- Actions attached to exact documentation head `23a9f55`: ACC-01–08 all concluded failure; Reading Period failed; Single Meter Acceptance and Single Meter MySQL failed; Final Accounting Integration was skipped. Run IDs: ACC-01 47150962893, ACC-02 47150962859, ACC-03 47150962918, ACC-04 47150962536, ACC-05 47150962629, ACC-06 47150962803, ACC-07 47150962707, ACC-08 47150962686, Reading Period 47150962762, Single Meter Acceptance 47150962568, Single Meter MySQL 47150962451, Final Integration 47150962573. No successful integrated acceptance is established.
- The most recent detailed failure evidence remains the 19:26 checkpoint below: SQLite full regression is 113 failed / 99 passed / 27,217 assertions with 800 warnings and one risky test; positive treasury/custody fixtures still bypass the gated opening writer and a negative fixture uses nonexistent source `treasury_posting` id 99999. Preserve the gate and identity trigger; repair only positive fixtures using the authorized gated writer and real persisted source rows.
- MySQL migration and bounded reconciliation checks passed in the referenced ACC-08 run, but the parallel financial-write step timed out at five minutes. This establishes a timeout only, not a deadlock. Do not change lock ordering or transaction semantics without worker progress, connection IDs, active SQL and InnoDB lock-wait evidence.
- Fresh-schema single-meter migration passed, while populated legacy scenarios fail closed on duplicate current rows. Keep all subscriber/meter/reading data untouched; prove rejection with before/after row, schema and migration-ledger fingerprints. Retired invoice/fee migrations must preserve linked evidence.
- The current record and delivery plan still require actual dated shortage/recovery/commitment documents and adjacent-period roll-forward on staging; complete live API, Filament, Flutter UI, CLI, queue, scheduler and raw-SQL entrypoint/effective-grant inventory; independent verifier and durable append-only challenge journal; trusted keys, distinct identities/connections and actual two-person close; integrated SQLite/MySQL acceptance; full application staging and encrypted backup/restore; and G2–G6.

No application code or tests were changed in this run. The available GitHub connector exposed repository file/commit/Actions operations but no remote shell or PHPUnit execution environment, so it was not possible to safely implement or run the required test-fixture repairs in this run. No staging/production command, hosting change, migration, database write, backup, reset, deletion, subscriber/reading repair or historical/opening-balance inference was performed. No unrelated accepted suite was rerun.

### Next execution boundary

1. Repair positive treasury/custody fixtures through the gated writer and valid persisted source identity; preserve negative direct-DML and invalid-source rejection tests.
2. Split the single-meter harness into clean success and populated fail-closed scenarios with explicit unchanged-state fingerprints.
3. Prove retired invoice/fee and linked-evidence preservation.
4. Instrument the MySQL concurrency harness with bounded per-worker progress, connection IDs, active SQL and InnoDB lock-wait diagnostics before changing locking behavior.
5. Run only affected suites, then consolidated SQLite/MySQL accounting acceptance on the resulting exact code head.
6. Keep all four release gates, staging evidence, independent close, full backup/restore, G2–G6 and production approval open. Strict close flags remain false; permanent close and production remain NOT APPROVED.


## Automation continuation — 2026-12-03 22:33 Asia/Aden

### Live candidate and authorized ancestry
- Re-read PR #204 metadata. It remains open, non-draft, unmerged, base `main` at `a193b58b5f12cb200c88e55d1f3313a71280f359`; sole head branch `fix/post-merge-accounting-acceptance`, exact head `fe9aa9551fe399d72aded5852136411f989de42b`.
- #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` → head: 1,214 ahead / 0 behind; merge base exactly #201.
- Fixed #175 `9c7b5eca59559d12439ec164dc64f78df278344a` → head: 1,254 ahead / 0 behind; merge base exactly #175.
- Current main → head: 35 ahead / 0 behind; merge base exactly main. No excluded #176–#190, #192–#194 or foundation branch was used. No competing branch was created.

### Exact-head Actions
Runs fetched for head `fe9aa955`:
- ACC-01 [47173913485], ACC-02 [47173913495], ACC-03 [47173913417], ACC-04 [47173913434], ACC-05 [47173913691], ACC-06 [47173913445], ACC-07 [47173913428], ACC-08 [47173913446]: all concluded failure.
- Reading period [47173913408]: failure.
- Single-meter acceptance [47173913410]: failure.
- Single-meter MySQL [47173913559]: failure.
- Final accounting integration [47173913435]: skipped.
- Flutter collection job in ACC-01 and ACC-06 completed successfully; MySQL live collection/migration path in ACC-01 completed successfully. These are targeted green jobs, not full-suite acceptance.

Detailed logs establish:
1. SQLite full regression: 113 failed, 99 passed, 27,217 assertions, 800 warnings, one risky test. The recurring positive fixture failures are `gated_treasury_opening_writer_required` from `TreasuryRegisterService`; a negative registry fixture also attempts nonexistent `treasury_posting` source id 99999 and is correctly rejected by the identity constraint. Keep both protections; positive fixtures must use `GatedTreasuryOpeningFundingWriter` and actual persisted source records, while negative tests should assert the rejection explicitly.
2. Single-meter MySQL fresh scenario passes. Both `legacy-clean` and `legacy-financial` stop at the first migration with `single_current_meter_migration_blocked:duplicate_current_rows; no data was changed.` The smoke fixture creates two current meters for one subscriber before invoking that migration. The migration correctly refuses ambiguous duplicate current rows and performs no cleanup. Repair the fixture contract: a positive historical-upgrade fixture must have exactly one current meter before applying the guard; a separate negative fixture must preserve the duplicate-current rows and assert unchanged row/schema/migration-ledger fingerprints after rejection. Never delete one of the duplicates to make the migration pass.
3. MySQL parallel-write job reached `Real parallel MySQL financial writes` and failed. The service log repeatedly reports `InnoDB Redo log writer is waiting for a new redo log file` with redo capacity 100 MiB fully consumed. This is concrete storage/redo pressure evidence, not proof of a row-lock deadlock. Instrument worker progress, connection IDs, active SQL and InnoDB lock waits; assess disposable CI redo capacity/fixture workload separately before any production locking change.
4. The MySQL migration job's fresh-schema case passes; legacy cases do not. Retired/strict migrations inspected in this run explicitly promise fail-closed behavior without deleting or rewriting meter/reading data.

### Work performed and limits
- Inspected the exact current smoke script, both one-meter migrations, `TreasuryRegisterService`, `GatedTreasuryOpeningFundingWriter` and `FinancialPostingRegistry`.
- No application code/test was changed because the available GitHub connector exposes repository contents and Actions evidence but no remote shell/PHPUnit environment. Editing these accounting fixtures blind would risk weakening a money-safety assertion. This checkpoint is documentation only and has no CI result of its own.
- No staging/production action, hosting change, migration, database write, backup, reset, deletion, subscriber/reading repair or historical/opening-balance inference was performed. No accepted unrelated suite was rerun.

### Next execution boundary
1. Correct the positive treasury/custody test setup to go through the gated writer with genuine source rows; retain direct-write and invalid-source negative tests.
2. Split the single-meter legacy smoke into one-current-meter successful upgrade and duplicate-current fail-closed/no-change proof. Keep the no-data-deletion contract in both migrations.
3. Add before/after schema, row and migration-history fingerprints to rejection tests; verify retired invoice/fee and linked evidence preservation.
4. Add bounded MySQL concurrency diagnostics for worker progress, connection IDs, active SQL, redo-log pressure and InnoDB lock waits; do not infer deadlock or change application lock order from timeout alone.
5. Run only affected suites, then integrated SQLite/MySQL acceptance on the resulting exact code head.
6. Real dated shortage/commitment evidence and adjacent-period roll-forward on staging, exhaustive API/Filament/Flutter UI/CLI/queue/scheduler/raw-SQL writer and grant inventory, independent verifier plus durable one-use challenge journal, trusted keys, distinct identities/connections, two-person approval, full staging, encrypted backup/restore and G2–G6 remain unproven. Strict flags remain false; permanent close and production remain NOT APPROVED.


## Automation continuation — 2026-12-03 23:26 Asia/Aden

### Exact candidate and ancestry
- Re-read the delivery plan and this permanent-close record from the active continuation branch. PR #204 is OPEN and UNMERGED on `fix/post-merge-accounting-acceptance`, base `main` at `a193b58b5f12cb200c88e55d1f3313a71280f359`. The PR head after the latest test-harness correction is `c97110859a5b1511d384d42b8bad2338eb351769`.
- GitHub compare: accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` to head is 1,215 ahead / 0 behind, exact merge base #201; fixed #175 `9c7b5eca59559d12439ec164dc64f78df278344a` to head is 1,255 ahead / 0 behind, exact merge base #175; main to head is 36 ahead / 0 behind, exact merge base main. No excluded PR range or foundation branch was introduced; no competing branch was created.

### Exact-head CI observed before the latest test-only correction
- Workflows on `20fdf61525754cb04484444ff4682226c9b24b6c`: ACC-01–08 all failed; Reading Period failed; Single Meter Acceptance failed; Single Meter MySQL failed; Final Accounting Integration was skipped. Exact run IDs: ACC-01 47186553650, ACC-02 47186553641, ACC-03 47186554003, ACC-04 47186553782, ACC-05 47186553649, ACC-06 47186553585, ACC-07 47186553829, ACC-08 47186553750, Reading Period 47186553892, Single Meter Acceptance 47186553683, Single Meter MySQL 47186553872, Final Integration 47186553722. These runs do not validate the later head `c971108`; no PR workflow run was yet returned for `c971108` at observation.
- Single-meter MySQL details: fresh and `legacy-clean` jobs passed. `legacy-financial` failed because the test expected a Laravel `ValidationException`, but the unchanged migration deliberately throws `RuntimeException('single_meter_physical_uniqueness_blocked:historical_rows_present; no data was changed.')`. The migration is fail-closed by design; this was a test-contract mismatch, not a data mutation.
- Corrected only the smoke-test assertion to catch that exact RuntimeException message, rethrow any other RuntimeException, and retain the existing before/after snapshot comparison of meters, invoices, payments, readings, transactions and subscribers plus schema and migration-ledger checks. Commit: `c97110859a5b1511d384d42b8bad2338eb351769`, file `tests/scripts/mysql_single_meter_smoke.php`. This change does not modify migrations or application financial behavior. Await exact-head CI; do not claim this correction passed yet.
- The Single Meter Acceptance workflow's focused meter/subscriber metadata tests passed, but the full Laravel regression failed. The full regression reports 113 failed, 99 passed, 27,217 assertions, 800 warnings and one risky test. Treasury registry/transfer tests still fail with `gated_treasury_opening_writer_required`; the deliberately invalid `treasury_posting` source id 99999 is rejected by the financial registry identity constraint. Keep both guards. Positive treasury/custody fixtures still require conversion to the authorized gated writer and genuine persisted source rows; retain negative direct-DML/invalid-source tests.
- ACC-08 MySQL migration and bounded live-collection regression passed (772 assertions, warnings only), but `Real parallel MySQL financial writes` timed out at five minutes. The logs do not establish a deadlock. The earlier observed redo-log pressure is not sufficient to change transaction semantics; collect per-worker progress, connection IDs, active SQL and InnoDB lock waits first.

### Remaining gates and safety
- Shortage/commitment original dated source documents, independent approvals and adjacent-period carry evidence are still not demonstrated on staging.
- Complete live API/Filament/Flutter UI/CLI/queue/scheduler/raw-SQL writer inventory and exact runtime/review/close grants remain unverified. Strict flags remain false.
- Integrated SQLite/MySQL acceptance is not green on this candidate. Independent verifier/journal ownership, distinct identities/connections, trusted keys, two-person close and consecutive-close proof remain unverified.
- Full Water staging, migration-impact review on a protected populated copy, encrypted backup and complete restore of MySQL objects plus reading attachments, and G2–G6 remain open.

No staging/production command, host configuration change, migration, database write, backup, deployment, deletion, reset, subscriber/reading repair or historical/opening-balance inference was performed. No unrelated accepted suite was rerun. Production and permanent close remain NOT APPROVED.

### Next execution boundary
1. Wait for and inspect exact-head PR CI on `c971108`; fix only the affected meter smoke contract if it still fails.
2. Repair positive treasury/custody test fixtures through the gated writer and real registered source identities; retain negative security assertions.
3. Add bounded MySQL concurrency instrumentation before considering any lock or capacity change.
4. Run only affected suites, then consolidated SQLite/MySQL acceptance.
5. Keep staging source evidence, exhaustive grants/entrypoints, independent close, backup/restore and G2–G6 as hard gates. Do not merge or deploy until every gate is independently evidenced.


## Automation verification — 2026-12-04 00:30 Asia/Aden

### Live PR and ancestry (re-read from GitHub)
- PR #204 is open, unmerged, base `main`, head branch `fix/post-merge-accounting-acceptance`, exact GitHub head `7e6661051523bf61415fa4dadb52b7475733524c`. The previous checkpoint's reference to `c971108` is not the current PR head; do not report it as the active head.
- Accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` → head: 1,218 ahead / 0 behind, merge base exactly #201. Fixed #175 `9c7b5eca59559d12439ec164dc64f78df278344a` → head: 1,258 ahead / 0 behind, merge base exactly #175. Current main `a193b58b5f12cb200c88e55d1f3313a71280f359` → head: 39 ahead / 0 behind, merge base exactly main. No excluded PR range or foundation branch appears in the selected ancestry.

### Exact-head Actions (head `7e666105`)
- ACC-01 [47196188600], ACC-02 [47196188766], ACC-03 [47196188612], ACC-04 [47196188583], ACC-05 [47196188683], ACC-06 [47196188528], ACC-07 [47196188930], ACC-08 [47196188740]: all failed.
- Reading period [47196188714]: failed.
- Single-meter acceptance [47196188638]: failed.
- Single-meter MySQL compatibility [47196188660]: success. The fresh and legacy-clean scenarios passed; legacy-financial also completed successfully. The prior test-only exception-contract correction is therefore validated by this exact-head workflow.
- Final accounting integration [47196188550]: skipped, not passed.
- ACC-02 and ACC-08 logs: focused collection regression passed; Flutter collection/analyze suites passed. SQLite full Laravel regression failed with 113 failed, 99 passed, 27,217 assertions, 800 warnings and one risky test. Treasury positive fixtures still call `TreasuryRegisterService` without `GatedTreasuryOpeningFundingWriter`, raising `gated_treasury_opening_writer_required`. A negative test inserts nonexistent `treasury_posting` source id 99999 and the financial registry correctly rejects it. Preserve both protections; fix only positive fixture setup through the gated writer and real persisted source rows.
- ACC-08 MySQL migration and focused live-collection regression passed, but `Real parallel MySQL financial writes` failed. This run's captured service log does not establish a deadlock or provide sufficient worker/lock diagnostics. Instrument progress, connection IDs, active SQL and InnoDB waits before changing locking behavior.

### Current release gates
- Actual dated source documents, independent approvals, recoverability/loss decisions, accountable owners/due dates and adjacent-period carry for shortage/commitment evidence remain unproven on staging.
- Exhaustive live writer and effective-grant inventory across API, Filament, Flutter UI, CLI, queue, scheduler and raw SQL remains unapproved.
- Integrated SQLite/MySQL accounting acceptance is not green; final integration is skipped.
- Independently hosted verifier, durable append-only one-use challenge journal, trusted external keys, distinct identities/connections, two-person approval and consecutive-close proof remain unproven.
- Full staging acceptance, encrypted backup and complete restore of MySQL schema/data/routines/triggers plus reading attachments, and G2–G6 remain open.
- Strict flags remain false: `raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `complete_writer_coverage_verified`, `closure_authorized`.

No application code was changed in this run. The available GitHub connector permits repository/Actions inspection and file updates, but no remote shell or PHPUnit execution environment was available. No staging or production command, migration, database write, backup, deletion, reset, subscriber/reading repair or historical/opening-balance inference was performed. No unrelated accepted suite was rerun. Permanent close and production remain NOT APPROVED.

### Next bounded work
1. Correct positive treasury/custody fixtures via the gated writer and genuine registered source records; keep negative direct-write and invalid-source rejection tests.
2. Keep the now-green single-meter smoke contract; extend explicit unchanged-state fingerprints only if a focused gap is identified.
3. Instrument MySQL parallel workers and InnoDB lock/redo diagnostics before any lock-order or transaction change.
4. Rerun only affected tests, then exact-head integrated SQLite/MySQL acceptance.
5. Do not merge or deploy until all four release gates and staging/backup/restore/G2–G6 are independently evidenced.


## Automation verification — 2026-12-04 01:25 Asia/Aden

### Live PR and authorized ancestry
- Re-read PR #204 from GitHub. It is OPEN, non-merged, base `main` at `a193b58b5f12cb200c88e55d1f3313a71280f359`, head branch `fix/post-merge-accounting-acceptance`, exact head `bf41438d8c2b407c3accf44064440c05e58994f0`. The PR description still prohibits production/staging data changes and requires exact-head acceptance before merge.
- Accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` → head: 1,219 ahead / 0 behind, merge base exactly #201.
- Fixed #175 `9c7b5eca59559d12439ec164dc64f78df278344a` → head: 1,259 ahead / 0 behind, merge base exactly #175.
- Current main → head: 40 ahead / 0 behind, merge base exactly main. No excluded #176–#190 or #192–#194 ancestry, and no foundation branch, was introduced. No competing branch was created.

### Exact-head GitHub Actions
Runs attached to exact PR head `bf41438`:
- ACC-01 [47207495615], ACC-02 [47207495618], ACC-03 [47207495611], ACC-04 [47207495656], ACC-05 [47207495745], ACC-06 [47207495518], ACC-07 [47207495595], ACC-08 [47207495715]: all concluded failure.
- Reading period [47207495876]: failure on SQLite full regression; MySQL focused reading/invoice regression passed.
- Single-meter acceptance [47207495565]: failure.
- Single-meter MySQL [47207495525]: success. The fresh, legacy-clean and legacy-financial jobs all passed; the latter validates the exact fail-closed migration smoke contract.
- Final accounting integration [47207495629]: skipped, not passed.
- Flutter collection jobs in ACC-06/07/08 completed successfully. They are bounded Flutter checks, not whole release acceptance.

### Newly isolated failures
1. SQLite full regression on ACC-07: 122 failed, 99 passed, 27,122 assertions, 791 warnings, one risky test. Positive treasury registry/transfer fixtures still fail at `TreasuryRegisterService` with `gated_treasury_opening_writer_required`. A negative fixture's attempt to insert nonexistent `treasury_posting` source id 99999 is rejected by the financial registry identity constraint; preserve that protection.
2. ACC-07 MySQL focused collection suite: two distinct failures in `FinancialReversalTest` (739 assertions):
   - Wrong-subscriber transfer: report `financial_movements.gross_valid_receipts` returned 0 where the fixture expects 1500.25; investigate whether the report's date/currency/receipt classification is correct before changing either implementation or fixture.
   - Refund preserving receipt: API returned 422, `السند غير مؤهل لهذا الاسترداد.`, where the fixture expects 200. Inspect the source payment's posting/eligibility evidence and the intended refund contract; do not bypass the eligibility gate.
   ACC-08 and ACC-06 MySQL focused runs show the same two failures (646 and 587 assertions respectively), so this is a shared focused regression, not a MySQL migration initialization issue.
3. Reading-period MySQL focused regression passed; its SQLite full suite still failed due to the broader regression failures.
4. MySQL single-meter compatibility is green across all three scenarios. Do not rerun it unless a directly affected change causes a regression.

### Required next work
- Inspect `FinancialReversalTest`, report query/filters and refund eligibility source proof; correct the fixtures only if their source evidence is incomplete, otherwise fix the production query/service with a narrowly scoped regression test. Preserve refund eligibility, receipt classification, account-transfer audit and ledger invariants.
- Repair positive treasury/custody fixtures using `GatedTreasuryOpeningFundingWriter` and genuine persisted source records; keep direct-DML and invalid-source negative tests.
- Instrument MySQL parallel-write workers with bounded progress, connection IDs, active SQL, InnoDB lock waits and redo status before changing transaction/lock behavior. The current ACC-08 job skipped its parallel-write step because the earlier focused regression failed; it provides no fresh concurrency conclusion.
- Rerun only affected suites, then consolidated SQLite/MySQL acceptance on the resulting exact head.

### Release gates and safety
- Actual dated source documents, independent approvals, recoverability/loss decisions, accountable owners/due dates and adjacent-period carry for shortage/commitment evidence remain unproven on staging.
- Exhaustive live writer and effective-grant inventory across API, Filament, Flutter UI, CLI, queue, scheduler and raw SQL remains unapproved.
- Integrated SQLite/MySQL acceptance is not green; final integration is skipped.
- Independently hosted verifier, durable append-only one-use challenge journal, trusted external keys, distinct identities/connections, two-person approval and consecutive-close proof remain unproven.
- Full staging acceptance, encrypted backup and complete restore of MySQL schema/data/routines/triggers plus reading attachments, and G2–G6 remain open.
- Strict flags remain false: `raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `complete_writer_coverage_verified`, `closure_authorized`.

No application code or tests were changed in this run. The available GitHub connector permits repository and Actions inspection plus file updates, but no remote shell or PHPUnit execution environment is exposed; making accounting fixture changes without running them would be unsafe. No staging/production command, hosting change, migration, database write, backup, deployment, deletion, reset, subscriber/reading repair or historical/opening-balance inference was performed. No unrelated accepted suite was rerun. Permanent close and production remain NOT APPROVED.
