# Financial exclusivity — bounded delivery plan (2026-11-30)

Status: approved direction; implementation and independent acceptance remain open.
Stable reference: e49efc3534a368ae59f55d5095c150149264d2b0 (all three workflows successful: 46322986986, 46322986904, 46322986919).
PR #202. Continue existing Laravel services and prospective financial logic. Synthetic historical data and opening balances are not a remediation project.

## Fixed scope and inventory

The full-schema QA grant fixture contains 38 INSERT tables and 8 UPDATE tables (including two activity-only tables). There are 44 financial table/right pairs, plus two activity-only UPDATE rights. The executable FinancialPostingSurface maps every current INSERT table exactly once to seven primary operation families:

- billing_receipts_allocations (10): subscribers, readings, invoices, invoice_items, invoice_tariff_lines, payments, payment_allocation_revisions, payment_allocations, payment_refunds, payment_account_transfers.
- treasury_custody_transfers (8): treasury_accounts, cash_sessions, cash_handovers, custody_shortage_recoveries, cash_session_fundings, treasury_transfers, treasury_transfer_receipts, treasury_postings.
- cash_count_adjustments (3): treasury_cash_counts, treasury_cash_count_reviews, treasury_cash_adjustments.
- held_cash (6): treasury_held_cash_liabilities, treasury_held_cash_assignments, treasury_held_cash_payout_authorizations, treasury_held_cash_payout_cancellations, treasury_held_cash_payouts, treasury_held_cash_credits.
- collection_settlements (4): late_receipt_reviews, treasury_late_cash_receipts, noncash_collection_claims, treasury_bank_collections.
- bank_reconciliation (4): bank_statements, bank_statement_lines, bank_statement_matches, treasury_bank_fees.
- registry_audit (3): audit_events, financial_posting_operations, financial_posting_events.

A family is a delivery grouping, not an exclusive list of dependencies. Cross-family registry and allocations participate in the same transaction. The ledger, meter and subscriber projections, and document sequence restrictions from the stable reference are retained.

## Architectural decision

Do not create one definer procedure per remaining table. Use an end-to-end operation boundary: authenticated business actor, explicit operation type and canonical input, one transaction and scope/period lock, source/ledger/allocation/registry invariants, idempotency, rollback, and independent review/close identities. Reuse existing Gated* services, FinancialWriteGate, posting registry and existing HTTP worker boundary. Never expose a generic SQL/CRUD executor or an endpoint that accepts arbitrary tables or statements. Establish deployment isolation of the posting worker from general web, queue and administrative credentials; cover Filament/API/CLI/queue entrypoints or explicitly deny them. Review and close workers remain distinct.

A trusted isolated posting worker is a useful architecture, but is NOT equivalent to strict raw SQL exclusivity against compromise of its database identity. Keep the current raw_sql_exclusivity_verified and closure_authorized false unless actual proof supports them. If a strict database boundary remains required, use operation-level atomic procedures with validated authorization and no standalone financial DML, not table-sized wrappers. Do not treat EXECUTE as authorization. Do not silently relax the strict acceptance criterion. Verify hosting feasibility before committing to a deployment architecture.

## Delivery gates (one consolidated implementation package)

1. Freeze inventory and threat model; classify every live table/right, every mutating routine, and every entrypoint. Resolve unmapped paths before acceptance. This change adds the first executable classification and keeps the maximum grant allowlist aligned.
2. Implement common operation authorization and transport, route all seven operation families through it, retain independent review/close roles. Eliminate direct financial writes from untrusted processes; for strict raw identity exclusivity remove direct rights and verify the actual installed operation routines. Bind authorization to operation, actor, scope, period, payload and replay protection. No schema-wide grants or generic mutation procedure.
3. Targeted developer tests for changed shared boundaries: unauthorized actor, altered input, direct SQL, replay, rollback, closed/frozen period, role separation, concurrent posting and close. Record actual results once per package. Do not run unrelated suites manually after each table change.
4. One acceptance run of full schema MySQL, review isolation and accounting integration (SQLite/MySQL as appropriate), plus entrypoint/worker deployment and performance checks with agreed representative synthetic volume. Require actual evidence; no guessed percentage or elapsed time estimates. Any failure must have a reproducible cause and narrowly scoped correction.
5. Permanent close: only after all existing strict prerequisites pass. Verify continuity of consecutive closes, immutable snapshots, failed operation rollback and late documents. Then continue hosting deployment and production acceptance.

## Stop rule

No extra historical corrections, speculative hardening, new business features or perpetual diagnostics during this package. A new finding is in scope only if it breaks one of the frozen acceptance criteria. After the package passes, stop this phase and move to production preparation. If strict exclusivity is incompatible with the supported hosting or existing architecture, report that specific blocker and alternatives rather than claiming completion or adding isolated table wrappers indefinitely.

## Implementation checkpoint (after e9d7e90)

The shared registry operation routine passed all three workflows (46324799337, 46324799355, 46324799304). Remaining direct INSERT tables: 36. This package adds mandatory HTTP process role admission for bound non-test environments; review and close roles cannot dispatch public HTTP, conflicting roles fail closed, and the reader flag cannot enter the posting gate even with the runtime PDO. Existing reviewed route allowlists remain intact. This is process/entrypoint isolation, not strict raw SQL identity exclusivity. Bound production HTTP still cannot activate staging-only workers; deployment routing, complete route coverage (including Filament/CLI/queue), credential isolation, and operation-level SQL authority remain open. No production activation is authorized.

## Database authority checkpoint

At fc67110 all three workflows passed; 34 direct INSERT tables remain. Introduce a separate authorization account with one short-lived, high-entropy permit per canonical operation payload, actor and exact open period fence. Only a reviewed atomic business routine may consume it within the same transaction as its effects; the posting account must have neither issue nor consume EXECUTE nor direct permit DML. The pilot name is bank_statement_import. This commit installs the permit primitive and real-account QA checks only. The independent authenticated issuer transport and bank import business routine are not yet implemented; no current business operation is authorized by this primitive and no strict exclusivity flag changes. This is the shared authority boundary, not another table-level wrapper.

## Authorized-operation pilot checkpoint

At a0a08a4 all three workflows passed. This package implements a restricted bank statement import procedure, consuming the independent permit in the same transaction as the statement, every line and its required audit. A dedicated execution account receives only EXECUTE on that specific procedure, not INSERT/UPDATE/DELETE or permit issuance. The integrated January fixture uses the pilot for the actual statement and the existing API then verifies/replays the same evidence. Malformed or mismatched permits and unbalanced statements must leave rows and permits unchanged. The issuer's authenticated production request transport and removal of existing runtime bank-statement grants are still open; the pilot does not establish exclusivity across the old path or other financial families. The trusted issuer must validate the actual request date and canonical input before issuing; production deployment is not activated.

## Bank statement route integration

At d41f894 all three workflows succeeded (46334061157, 46334061184, 46334061247). This package makes the separate bank-import HTTP process the only candidate path for new bank statements, reuses the existing canonical validation and report, verifies live issuer/executor grants and server identity, removes the two raw INSERT grants from the runtime manifest, and checks the same authenticated API in the integrated January collection scenario. Existing runtime replay remains read-only. The independent process still requires separate deployment configuration and credentials; no production activation or full exclusivity claim. 32 direct INSERT tables remain in the candidate manifest.

## Bank matching checkpoint

At 4d6c50b all three workflows passed. New manual matches use the same independently authenticated bank evidence process and one-use permit. Automatic fee/collection matches derive actor/evidence from their existing posting source within the parent transaction; the runtime loses direct INSERT on bank_statement_matches. The parent fee/collection operations still retain source/posting DML, so the automatic match capability is not independent business authorization. 31 direct INSERT tables remain. No production activation.

## Bank fee checkpoint

At 5307410 all three workflows passed. This package introduces the independently authorized fee operation (fee, treasury posting, bank match, audit and canonical registry envelope in one transaction), routes the candidate API through the existing independent bank process and removes direct INSERT on treasury_bank_fees. The integrated fixture independently recomputes the stored registry and fee provenance using the existing PHP verifiers. 30 direct INSERT tables remain in the candidate manifest; bank collection and shared posting/registry authority still need migration. No production activation.

## Collection treasury effects checkpoint

All three workflows passed at 0e391f7. This package replaces direct insertion of bank collections and separately received late cash documents with a fixed treasury operation derived from the linked decision, receipt and ledger inside the existing gate-first transaction. It also writes the associated treasury posting and bank match atomically. It removes the two direct document grants and the now unused runtime automatic-match routine grant; existing PHP decision, audit and registry checks still run. The parent claim/review and payment effects are still writable under the runtime account; the new procedure is source-constrained, not independently authorized end-to-end. 28 direct INSERT tables remain in the candidate manifest, pending testing. No production activation.

## Shared receipt document checkpoint

MySQL full schema and review isolation passed at 61547dd. Candidate replaces the shared receipt INSERT in PaymentService with a fixed procedure for ordinary cash, pending claim and late receipt review sources. The existing outer transaction still performs allocation, ledger, decision and registry verification. Runtime direct payment INSERT is removed, narrow lifecycle UPDATE retained and combined INSERT+UPDATE bypass denied by the manifest. The procedure is source-constrained and does not yet independently authenticate the full operation. 27 direct INSERT tables remain in this untested candidate. No production activation.

## Receipt lifecycle checkpoint

MySQL full schema and review isolation passed at e4c66b2. The new candidate removes direct payment UPDATE as well as the previously removed INSERT. Four fixed lifecycle transitions preserve existing audit and reversal triggers, approval threshold, actor permissions, separation of decision actors, and gate rollback checks. Direct table mutation tests now expect database permission denial; the source-only untracked request test exercises the procedure. 27 INSERT tables remain; five financial UPDATE tables remain. Independent authorization of complete parent operations and production provisioning remain open.

## Invoice issuance checkpoint

All three workflows passed at 6168de5. The next candidate derives invoice header, consumption and arrears items and historical tariff detail from the entire locked pending reading set and tariff catalog, in one fixed routine. Removes direct INSERT on invoices, invoice_items and invoice_tariff_lines. Existing PHP allocation, observation links, ledger and independent quote verification remain within the same outer transaction. Adds a source-only rollback probe before first invoice; retains sequence trigger tests through the schema owner and verifies runtime direct INSERT denial. 24 direct INSERT tables and five financial UPDATE tables remain pending testing. No independent parent authorization or production activation claimed.

## Invoice projection checkpoint

All three workflows passed at 0cf0f93. The next candidate removes runtime direct invoice UPDATE and derives amount_paid from the latest allocation revision and status from the current allocation, existing grace policy and latest invoice. Cancellation checks actor permission, original registered debit and reversal. Existing audit, reading-link changes and registry remain in the parent transaction. The runtime direct grant denial and owner-side evidence trigger checks are retained. 24 direct INSERT tables and four financial UPDATE tables remain, subject to testing. Independent operation authorization and production activation remain open.

## Observation and invoice link checkpoint

All three workflows passed at a35c647. Candidate removes direct runtime reading INSERT/UPDATE, adds a source-derived physical observation procedure, original-actor image attachment and a period-locked link/cancel routine requiring exact tariff details and reversal on unlink. Physical observation remains committed separately from invoice issuance; existing HTTP permission, chain validation, auto-invoice intent and replay are retained. Raw procedure actor identity is not independently authenticated, and production/web admin provisioning is still open. 23 INSERT tables and three financial UPDATE tables remain pending CI.

## Receipt correction checkpoint

All three workflows passed at 4aa68ec. Candidate removes direct INSERT of refund and receipt transfer documents. Fixed source-derived routine verifies registered receipt, approved custody, actor separation, refund capacity and open invoice settlement, or full-value reassignment to a distinct account. Parent gate retains completed-cash signed review, treasury posting, audit, allocation and complete registry effects. Raw procedure is not independent parent operation authorization; no production activation claimed. 21 direct INSERT tables and three financial UPDATE tables remain pending CI.

## Cash session and funding checkpoint

All three workflows passed at a3b337e. Candidate removes direct runtime INSERT/UPDATE on cash_sessions and INSERT on cash_session_fundings. Fixed lifecycle procedure derives physical close totals from current receipts, preserves closed counts, checks independent supervisor, and appends funded opening plus matching treasury debit within one savepoint. Parent gate retains liquidity/reservation and registry/audit proofs; raw EXECUTE is not independent authorization. The untracked closure rollback probe now uses the constrained routine. 19 direct INSERT tables and two financial UPDATE tables remain pending CI. No production activation.

## Treasury custody checkpoint

All three workflows passed at 67f7c4a. Candidate removes direct INSERT on treasury_accounts, treasury_transfers, treasury_transfer_receipts and cash_handovers. Fixed routine creates openings, atomic dispatch/receipt pairs and approved counted-cash handover documents; receiver must differ from sender, and receipt amount equals registered dispatch. Existing reservation, audit, registry, exact replay and full gate remain. Direct treasury_postings INSERT is still required by other posting families; independent operation authorization and production remain open. 15 INSERT tables and two financial UPDATE tables remain pending CI.

## Held cash release acceptance and next settlement boundary (2026-12-01)

At d0ed68bf5c48324db44c0d42cb39621ac4faabee, all three pull-request workflows completed successfully: full-schema MySQL 46533378989, review isolation 46533378987, accounting integration 46533378992. The existing five-path release package can be treated as accepted within the tested candidate scope; this is not production activation or permanent closure approval. The last commit adjusts the integrated test (not application implementation), including the post-counted-receipt liquidity check: recorded 12325 minor units and active released amount in [0,1]. Do not repeat the accepted release scenarios in a separate manual run absent a relevant regression.

Next bounded change: independent signed authorization for collection settlements. Review of ProspectiveSettlementEntry and GatedCollectionWriter at the above SHA shows that claim clearance, late bank clearance and late cash receipt use authenticated actors, source identity, a scope-first transaction, locked source and destination, and registry verification, but the inspected entry/writer does not itself consume an independent signed permit. The local mutationIdentity is a transaction-scoped application guard, not independent authorization. Preserve these controls and exact replay behavior. Bind any new permit to the specific operation, actor, claim/review ID and UUID, destination account or statement and line, effective date, canonical evidence/reference payload and open period fence. Reject altered, absent, expired or cross-operation permits and preserve all effects and permit state on rollback; verify valid retry without duplicate receipts, allocations, ledger legs or registry events. Establish the independently authenticated issuer and actual execution authority before claiming strict exclusivity. Keep staging-only admission and production closure flags unchanged. Implementation and targeted acceptance remain open; no new financial code is claimed by this documentation checkpoint.


## Collection settlement acceptance and remaining operation authority (2026-12-01)

At eefe69055b71cc7f062ca382ae9e9b4eb2b77c68 all three workflows completed successfully: full-schema MySQL 46552567275 (1 integrated test, 2259 assertions; refund signature unit tests 3/17), review isolation 46552567405, accounting integration 46552567282. The actual bound runtime inventory in FinancialFullSchemaIsolationTest asserts zero financial direct rights, no unclassified rights, and no direct financial DML. Activity-only grants are deliberately not classified as financial writes. The initial 38 direct INSERT tables have been removed from the candidate runtime manifest. No production identity was observed.

Four settlement paths (claim, late_bank, late_cash, already_counted) now require independent signed permit authority at receipt issuance. The receipt binding, actor, evidence, settlement kind, decision, permit consumption and required treasury/ledger legs are checked before registry registration. The counted-cash permit cannot authorize a separate handover; failed attempts restore receipt and permit state. This is accepted within the existing integrated candidate test, not an assertion that arbitrary raw SQL can never commit a partial operation. Do not repeat these scenarios manually unless the affected boundary changes.

The remaining strict raw-SQL blocker is specific: individual definer procedures are still callable by the runtime, and application outer transaction completeness is not a database-level commit guard. A caller with a valid permit must not be able to commit receipt/ledger/decision without the rest of the operation. Also ordinary cash receipt issuance currently accepts caller-supplied actor and valid source facts without independent permit authority. Keep raw_sql_exclusivity_verified, exclusive_entrypoints_verified and closure_authorized false. No claims of full strict exclusivity or production readiness. Next bounded package: ordinary cash receipt authority, with a distinct permission check for collectors (not a super_admin-only restriction), canonical immutable input, no generic issue/consume grant, exact replay and one transaction for all monetary effects. Consolidate operation execution rather than adding independent table wrappers. Subsequent acceptance must include the arbitrary SQL partial-commit threat, actual entrypoint isolation, and target hosting feasibility; if unsupported, report the concrete blocker instead of extending the diagnostic loop.


## Ordinary cash receipt acceptance (2026-12-01)

At 56813bd847687da2ce52cd5b1157cbd9e6df0a9a the three workflows completed successfully: full-schema MySQL 46557285912 (1 integrated test, 2274 assertions; 3 signature unit tests, 17 assertions), review isolation 46557286847, integration 46557285578. Ordinary cash permits bind the authenticated payer and existing payment permission, subscriber, resolved meter/invoice, original till, amount, UUID, date, evidence fields and fence. Bound candidate issuance requires the permit at the actual SQL procedure, not an optional application flag. The four API entrypoints share the guarded writer; exact receipt replay is preserved. The fixture verifies a non-super-admin collector, missing/forged/altered authority, raw unsigned SQL denial and rollback of an authorized source-only call inside the PHP gate. No manual repetition of accepted receipt tests is necessary absent a relevant regression.

The authorized source-only rollback probe also establishes the precise remaining architectural limitation: the SQL receipt procedure itself returns a new receipt before the allocation/ledger/registry effects, and the *PHP gate* detects missing effects at commit. A caller with a valid permit and the shared raw procedure grants could commit outside that gate. The tested application rollback is not a database-level commit guarantee. Neither more receipt field checks nor another independent table wrapper solves this. The next strict acceptance package must move the entire monetary effect set to an operation-specific atomic database entry, deny direct EXECUTE on its component mutators to untrusted identities, and demonstrate that a raw caller cannot preserve a partial operation. Existing PHP allocation planning depends on invoice/credit FIFO, allocation revision history, held-cash shadow reinstatement, invoice projection, account/meter projections and canonical source hashes. These must remain semantically identical; do not replace them with an approximate simplified calculation. If a deployment-isolated trusted PHP worker is selected instead, it is a different threat model, not strict raw-SQL exclusivity. Target hosting feasibility and authority transport are still unverified. No production enablement or permanent-close acceptance.

The preflight command now has a separate candidate option --financial-write-surface: zero financial DML and zero unknown rights are mandatory; the existing narrow activity-only column rights are not misreported as financial writes. The original --raw-write-surface remains strict about any DML. Neither option certifies operation or entrypoint exclusivity. New command acceptance pending CI.


## Invoice permit acceptance and atomic account transfer (2026-12-01)

At f7bf0a1cade8aff7caebf2b71f15bfda507058fc all three workflows succeeded (46583980025, 46583980050, 46583980027). Independent invoice issuance permits are mandatory in the bound SQL routine and reading batch API; completed operations can be replayed without a new permit. Actual hosting transport remains unverified.

The next candidate makes receipt account transfer a single savepoint in the existing correction routine: transfer document, original reversal and destination ledger credit, both canonical allocation snapshots and invoice projections, ledger-derived balances, two-leg registry and audit. The runtime component ledger procedure rejects standalone transfer and reversal writes. The existing PHP gate verifies the same amounts, allocation evidence and registry. The old document-only call must fail. Independent authenticated authorization for the transfer itself and ordinary refund/other remaining operation families are still open; do not certify strict raw-SQL exclusivity or enable production. CI pending.


## Atomic account transfer acceptance and independent authority (2026-12-01)

4df547a416628abeb2b7ec66ebae27b89073f38a passed all three workflows (46585938743, 46585938757, 46585938751). This candidate binds a one-use independent verifier permit to the actor, source receipt, both subscribers, amount, period/epoch/version, UUID and documented reason/evidence. SQL consumes it before the atomic transfer; matching completed replay remains permit-free. Candidate API accepts transfer_permit; no production activation or hosting verifier transport certification. CI pending. Ordinary refunds and remaining monetary families remain open.


## Transfer permit acceptance and atomic bank refund (2026-12-01)

e546c1f03faa0edfb842685fc7be4ab0ac232059 passed all three workflows (46587872790, 46587872734, 46587872838). The new candidate moves ordinary bank refunds into one SQL savepoint with source document, ledger reversal of credit, canonical allocation, invoice status, subscriber balance, treasury posting, audit and two-leg registry. Old document-only calls and separate bank refund ledger/treasury calls are rejected. Existing cash refund / independently evidenced completed-cash refund paths remain unchanged because the held-reserve and incident rules must not be bypassed. Independent bank refund authority and cash refund atomic exclusivity remain open; CI pending; no production activation.


### Bank refund CI correction

714e0d5ebb000ffd605df17483ad48bc6773072a: integration (46589660465, both engines) and review isolation (46589660485) passed. Full schema (46589660464) reached 1943 assertions before MySQL 1267 (utf8mb4_unicode_ci vs utf8mb4_0900_ai_ci) on the new bank refund procedure. Use binary comparisons for operation UUID joins, UUID parameter and event source IDs in this branch; preserve exact identity, no changes to accounting logic or existing tests. Acceptance pending at corrected revision.


## Bank refund atomic acceptance and independent authority (2026-12-01)

4cc5b51f015e5b182c777caaea5a772bbf27fba8 passed all three workflows (46590651207, 46590651168, 46590651081). This candidate requires an independently issued one-use bank_refund permit, bound to actor, receipt, subscriber, treasury account, amount, source UUID, reference, effective date, reason, evidence and period/epoch/version. The existing SQL savepoint consumes the permit before any refund document/ledger/treasury effects. Completed exact replay remains permit-free. Raw SQL and API negative scenarios cover forged authority and changed amount; CI pending. Cash refund and held-cash incident paths remain unchanged. This is not authorization to send money, or evidence of production hosting isolation.


## Bank refund permit acceptance and cash refund source boundary (2026-12-01)

All three workflows at a475deb8b72c3faf309322fb45db911d7cece903 passed (46592293169, 46592293234, 46592293238). Atomic bank refund and independent authorization accepted in the tested candidate. This next revision makes cash refund document, subscriber ledger debit, derived subscriber balance and ledger audit one SQL savepoint and denies all standalone refund ledger writes. Existing PHP allocation, cash reserve, incident review, treasury posting and registry remain in their enclosing transaction. The disposable raw SQL test verifies source atomicity and rollback; it does NOT establish raw SQL cash refund exclusivity (source operation can still be called without the final cash authorization and treasury leg). Next unify the full ordinary cash operation with independently verified reserve evidence and bind the signed incident batch to atomic completion; do not loosen reserve or incident protections. CI pending; no production activation.


## Cash refund source acceptance and independent liquidity proof (2026-12-01)

All three workflows at b6c62f04b041041b35d508a9500cc0d321123dbe passed (46593889911, 46593889941, 46593889922). This candidate extracts the existing ordinary outflow reservation decision into a shared read-only proof (same account, date, requested amount, protected cash, active release, pending unposted refunds, recorded balance and margin). The isolated verifier reconstructs it with its own connection and scope-first gate; runtime cannot enter that verifier boundary. The runtime ordinary cash refund writer now checks the reservation before document creation as well as at existing treasury posting after allocation. Exact proof equality and over-margin rejection are tested with a real active release. Existing unreserved-account policy and incident settlement paths unchanged. This is evidence preparation, not a signed spending permit or full raw-SQL cash refund exclusivity. Next bind freshness of all relevant sources to permit consumption and atomic treasury/registry effects, preserving reinstatement liquidity checks. CI pending; no production activation.


## Ordinary cash refund atomic candidate (2026-12-01)

b40f0244bc9bf8ad92e0d7e07d1dd0989d817493 passed all three workflows (46595426566, 46595426579, 46595426652). The next candidate binds ordinary cash refunds to an independently issued one-use permit, current reserve evidence and conservative source watermarks, and commits the document, ledger, balance, allocation, treasury posting, audit and registry together. SQL checks restored active release amounts against signed margins. Direct split ordinary cash source/treasury calls are denied; existing incident path is retained only for matching incident requests. The watermark is count/max identity evidence, not a cryptographic digest of every mutable source field; conservative global invalidation may require a fresh permit after unrelated activity. The disposable full-schema probe checks missing permit, changed watermark, both posting legs and rollback of source effects and permit consumption. Integrated incident authorization and real hosting transport remain open; full raw SQL exclusivity and production activation are not certified. CI pending.


## Ordinary cash refund acceptance and signed incident member gate (2026-12-01)

All three workflows at a1ce4aabde6a371967ff0b1358900a57c6483db9 passed (46597433954, 46597433883, 46597433902). The next candidate requires each new incident refund source to match a current signed batch permit, the exact posting-required member, current proposal, trusted source attestation, recorded request and requester. The existing batch writer passes the exact canonical signed payload; permit consumption remains at final group approval. A forged batch member cannot create a source; the full-schema negative probe verifies rejection and unchanged accounting state. This narrows the split incident path but does not prove that a holder of a genuine permit cannot commit a partial group through raw SQL. Group-level SQL atomicity and full positive incident flow validation remain open. No production activation. CI pending.


## Signed incident member gate acceptance and atomic group candidate (2026-12-01)

9f401b22721dca94ef1799fcba42ce4480089e2d passed all three workflows (46599310634, 46599310728, 46599310608). The next candidate moves posting-required incident members into the signed batch approval SQL savepoint, with per-member refund, ledger, balance, allocation, treasury posting, two registry legs, and independent completion audit; nonposting classifications remain nonmonetary. The batch permit binds source watermarks and affected release-account margins; recorded and counted liquidity and cumulative reinstatements are checked before completion. Standalone incident refund source and cash treasury calls cannot complete a monetary effect. Runtime tracks all newly created allocation revisions and registry entries in its existing outer gate. The test adds a stale group authorization failure and verifies rollback of the ticket and financial state. Full positive signed incident group on restricted MySQL and partial-group rollback with actual members are still to be demonstrated; existing negative tests do not establish this. CI pending; production activation and full raw SQL exclusivity not certified.


## Signed incident group end-to-end verification candidate (2026-12-01)

ad7db47ed4274e79960f1992cd1219da04bfe134: review isolation passed; SQLite integration passed; full-schema MySQL run 46600768640 rejected the obsolete split member call correctly but the test expected its previous message (1979 assertions, one failure). The new test expects the exact atomic-batch rejection, and adds two posting-required incident members through distinct actors, accepted cash observation, actual Ed25519 signatures and the isolated verifier-issued permit. It injects a disposable trigger rejecting the second refund and checks exact accounting state and permit rollback, removes the trigger, retries, and checks both registered legs, balances and exact replay. No production changes in this revision. The new positive flow and rollback evidence remain pending CI; do not certify final exclusivity until they pass.


## Incident lifecycle MySQL text comparison fix (2026-12-01)

1b14d9d7c8dd71aad5de3248ed7504bc1ad27369: review isolation and final accounting integration succeeded (46601534520, 46601534498). Full-schema run 46601534441 reached 2488 assertions and failed with MySQL 1267 when creating the incident request (CompletedCashRefundRequest::submit). This revision makes the request UUID checks byte-exact and aligns remaining proof joins, amount/date text checks and chronological document checks in the correction procedure. No relaxation of evidence predicates or expected errors. The full positive signed group and injected second-member rollback remain pending; no production activation.


## Signed cash count variance arithmetic (2026-12-01)

450ea07fbf834a2f54bbc90ac6ac51aef88bc3ca: integration and review isolation passed (46603376553, 46603376577). Full-schema run 46603376576 advanced to 2493 assertions, through incident request, decision, count and review, then failed with MySQL 1690 at the negative cash count variance calculation during proposal. Use exact signed DECIMAL(65,0) arithmetic before subtraction of unsigned columns; apply the same correction to both reinstatement aggregates. The positive signed group and second-member rollback remain pending; no production activation.


## Independent source permit callback return type (2026-12-01)

9bdfb9e1d23d835643b4e92dde0b8b39c992a545: integration and review isolation passed (46604534506, 46604534548). Full-schema run 46604534480 reached 2493 assertions and advanced through the corrected proposal, document record and byte review to the independent source permit callback. The callback returns a string ticket but the private document context declared only array; allow its two actual return types (array|string), preserving typed public methods, actor checks, signature verification and transaction boundary. Positive signed batch and injected rollback are still pending. No production activation.


## Signed incident batch acceptance and treasury transfer operation boundary (2026-12-01)

3bf28c691a1c6e92409d93a1792608c16d8c347e passed all three workflows (46607212310, 46607212295, 46607212285). Full schema MySQL completed 1 test / 2510 assertions; signature verifier completed 3 tests / 17 assertions. The positive two-member signed incident group, second-member failure rollback, retry and replay are accepted in the exercised fixture. Ordinary cash, bank and signed incident refunds are accepted within tested scope; real-host independent authority transport is not proven.

Next consolidated candidate moves treasury dispatch and receipt registry effects into the same SQL savepoint as their source, posting and audit. Separate one-use independent permits bind actor, operation UUID, reference/evidence, amount, accounts, registered dispatch hash (receipt), date/period/epoch/version, source watermarks and existing held cash reserve proof (dispatch). Legacy standalone transfer source calls lack authority. The API accepts transfer_permit for new writes; exact replay does not need it. The integrated fixture issues permits from the isolated verifier, rejects missing/altered authority, verifies consumption, and retains next-period receipt. Existing reserve policy is unchanged (including unreserved accounts); watermarks are conservative count/max evidence, not full mutable-state digests. CI pending. Opening, funding, handover, cash adjustment, held-cash and other remaining routine boundaries and hosting transport still require review/acceptance. Do not set exclusivity or production flags.


## Treasury transfer acceptance and opening/funding operation boundary (2026-12-01)

3a7c2a5666cacc3c85ec943841e5c750bab57c4c passed all three workflows (46609148961, 46609148952, 46609148900). Independent transfer dispatch/receipt permits, exact replay and carried receipt across periods are accepted in the tested candidate.

Next candidate requires distinct treasury_opening and collector_funding permits, issued by the isolated verifier and bound to actor, operation UUID, scope/period/epoch/version, canonical record and conservative source watermark. Funding binds registered opening evidence, the actual collector and reserve proof. Treasury opening and funded session routines consume the permit and append the canonical registry leg in the same SQL savepoint as the documents, posting (funding) and audits. API fields opening_permit and funding_permit apply to new candidate operations, not exact replay. The test now rejects absent and changed permits, checks consumption, and uses independent authority for later January accounts and funding. Previous source-only opening probes now expect denial before any forged registry is possible; they no longer exercise the deeper gate checks using newly created unregistered opening rows. No historical opening-balance remediation. CI pending; remaining operation families, actual hosting authority transport and complete entrypoint exclusivity are not certified. No production activation.


## Funding fixture authority correction (2026-12-01)

At a1099c4690150160170f681333201bcabb31311f, review isolation passed (46611245804), SQLite integration passed, full-schema MySQL (46611245785) reached 1304 assertions and rejected a direct fixture funding call without its new independent permit. The fixture had already exercised successful authorized opening/funding, changed amount rejection and exact replay. Add independent permits to both remaining direct new funding cases (shortage and surplus); preserve all original custody assertions and the permit requirement. The replay-only direct call is intentionally unchanged. MySQL integration was still running when inspected. Full acceptance pending. No production activation.


## Opening/funding acceptance and atomic cash handover candidate (2026-12-01)

97be8428ca775acded9adf9351b36812afd6270b passed all three workflows (46611831384, 46611831399, 46611831386). New treasury openings and collector funding, including shortage/surplus fixtures and independent authority, are accepted within the tested candidate.

Next candidate reuses the existing full handover prerequisite checks on the isolated verifier to issue a cash_handover permit. The exact destination, session, actor, amount, reference, operation UUID, approval and counted/expected/variance/prior amounts, registered opening hash, date/fence and conservative source watermark are bound. SQL consumes authority, creates the handover and treasury posting, registers the canonical single leg, records both audits and reserves any surplus in the same savepoint. Standalone handover posting is denied; duplicate reserve calls cannot create another proof. New candidate API accepts handover_permit; exact replay remains unchanged. Integrated normal, shortage, surplus and January counted-receipt cases use the independent verifier; missing/changed permit probes check unchanged state. CI pending. Real-host transport, other operation families and full exclusivity remain unverified. No production activation.


## Cash handover acceptance and atomic cash adjustment candidate (2026-12-01)

72ab40e4c567ccb83e9943081582d9d9b0906c6e passed all three workflows (46613190607, 46613190392, 46613190431). Independent handover authority, normal/shortage/surplus and counted-receipt fixtures, atomic treasury registration and surplus reservation are accepted within the tested candidate.

Next candidate binds investigated cash adjustments to a separate cash_adjustment permit issued after the existing exact service validation (read-only on the isolated verifier). The permit binds the count ledger hash, observation/review audit identities, actual amount and classification, reference/reason/evidence, actor, operation UUID, date/fence and conservative source watermark. SQL consumes authority, creates adjustment/posting/audit and canonical registry, and inserts the matching held liability for positive variance in one savepoint. Negative variance remains an actual loss, not a discretionary spend. API accepts adjustment_permit for new candidate operations, not exact replay. Integrated positive surplus test checks missing/changed permits and consumption; the previous missing-liability raw source probe now expects rejection before a source can be created. Full isolated negative-variance operation and independent actual-host transport remain to be demonstrated. CI pending; no claim of global raw SQL exclusivity or production activation.


## Negative cash adjustment and registry rollback verification candidate (2026-12-01)

At 2ea3f41d146b2e9b7f1bbea7106bba11f570ac49 review isolation and SQLite integration have passed; the two MySQL jobs were running when inspected. Add a new synthetic restricted-worker cash account after all close continuity and signed incident assertions; independently observe a five-minor-unit shortage, review it, issue the exact adjustment permit from the isolated verifier, inject a failure on the operation registry leg, and compare complete financial rows and unused permit before and after rollback. Retry the same permit; assert the exact negative leg, cash reduction, unchanged held liabilities, consumed permit and exact replay. This is new coverage, not historical remediation. Full positive and negative adjustment acceptance remains pending CI; no production activation.


## Cash surplus acceptance and held ownership / payout authority candidate (2026-12-01)

2ea3f41d146b2e9b7f1bbea7106bba11f570ac49 passed all three workflows (46614727113, 46614727416, 46614727146). Positive investigated cash surplus, matching registry and held liability accepted in the tested restricted fixture. The negative adjustment and registry failure test at 8bb1ce9f886b2f457b4ab0bd09bc3b872c147c5b remained pending MySQL on inspection (review isolation passed).

Next candidate adds isolated verifier permits for held assignment, prior payout authorization and cancellation, reusing existing ownership, capacity, actor separation, evidence and cash-reserve checks. The exact operation, lot hash, actor, destination, amount/reference/evidence (where applicable), date/fence and conservative source watermark are bound. Assignment creates the identified and unidentified liability legs and document in a single SQL savepoint; authorization and cancellation consume their independent permits together with documents/audits, without financial postings. Exact replay retains existing behavior. Integrated probes reject missing and changed assignment authority, assert consumption and retain unchanged cash/liability checks; old split-source probes now expect early rejection. Actual payout and subscriber credit, remaining independent source boundaries and actual hosting transport are not certified. CI pending; no production activation.


## Held cash payout atomic execution candidate (2026-12-01)

At inspection, 8bb1ce9f886b2f457b4ab0bd09bc3b872c147c5b passed integration and review isolation, with full-schema MySQL still running. 26d341102109557a018712d6ef72d4263b112f7f passed review isolation; integration and full-schema MySQL were still running.

The next candidate reuses the exact payout prerequisite verification, including the existing independent prior authorization, source documents, ownership, capacity and cash reserve, to issue a separate one-use execution permit. It binds the actual authorization fingerprint, payout source fingerprint, account, actor, amount, evidence, period/fence and conservative source watermark. The SQL routine consumes it and creates the payout, cash posting, audit and both registry legs in one savepoint. PHP verifies canonical replay against the independently derived legs. The test denies execution without its permit, injects a failure in the treasury registry leg, compares complete effects and unused permit, retries the same permit, verifies both negative legs and replay. No change to physical cash authorization workflow. This is a candidate; full MySQL acceptance, subscriber credit atomicity, remaining source boundaries, and actual-host permit transport remain unverified. No production activation.


## Negative variance acceptance and held registry ordering correction (2026-12-01)

8bb1ce9f886b2f457b4ab0bd09bc3b872c147c5b passed all three workflows (46615217972, 46615218192, 46615217885), including negative cash adjustment, forced registry failure, full rollback, retry and exact replay. Both directions of cash count adjustment are accepted within the tested scope.

Full-schema runs 46616356034 and 46616857844 both failed after 1401 assertions with SQLSTATE 45000 'Held cash source period is fenced' on assignment insertion. HeldRegistryLinkProtection explicitly requires both registry legs before assignment/payout source insertion. Preserve the trigger and move registry insertion before the source documents within the same permit-consuming SQL savepoint. Apply the ordering correction to assignment and payout together. Move the payout fault injection to the treasury posting after registry/document creation, so rollback proves the two preceding registry legs and source document disappear and the permit is reusable. No trigger weakening, historical remediation or production activation. Full restricted MySQL acceptance pending; actual subscriber credit atomicity and other remaining boundaries still open.


## Held cash subscriber credit atomic operation candidate (2026-12-01)

7ac619f15b49468a618af03254e18beb3bdd2b85 passed review isolation (46617595279); integrated and full-schema workflows were running at inspection. The next candidate adds a distinct held_credit permit from the isolated verifier using the same ownership, independent actor, capacity, and reference checks as the executor. It binds the lot fingerprint, assignment, beneficiary, amount, evidence, scope/period/fence and conservative source watermark. The SQL routine consumes the permit and writes the credit document, audit, subscriber ledger, derived balance, allocation snapshot and invoice transitions, and both canonical registry legs in a single savepoint. The public standalone ledger wrapper denies held_cash_credit; PHP checks reconstructed registry, reconciliation and exact replay, and registers newly appended allocation revisions with the outer gate. No treasury movement is created. The restricted fixture denies missing authority, injects late subscriber registry failure, compares full effects and unconsumed permit, then retries and verifies both legs, unchanged treasury, and existing subscriber/allocation checks. Candidate only: CI, actual-host transport, remaining raw entrypoint inventory and final close authorization not certified. No production activation.

## Atomic custody shortage recovery candidate (2026-12-01)

7ac619f15b49468a618af03254e18beb3bdd2b85 passed all three workflows (46617595279, 46617594989, 46617594953), accepting the corrected held assignment and payout within the tested candidate. At inspection of 102ea49c64fad341adc3e5b4e35e2fdf9e5558a4, review isolation passed (46618732996), and integrated/full-schema workflows remained in progress.

The existing restricted cash-control recover branch created the treasury posting and recovery document, but returned before the PHP registry call; no independent permit was consumed by SQL. This candidate adds an isolated verifier-issued custody_shortage_recovery permit bound to the exact approved proposal, actors, amount, account, date, UUID, period fence and conservative source watermark. The signed canonical fingerprint suffix preserves the existing PHP JSON hash format (including escaping) and SQL checks its fields against locked sources before consuming the permit, then writes the recovery document, cash movement and registry leg in one savepoint. Exact completed replay does not require a fresh permit. API accepts recovery_permit. The restricted fixture covers direct unsigned SQL denial, injected registry failure and complete rollback including the unused permit, successful retry and partial recovery before residual loss classification. No historical changes or production activation. CI and actual-host independent authority transport remain unverified; full raw-SQL and entrypoint exclusivity must remain false.

## Shortage decision authority candidate (2026-12-01)

102ea49c64fad341adc3e5b4e35e2fdf9e5558a4 passed all three workflows (46618732996, 46618733027, 46618732914): held cash subscriber credit, allocations, registry rollback and retry accepted within the tested scope. At a0dd839fc9b2b4dc28d57cd982badee781edb398, accounting integration and review isolation passed (46619609269, 46619609227); full schema 46619609413 was running at inspection.

The next package independently authorizes all three nonmonetary shortage decisions: recovery proposal, loss proposal and loss approval. The issuer reuses the locked service's original source, verified prior recovery, roles and separation of actors, and binds the entire resulting document, operation kind, session, actor, date and period fence. The SQL routine checks the generated immutable document against those exact signed bytes before consuming the permit and inserting its audit record in the same savepoint. Existing date/source predicates and exact replay remain unchanged. The API accepts decision_permit for new documents; tests cover missing/changed authority, cross-kind/used authority rejection, consumption and preserved no-cash/no-receivable semantics. The signed document is not a general-purpose audit mutation API. CI pending. Actual hosting permit transport and other raw procedure/entrypoint inventory remain unverified; no closure or production activation.

## Independent treasury observation and review candidate (2026-12-01)

At a0dd839fc9b2b4dc28d57cd982badee781edb398 all three workflows passed (46619609413, 46619609227, 46619609269), accepting atomic shortage recovery including the late registry rollback and partial recovery before residual loss. At 1d8336eb98c5f55209950762034d2c098574e99c review isolation passed (46620930122); full schema and integration were still running at inspection.

This candidate adds independently authenticated one-use cash_count and cash_review permits for the two nonmonetary treasury observation operations. The issuer uses the actual existing snapshot validation, exact observed amount, reference, evidence, actor, count identity/ledger hash (review), current period fence and conservative source watermark. The SQL routine validates the generated document before consuming authorization and saving the observation/review plus audit in its existing savepoint. Count/review do not create a ledger or treasury posting. Existing exact replay remains permit-free. The API accepts observation_permit. Restricted fixture tests missing/changed permits, unsigned raw calls, consumption, and all existing cutoff and incident observations using the isolated issuer. No historical changes or production activation. Actual hosting transport, remaining procedure/entrypoint boundaries and final close remain unverified; CI pending.

## Remove standalone ledger execution from runtime (2026-12-01)

At inspection, shortage decision candidate 1d8336eb98c5f55209950762034d2c098574e99c passed review isolation and accounting integration; full schema 46620930144 remained running. Treasury observation candidate 345e9b63af4a3a332dcbd98527a695520407ac59 passed review isolation; accounting integration and full schema 46621742253 were pending. Both migrated/provisioned their restricted schemas successfully.

The ordinary/settled receipt atomic executor was still calling the publicly granted ledger wrapper, even though all inspected invoice, void, transfer, refund and held-credit parents already call financial_apply_source_ledger internally. Switch the receipt parent to that internal helper, remove the standalone financial_append_source_ledger EXECUTE grant from the restricted runtime fixture and allowlist, and fail closed in TransactionService when a bound source has no pre-existing atomic ledger entry. Unbound behavior is unchanged. Existing raw probes now require permission denial (1370), and the manifest test rejects the old grant. The helper remains installed for compatibility but is not granted to runtime. This is a candidate, not evidence of production grant revocation; full-schema CI must confirm no remaining runtime caller needs the old split path. Other exposed registry, allocation and evidence routines still require final inventory and entrypoint/hosting verification. No production activation or closure authorization.

## Remove standalone allocation execution from runtime (2026-12-01)

All three workflows passed at 1d8336eb98c5f55209950762034d2c098574e99c (46620930349, 46620930122, 46620930144) and 345e9b63af4a3a332dcbd98527a695520407ac59 (46621742211, 46621742253, 46621742250). Shortage decisions and treasury observation/review are accepted within the tested restricted scope. At 9119670d4b36845333604ba15479950ad7818a8a review isolation passed, other two workflows pending at inspection.

All eight inspected allocation calls in the six atomic parent services now invoke the private persistence helper with canonical checking explicitly TRUE (receipt issuance and settlement, correction including refund/batch/transfer, invoice issue/cancel, held credit and receipt void). Remove financial_append_allocation_snapshot from runtime grant and allowlist. PaymentAllocationHistory returns the existing exact verified revision, otherwise fails closed for bound runtime; no PHP fallback can manufacture a missing revision. The unbound legacy path remains unchanged. Raw public and private calls, even with valid deterministic bytes or canonical flag, must be denied with 1370. The manifest rejects the former grant. Full schema and integration must prove all legitimate operations still complete, including unchanged revisions. No historical repairs or production changes; remaining raw registry, projection/evidence routines, authority transport and final closure still require acceptance.

## Allocation permission test correction (2026-12-01)

All three workflows passed at 9119670d4b36845333604ba15479950ad7818a8a (46622557246, 46622557595, 46622557312): standalone ledger execution removal accepted in tested scope. The next allocation candidate 406bf26eede00a38d334fdc3f74f64cd67f41bda failed full schema 46623318085 after 1,164 assertions, at FinancialFullSchemaIsolationTest line 1591. Actual MySQL denied EXECUTE with 1370 during PDO prepare, outside the test's try/catch. Move prepare into the protected test block and close the cursor only if it exists. Continue to require exactly 1370, not arbitrary failures. No runtime grant or implementation change, and no historical repair. The remaining part of the full schema test still needs execution before acceptance; review isolation passed; integration pending at inspection.

## Remove independent operation registry execution (2026-12-01)

At efb7edd8cca63a5a7e39270c8ad68aa20a699e0c review isolation passed (46624054741); integration and full schema were still running at inspection. Prior allocation integration passed (46623317853), but the corrected full schema remains necessary.

The inspected atomic financial SQL parents already call financial_record_operation as nested definer routines for invoice issue/cancel, cash receipt/collection settlements, receipt void, cash/bank refund and signed refund group, account transfer, treasury opening/funding/handover/transfers, shortage recovery, cash count adjustment, held assignment/payout/credit and bank fee. Remove its standalone EXECUTE from the restricted runtime and its allowlist; retain the procedure for internal calls. FinancialPostingRegistry continues to validate existing exact envelopes and all legs, but rejects missing registry data for a bound runtime rather than manufacturing it through a separate call. Unbound synthetic/legacy behavior is unchanged. Tests now require permission denial (1370) for independent raw registration, even valid canonical envelopes, and fail closed for registry-first held assignments; manifest rejects the former grant. This is not a production grant change. Full schema must still prove that all supported runtime operations are atomic; other nonmonetary/projection entrypoints, hosting authority transport and final closure remain unverified.

## Restrict balance projections to atomic source operations (2026-12-01)

All three workflows passed at efb7edd8cca63a5a7e39270c8ad68aa20a699e0c (46624054741, 46624054673, 46624054803), accepting the standalone allocation removal. At aa3d08451b6e423e7c6cba5c8f2e2a7b53a8bddd review isolation passed, integration/full schema still running at inspection.

The inspected atomic invoice, receipt, refund, transfer, void, cancellation and held-credit procedures already invoke the two balance projection helpers. Retain the internal definer procedures and remove their direct runtime EXECUTE grants and allowlist entries. PHP refresh methods only read and verify the exact expected projection under the existing bound gate; no fallback write. Unbound legacy behavior is unchanged. Full-schema tests reject both routines with valid and invalid period IDs, with and without a transaction, and verify unchanged records. Manifest rejects each old grant. Actual runtime integration and full-schema validation remain pending; no production grants changed. Other independent evidence and projection routines still require inventory and acceptance.

## Restrict standalone treasury source and invoice amount projections (2026-12-01)

All three workflows passed at aa3d08451b6e423e7c6cba5c8f2e2a7b53a8bddd (46624974238,46624974204,46624974352). Registry exclusivity is accepted within tested scope. At b14549654b06e2d5066cbcc443e6375559945b3d review isolation passed; integration/full schema pending at inspection.

Remove direct financial_post_treasury_source EXECUTE: handovers, refunds and surplus reservation proofs already persist inside their atomic parent; PHP may verify existing effects, not reconstruct missing effects. Preserve the installed helper without runtime grant. Raw calls for all three actions must receive 1370 and leave postings/audit unchanged; policy rejects the grant. All 16 invoice allocation/status calls in six SQL parent services now target private financial_apply_invoice_projection. Public financial_transition_invoice allows derived status only, no amount change or cancellation/issue proof. PHP allocation/cancel projection verifies persisted fields instead of making a second write. Time-driven status refresh is retained deliberately; its standalone date/authority binding remains a separate explicit residual. Full schema must validate all legitimate sources and exact replay. No production or historical changes.

## Independent cash-session decision authority (2026-12-01)

All three b14549654b06e2d5066cbcc443e6375559945b3d workflows passed (46625799683,46625799775,46625799685), accepting bound balance refresh removal. At c1997ae8fa70ed23f40c46bb6344dd8701773d63 review isolation passed, integration and full schema pending.

Cash session approve/reject previously trusted a supplied supervisor ID at the raw SQL boundary. Require a one-use independently issued permit binding actor, till, decision, exact closed cash values, closing timestamp, notes, scope/date/period/epoch/version. Same locked decision validation is used by verifier preparation and executor; permit consumption precedes the state change and audit in the existing savepoint. API accepts decision_permit, tests cover missing raw/API permit, wrong decision, unchanged records and unused ticket on rejection, successful consumption and existing funded/shortage/surplus/January cycles. Close/open remain separate residuals; Filament/Flutter and actual hosting permit transport still require integration before production. No production or historical changes.

## Independent zero-opening and close authority (2026-12-01)

At c1997ae8fa70ed23f40c46bb6344dd8701773d63 review/integration passed, full schema pending at inspection. At 9f96b5b94f57c6add764b1f344c99a2216980dd8 review passed, remaining two pending. Complete the cash-session lifecycle candidate by requiring independent one-use permits for zero opening and closing. Bind actor, target/session identity, opening/count amounts, notes, calendar fence, source watermark and current source values; SQL revalidates permissions, ownership and actual cash totals, consumes inside the same savepoint as state and audit. The isolated preparer shares the existing locked service validation. Issuer accepts active actors for these two kinds only, with opener/owner/supervisor validation in both preparation and execution; funded opening remains unchanged. API lifecycle_permit is optional in schema for unbound compatibility and mandatory in bound runtime. Tests cover raw close denial, wrong/missing permit, unchanged records and successful consumption, including November and January cycles. No production or historical changes; UI/hosting permit transport and remaining evidence routines are still not accepted.

## Independent receipt request and rejection authority (2026-12-01)

All three workflows passed at c1997ae8fa70ed23f40c46bb6344dd8701773d63 and 9f96b5b94f57c6add764b1f344c99a2216980dd8. At d1e0f380ee129d3bc4bb841c810f8a0ec1d476f0 review/integration passed, full schema pending. Require independent permits for pending void request and rejection, using existing void_permit and locked writer preparation. Wrapper binds exact actor/source/request/intent/date/period and consumes in its own savepoint. Pending intent is recorded within the signed request, not a separate public call; completed direct-void intent remains bound to registered reversal. Tests cover missing and altered request, consumption, replay and unsigned rejection. Positive rejection and rollback validation still required. No production or historical changes.

## Independent collection evidence submission and rejection (2026-12-01)

At d1e0f380ee129d3bc4bb841c810f8a0ec1d476f0 review and integration passed; full schema still running. At 3a23aaef852f1ab8ebee40e6171e46b0f8c5f0a1 review passed, full schema and integration pending at inspection. Four evidence-only paths now require one-use permits: noncash claim and late receipt submission and rejection. Independent service preparation shares locked validation; the public wrapper binds actor, document arguments, target/source UUID, rejection evidence, period/date/version/epoch; consumes in a savepoint around private routine and audit. The independent issuer allows these specific evidence kinds for active actors, with operation permission and ownership independently checked in preparer and private executor. Monetary approval remains private and unchanged. API evidence_permit, replay unchanged. Full schema tests cover altered/missing authority and successful rejection with consumption. No production or historical changes; UI transport and full-schema acceptance remain required.

## Cash-session acceptance and receipt rejection test correction (2026-12-01)

All three d1e0f380ee129d3bc4bb841c810f8a0ec1d476f0 workflows passed (46628462457,46628462796,46628462384). The full cash session lifecycle is accepted within the tested scope. At 3a23aaef852f1ab8ebee40e6171e46b0f8c5f0a1 review/integration passed; full schema 46629541186 failed after 1,898 assertions at line 3894 with 403 rather than 409. The test switched from the requesting actor to reviewer without resetting cached guards; reset guards before the unsigned rejection assertion, retaining the expected 409. Add a positive signed rejection executed in a rolled-back disposable transaction and altered-evidence attempt committed after catching the error: check the payment, audit, registry count, permit consumption and restoration. Do not weaken authorization or change application logic. At 24c0ee52a69058b5e14dfd34ada452cb4e89cde3 review passed; full schema/integration pending at inspection.

Reading inventory: invoice issue and cancellation already invoke the private financial_link_invoice_observations; no runtime grant. The outstanding exposed observation routines are financial_record_observation, financial_capture_observation_intent, financial_attach_observation_image. All still accept supplied actor IDs; SQL role/source/chain/freeze checks do not independently authenticate the actor. Observation itself is not a financial posting; the existing independently permitted invoice issue and reading invoice authority transport remain distinct. A consolidated observation authority design must preserve batch/replay/image handling and the observation fence without imposing historical corrections. No reading changes in this corrective commit.

## Atomic observation and automatic invoice intent (2026-12-01)

Full schema at 24c0ee52a69058b5e14dfd34ada452cb4e89cde3 stopped after 1,902 assertions at the same reviewer guard-switch test (46630177173); review/integration passed. Correction 5a281c0e5ea2f7ccb69a39364a47fd5bba1914ba review passed, remaining workflows pending at inspection. The current change consolidates observation insertion and the durable automatic issuance intent in one definer procedure/savepoint; parent passes original notes and returns observation ID after consuming nested result sets. Remove direct runtime EXECUTE on financial_capture_observation_intent, keep private routine for the parent. PHP capture only verifies the persisted audit. Existing invoice authority, batch retry and unbound paths are retained. Full-schema negative calls prove 1370 and unchanged reading/audit, manifest rejects old grant. The actual actor authority for recording a reading and attaching its image remains open, as does bound Filament transport. No production or historical changes. Do not claim raw SQL exclusivity from this consolidation alone.

## Consolidated observation authority and evidence delivery candidate (2026-12-01)

5a281c0e5ea2f7ccb69a39364a47fd5bba1914ba passed all three workflows (46630981947,46630981954,46630982019), including positive signed receipt rejection/rollback and collection evidence submission/rejection. 0a53484ac26db906b9f91a4446f76fb3ea4093ea review and integration passed; full schema 46631723941 failed because the old PHP capture guard rejected the already persisted atomic intent. Correct the guard to verify the parent's persisted intent. Consolidate observation creation, image identity and automatic invoice intent in the same independent one-use permit, SQL savepoint, and recording transaction. Private image routine remains installed but runtime grant removed; no independent image mutation or intent creation. Independent verifier rederives meter, subscriber, previous observation, quantities, interval, source UUID, recording-period fence, notes and content-addressed image path. Runtime requests the permit before taking locks via the existing fixed HTTPS authority endpoint, supports explicitly supplied permits, validates actual image bytes and stores the exact signed path inside the transaction. Storage is not transactional with MySQL: failure rolls DB back; a failed commit may leave an unreferenced content-addressed file, not a posted reading. Observation is still separate from financial invoice posting, which requires its existing independent invoice permit. Tests include missing/changed reading and image permit, consumption, stored image, invoice retry and retired routine grant denial. Actual target hosting, bound Filament entry, independent whole-surface acceptance and closure remain unverified; no blanket diagnostic flag changes. No historical data or production mutations.

## Zero-balance subscriber identity boundary (2026-12-01)

4fd7df4e30ba5111c68db1db8c1cf63df58ebf66 review isolation passed (46667033895); remaining two workflows pending at inspection. Inventory confirmed financial_create_subscriber accepted a supplied actor ID and could commit new zero-balance accounts without independent authority. This candidate requires a one-use subscriber_birth permit over exact new-account fields, actor and period fence, via the same narrow independently authenticated HTTPS authority, not runtime credentials. SQL consumes inside the birth savepoint and preserves zero-balance-only creation. Tests cover front denial, missing authority, altered identity, successful restricted birth and rollback/permit restoration. This is part of the frozen inventory, not historical correction. Remaining evidence-only refund/release transitions, status projection date authority, entrypoint deployment transport and whole-surface proof remain open. No production activation.

## Held release evidence authority completion candidate (2026-12-01)

4fd7df4e30ba5111c68db1db8c1cf63df58ebf66 passed all three workflows (46667033895,46667033705,46667033720), accepting consolidated reading/image/intent authority in tested scope. 3bdde244a041fecdccbd7c4c52158da892e077cf review and integration passed; full schema pending at inspection. Three remaining held release evidence branches (proposal, withdrawal, shadow decision) now require distinct one-use independent permits over exact derived document, actor, credit/account, date, period/epoch/version. Shared locked planning methods issue without writing. SQL compares full derived proof and consumes within savepoint before audit; failure rolls back tentative document. Active release signed path unchanged, no shadow adoption. Tests cover raw missing permit, altered proof, valid proposal/withdrawal consumption and replay, missing shadow permit; positive shadow decision needs independent fixture acceptance. No production or historical changes. Completed refund evidence and deployment remain separate unresolved criteria, not certified.

## Completed refund evidence authority (2026-12-01)

3bdde244a041fecdccbd7c4c52158da892e077cf and fc89f58a4c07507f0d3a6648b9bb259acf9dbe93 each passed all three workflows (46668536128/46668536079/46668536113 and 46669855829/46669855818/46669855778). This candidate adds independent one-use authority to five completed-refund evidence transitions: request, rejection/withdrawal, initial resolution proposal, document recording and byte review. Shared validation prepares the full expected document on the isolated verifier; SQL rederives the document, matches exact proof and consumes before audit within the existing savepoint. Preserve replay, signed source attestation and signed batch posting. Test existing integrated two-incident cycle with missing and altered request permits, all five positive permit consumptions and replay. Initial request, close and proposal API accept document_permit; real verifier transport remains open. Revision/group renewal requires separate atomic group proof; standalone proof for legacy completed refund and held recognition/status projection must still be assessed; no closure flags changed. No historical or production mutation.


## Atomic refund group renewal candidate (2026-12-01)

Candidate: a distinct independent permit binds the entire locked group renewal plan; MySQL derives and inserts all revisions under one procedure savepoint, consumes the group permit once, rejects individual group-member revisions, and rolls back the whole group on error. Single-member revisions require their own independent permit. The full-schema scenario exercises missing/changed permits, second-member failure and rollback, successful renewal and idempotent retry before signed settlement. Await CI; actual deployment and independent verifier transport remain unproven. No historical or production changes.


## Retire redundant standalone financial evidence (2026-12-01)

All three workflows passed at a5e8b10b869ef7591f14f85a5e1a1d5f0ed3521d (46672184486/46672184526/46672184605) and bc4f5e42a3478317bfa3ea0fbbfd0d5d10137d58 (46672855017/46672854966/46672854998), accepting completed refund documents and atomic group renewal within tested scope. Remove the public held recognition branch: signed cash adjustment already persists the source, registry and liability within one savepoint. Bound PHP may only verify that exact row. Remove the standalone completed refund proof branch: new bound completed refunds must use signed batch settlement; existing audit verification/replay and unbound synthetic fixture behavior remain. Tests exercise both retired raw actions, assert explicit rejection and unchanged evidence, and preserve successful signed parent workflows. CI pending. Invoice status clock, remaining exposed action inventory and actual hosting authority transport remain open. No production or historical changes.


## Trusted live invoice status clock candidate (2026-12-01)

At 8ed5f10a98242c4dae657ec8acd49f28ba9a729f review and integration passed; full schema 46675178368 stopped at PHP lint due to two doubled namespace separators in new negative probes, corrected at d99236f902138a8ae1f347be9e2063451e744569 without relaxing assertions. This candidate constrains the only public invoice projection (status) to the actual MySQL SYSDATE wall clock in a UTC session, derives the Aden day and persists server recording time rather than caller time. Atomic parent projections keep their existing effective dates. PHP skips duplicate writes when the parent already persisted the desired status and uses Aden calendar dates in bound runtime. Negative full-schema probes override session timestamp and timezone and require rejection without any document mutation. Positive standalone refresh in actual target open period and verification that target MySQL SYSDATE is not configured as NOW remain explicit deployment criteria; no historical or production changes. CI pending.


## Retire separate receipt intent and account transfer evidence writers (2026-12-01)

Both d99236f902138a8ae1f347be9e2063451e744569 (46676602007/46676601923/46676601890) and dd677ce6ba93c84a61523bce8697b5cf885f1340 (46677031884/46677031817/46677031885) passed all three workflows. Retire public prove_transfer since signed transfer already persists the audit with both ledger legs. Move immediate gated void intent persistence into the signed atomic void savepoint, after registry insertion; the signed posting UUID is also the canonical intent UUID for all direct gated voids. Approval-based voids do not create an extra intent; pending requests still use their existing signed request. PHP verifies and registers the persisted intent instead of issuing a second write. Tests reject raw retired actions and preserve evidence. CI pending; positive direct-void coverage and deployment clock/authority verification remain explicit criteria. No historical or production changes.


## Target runtime readiness inventory (2026-12-01)

All three workflows passed at f01a3f77d4c880a61db19a3c2c48322fac58c30b (46679249745/46679249506/46679249429). Static review of the fourteen exposed business routines found independent permits on the mutation branches; the only separate derived refresh is clock-bound status. Add a read-only deployment preflight --runtime-readiness for the actual restricted runtime identity: require accepted maximum privilege policy, zero direct financial DML, all fifteen exact runtime procedure grants (including metadata), and a UTC clock unaffected by session timestamp override. The CLI probe modifies only transient session timestamp and restores it; it is forbidden in a financial transaction. Update stale diagnostic labels to target execution unverified, not unimplemented, without changing closure authority or other fail-closed flags. Full-schema fixture tests real grants, missing grant detection and trusted clock. Required grant presence is not routine body validation or target workflow execution. CI pending; real host and full independent acceptance remain open. No historical or production changes.


## Explicit independent financial permit transport candidate (2026-12-01)

61bead526a464d32f50db5b572eb10c4754de43f passed all three workflows (46681787641/46681787578/46681787657). The owner confirms target MySQL, not MariaDB; do not broaden the database engine scope. The trusted Namecheap main-only manual workflow is available in the repository but its dispatch is not available through the current connector; no production access or change occurred. Extend the existing isolated bearer-authenticated authority endpoint with a typed allowlist for ordinary cash receipt, immediate/approved void, invoice cancellation, subscriber transfer, and cash/bank refund. Each existing locked issuer derives source facts and actor permissions, rejects unexpected fields, binds operation/UUID and issues only a one-use permit. The shared cash receipt API can request the permit before acquiring locks when a fixed authority URL is configured; supplied tickets and replay retain their prior semantics. Add actual isolated endpoint authorization, wrong bearer/extra actor rejection and downstream cash receipt consumption coverage in existing fixture. Other listed operations have explicit permit transport, not yet automatic UI wiring or endpoint positive acceptance; remaining evidence/treasury authority transport, actual host, and close proof remain open. CI pending. No historical or production changes.


## Automatic core financial authority transport (2026-12-01)

All three 9fea1674897b83b82a602244579333c9512c0390 workflows passed (46684663988/46684663991/46684663997). Wire invoice cancellation, receipt transfer, and both ordinary refund methods to the fixed independent HTTPS authority when configured; explicit supplied permits remain valid, replay bypasses issuance only when the operation UUID exists and still undergoes locked identity/source checks. The automatic transport runs outside the financial transaction. Full schema tests use real pre-issued independent tickets and mock HTTPS responses, asserting exact outbound body, one request and successful replay for cancellation, bank refund and account transfer. Cash refund shares the same path but positive HTTP transport for cash remains untested. Receipt void request/rejection and treasury/evidence families, Filament session-only transport, actual host authority and closure are still open. CI pending. No historical or production changes.


## Automatic receipt cancellation authority (2026-12-01)

966bf03d09b3148c8111a279aeab1407d89ec90c passed all three workflows (46686806025/46686805945/46686805998), accepting automatic cancel/transfer/bank-refund transport and replay. Extend typed independent endpoint to evidence-only request and rejection, with a locked planner deriving exact period fence and source/actor evidence on verifier PDO; no nested runtime transaction. Immediate and approved reversals use existing signed receipt_void operation; pending request uses intent UUID, rejection uses exact request ID without creating posting UUID. Controller requests outside locks only for new decisions, and all replays remain validated by existing locked writer. Full-schema scenario uses real endpoint tickets for request/rejection, verifies automatic request/approval transport and replay, and retains rejection rollback. CI pending. Direct immediate void and automatic rejection positive HTTP coverage, other authority families, session-only UI, hosting and closure remain open. No production or historical changes.


## Treasury custody authority transport (2026-12-01)

229baac68dab1a25bf8ee57f102c191bdfee04ea passed all three workflows (46689385022/46689385045/46689385238). Add five typed treasury operations to the isolated bearer endpoint; reuse the existing verifier gate and locked issuers for new treasury accounts, collector funding, dispatch, independent receipt and cash handover. Reuse handover planner in existing verifier transaction with no nested gate. API requests tickets outside runtime locks, retains explicit ticket support and locked replay checks. Full schema candidate covers isolated endpoint and automatic client for opening, funding, dispatch and receipt; handover still needs positive HTTP acceptance. No historical opening balance reconstruction or production changes. CI pending; remaining settlement/evidence families, Filament session-only transport, host and closure remain open.


## Cash session and count authority transport (2026-12-01)

All three workflows at 3cb3edf7625f51af3dcd41ded362814ec25ec24a passed (46692772763/46692772659/46692772633). This candidate wires cash session opening, closing and decisions, cash count recording and independent review, and posted cash count adjustment to the fixed isolated authority. Reuse existing locked planning inside verifier-only gate; non-posting permits bind subject identity rather than a fabricated posting UUID, and existing replay/state rules remain. Full-schema tests exercise real independent HTTP issuance plus simulated HTTPS delivery for close, decision, handover, count, review and adjustment. Opening is wired but positive automatic opening not separately exercised. CI pending; remaining held liabilities, collection and refund evidence families, Filament session-only transport, target host and closure remain open. No production or historical changes.


## Held liability and release authority transport (2026-12-01)

All three workflows at 5c45f60b6cfb60dc22051842dcad22ce28afa39a passed (46696337729/46696337737/46696337848). Add nine explicit operations to independent bearer authority: held assignment, payout authorization, cancellation, payout, subscriber credit, release proposal, withdrawal, shadow decision and active release. Reuse the existing source and liquidity verification under the same verifier-only financial gate. Automatic permit transport is at existing service boundaries when the restricted HTTP worker and fixed authority URL are configured; each operation checks its own immutable document key to preserve existing locked replay checks. No new public write routes or UI activation, no authority to initiate physical cash movement. Full-schema scenario covers actual isolated endpoint issuance for assignment, release proposal and withdrawal, consumes those tickets in existing independent execution and rejects extra actor inputs. Positive automatic HTTP transport and remaining six isolated endpoint cases remain unverified; no bypass of active release feature gate. CI pending. Collection/refund incident/shortage evidence, Filament session-only transport, actual host and closure remain open. No historical reconstruction or production changes.


## Shortage and refund incident authority transport (2026-12-01)

All three workflows at 9b70ae52c7d4ef14ddf3a46426b64c1045181de7 passed (46698696455/46698696485/46698696495). Candidate wires eight typed operations: recovery proposal and posting, residual loss proposal and independent approval, completed refund incident request, close request, initial resolution proposal and individual revision. Reuse locked verifier planners, with Sanctum principal bound only after validating the bearer token on the isolated endpoint, no token activity write. Document existence checks skip new permit issuance only, not locked validation. Full-schema tests exercise real independent endpoint issuance and automatic client for the four shortage paths; refund incident transport positive coverage remains open. No final closure permission or historical repair, no production changes. Remaining collection evidence, refund document/source/batch/group transport, Filament session-only transport, target host and closure. CI pending.


## Complete refund document authority transport (2026-12-01)

All three workflows at 6c6c3238d26e5a6c376333e0c557a46d0ed906b1 passed (46701124497/46701124573/46701124496). Candidate connects five remaining refund operations: record document, independent byte review, source-signature attestation, complete group renewal and signed batch settlement. Existing planners run inside the verifier gate; exact document bytes, canonical base64, positive distinct member IDs and complete signed selection are checked. Runtime requests a permit before its write transaction and preserves locked replay. Full schema fixture issues request, closure, initial proposal and all five new permits from the real bearer endpoint, rejects supplied actor overrides, retains explicit ticket mutation/rollback tests and group atomicity. Positive automatic HTTP delivery remains open for incident paths. Individual revision endpoint was wired previously; separate positive coverage remains open. Collection authority, Filament/session transport, target host and closure remain outstanding. No production or historical changes. CI pending.


## Collection evidence and signed settlement authority transport (2026-12-01)

All three workflows at c5152d1c2ce8970c3c2dc14d9af2fa3f581d8ff8 passed (46704400235/46704399997/46704399991). Candidate connects claim and late-receipt submission/rejection and signed collection settlement (claim, late bank, separate cash, already counted). Existing locked planners and independent signatures remain mandatory. HTTP API may omit a permit only when the trusted configured authority supplies it; no signature fabrication or implicit evidence approval. Full schema scenario exercises actual isolated endpoint issuance for submission/rejection and counted settlement, with automatic transport for late submission and both rejections. Positive automatic signed settlement, other signed settlement endpoint cases, session-only Filament transport, host and final closure remain outstanding. CI pending. No production or historical changes.


## Isolated Filament admin action pilot (2026-12-01)

All three workflows at ebb66f761a0dd6004474dc0c9cba0c14b5b36637 passed (46706576998/46706576985/46706577249). Add a separately configured read-only web worker with host-only secure file sessions and file cache, exact database grant verification and a narrow Filament cash-count page inventory. Never permit general Livewire on the financial runtime. The admin worker holds the Ed25519 private delegation key; runtime and verifier hold only the public key and deployment audience. Per-action proofs bind exact runtime path/body and exact authority body, actor and 60-second validity. Existing independent permit issuance and atomic document replay remain required; no general bearer minting, cookies or connection switching. Wire record/review/adjust UI actions to existing API controllers, retaining unbound behavior. Real-schema tests use reader, verifier and runtime identities and exercise modified payload rejection, wrong route rejection, successful signed permit transport and exact replay for all three pilot actions. HTTP is simulated between workers. Actual Livewire session/browser execution, broader admin route coverage, target provisioning, other entrypoints and final closure remain unverified. Do not activate production or reconstruct historical balances. CI pending.


## Filament cash-session and shortage action delegation (2026-12-01)

All three workflows at 224a3da2f17b025806a5353ed391e4775d5b471b passed (46710321599/46710321476/46710321470). Expand the fixed admin action contracts to seven additional operations: cash session decision, treasury handover, partial shortage recovery proposal and approval, residual loss proposal and approval, late receipt rejection. The signed proof binds the canonical transport and independently reconstructed authority arguments; all existing financial gates remain required. Extend the read-only admin page inventory to cash sessions. In bound bridge mode historical duplicate correction is disabled and late receipt approval requiring a source signature is not offered until its signed transport is implemented. The existing full-schema scenarios are reused to test real verifier issuance, tampered data rejection, runtime execution, exact replay or already-decided rejection and unchanged accounting assertions. Actual browser/session flow and wider admin coverage, target provisioning and closure remain unverified. CI pending. No production changes.


## Filament receipt and invoice action delegation (2026-12-01)

All three workflows at 6ab0561d88624443aca06d5694da774ae3416003 passed (46712675968/46712676006/46712675991). Candidate expands the fixed admin bridge to ordinary cash receipt creation and invoice collection, immediate void, pending void request, independent approval/rejection, invoice cancellation, evidenced cash/bank refunds and prospective receipt-account reassignment. Preserve exact modal request ID and stable UUID; signature binds actual request reason, no silent stale request substitution. Map only exact API and independently derived authority arguments; accept only expected HTTP result status per action. In bridge mode manual invoice creation and historical correction are blocked, and direct receipt editing is hidden. Keep existing isolated runtime and verifier policies. Full schema scenario exercises real permit issuance and automatic signed transport for pending request, approval, invoice cancellation, cash receipt, bank refund and transfer; separate immediate/rejection/cash-refund positive admin tests and actual Livewire browser sessions remain unverified. Bank import/matching/fees require separate worker transport, signed settlement UI, reading/subscriber creation and broader route inventory remain outstanding. Target host and closure not certified. CI pending; no production changes.


## Filament reading observation and original invoice continuation (2026-12-01)

Candidate extends the admin delegation to reading creation from the modal and create page. A signed observation binds exact meter, sync UUID, dates, quantity, notes and optional image bytes via their content-addressed path. The same short-lived proof may request invoice authority only for the persisted observation with matching actor, UUID and complete canonical source fingerprint, and the existing independent invoice issuer must verify its original durable intent. Replays through the admin channel must match the stored source. UI manual/bulk invoice generation and reading edit/delete are disabled in isolated mode. The integrated full schema fixture exercises signed observation with a PNG, altered image/quantity rejection, unavailable invoice authority, subsequent signed continuation, rejection of a different reading ID and replay. The existing admin reading form does not yet accept file uploads; only API signed image transport is covered. UI retry after an expired proof, subscriber creation idempotency and meter provisioning, bank worker UI, browser/session verification, actual deployment and final closure remain open. Previous 8f6de04 CI review isolation passed; full schema and integration were still running when this candidate was prepared. No production changes or historical correction.


## Subscriber creation delegation and idempotency candidate (2026-12-01)

All three workflows passed at c6c57fe770fcf37468b1fae8913fd2bebeb76440 (46720469580/46720469728/46720469665), including signed reading continuation. Add optional stable UUID to the independent subscriber birth payload; the candidate permit table stores a unique UUID, resulting subscriber ID and immutable input fingerprint atomically with successful creation. Exact actor and payload replay returns the original identity without another insertion; a changed replay is rejected. Legacy bearer clients without UUID retain single-use permits but no cross-request idempotency. Bind the admin create form to this exact signed action, expose only subscriber list/create, and hide direct edit/delete in isolated mode. Raw MySQL fixture probes successful replay and altered input, and checks rollback. Actual session and signed HTTP creation, meter provisioning, existing candidate permit schema upgrade and target host are not yet verified. No historical changes or production activation. CI pending.


## Initial meter installation authority candidate (2026-12-01)

Add a narrowly granted meter creation procedure, separate independent meter_birth permit, and atomic UUID receipt. Only current open accounting period installations, one physical meter per subscriber, unique code and square/path, and zero financial balance; initial measured quantity is not a financial opening balance. Exact actor/input replay is read-only, and changed replay or second meter is rejected. Wire restricted API and a Filament subscriber-list action; no arbitrary meter edit, replacement or deletion grants. Full schema scenario replaces the privileged January meter fixture with actual independent endpoint issuance and restricted API creation, then checks tampering, replay and one-meter inventory. Actual admin session/HTTPS integration, installation on existing candidate schema, target provisioning, and meter replacement remain outstanding. CI pending; prior subscriber candidate still running at preparation. No production or historical mutation.


## Meter grant inventory and signed birth HTTP acceptance candidate (2026-12-01)

All three workflows passed at e936458b35b3322a5a9e7244eaf7d100170e437a (46724791505/46724791540/46724791467), accepting subscriber birth atomic UUID replay within tested scope. At 0c2d313c06b1e297b8cf7027f36dc05ef4b18f56 review and integration passed, while full-schema stopped at 1,015 assertions because the fixed readiness output still expected 15/15 rather than 16/16 after adding meter birth. Correct the exact expected inventory, retain the missing-grant rejection, and use the actual independent signed admin authority/runtime helper for the January subscriber and meter instead of privileged subscriber insertion. Verify altered identity, exact replay, consumed independent ticket, single subscriber/meter, and no consumption of a spare meter permit on replay. HTTPS remains simulated; actual Filament browser sessions, existing candidate schema upgrade, meter replacement, target hosting and close are still open. CI pending. No historical or production mutation.


## Meter birth rejection localization (2026-12-01)

098ea76: review and integration succeeded; full-schema reached 2,051 assertions, signed subscriber birth succeeded, and signed meter birth returned HTTP 409 at line 4090. The output did not expose the internal cause. Add a direct valid-permit SQL probe with rollback in the existing synthetic fixture before signed transport; preserve the exception chain for the two synthetic positive birth HTTP requests only. This distinguishes procedure rejection from authority transport without changing application error redaction, authorization, or acceptance requirements. CI pending. Meter birth is not accepted; no production writes.


## Meter code collation correction (2026-12-01)

cff91fa review and integration passed; direct valid-permit SQL probe failed at 2,040 assertions with MySQL 1267 (utf8mb4_unicode_ci vs utf8mb4_0900_ai_ci). Explicitly compare the incoming meter code using the Laravel column collation, retaining case/accent-insensitive uniqueness and the unique index. Add an independent valid-permit negative probe for a case-equivalent existing meter code, requiring exact business rejection 1644 and no meter or permit consumption. Existing positive SQL rollback and signed transport acceptance remain mandatory. No permission changes, production changes, or historical corrections. CI pending.


## Meter replacement independent capability candidate (2026-12-01)

3ccf419 passed all three workflows (46733061890/46733061714/46733061550). Initial meter installation and signed subscriber/meter birth accepted within tested scope. New replacement procedure consumes distinct independent meter_replace permit, reuses unique meter UUID receipt, locks issuance/scope/subscriber, validates exact old/new meter, dates, evidence graph and pending reviews, discards only unlinked readings, preserves billed readings/invoices/payments/ledger by existing retirement provenance rules, leaves subscriber balance untouched and records an atomic audit event. No raw DML rights added. Restricted HTTP and Filament list action use signed exact body; legacy replacement service refuses bound runtime. Candidate API requires flat explicit old/subscriber IDs and stable UUID; Flutter adaptation and actual browser session, closed/billed-history replacement validation remain pending. Existing synthetic January scenario now exercises signed replacement before automatic invoice; 17 required routines. CI pending; no production or historical mutation.


## Billed meter replacement projection and atomic history acceptance candidate (2026-12-01)

061de52 passed all three workflows (46736710938/46736711001/46736711176): signed initial replacement is accepted in the tested no-history scenario. Review found that the subscriber general balance cache must be recalculated after moving ledger provenance from meter_id to retired_meter_id (the unified balance is unchanged). Invoke existing private projection routine inside replacement, check unified total before/after. In the real January invoice/receipt scenario, test a valid independent replacement permit against an injected audit failure, compare exact source/registry/closure/permit snapshots after rollback, then execute successfully in an outer rolled-back probe and verify source rows differ only by retired-meter provenance, original ledger fingerprints and subscriber total remain equal, general cache is 0.30, new meter cache zero, old row removed, and exactly one current meter. This does not yet prove replacement of a meter linked to previously closed-period sources, nor live admin/Flutter/host delivery. CI pending. No production data or historical correction.


## Signed bank administration candidate (2026-12-01)

20ad135 passed all three workflows (46739616443/46739617458/46739616538), accepting billed-meter replacement rollback and subscriber projection in the open-period synthetic case. Route signed bank statement import, manual matching and bank fee to a dedicated HTTPS bank origin (WATER_ADMIN_ACTION_BANK_ORIGIN); exact request signatures are accepted only by the existing isolated bank worker, not the normal runtime. The bank worker retains its independent permit issuer/executor and business separation. Enable the bank admin page with consistent read-only provisional report snapshots; hide and deny direct collection-clear actions until their external settlement evidence signature UI is wired. Exercise three signed bank operations in existing January scenario with altered body, wrong worker, unrelated endpoint, replay and reader report. CI pending. No new DML grants; no production/hosting changes. Closed-period meter replacement and Flutter remain unverified.


## Signed bank collection settlement administration candidate (2026-12-01)

24f7094 passed all three workflows (46741581385/46741581367/46741581466). Bank import, manual matching and fee administration accepted in synthetic signed transport. Enable ordinary claim and late bank clearance UI with independent settlement issuer/signature input; exact admin action binds stored source UUID, statement line day, references and evidence to the independently verified settlement request. No client-selected permit or private settlement key in the UI. Existing signed settlement raw atomic probes remain; positive claim/late-bank path now uses real verifier endpoint and signed runtime transport, including replay and alteration rejection. CI pending. External evidence signing/issuance workflow and live browser/host remain unverified; no production data changes.


## External settlement evidence export candidate (2026-12-02)

11bfd93 passed all three workflows (46743544914/46743544882/46743545095), accepting signed admin claim and late bank clearances within tested scope. Add two read-only export actions to the bank reconciliation page: direct signed request to the existing independent verifier, reconstruction under scope/source locks, configured current public-key trust check, exact canonical settlement bytes and SHA-256, without permit issuance or financial writes. Download exact UTF-8 statement for independent offline evidence signing; no private evidence key on admin/runtime/verifier, no automatic approval. The existing integrated settlement scenarios now sign the actual exported bytes with disposable QA keys, reject altered preview payloads and compare unchanged permit/source/registry/audit snapshots before final settlement. Candidate external trust roots and operational independent signing process must still be provisioned; browser/host testing and Flutter remain open. CI pending; no production or historical changes.


## Signed late cash and counted cash administration candidate (2026-12-02)

3432914 passed all three workflows (46746857635/46746857730/46746857779), including canonical settlement export and rejection of a rehashed statement for a different bank line. Extend exact admin intent and read-only export to separate late cash handover and already-counted cash allocation; derive source UUID and counted destination/day from stored review, bind separate cash destination/date explicitly, keep independent signature and permit mandatory. Add four fixed cash-session actions (export and clear for each kind); no direct write fallback or private key. Reuse existing isolated MySQL late cash export/settlement and counted settlement fixtures with actual signed admin transport, preserving atomic probes and original till/registry assertions. Counted export uses the same canonical path; positive distinct counted export test and actual browser/host still outstanding. CI pending; no production or historical changes.


## Counted evidence export and deployable settlement trust roots (2026-12-02)

78cf416 passed all three workflows (46748911788/46748911872/46748911893). All seven bank and cash settlement administration operations passed in the tested isolated scenario. Complete counted cash export coverage by signing exact verifier-exported bytes, rejecting a changed settlement kind and checking unchanged permit/source/cash-session/registry/audit rows before posting. Add deployment-controlled WATER_SETTLEMENT_SOURCE_PUBLIC_KEYS_JSON for verifier/runtime, default empty; accept only issuer names and canonical base64 32-byte public keys, reject malformed maps and 64-byte private keys. No automatic key generation or trust activation. The independent evidence holder must review actual evidence and sign the exact exported UTF-8 bytes outside the application; provide only detached base64 signatures and deploy only public keys. Key provisioning, real browser/session and target host remain unverified. CI pending. No production or historical writes.


## Counted preview fixture correction (2026-12-02)

74608bf integration and review isolation passed (46750842232/46750842200); full schema failed at 1,970 assertions (46750842271) because the counted-preview test reused the outer close proof fixture variable `$proof` for an admin delegation string. The preview itself completed before the close fixture error. Rename only the two references within the counted preview block to `$countedPreviewProof`, preserving the close fixture, all assertions, and production code. Re-run CI. No production or historical changes.


## File-session administration transport candidate (2026-12-02)

94697dd passed all three workflows (46752373488/46752373994/46752373845), completing counted settlement preview and trust configuration tests. Replace the direct signer in the existing positive cash-count admin test with actual Laravel web guard credential authentication and a persisted/reloaded file session on the read-only MySQL account. Verify wrong password, no authenticated session, bearer header, GET, mismatched session principal and cleared session fail without issuing outbound requests; correct session produces exactly one HTTPS request with signed proof and no bearer/cookie. Reuse that captured proof through the real independent verifier and restricted runtime in the existing accounting scenario. No production route, privilege or data change. This tests the guard, storage and bridge service, not a real browser or full Filament/Livewire page interaction; actual hosting remains unverified. CI pending. The current composer requires PHP ^8.3 and Laravel ^13.8; target host runtime must be confirmed before staging deployment.


## Read-only administration credential lifecycle candidate (2026-12-02)

Owner confirms Namecheap PHP 8.4; do not repeat version verification. At preparation 70f085d review isolation passed; full-schema/integration still running (46754507659/46754507727). Laravel 13 standard login can rehash stored credentials, remember-me may issue persistent cookies and standard logout rotates an existing database remember token. Use a dedicated web guard only on the isolated admin role, disable automatic password rehash, ignore remember cookies/requests, logout current device only, forbid other-device password mutation; hide remember UI and require super_admin panel access for this role. The actual read-only session test requests remember=true, checks no queued persistent cookie, and logs out while proving user row unchanged. No new DB privileges, no production data writes; full UI/browser acceptance still pending. CI pending.


## Restricted signed refund incident HTTP lifecycle candidate (2026-12-02)

cd47761 passed all three workflows (46755435883/46755435880/46755435775), accepting read-only Laravel file session login/logout and captured signed dispatch in QA. The HTTP write boundary still omitted the already implemented signed cash-refund incident lifecycle. Admit only eight independently permitted route patterns: submit, close, proposal/revision, document recording, byte review, source attestation, group renewal and signed batch settlement; keep old direct approve/resolution-approve/resolution-post routes forbidden. Reuse the existing MySQL incident scenario and real independent bearer authority tickets for positive controller calls, checking exact forwarded bearer/payload, permit consumption, and preserving negative direct SQL/atomic rollback/replay probes. Inter-worker HTTPS remains simulated; no new DML grants or production changes. Remaining UI/Flutter and target deployment, held release transport, comprehensive writer exclusivity and close authority remain open. CI pending.


## Signed incident HTTP fixture isolation correction (2026-12-02)

b3b9d3e integration/review passed (46758073714/46758073717); full schema failed with HTTP 409 at the request submission helper, 3,337 assertions (46758073724). Laravel HTTP fake callbacks can accumulate across repeated incident operation URLs, so isolate each synthetic authority ticket by a unique test origin and move assertions outside the client exception-redaction boundary. Keep exact bearer, argument and consumption assertions and report the safe synthetic response message on failure. This is a test harness correction; the precise cause of the 409 is not yet confirmed. No production code, privileges or data changed. CI pending.


## Restricted held release HTTP transport candidate (2026-12-02)

82d646e passed all three workflows (46759891095/46759891113/46759891371), accepting the eight signed incident refund HTTP paths. Add exact staging/testing HTTP operations for release proposal, withdrawal and real activation on the restricted runtime only; require independent authority URL, current proof, no caller permit/actor override, strict minor units and UUIDs. No public manual shadow adoption or reinstatement endpoint; automatic allocation-linked reinstatement remains unchanged. In the existing MySQL scenario use actual independent permits with unique transport stubs, check exact forwarded arguments, consumption, unknown permit input rejection and replay with no additional authority call. No privilege expansion or production changes. Remaining held ownership/payout and admin/Flutter operational paths, live browser and host, close authority open. CI pending.


## Held ownership and payout HTTP transport candidate (2026-12-02)

 a1147e1 passed all three workflows (46763062055/46763062068/46763062043). The three release commands are accepted in isolated QA. Add five fixed restricted runtime endpoints for assigning held ownership, authorizing and cancelling a payout, executing the authorized payout, and applying owner credit to the subscriber. All inputs exact, server-derived Aden day, separate executor/authorizer identities, no caller permit, no new SQL grant. Reuse existing independent permits and atomic rollback fixtures; positive paths now exercise exact HTTP authority forwarding, permit consumption and duplicate replay, retaining existing negative raw SQL and ledger/treasury/registry checks. No historical or production changes. CI pending; admin/Flutter and target host remain unverified.


## Signed held cash administration candidate (2026-12-02)

306d951 passed all three workflows (46765788848/46765789013/46765789093), accepting all eight restricted held-cash HTTP commands. Add eight fixed admin intents bound to exact API body and independent authority arguments; assignment/authorization selections are checked against the selected liability, date derived in Aden, no generic forwarding or direct DML. Add confirmed Filament actions to the existing cash-count adjustments page, showing the operation UUID after execution; IDs are explicit inputs, not a finished guided selection workflow. Reuse existing full schema active release positive case with signed admin authorization and real authority endpoint (inter-worker HTTP simulated), retain original unconsumed negative-probe ticket. Other seven admin intents require targeted acceptance; bearer API already passed. No production activation. CI pending.


## Complete signed held cash administration acceptance candidate (2026-12-02)

46b9b9a passed all three workflows (46767681233/46767680532/46767681169), including independently issued signed activation. Extend the same actual signed authority endpoint, exact forwarding and replay checks to the remaining seven held operations, preserving original unused negative-probe tickets and prior rollback checks; retain bearer proposal transport. Unique QA authority origins prevent reused stubs. Add read-only liability, assignment, authorization, credit and release proposal selection lists scoped to the selected source, labelled with original document amount/reference/date rather than claiming a certified available balance. IDs and evidence remain independently revalidated; no SQL grants or production changes. CI pending. Actual browser and deployment acceptance remain outstanding.


## Deployment-configurable independent evidence trust (2026-12-02)

ec09fab passed all three workflows (46769491534/46769490041/46769491239), completing the eight signed held-cash actions in isolated QA. Do not repeat these cases as new development work. The deployment config still hardcoded refund current/archive trust to empty maps and independent cash receipt / signed collection settlement switches to false. Add validated environment-controlled current public keys and exact fingerprint-indexed archive; archive remains verification-only and cannot authorize a new assertion. Expose the two switches exclusively in testing/staging with explicit true and default false. No keys are generated or trusted automatically, no environment values changed on the actual host, no production activation. Tests cover valid maps, malformed/private keys and archive non-authority; CI pending. Actual target process/route isolation, review and close transport, independently certified close proof, and host preflight remain outstanding.


## Review and close worker deployment preflight candidate (2026-12-02)

Expose read-only `financial:database-preflight --review` and `--close` using the existing actual-default-PDO privilege diagnostic, restricted to testing/staging and rejecting other HTTP worker flags. Require exactly one requested role and reject mismatched configuration or account. Extend the existing disposable three-account diagnostic test to exercise the new CLI paths, wrong PDO, conflicting options and conflicting HTTP role. This is deployment preparation, not a review command transport or a certified close proof; no grants, production settings, or data changed. CI pending.


## Isolated signed review document transport candidate (2026-12-02)

Add a fixed dedicated review endpoint and admin bridge destination, with six explicit carry/recoverable document actions and exact signed body/actor binding. Review process cannot route the ordinary API; other roles cannot reach the review endpoint. Require actual review worker grants, staging/testing, and existing authenticated writer checks. Replace positive transit proposal/approval in existing full-schema scenario with signed transport and reject changed body; retain direct replay and independent-actor assertions. Other review document actions, Filament integration and live target process acceptance still need verification. No close HTTP endpoint, no new grants, no production changes. CI pending.


## Read-only financial review administration page candidate (2026-12-02)

Expose the six explicit review actions in a dedicated Filament page admitted by the existing read-only admin bridge. Select recorded sources and immutable proposal ID/hash pairs; display source amount, reference, due date and evidence/proposal fingerprints. Candidate lists are bounded, not certified available balances. No direct review writer calls, no close capability, no grant changes. Add all-six exact-action contract checks to the existing review policy suite. Full signed transport coverage for remaining four operations and live browser/host acceptance are not yet established. CI pending.


## Signed review rejection coverage for all remaining operations (2026-12-02)

Extend the real full-schema review endpoint fixture to reject authenticated requests for fully handed-over custody, settled held lot and fully recovered shortage (proposal and approval), plus signed self-approval of the transit proposal. Compare review documents, ledger, treasury, registry and close state before/after. No synthetic outstanding balances are introduced into the existing cutoff fixture. Positive signed transport for the remaining four actions and live browser/host remain outstanding; the positive underlying writer scenarios are separate. CI pending; no production changes.


## Positive signed review transport integration (2026-12-02)

Use existing integrated custody, held-liability and partially recovered shortage fixtures to exercise positive signed requests through the fixed review HTTP boundary and real document writers on SQLite/MySQL. Preserve existing replay, source, independence, reconciliation and no-posting assertions. Explicitly substitute only the DB-grant boundary in these disposable migration-account fixtures, checking the same PDO, gate and transaction; this is not evidence of positive acceptance under the restricted MySQL account. The separate full-schema fixture exercises actual restricted credentials for transit and settled-source rejection. Remaining positive restricted-account acceptance and live browser/host verification are not claimed. CI pending.


## Correct review transport fixture and use actual restricted MySQL grants (2026-12-02)

The b9d1c60 integration failed on both engines with HTTP 409. The test enabled the review role without distinct configured identities; FinancialWriteGate independently checks writer role and privileges. Keep application checks unchanged. Configure distinct fixture identities and use the actual privilege inspector and review PDO in MySQL CI, provision only SELECT/LOCK, four document INSERT grants and metadata EXECUTE in the disposable schema. SQLite/local unbound fixtures substitute only the grant inspector, not the execution boundary or gate. Restore the default connection and settings after each request. No production grants or changed writer rules. CI pending.


## Certified close cutoff observation correction (2026-12-02)

At c0d5922 integration and review isolation passed, but full-schema MySQL failed at 3645 assertions with close_privilege_intent_state_unverified, including cash_period_balances_unmatched, cutoff_account_movements_unmatched, and missing candidate manifest (46789310404). The test performs a late January signed refund batch of 10 minor and a new-account loss adjustment of 5 minor after its earlier final counts; the latest observations still have nonzero variance. Record and independently review new synthetic final-day equal physical observations (128.15 and 9.75) after all postings, using the existing real permit flow. Keep periodEndObservation, signed challenge, and close readiness requirements unchanged. Add precise cash/movement/recoverable issues to failure diagnostics; remaining blockers are not yet proven resolved. No production data or permissions changed. CI pending.

## Current candidate checkpoint — verifier file boundary and current CI (2026-12-02)

The requested path `docs/coordination/accounting/PERMANENT_CLOSE_LOCKED_BALANCES_20261126.md` was not present in the candidate tree. This checkpoint creates that permanent index; this delivery plan remains the detailed implementation history.

The approved ancestry is still intact: #175 `9c7b5eca59559d12439ec164dc64f78df278344a` to accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` is exactly 40 commits. The current #202 branch head observed before this checkpoint was `70b84f1e89b23a91ee44915878fcfe0a3e8a4236`, 1,074 commits ahead of #201 with no divergence. PR #202 remains open and draft.

At `e538f4a95e98c8994f0c547ae3c380fe07e01630`, the following runs completed successfully:
- Full-schema MySQL, including restricted runtime/review/close accounts, signed three-role close CLI flow, closed-fixture restore and reading attachment hash checks: [46904000394](https://github.com/iitij/water/actions/runs/46904000394).
- Review/close worker grant isolation: [46904000129](https://github.com/iitij/water/actions/runs/46904000129).
- Integrated accounting on SQLite and MySQL: [46904001092](https://github.com/iitij/water/actions/runs/46904001092).
- Isolated MySQL restore and populated legacy meter-impact fixture: [46904000060](https://github.com/iitij/water/actions/runs/46904000060).

Those runs are attached to `e538f4a`, not the later head. The branch advanced 10 commits from `e538f4a` to `70b84f1`; the exact current head had no workflow runs and no combined status checks when inspected. Do not treat the earlier green runs as current-head acceptance.

The current candidate adds a fail-closed boundary to `financial:close`: the verifier journal and signed envelope file must be regular, owner-only (0600), non-symlink files outside the application tree, and must not be the same inode. The MySQL full-schema test now proves that app-local journal/bundle files and a 0644 bundle cannot consume the approval challenge or create a close command. This is file-handling hardening only; CI is pending and it does not prove a separate verifier host or OS identity.

Still not certified:
- Actual Namecheap staging process/credential routing, independent verifier service/journal ownership, browser/session transport, and deployment public-key provisioning.
- Strict raw-SQL and all-entrypoint exclusivity. `FinancialWriterCoverageDiagnostic` intentionally reports `raw_sql_exclusivity_verified=false`, `exclusive_entrypoints_verified=false`, `complete_writer_coverage_verified=false`, and `closure_authorized=false` until actual proof exists.
- The known held-cash release and signed-refund restricted execution gaps remain target-unverified.
- No real staging migration state, live financial balances, backup schedule, or production restore has been inspected. The populated migration and restore evidence above is disposable CI only.
- No production data, settings, or deployment were changed.

## CI confirmation and follow-up (2026-12-02)

The previous checkpoint's statement that `70b84f1` had no workflow runs was incorrect. The Actions run-list was rechecked by head SHA. Four workflows completed successfully on exactly `70b84f1e89b23a91ee44915878fcfe0a3e8a4236`:
- Full-schema restricted MySQL close and restore: [46922709853](https://github.com/iitij/water/actions/runs/46922709853).
- Review/close grant isolation: [46922710078](https://github.com/iitij/water/actions/runs/46922710078).
- SQLite and MySQL integrated accounting: [46922710075](https://github.com/iitij/water/actions/runs/46922710075).
- Isolated MySQL backup/restore and populated meter-migration impact: [46922709890](https://github.com/iitij/water/actions/runs/46922709890).

All jobs and steps in those four runs concluded successfully. The full-schema run included the restricted-account fixture, three-role signed close CLI transition, and restore of the closed accounting fixture with reading attachments. The restore run included restricted trigger-metadata verification and populated legacy meter-impact checks. These are CI fixtures, not live staging evidence.

The new candidate commit `e5681c5c1d92d28f624c00f6e2a2a36e379f7e28` adds the protected evidence-file boundary and corresponding fail-closed assertions. At the time of this update, no Actions run was yet attached to `e5681c5`; do not treat the `70b84f1` green runs as validation of the new change. The PHPDoc placement in the helper was corrected in the follow-up commit. Fresh CI remains required.

## Current head after checkpoint correction (2026-12-02)

PR #202 now points to `8aac5de1a58462116439b8b3c072459c46be4fd7`, 1,076 commits ahead of accepted #201 with no divergence. GitHub reports the PR open, draft, and mergeable; mergeability is not acceptance.

The four green workflows listed above ran on `70b84f1e89b23a91ee44915878fcfe0a3e8a4236`. The code/test change was introduced at `e5681c5c1d92d28f624c00f6e2a2a36e379f7e28`; `8aac5de` only corrected PHPDoc placement and the CI record. No Actions run is attached to either newer commit yet. The new file-boundary assertions therefore remain unexecuted and the candidate is not accepted.

## Latest close-file hardening checkpoint (2026-12-02)

Code/test commit `580f9cd45d559cdb6a1265ea051d17267f234c05` extends the full-schema MySQL test with two more fail-closed cases: a symlink to an otherwise valid signed bundle and a hard link aliasing the challenge database and bundle to the same inode. Both must fail before a close command is recorded or the period leaves FROZEN. The underlying command change is at `e5681c5`; PHPDoc placement was corrected at `8aac5de`.

No workflow run is attached to `e5681c5`, `8aac5de`, or `580f9cd` at the time of this checkpoint. The last four green workflows are still the runs on `70b84f1` listed above. The full-schema test path is affected, so that workflow must run on the new code before acceptance. Do not rerun the unrelated integrated or restore suites solely to refresh a green badge.

The Namecheap workflow inventory was reviewed. The existing remote audit, database connection, backup, and administrator operations are manual workflows restricted to `main`; some mutate production configuration or cron. The stage-browser workflow only tests a synthetic PDF browser and is not a full application staging environment. No full Water staging deployment/verification run was found in the recent Actions history. No Namecheap operation was dispatched and no hosting configuration was changed.

The file-path hardening reduces accidental exposure but does not establish an independently owned verifier process or durable remote challenge journal. The staging gate remains closed.


## Strict close authorization gate correction (2026-12-02)

Implementation commit `ffc6b46b19498d4ee96e69bb4c2c7be47c401ee0` adds a single strict writer-certification gate to `FinancialCloseReadinessProofSource`. It requires all five explicit flags (`raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `runtime_privileges_verified`, `complete_writer_coverage_verified`, `closure_authorized`), an observed operation surface with no unclassified writes and zero direct financial DML, explicit entrypoint verification for every writer/direct-writer row, and acceptance of every known operational gap. The gate is called by `FinancialClosePrivilegeIntent` before a challenge can be issued and recomputed by the readiness proof under the close transaction for freeze/prepare/approve. Abort recovery and read-only approval replay are not converted into close authorization.

QA harness follow-up `c48e0e60b3ce25e29cff1dcfb91a291337fefed2` explicitly scopes the synthetic lifecycle test override to the `testing` environment. The full-schema fixture first checks that default false certification blocks the intent before challenge issuance, then enables the override only for its disposable signed-flow test and restores it in `finally`. No staging/production override is available through environment configuration.

The current diagnostic still reports strict flags false and known held-release/refund entrypoint gaps unaccepted. Therefore freeze/prepare/approve are now intentionally blocked on the real candidate until actual proof exists. This is a safety correction, not completion of writer exclusivity.

At code head `c48e0e60b3ce25e29cff1dcfb91a291337fefed2`, PR #202 is open/draft/unmerged. #175-to-#201 remains exactly 40 commits; #201 to candidate is 1,081 ahead, zero behind, merge base #201. Base `main` is `0681c12f47d6b542c35d6d487a2bb810762bfb16`. No Actions workflow run or commit status exists for `ffc6b46` or `c48e0e6`; only unrelated `reject-removed-feature` check 46933940184 succeeded. Prior green workflows 46922709853, 46922710078, 46922710075 and 46922709890 are on `70b84f1` and do not validate this change. Run the affected full-schema workflow on the new code before acceptance; do not refresh unrelated suites.

Namecheap audit remains undispatched pending the documented cPanel SSH authorization and `NAMECHEAP_SSH_PRIVATE_KEY` secret. No full application staging workflow is present; the PDF browser trial is not staging. Production remains unchanged and close approval is not authorized.

## Two-phase close proof sequencing (2026-12-02)

A code review found a circular dependency: the close-intent endpoint required `runtime_privileges_verified` before issuing the challenge that gathers signed observations from runtime, review and close workers. The final transition also needs a distinct period-readiness decision.

The candidate now separates:
1. **Before challenge:** certify the observed writer inventory, raw-SQL boundary, entrypoint coverage, zero direct financial DML, no unclassified rights and acceptance of every known operational gap.
2. **After challenge consumption:** derive runtime privilege verification only from the coordinator's successful one-use three-role signature verification.
3. **Before each non-abort transition:** after the action-specific period evidence and immutable snapshot/carry checks pass under the locked transaction, apply the final close gate. Abort recovery and read-only approval replay remain separate.

Commits: `15384a5`, `e8bbc41`, `a6d465a`. Five unit tests were added for pre-challenge/final gate separation and fail-closed behavior.

The current diagnostic has not produced the required raw-SQL/entrypoint/complete-writer certification, and the held-cash release and signed-refund restricted-execution gaps remain unaccepted. The pre-challenge gate therefore still rejects the real candidate. This is not a close approval.

No Actions workflow run or commit status was found for head `a6d465a9df1f59e1b0deb9bc274b148f0215de7a`; the new unit tests and affected full-schema workflow are pending. Previous green runs on ancestor `70b84f1` remain historical evidence only. No staging or production operation was dispatched; no database or application data was changed.

## Collection-evidence path audit (2026-12-02)

Reviewed the current candidate versions of `NonCashClaimService`, `LateReceiptReviewService`, `ProspectiveSettlementEntry` and `CollectionEvidenceGate`. Evidence submission and rejection now pass through the scope-first gate; the effective period date is the current event day in `Asia/Aden`, not the historical instrument/payment date. Approval/posting remains delegated to the dedicated gated writer.

Closed a legacy bypass: an absent `financial_scopes.water` row plus disabled candidate flags previously allowed evidence writes through an ordinary transaction in any environment. The legacy fallback is now limited to test/local only. Missing scope outside those environments is rejected; production remains blocked pending full staging evidence.

Added `CollectionEvidenceGatePolicyTest` (2 tests) and wired it plus `FinancialCloseReadinessProofSourceTest` (5 tests) into `financial-full-schema-isolation.yml`, including PHP lint. The workflow is configured to run them, but no run/status is available on current head `a57afbdd09b7cd99f8736d254cb1da3fa70ae004`.

Current candidate blockers remain: raw SQL and entrypoint exclusivity have not been independently certified; held-cash release and signed-refund restricted execution remain unaccepted; actual shortage/carry source documents and adjacent-period proof on staging are absent; current-head SQLite/MySQL integration and MySQL restore have not been rerun for the affected changes; independent verifier/journal ownership and full staging restore remain unproven. Production is unchanged.

## Actual collection API surface and production boundary (2026-12-02)

Route inspection confirmed the active API entrypoints: `POST /api/noncash-claims`, `POST /api/noncash-claims/{id}/reject`, `POST /api/late-receipt-reviews`, `POST /api/late-receipt-reviews/{id}/decide`, plus the claim clear and late-review cash/bank clear endpoints. Submit/reject operations delegate to the evidence-gated services; clear and settlement decisions delegate to `ProspectiveSettlementEntry` and the dedicated gated posting writers. The late-review decision controller routes through `ProspectiveSettlementEntry::decide`, so HTTP does not bypass the shared boundary.

Production is still intentionally not enabled: `CollectionEvidenceGate` allows the period-gated candidate only in testing/staging, `ProspectiveSettlementEntry::enabled` is testing/staging-only, and `FinancialReviewDocuments::canAccess` is also testing/staging-only. These controls must not be relaxed until a complete Namecheap staging deployment proves separate runtime/review/close identities, restricted posting routines, TLS/authority transport and backup/restore. No production route, flag, database or data was changed.

The route/service review is targeted, not a certification of every Filament, CLI, queue and raw-SQL writer. The diagnostic's complete-writer and entrypoint flags remain false; do not treat this route sample as full writer coverage.

## Shared candidate-entry policy for payment and settlement routes (2026-12-02)

Found and closed a common legacy fallback: candidate entrypoints previously returned `false` when the candidate flag was disabled and `financial_scopes.water` was missing. Several controllers then called ordinary `PaymentService` writers. A shared `FinancialCandidateEntryPolicy` now allows this legacy branch only in `testing`/`local` with no candidate flag and no scope row. Missing scope in staging/production rejects; an existing scope forces the candidate path. Testing/staging-only environment restrictions remain in place, so production is not enabled.

Applied to collection evidence, cash receipts, invoice issue, refunds, subscriber transfers, cash handovers, settlements and the API receipt-void decision. Verified the actual payment collection routes (`/payments`, `/subscribers/{id}/collect-payment`, `/invoices/pay`, `/invoices/{id}/pay`) and void/refund/transfer endpoints call the corresponding candidate entry service. The payment model also rejects delete/restore and financial-field mutation; the invoice model rejects mutation/deletion once financially locked.

Added/retained the common policy unit test and expanded the full-schema workflow to lint the shared policy, all changed prospective entry services and `PaymentController`, then run the policy and close-gate unit suites. No workflow run/status is available for the latest code head; do not report the tests as passed.

Still unproven: exhaustive route/Filament/CLI/queue/raw-SQL inventory, staging execution for cash-release/refund, real shortage/carry documents, two-engine current-head regression tests, independent close journal ownership, full staging backup/restore, and G2–G6. Production remains unchanged.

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


## Current candidate verification — disposable MySQL test ordering (2026-12-02)

The current PR #202 branch is `release/resume-175-final-accounting-integration`. The accepted ancestry remains exact:
- #175 `9c7b5eca59559d12439ec164dc64f78df278344a` to accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c`: 40 commits ahead, zero behind, merge base #175.
- Accepted #201 to code checkpoint `b0742b82b6df0e13581d286f8806259774646fc6`: 1,115 commits ahead, zero behind, merge base exactly #201.
- PR #202 remains open, draft, unmerged; base `main` at `0681c12f47d6b542c35d6d487a2bb810762bfb16`.
- Excluded #176–#190, #192–#194, and the foundation branch were not used.

### Exact-head CI observation before the workflow correction

The previous code head was `c8aa106fb1597a4688c2aae8a6c72cc8d37bc359`. Its relevant workflow runs were:
- Financial review worker isolation: [46950116317](https://github.com/iitij/water/actions/runs/46950116317) — success.
- Isolated MySQL backup and restore: [46950116351](https://github.com/iitij/water/actions/runs/46950116351) — success.
- Financial full-schema worker isolation: [46950116333](https://github.com/iitij/water/actions/runs/46950116333) — failure.

The failed job stopped in the targeted `ReadingPeriodInvoiceConsistencyTest` step, before the full-schema fixture. All 18 tests errored during `RefreshDatabase` with MySQL SQLSTATE 1419 while migration `2026_11_25_010000_protect_user_identity.php:25` attempted to create `protect_user_identity_delete`. The disposable MySQL service had binary logging enabled and `log_bin_trust_function_creators` was set only later in the workflow's schema-install step, after the feature tests. This is a CI service initialization-order failure; the tests recorded zero assertions, so no application assertion passed in that step.

### Targeted correction

Commit `b0742b82b6df0e13581d286f8806259774646fc6` adds an early workflow step that sets `log_bin_trust_function_creators=1` on the disposable MySQL service before any database-backed feature test. The existing later setting remains idempotent. This changes only the disposable CI container; it does not grant SUPER to the application QA account, change a migration, or modify staging/production.

No Actions run or commit status was visible for `b0742b8` when this checkpoint was written. The fix is not yet validated. The next CI action should be only the affected full-schema workflow on this code checkpoint; the already-green review-isolation and restore workflows do not need rerunning for this workflow-only change.

### Remaining release gates

1. Shortage and commitments: synthetic CI evidence exists, but actual source documents, approvals, recoverability, loss disposition, carry terms, owner/due-date evidence and adjacent-period roll-forward have not been demonstrated on staging. Do not manufacture balances or liabilities to force equality.
2. Actual posting-path coverage: route-level improvements exist, but exhaustive API, Filament, Flutter, CLI, queue, scheduled-task and raw-SQL coverage plus real runtime/review/close grants remain uncertified. The diagnostic flags `raw_sql_exclusivity_verified`, `exclusive_entrypoints_verified`, `complete_writer_coverage_verified` and `closure_authorized` must remain false until independently observed proof supports them. Flutter's invoice remote data source still exposes legacy create/update/generate/delete calls; the API and Filament blocks do not by themselves prove that every client affordance has been removed or safely redirected.
3. Integrated accounting cycle: earlier SQLite/MySQL integration runs are ancestor evidence only. No current-code-head dual-engine integrated-cycle run is recorded here. Do not rerun unrelated accepted suites; run only the targeted suites affected by this candidate.
4. Independent permanent close: the candidate's signed challenge mechanics and fail-closed gates are test evidence, not proof of an independently owned staging verifier/journal, distinct OS/service identities, durable challenge storage, or real two-person close. No real close is authorized.

No Namecheap staging command, migration, data write, backup schedule change, production configuration change, or deployment was performed. No subscriber/reading data was repaired, deleted, reset, or used to infer historical/opening balances. Production remains unchanged.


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

Candidate PR #202 remains draft/open/unmerged. Live code head before this documentation-only checkpoint: `4bb8f6b76bd79f3004b1cc6fdd0f63600ca24218`. Accepted ancestry is intact: #201 `e150d285512cbf94854a80b6ad466fee1bd6959c` → head 1,168 ahead / 0 behind, exact merge base #201; #175 → head 1,208 ahead / 0 behind. No excluded PR range or foundation branch used.

Exact-head CI is green:
- [Final accounting integration 46983595564](https://github.com/iitij/water/actions/runs/46983595564): SQLite and MySQL both success.
- [Full-schema worker isolation 46983595453](https://github.com/iitij/water/actions/runs/46983595453): success.
- [Review worker isolation 46983595471](https://github.com/iitij/water/actions/runs/46983595471): success.
- [MySQL backup/restore 46983595521](https://github.com/iitij/water/actions/runs/46983595521): success.
- [Flutter invoice write boundary 46983595446](https://github.com/iitij/water/actions/runs/46983595446): success.

These CI results validate the tested candidate scenarios only. They do not certify production writer exclusivity, actual staging shortage/commitment evidence, independently owned close-verifier/journal identities, or operational hosting readiness. The four final accounting release gates remain open as recorded in `accounting/PERMANENT_CLOSE_LOCKED_BALANCES_20261126.md`. Strict writer/close certification flags remain false. Do not merge or deploy.

No production/staging operation or data mutation was performed. No subscriber/reading data was changed. Next work should be source-level coverage/grant inventory and a protected staging evidence plan; retain green CI and rerun only affected checks after relevant changes.


## Post-merge safety clarification — 2026-12-03 04:34 Asia/Aden

PR #202 was merged into `main` by the repository owner while the scheduled verification run was in progress. Merge commit: `bb32a7f52891b63faeb9b8e3c6a4e12987eb4a1b`. This was not performed by this run. The merge incorporates the candidate code; it does not certify permanent close, stage the application, or deploy production.

**Controlling data-safety instruction:** the latest owner instruction explicitly prohibits an empty-database requirement, deletion, truncation, reset or zeroing of current subscriber/reading data. This supersedes any older empty-schema sequence text carried in PR #202's historical body or prior coordination notes. Do not execute the PR body's fresh-schema/drop-table step. Any staging/production preparation must preserve the existing populated MySQL schema and records, first create an independent encrypted backup and restore it to a separate temporary database, compare schema/data/routines/triggers and attachments, and inspect each pending migration's impact before any non-destructive forward migration. No destructive database operation is authorized.

The five candidate workflows were green on the exact pre-merge head `77ff4e96069de0ecd3a6620ab9cbd1d365a77e1a` (runs 47010747062, 47010747046, 47010747040, 47010747189, 47010747024). They are CI evidence for that code head, not proof of a production deployment or independent real-world close. The four strict close flags remain false until externally evidenced. Actual staging shortage/commitment documents, exhaustive writer/grant coverage, separately owned verifier and durable challenge journal, real two-person close, full staging acceptance, G2–G6 and operational handover remain open.

No staging or production workflow, migration, backup against the live host, database write, deletion, reset or deployment was performed in this run. Subscriber and reading records remain untouched. Continue from the merged `main` commit only for safe, non-destructive work; do not deploy or close until all independent gates pass.

## Mainline post-merge verification (2026-12-03)

PR #202 merged as `bb32a7f52891b63faeb9b8e3c6a4e12987eb4a1b`; tested PR head `77ff4e96069de0ecd3a6620ab9cbd1d365a77e1a`. The #201-to-main comparison is 1,174 ahead, zero behind, merge base exactly accepted #201. Five targeted candidate workflows passed on the tested PR head (47010747062, 47010747046, 47010747040, 47010747189, 47010747024).

Post-merge main push exposed acceptance-suite failures:
- ACC-06/07/08 MySQL migrate:fresh jobs fail with MySQL 1419 at `protect_user_identity_delete`; CI must set `log_bin_trust_function_creators=1` for the disposable MySQL service before migrations. Do not grant SUPER to application identities or weaken the trigger.
- ACC-06/07/08 SQLite focused suites contain obsolete expectations in FinancialReversalTest: historical correction routes now correctly return 403, but tests expect 422. Update to assert 403 and unchanged data.
- Single-meter workflow's MobileApiIntegrationTest still expects manual `/api/invoices/generate-meter` to create a 201 response; it now correctly returns 403. Rewrite the scenario around automatic invoice creation on reading approval and assert manual route denial.

These are CI/test alignment and service initialization issues; no production or staging database was touched. Candidate five-workflow success does not clear these separate mainline suites. Staging and permanent close remain unapproved.


## 2026-12-03 mainline follow-up checkpoint

Main advanced to `a193b58b5f12cb200c88e55d1f3313a71280f359` through owner-merged PR #203, which updates Namecheap public asset refresh, the public entrypoint and service-worker cache version. The repository owner separately dispatched successful first-administrator initialization on Namecheap ([47020609031](https://github.com/iitij/water/actions/runs/47020609031)); this is not a full staging deployment or financial acceptance.

Current-main comparison against accepted #201 `e150d285512cbf94854a80b6ad466fee1bd6959c`: 1,179 ahead, zero behind, exact merge base. No excluded ancestry used.

Post-#203 CI:
- ACC-06/07/08 fail in MySQL before tests because the disposable MySQL service lacks `log_bin_trust_function_creators=1`; SQLite has three obsolete historical-correction expectations (422 vs required 403). Flutter collection jobs pass.
- ACC-01–05 and reading-period acceptance were still running at observation.
- This continuation created `fix/post-merge-accounting-acceptance` from the observed main head. It adds the MySQL trigger-creator setting through a root-only SQL command against the disposable CI service before migrations, changes the three stale tests to assert forbidden historical corrections and unchanged records, and adds pull-request triggers to the affected MySQL/accounting acceptance workflows. No application DB grant is expanded.
- Candidate code/tests and workflow changes are not accepted until exact-head PR CI completes. Do not merge based on the ancestor green suite.

Financial gates remain unchanged: source-backed shortage/commitment evidence on staging; exhaustive live writer/grant inventory; integrated SQLite/MySQL acceptance on the corrected head; independently hosted verifier and durable one-use journal with distinct identities, trusted keys, two-person approval and consecutive-close proof. Production, permanent close, and full staging remain NOT APPROVED. No migration, database write, deletion, reset, or data repair was performed.
