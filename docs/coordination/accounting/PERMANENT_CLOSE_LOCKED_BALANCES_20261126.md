# Permanent close — locked balances (2026-11-26)

**Status: NOT APPROVED.** PR #202 is a draft candidate. No production merge, migration, data mutation, or deployment is authorized by this record.

## Approved ancestry

- Fixed base: #175 at `9c7b5eca59559d12439ec164dc64f78df278344a`.
- Accepted continuation: #191 and accepted #195–#201 only.
- The accepted #175-to-#201 ancestry was verified as exactly 40 commits, ending at `e150d285512cbf94854a80b6ad466fee1bd6959c`.
- Excluded: #176–#190, #192–#194, and the foundation branch.
- Candidate: PR #202, `release/resume-175-final-accounting-integration`, based on `main`. Do not merge while any gate below remains unproven.

## Latest repository observation

The latest observed PR head before this checkpoint was `70b84f1e89b23a91ee44915878fcfe0a3e8a4236`. It was 1,074 commits ahead of accepted #201 and had no divergence. PR #202 was open and draft.

The detailed chronology is maintained in [FINANCIAL_EXCLUSIVITY_DELIVERY_PLAN_20261130.md](../FINANCIAL_EXCLUSIVITY_DELIVERY_PLAN_20261130.md). The most recent complete green CI set observed was attached to ancestor `e538f4a95e98c8994f0c547ae3c380fe07e01630`, not the observed PR head:

- Full-schema MySQL, including restricted worker identities, signed close CLI fixture and restore/attachment verification: [46904000394](https://github.com/iitij/water/actions/runs/46904000394).
- Review and close grant isolation: [46904000129](https://github.com/iitij/water/actions/runs/46904000129).
- Integrated SQLite and MySQL accounting cycle: [46904001092](https://github.com/iitij/water/actions/runs/46904001092).
- Isolated MySQL restore and populated meter-migration impact fixture: [46904000060](https://github.com/iitij/water/actions/runs/46904000060).

The candidate moved 10 commits after `e538f4a`; no workflow run or combined status was attached to `70b84f1` when inspected. The new file-boundary change in this checkpoint requires fresh CI before any candidate acceptance.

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
