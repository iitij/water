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
