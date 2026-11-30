<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\FinancialClosePolicy;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Foundation for future all-writer integration. No public activation or caller.
 * Authorization and posting provenance remain the responsibility of a reviewed
 * writer adapter; this gate alone is not a complete financial close.
 */
final class FinancialWriteGate
{
    private static ?array $current = null;

    public static function currentContext(): array
    {
        if (self::$current === null || DB::transactionLevel() <= 0
            || self::$current['connection'] !== DB::connection()
            || self::$current['pdo'] !== DB::connection()->getPdo()
            || ! self::$current['pdo']->inTransaction()) {
            throw new DomainException('active_held_release_requires_gate');
        }
        return self::$current['context'];
    }

    public static function hasBoundWriter(): bool
    {
        self::currentContext();
        return self::$current['role'] !== 'unbound';
    }

    /** Bound deployments must not use ordinary helper transactions as
     * substitutes for the financial gate. Unconfigured legacy fixtures
     * keep their pre-cutover behavior. This is an application boundary,
     * not a database-level capability against arbitrary SQL. */
    public static function requireConfiguredRuntimeContext(): void
    {
        if (config('database.financial_runtime_identity') !== null
            && config('database.financial_runtime_identity') !== '') {
            if (self::$current === null || self::currentContext()['scope'] !== 'water'
                || self::$current['role'] !== 'runtime') {
                throw new DomainException('financial_bound_runtime_gate_required');
            }
        }
    }

    /** Called after a successful registry savepoint. This is a transaction
     * completeness check, not a capability against arbitrary application code. */
    public static function recordRegistryWrite(array $context, string $uuid, string $hash, int $events): void
    {
        if (self::currentContext() !== $context || $events < 1) {
            throw new DomainException('financial_gate_registry_tracking_conflict');
        }
        if (self::$current['role'] !== 'runtime') return;
        if (isset(self::$current['registry_writes'][$uuid])) {
            throw new DomainException('financial_gate_registry_tracking_conflict');
        }
        self::$current['registry_writes'][$uuid] = ['hash' => $hash, 'events' => $events];
    }

    /** Non-posting payout authority changes must be tracked separately
     * from registry effects. The outer transaction checks exact documents
     * and reconstructs their affected liability before committing. */
    public static function recordHeldAuthorityWrite(array $context, string $kind, string $uuid): void
    {
        if (self::currentContext() !== $context || ! in_array($kind, ['authorization', 'cancellation'], true)) {
            throw new DomainException('financial_gate_held_authority_mismatch');
        }
        if (self::$current['role'] !== 'runtime') return;
        if (isset(self::$current['held_authority_writes'][$kind][$uuid])) {
            throw new DomainException('financial_gate_held_authority_mismatch');
        }
        self::$current['held_authority_writes'][$kind][$uuid] = true;
    }

    private function heldAuthorityCounts(): array
    {
        return [
            'authorization' => DB::table('treasury_held_cash_payout_authorizations')->count(),
            'cancellation' => DB::table('treasury_held_cash_payout_cancellations')->count(),
        ];
    }

    private function assertHeldAuthorityWrites(array $context, array $before): void
    {
        $after = $this->heldAuthorityCounts();
        $lots = [];
        foreach (['authorization' => 'treasury_held_cash_payout_authorizations',
            'cancellation' => 'treasury_held_cash_payout_cancellations'] as $kind => $table) {
            $writes = self::$current['held_authority_writes'][$kind] ?? [];
            if ($after[$kind] !== $before[$kind] + count($writes)) {
                throw new DomainException('financial_gate_held_authority_mismatch');
            }
            foreach (array_keys($writes) as $uuid) {
                $doc = DB::table($table)->where('operation_uuid', $uuid)->lockForUpdate()->first();
                $auth = DB::table('treasury_held_cash_payout_authorizations')
                    ->where('operation_uuid', $uuid)->lockForUpdate()->first();
                $assignment = $auth ? DB::table('treasury_held_cash_assignments')
                    ->where('operation_uuid', $auth->assignment_uuid)->lockForUpdate()->first() : null;
                if (! $doc || ! $assignment || $doc->effective_on !== $context['effective_on']) {
                    throw new DomainException('financial_gate_held_authority_mismatch');
                }
                $lots[(int) $assignment->liability_id] = true;
            }
        }
        foreach (array_keys($lots) as $id) {
            app(TreasuryHeldCashLiabilityService::class)->inspect($id);
        }
    }

    public static function recordHeldReleaseDocument(string $kind, string $uuid, int $accountId): void
    {
        self::currentContext();
        if (! in_array($kind, ['proposal', 'withdrawal', 'journal', 'active'], true) || $accountId<=0) {
            throw new DomainException('financial_gate_held_release_mismatch');
        }
        if (self::$current['role'] !== 'runtime') return;
        if (isset(self::$current['held_release_documents'][$kind][$uuid])) {
            throw new DomainException('financial_gate_held_release_mismatch');
        }
        self::$current['held_release_documents'][$kind][$uuid] = $accountId;
    }

    private function heldReleaseCounts(): array
    {
        return [
            'proposal' => DB::table('held_cash_release_proposals')->count(),
            'withdrawal' => DB::table('held_cash_release_withdrawals')->count(),
            'journal' => DB::table('held_cash_release_journal')->count(),
            'active' => DB::table('held_cash_active_releases')->count(),
            'audit' => DB::table('audit_events')->whereIn('event', ['treasury.held_release_proposed','treasury.held_release_withdrawn',
                'treasury.held_release_journal_recorded','treasury.held_release_activated'])->count(),
        ];
    }

    private function assertHeldReleaseDocuments(array $before): void
    {
        $after = $this->heldReleaseCounts();
        $total = 0;
        $active = self::$current['held_release_documents']['active'] ?? [];
        if ($after['active'] !== $before['active']+count($active)) throw new DomainException('financial_gate_held_release_mismatch');
        foreach (['proposal','withdrawal','journal'] as $kind) {
            $writes = self::$current['held_release_documents'][$kind] ?? [];
            if ($after[$kind] !== $before[$kind]+count($writes)+($kind === 'journal' ? count($active) : 0)) {
                throw new DomainException('financial_gate_held_release_mismatch');
            }
            $total += count($writes);
            foreach ($writes as $uuid => $accountId) {
                app(HeldCashReleaseProposalService::class)->verifyNewReleaseDocumentLocked($kind, $uuid, $accountId);
            }
        }
        foreach ($active as $uuid => $accountId) {
            app(HeldCashReleaseProposalService::class)->verifyNewReleaseDocumentLocked('active', $uuid, $accountId);
        }
        if ($after['audit'] !== $before['audit']+$total+2*count($active)) throw new DomainException('financial_gate_held_release_mismatch');
    }

    /** Cash observations and their decisions are evidence, not postings. */
    public static function recordCashObservationWrite(string $kind, int $id): void
    {
        self::currentContext();
        if ($id <= 0 || ! in_array($kind, ['count', 'review'], true)) {
            throw new DomainException('financial_gate_cash_observation_mismatch');
        }
        if (self::$current['role'] !== 'runtime') return;
        if (isset(self::$current['cash_observation_writes'][$kind][$id])) {
            throw new DomainException('financial_gate_cash_observation_mismatch');
        }
        self::$current['cash_observation_writes'][$kind][$id] = true;
    }

    private function cashObservationWatermarks(): array
    {
        $result = [];
        foreach (['count' => 'treasury_cash_counts', 'review' => 'treasury_cash_count_reviews'] as $kind => $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
            $result[$kind] = ['count' => $this->counter($row->row_count),
                'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
        }
        return $result;
    }

    private function assertCashObservationWrites(array $context, array $before): void
    {
        $after = $this->cashObservationWatermarks();
        foreach (['count' => 'treasury_cash_counts', 'review' => 'treasury_cash_count_reviews'] as $kind => $table) {
            $writes = self::$current['cash_observation_writes'][$kind] ?? [];
            if ($after[$kind]['count'] !== $before[$kind]['count'] + count($writes)) {
                throw new DomainException('financial_gate_cash_observation_mismatch');
            }
            foreach (array_keys($writes) as $id) {
                $doc = DB::table($table)->where('id', $id)->lockForUpdate()->first();
                $audit = \App\Models\AuditEvent::query()
                    ->where('event', $kind === 'count' ? 'treasury.cash_count_recorded' : 'treasury.cash_count_reviewed')
                    ->where('entity_type', $kind === 'count' ? 'treasury_cash_count' : 'treasury_cash_count_review')
                    ->where('entity_id', (string) $id)->lockForUpdate()->get();
                if ($id <= $before[$kind]['max'] || ! $doc || $audit->count() !== 1) {
                    throw new DomainException('financial_gate_cash_observation_mismatch');
                }
                $proof = $audit->first();
                $data = $proof->after;
                $day = static fn (string $value): string => (new DateTimeImmutable($value, new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
                if (! is_array($data) || $day($doc->created_at) !== $context['effective_on']
                    || $day($proof->getRawOriginal('occurred_at')) !== $context['effective_on']) {
                    throw new DomainException('financial_gate_cash_observation_mismatch');
                }
                if ($kind === 'count') {
                    $expected = ['treasury_account_id' => (int) $doc->treasury_account_id,
                        'counted_by' => (int) $doc->counted_by, 'reference' => $doc->reference,
                        'counted_minor' => (int) $doc->counted_minor, 'recorded_minor' => (int) $doc->recorded_minor,
                        'variance_minor' => (int) $doc->variance_minor, 'evidence' => $doc->evidence,
                        'ledger_hash' => $doc->ledger_hash];
                    if ((int) $proof->actor_user_id !== (int) $doc->counted_by
                        || $day($doc->observed_at) !== $context['effective_on']) {
                        throw new DomainException('financial_gate_cash_observation_mismatch');
                    }
                } else {
                    $count = DB::table('treasury_cash_counts')->where('id', $doc->treasury_cash_count_id)
                        ->lockForUpdate()->first();
                    $expected = ['treasury_cash_count_id' => (int) $doc->treasury_cash_count_id,
                        'reviewed_by' => (int) $doc->reviewed_by, 'accepted' => (bool) $doc->accepted,
                        'evidence' => $doc->evidence, 'financial_adjustment_created' => false];
                    if (! $count || (int) $count->counted_by === (int) $doc->reviewed_by
                        || (int) $proof->actor_user_id !== (int) $doc->reviewed_by
                        || $doc->created_at < $count->observed_at) {
                        throw new DomainException('financial_gate_cash_observation_mismatch');
                    }
                }
                app(TreasuryCashCountService::class)->assertObservationSnapshot($kind === 'count' ? $doc : $count);
                foreach ($expected as $key => $value) {
                    if (! array_key_exists($key, $data) || $data[$key] !== $value) {
                        throw new DomainException('financial_gate_cash_observation_mismatch');
                    }
                }
            }
        }
    }

    /** Track documentary bank writes separately from monetary postings. */
    public static function recordBankEvidenceWrite(string $kind, int $id): void
    {
        self::currentContext();
        if ($id <= 0 || ! in_array($kind, ['statement', 'match'], true)) {
            throw new DomainException('financial_gate_bank_evidence_mismatch');
        }
        if (self::$current['role'] !== 'runtime') return;
        if (isset(self::$current['bank_evidence_writes'][$kind][$id])) {
            throw new DomainException('financial_gate_bank_evidence_mismatch');
        }
        self::$current['bank_evidence_writes'][$kind][$id] = true;
    }

    private function bankEvidenceWatermarks(): array
    {
        $result = [];
        foreach (['statement' => 'bank_statements', 'line' => 'bank_statement_lines',
            'match' => 'bank_statement_matches'] as $kind => $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
            $result[$kind] = ['count' => $this->counter($row->row_count),
                'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
        }
        return $result;
    }

    private function assertBankEvidenceWrites(array $context, array $before): void
    {
        $after = $this->bankEvidenceWatermarks();
        $service = app(BankReconciliationService::class);
        $lines = 0;
        foreach (['statement', 'match'] as $kind) {
            $writes = self::$current['bank_evidence_writes'][$kind] ?? [];
            if ($after[$kind]['count'] !== $before[$kind]['count'] + count($writes)) {
                throw new DomainException('financial_gate_bank_evidence_mismatch');
            }
            foreach (array_keys($writes) as $id) {
                if ($id <= $before[$kind]['max']) {
                    throw new DomainException('financial_gate_bank_evidence_mismatch');
                }
                $lines += $service->verifyNewEvidence($kind, $id, $context, $before['line']['max']);
            }
        }
        if ($after['line']['count'] !== $before['line']['count'] + $lines) {
            throw new DomainException('financial_gate_bank_evidence_mismatch');
        }
    }

    /** Mutable evidence is not a monetary leg. Track its exact final row
     * separately, including evidence-only submissions and rejections.
     * Legacy, unconfigured callers retain their existing behavior. */
    public static function recordCollectionWrite(string $table, int $id, string $action): void
    {
        if (self::$current === null) return;
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        if (! in_array($table, ['noncash_collection_claims', 'late_receipt_reviews'], true)
            || $id <= 0 || ! in_array($action, ['submitted', 'rejected', 'cleared', 'approved'], true)
            || isset(self::$current['collection_writes'][$table][$id])) {
            throw new DomainException('financial_gate_collection_evidence_mismatch');
        }
        $row = DB::table($table)->where('id', $id)->lockForUpdate()->sole();
        self::$current['collection_writes'][$table][$id] = ['action' => $action, 'row' => (array) $row];
    }

    private function collectionEvidenceState(): array
    {
        $state = [];
        foreach (['noncash_collection_claims', 'late_receipt_reviews'] as $table) {
            $state[$table] = [];
            foreach (DB::table($table)->orderBy('id')->get() as $row) {
                $state[$table][(int) $row->id] = (array) $row;
            }
        }
        return $state;
    }

    private function assertCollectionWrites(array $before): void
    {
        $after = $this->collectionEvidenceState();
        $fail = static fn () => throw new DomainException('financial_gate_collection_evidence_mismatch');
        foreach ($before as $table => $rows) {
            $writes = self::$current['collection_writes'][$table] ?? [];
            $remaining = $after[$table];
            $late = $table === 'late_receipt_reviews';
            $prefix = $late ? 'late_receipt' : 'noncash_claim';
            $type = $late ? 'late_receipt_review' : 'noncash_collection_claim';
            $owner = $late ? 'collector_id' : 'submitted_by';
            $approved = $late ? 'approved' : 'cleared';
            $mutable = ['status', 'payment_id', 'decided_by', 'decided_at', 'updated_at',
                ...($late ? ['settlement_method', 'evidence_reference', 'bank_clearance_reference', 'evidence'] : ['decision_evidence'])];
            foreach ($writes as $id => $write) {
                $row = $remaining[$id] ?? null;
                $action = $write['action'];
                if ($row === null || $row !== $write['row']) $fail();
                $old = $rows[$id] ?? null;
                if ($action === 'submitted') {
                    if ($old !== null || $row['status'] !== 'pending' || $row['payment_id'] !== null
                        || $row['decided_by'] !== null || $row['decided_at'] !== null) $fail();
                    $actor = (int) $row[$owner];
                } else {
                    if ($old === null || $old['status'] !== 'pending' || $old['decided_at'] !== null
                        || ! in_array($action, ['rejected', $approved], true) || $row['status'] !== $action
                        || $row['decided_at'] === null || $row['decided_by'] === null
                        || (int) $row['decided_by'] === (int) $row[$owner]
                        || ($action === $approved) !== ($row['payment_id'] !== null)
                        || array_diff_key($old, array_flip($mutable)) !== array_diff_key($row, array_flip($mutable))) $fail();
                    $actor = (int) $row['decided_by'];
                    if ($action === $approved && ! isset(self::$current['registry_writes'][$row['sync_uuid']])) $fail();
                }
                $audits = \App\Models\AuditEvent::query()->where('entity_type', $type)
                    ->where('entity_id', (string) $id)->where('event', $prefix.'.'.$action)->lockForUpdate()->get();
                if ($audits->count() !== 1 || (int) $audits->first()->actor_user_id !== $actor
                    || ! is_array($audits->first()->after)) $fail();
                $data = $audits->first()->after;
                $fields = $action === 'submitted'
                    ? ['sync_uuid', 'subscriber_id', 'invoice_id', 'payment_method', 'notes', $owner,
                        ...($late ? ['cash_session_id', 'submitted_meter_id', 'amount', 'payment_date', 'reference_number', 'reason']
                            : ['amount_minor', 'instrument_reference', 'instrument_on'])]
                    : array_values(array_diff($mutable, ['updated_at', 'decided_at']));
                foreach ($fields as $field) {
                    $value = $data[$field] ?? null;
                    $stored = $row[$field];
                    if ($field === 'amount') {
                        if (\App\Support\CashCustodyAmounts::positiveStored($stored, DB::getDriverName(), \App\Support\DecimalDomain::D12)
                            !== \App\Support\MoneyBoundary::numericInput($value, \App\Support\DecimalDomain::D12, false, 1)) $fail();
                    } elseif ($stored === null || $value === null ? $stored !== $value : (string) $stored !== (string) $value) {
                        $fail();
                    }
                }
                unset($rows[$id], $remaining[$id]);
            }
            if ($rows !== $remaining) $fail();
        }
    }

    /** A till lifecycle decision is documentary evidence even when it
     * has no monetary registry leg. Bind the exact row and audit actor. */
    public static function recordCashSessionWrite(int $id, string $action, int $actor): void
    {
        if (self::$current === null) return;
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        if ($id <= 0 || $actor <= 0 || ! in_array($action, ['opened', 'closed', 'approved', 'rejected'], true)
            || isset(self::$current['session_writes'][$id])) {
            throw new DomainException('financial_gate_cash_session_mismatch');
        }
        $row = DB::table('cash_sessions')->where('id', $id)->lockForUpdate()->sole();
        self::$current['session_writes'][$id] = ['action' => $action, 'actor' => $actor, 'row' => (array) $row];
    }

    private function cashSessionState(): array
    {
        $rows = [];
        foreach (DB::table('cash_sessions')->orderBy('id')->get() as $row) {
            $rows[(int) $row->id] = (array) $row;
        }
        return $rows;
    }

    private function assertCashSessionWrites(array $before): void
    {
        $after = $this->cashSessionState();
        $fail = static fn () => throw new DomainException('financial_gate_cash_session_mismatch');
        foreach (self::$current['session_writes'] as $id => $write) {
            $row = $after[$id] ?? null;
            $old = $before[$id] ?? null;
            $action = $write['action'];
            $actor = $write['actor'];
            if ($row === null || $row !== $write['row'] || $row['state'] !== ($action === 'opened' ? 'open' : $action)) $fail();
            if ($action === 'opened') {
                if ($old !== null || $row['closed_at'] !== null || $row['approved_by'] !== null
                    || $row['opened_at'] === null) $fail();
                $funding = DB::table('cash_session_fundings')->where('cash_session_id', $id)->lockForUpdate()->first();
                if ($funding) {
                    if ((int) $funding->issued_by !== $actor || $actor === (int) $row['user_id']) $fail();
                } elseif ($actor !== (int) $row['user_id'] || (string) $row['opening_amount'] !== '0.00') {
                    $fail();
                }
            } else {
                $allowed = $action === 'closed'
                    ? ['settlement_basis', 'expected_amount', 'counted_amount', 'variance_amount', 'state', 'closed_at', 'closing_notes', 'updated_at']
                    : ['state', 'approved_at', 'approved_by', 'approval_notes', 'updated_at'];
                if ($old === null || $old['state'] !== ($action === 'closed' ? 'open' : 'closed')
                    || array_diff_key($old, array_flip($allowed)) !== array_diff_key($row, array_flip($allowed))) $fail();
                if ($action !== 'closed' && ((int) $row['approved_by'] !== $actor || $actor === (int) $row['user_id']
                    || ($action === 'approved') !== ($row['approved_at'] !== null))) $fail();
                if ($row['closed_at'] === null) $fail();
            }
            $audits = \App\Models\AuditEvent::query()->where('entity_type', \App\Models\CashSession::class)
                ->where('entity_id', (string) $id)->where('event', 'cash_session.'.$action)->lockForUpdate()->get();
            if ($audits->count() !== 1 || (int) $audits->first()->actor_user_id !== $actor) $fail();
            $data = $audits->first()->after;
            if (! is_array($data)) $fail();
            foreach (['id', 'state', 'session_date', 'opening_amount', 'settlement_basis', 'counted_amount', 'variance_amount',
                'closing_notes', 'approval_notes'] as $field) {
                $value = $data[$field] ?? null;
                $stored = $row[$field];
                if ($stored === null || $value === null ? $stored !== $value : (string) $stored !== (string) $value) $fail();
            }
            if ($action !== 'opened' && (string) ($data['expected_amount'] ?? '') !== (string) $row['expected_amount']) $fail();
            unset($before[$id], $after[$id]);
        }
        if ($before !== $after) $fail();
    }

    private const SHORTAGE_AUDIT_EVENTS = [
        CustodyShortageRecoveryProposal::EVENT, CustodyShortageLossDecision::PROPOSED,
        CustodyShortageLossDecision::APPROVED,
    ];

    /** These audit rows are business documents, not incidental log entries. */
    public static function recordShortageDocument(\App\Models\AuditEvent $audit): void
    {
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        $id = (int) $audit->id;
        if ($id <= 0 || ! in_array($audit->event, self::SHORTAGE_AUDIT_EVENTS, true)
            || isset(self::$current['shortage_documents'][$id])) {
            throw new DomainException('financial_gate_shortage_document_mismatch');
        }
        $row = DB::table('audit_events')->where('id', $id)->lockForUpdate()->sole();
        self::$current['shortage_documents'][$id] = (array) $row;
    }

    private function shortageDocumentWatermark(): array
    {
        $row = DB::table('audit_events')->whereIn('event', self::SHORTAGE_AUDIT_EVENTS)
            ->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
        return ['count' => $this->counter($row->row_count),
            'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
    }

    private function assertShortageDocuments(array $context, array $before): void
    {
        $after = $this->shortageDocumentWatermark();
        $documents = self::$current['shortage_documents'];
        $fail = static fn () => throw new DomainException('financial_gate_shortage_document_mismatch');
        if ($after['count'] !== $before['count'] + count($documents)) $fail();
        foreach ($documents as $id => $expected) {
            $row = DB::table('audit_events')->where('id', $id)->lockForUpdate()->first();
            if ($id <= $before['max'] || ! $row || (array) $row !== $expected
                || $row->source !== 'internal' || (int) $row->actor_user_id <= 0) $fail();
            $day = (new DateTimeImmutable($row->occurred_at, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
            $audit = \App\Models\AuditEvent::query()->findOrFail($id);
            $data = $audit->after;
            $approved = $row->event === CustodyShortageLossDecision::APPROVED;
            if ($day !== $context['effective_on'] || ! is_array($data)
                || ($data[$approved ? 'approved_on' : 'proposed_on'] ?? null) !== $day
                || ($data[$approved ? 'approved_by' : 'proposed_by'] ?? null) !== (int) $row->actor_user_id
                || (int) ($data['collector_id'] ?? 0) === (int) $row->actor_user_id) $fail();
            if ($approved) {
                $proposal = \App\Models\AuditEvent::query()->where('id', $data['proposal_id'] ?? 0)
                    ->where('event', CustodyShortageLossDecision::PROPOSED)->lockForUpdate()->first();
                if (! $proposal || $proposal->entity_id !== $row->entity_id
                    || (int) $proposal->actor_user_id === (int) $row->actor_user_id) $fail();
            }
        }
    }

    private const REFUND_DOCUMENT_EVENTS = [
        CompletedCashRefundRequest::EVENT, CompletedCashRefundRequest::CLOSED,
        CompletedCashRefundRequest::RESOLUTION_PROPOSED, CompletedCashRefundRequest::RESOLUTION_REVISED,
        CompletedCashRefundRequest::BATCH_APPROVED, CompletedCashRefundRequest::DOCUMENT_RECORDED,
        CompletedCashRefundRequest::DOCUMENT_REVIEWED, CompletedCashRefundRequest::SOURCE_ATTESTED,
        CompletedCashRefundRequest::RESOLUTION_APPROVED,
    ];

    /** A refund incident document must originate from its reviewed service,
     * not from an incidental audit insert. Source verification remains
     * with the incident service; this is an outer transaction invariant. */
    public static function recordRefundDocument(\App\Models\AuditEvent $audit): void
    {
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        $id = (int) $audit->id;
        if ($id <= 0 || ! in_array($audit->event, self::REFUND_DOCUMENT_EVENTS, true)
            || isset(self::$current['refund_documents'][$id])) {
            throw new DomainException('financial_gate_refund_document_mismatch');
        }
        $row = DB::table('audit_events')->where('id', $id)->lockForUpdate()->sole();
        self::$current['refund_documents'][$id] = (array) $row;
    }

    private function refundDocumentWatermark(): array
    {
        $row = DB::table('audit_events')->whereIn('event', self::REFUND_DOCUMENT_EVENTS)
            ->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
        return ['count' => $this->counter($row->row_count),
            'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
    }

    private function assertRefundDocuments(array $context, array $before): void
    {
        $after = $this->refundDocumentWatermark();
        $documents = self::$current['refund_documents'];
        $fail = static fn () => throw new DomainException('financial_gate_refund_document_mismatch');
        if ($after['count'] !== $before['count'] + count($documents)) $fail();
        foreach ($documents as $id => $expected) {
            $row = DB::table('audit_events')->where('id', $id)->lockForUpdate()->first();
            if ($id <= $before['max'] || ! $row || (array) $row !== $expected
                || $row->entity_type !== 'completed_cash_refund_request' || $row->source !== 'internal'
                || (int) $row->actor_user_id <= 0 || trim((string) $row->entity_id) === '') $fail();
            $audit = \App\Models\AuditEvent::query()->findOrFail($id);
            $data = $audit->after;
            if (! is_array($data)) $fail();
            if ($row->event === CompletedCashRefundRequest::EVENT
                && (($data['operation_uuid'] ?? null) !== $row->entity_id
                    || ($data['date'] ?? null) !== $context['effective_on']
                    || ($data['requested_by'] ?? null) !== (int) $row->actor_user_id)) $fail();
        }
    }

    /** Track immutable allocation revisions, including the exact row count.
     * Reconstruct the final revision for each affected account from its
     * persisted invoices, receipts, refunds, transfers and held credits. */
    public static function recordAllocationRevision(int $id): void
    {
        if (self::$current === null) return;
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        if ($id <= 0 || isset(self::$current['allocation_revisions'][$id])) {
            throw new DomainException('financial_gate_allocation_mismatch');
        }
        $revision = DB::table('payment_allocation_revisions')->where('id', $id)->lockForUpdate()->sole();
        self::$current['allocation_revisions'][$id] = [
            'revision' => (array) $revision,
            'rows' => DB::table('payment_allocations')->where('revision_id', $id)->orderBy('position')
                ->lockForUpdate()->get()->all(),
        ];
    }

    private function allocationWatermarks(): array
    {
        $result = [];
        foreach (['payment_allocation_revisions', 'payment_allocations'] as $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
            $result[$table] = ['count' => $this->counter($row->row_count),
                'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
        }
        return $result;
    }

    private function assertAllocationWrites(array $before): void
    {
        $after = $this->allocationWatermarks();
        $writes = self::$current['allocation_revisions'];
        $fail = static fn () => throw new DomainException('financial_gate_allocation_mismatch');
        if ($after['payment_allocation_revisions']['count'] !== $before['payment_allocation_revisions']['count'] + count($writes)) $fail();
        $integrity = app(AllocationSnapshotIntegrity::class);
        $last = [];
        $count = 0;
        foreach ($writes as $id => $write) {
            $revision = DB::table('payment_allocation_revisions')->where('id', $id)->lockForUpdate()->first();
            $rows = DB::table('payment_allocations')->where('revision_id', $id)->orderBy('position')->lockForUpdate()->get();
            if ($id <= $before['payment_allocation_revisions']['max'] || ! $revision
                || (array) $revision !== $write['revision'] || $rows->all() != $write['rows']
                || $rows->contains(fn ($row) => (int) $row->id <= $before['payment_allocations']['max'])
                || ! $integrity->valid($revision)) $fail();
            $count += $rows->count();
            $last[(int) $revision->subscriber_id] = $id;
        }
        if ($after['payment_allocations']['count'] !== $before['payment_allocations']['count'] + $count) $fail();
        foreach ($last as $subscriberId => $id) {
            $subscriber = \App\Models\Subscriber::query()->lockForUpdate()->findOrFail($subscriberId);
            $plan = app(PaymentService::class)->allocationPlanLocked($subscriber);
            $allocated = \App\Support\SignedMinor::sum($plan['paid']);
            $unallocated = \App\Support\SignedMinor::subtract($plan['available'], $allocated);
            $expected = $integrity->fingerprint($subscriberId, $plan['available'], $allocated, $unallocated, $plan['rows']);
            $latest = DB::table('payment_allocation_revisions')->where('subscriber_id', $subscriberId)
                ->orderByDesc('revision')->lockForUpdate()->first();
            if (! $latest || (int) $latest->id !== $id || ! hash_equals($expected, $latest->allocation_hash)) $fail();
        }
    }

    private const VOID_FIELDS = [
        'voided_at', 'void_reason', 'voided_by', 'voided_via',
        'void_requested_at', 'void_requested_by', 'void_request_reason',
        'void_decision_notes', 'void_decided_by', 'void_decided_at',
    ];
    private const VOID_EVENTS = [
        'payment.voided', 'payment.void_requested', 'payment.void_approved',
        'payment.void_rejected', 'financial.void_request_gated', 'financial.void_intent',
    ];

    public static function receiptVoidProjection(int $id): array
    {
        $row = DB::table('payments')->where('id', $id)->lockForUpdate()->sole(self::VOID_FIELDS);
        return (array) $row;
    }

    public static function recordReceiptVoidProjection(int $id, array $before): void
    {
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        $after = self::receiptVoidProjection($id);
        if ($before === $after) return;
        if (isset(self::$current['void_projections'][$id])) {
            throw new DomainException('financial_gate_void_projection_mismatch');
        }
        self::$current['void_projections'][$id] = ['before' => $before, 'after' => $after];
    }

    public static function recordReceiptVoidAudit(\App\Models\AuditEvent $audit): void
    {
        if (self::$current === null) return;
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        $id = (int) $audit->id;
        if ($id <= 0 || ! in_array($audit->event, self::VOID_EVENTS, true)
            || isset(self::$current['void_audits'][$id])) {
            throw new DomainException('financial_gate_void_projection_mismatch');
        }
        self::$current['void_audits'][$id] = (array) DB::table('audit_events')->where('id', $id)->lockForUpdate()->sole();
    }

    private function receiptVoidState(): array
    {
        $rows = [];
        $query = DB::table('payments')->select(['id', ...self::VOID_FIELDS]);
        $query->where(function ($q) {
            foreach (self::VOID_FIELDS as $field) $q->orWhereNotNull($field);
        });
        foreach ($query->orderBy('id')->get() as $row) {
            $data = (array) $row;
            unset($data['id']);
            $rows[(int) $row->id] = $data;
        }
        $audit = DB::table('audit_events')->whereIn('event', self::VOID_EVENTS)
            ->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
        return ['rows' => $rows, 'audit_count' => $this->counter($audit->row_count),
            'audit_max' => $audit->max_id === null ? 0 : $this->counter($audit->max_id)];
    }

    private function assertReceiptVoidWrites(array $before): void
    {
        $after = $this->receiptVoidState();
        $fail = static fn () => throw new DomainException('financial_gate_void_projection_mismatch');
        $expected = $before['rows'];
        $audits = self::$current['void_audits'];
        if ($after['audit_count'] !== $before['audit_count'] + count($audits)) $fail();
        foreach ($audits as $id => $row) {
            $current = DB::table('audit_events')->where('id', $id)->lockForUpdate()->first();
            if ($id <= $before['audit_max'] || ! $current || (array) $current !== $row
                || (int) $current->actor_user_id <= 0) $fail();
        }
        $empty = array_fill_keys(self::VOID_FIELDS, null);
        foreach (self::$current['void_projections'] as $id => $write) {
            if (($expected[$id] ?? $empty) !== $write['before']
                || self::receiptVoidProjection($id) !== $write['after']) $fail();
            $new = $write['after'];
            $old = $write['before'];
            if ($old['voided_at'] !== null && $old !== $new) $fail();
            if ($new['voided_at'] !== null && $old['voided_at'] === null) {
                $entry = DB::table('transactions')->where('reference_type', \App\Models\Payment::class)
                    ->where('reference_id', $id)->where('type', 'payment_reversal')->lockForUpdate()->sole();
                $event = DB::table('financial_posting_events')->where('source_type', 'ledger_transaction')
                    ->where('source_id', (string) $entry->id)->where('leg', 'subscriber')->lockForUpdate()->sole();
                if (! isset(self::$current['registry_writes'][$event->operation_uuid])) $fail();
            }
            if ($new === $empty) unset($expected[$id]);
            else $expected[$id] = $new;
        }
        ksort($expected);
        if ($expected !== $after['rows']) $fail();
    }

    /** Invoice detail rows and observation links are financial evidence,
     * not additional ledger movements. Track both with issuance/cancellation. */
    public static function recordInvoiceDetails(int $id, string $action, array $readingIds): void
    {
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        if ($id <= 0 || ! in_array($action, ['issue', 'cancel'], true)
            || isset(self::$current['invoice_details'][$id])) {
            throw new DomainException('financial_gate_invoice_detail_mismatch');
        }
        self::$current['invoice_details'][$id] = ['action' => $action, 'readings' => array_map('intval', $readingIds)];
    }

    private function invoiceDetailState(): array
    {
        $state = [];
        foreach (['invoice_items', 'invoice_tariff_lines'] as $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
            $state[$table] = ['count' => $this->counter($row->row_count),
                'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
        }
        $state['links'] = [];
        foreach (DB::table('readings')->where(fn ($q) => $q->whereNotNull('invoice_id')->orWhere('is_invoiced', true))
            ->orderBy('id')->get(['id', 'invoice_id', 'is_invoiced']) as $row) {
            $state['links'][(int) $row->id] = [$row->invoice_id === null ? null : (int) $row->invoice_id, (bool) $row->is_invoiced];
        }
        return $state;
    }

    private function assertInvoiceDetails(array $before): void
    {
        $after = $this->invoiceDetailState();
        $links = $before['links'];
        $counts = ['invoice_items' => 0, 'invoice_tariff_lines' => 0];
        $fail = static fn () => throw new DomainException('financial_gate_invoice_detail_mismatch');
        foreach (self::$current['invoice_details'] as $id => $write) {
            $invoice = \App\Models\Invoice::query()->lockForUpdate()->findOrFail($id);
            $ids = $write['readings'];
            if ($ids === [] || count($ids) !== count(array_unique($ids))) $fail();
            $cancel = $write['action'] === 'cancel';
            $entry = DB::table('transactions')->where('reference_type', \App\Models\Invoice::class)
                ->where('reference_id', $id)->where('type', $cancel ? 'invoice_reversal' : 'invoice')->lockForUpdate()->sole();
            $event = DB::table('financial_posting_events')->where('source_type', 'ledger_transaction')
                ->where('source_id', (string) $entry->id)->where('leg', 'subscriber')->lockForUpdate()->sole();
            if (! isset(self::$current['registry_writes'][$event->operation_uuid])) $fail();
            if ($cancel) {
                if ($invoice->status !== 'cancelled' || $invoice->readings()->exists()) $fail();
                foreach ($ids as $readingId) {
                    if (($links[$readingId] ?? null) !== [$id, true]) $fail();
                    unset($links[$readingId]);
                }
                $audit = \App\Models\AuditEvent::query()->where('event', 'invoice.cancelled')
                    ->where('entity_type', \App\Models\Invoice::class)->where('entity_id', (string) $id)->lockForUpdate()->sole();
                $recorded = array_map('intval', $audit->before['reading_ids'] ?? []);
                sort($recorded);
                sort($ids);
                if ($ids !== $recorded || (int) $audit->actor_user_id !== (int) $invoice->voided_by
                    || ($audit->after['reason'] ?? null) !== $invoice->void_reason) $fail();
                continue;
            }
            $readings = $invoice->readings()->orderBy('period_start')->orderBy('period_end')->orderBy('id')->lockForUpdate()->get();
            $actualIds = array_map('intval', $readings->modelKeys());
            sort($actualIds);
            sort($ids);
            if ($ids !== $actualIds || $invoice->status === 'cancelled') $fail();
            foreach ($readings as $reading) {
                $readingId = (int) $reading->id;
                if (isset($links[$readingId]) || (int) $reading->meter_id !== (int) $invoice->meter_id
                    || ! $reading->is_invoiced) $fail();
                $links[$readingId] = [$id, true];
            }
            $quote = app(HistoricalTariffService::class)->quote($readings);
            $minor = static fn ($value): int => \App\Support\FinancialAmount::parse((string) $value)->minor;
            if ($minor($quote['total']) !== $minor($invoice->total_amount)
                || $minor($quote['total']) !== $minor($invoice->consumption_fee)) $fail();
            $lines = DB::table('invoice_tariff_lines')->where('invoice_id', $id)->orderBy('id')->lockForUpdate()->get();
            if ($lines->count() !== count($quote['lines'])) $fail();
            foreach ($lines as $i => $line) {
                if ((int) $line->id <= $before['invoice_tariff_lines']['max']) $fail();
                foreach ($quote['lines'][$i] as $key => $value) {
                    if (in_array($key, ['units', 'unit_price', 'amount'], true)
                        ? $minor($line->$key) !== $minor($value)
                        : (string) $line->$key !== (string) $value) $fail();
                }
            }
            $counts['invoice_tariff_lines'] += $lines->count();
            $expectedItems = [];
            foreach (['consumption' => $invoice->consumption_fee, 'previous_balance' => $invoice->previous_balance] as $kind => $amount) {
                if ($minor($amount) > 0) $expectedItems[$kind] = $minor($amount);
            }
            $items = DB::table('invoice_items')->where('invoice_id', $id)->lockForUpdate()->get();
            if ($items->count() !== count($expectedItems)) $fail();
            foreach ($items as $item) {
                if ((int) $item->id <= $before['invoice_items']['max'] || $item->deleted_at !== null
                    || ($expectedItems[$item->type] ?? null) !== $minor($item->amount)) $fail();
                unset($expectedItems[$item->type]);
            }
            if ($expectedItems !== []) $fail();
            $counts['invoice_items'] += $items->count();
        }
        ksort($links);
        if ($links !== $after['links']) $fail();
        foreach ($counts as $table => $count) {
            if ($after[$table]['count'] !== $before[$table]['count'] + $count) $fail();
        }
    }

    /** Reservations belong to the same transaction as their new documents.
     * A sequence change alone is not an authorized financial operation. */
    public static function recordDocumentReservation(string $kind, string $period, int $number, string $document): void
    {
        if (self::$current === null) return;
        self::currentContext();
        if (self::$current['role'] !== 'runtime') return;
        if (! in_array($kind, ['INV', 'REC'], true) || $number <= 0
            || isset(self::$current['document_reservations'][$document])) {
            throw new DomainException('financial_gate_document_sequence_mismatch');
        }
        self::$current['document_reservations'][$document] = ['kind' => $kind, 'period' => $period, 'number' => $number];
    }

    private function documentSequenceState(): array
    {
        $state = [];
        foreach (DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get() as $row) {
            $state[$row->kind.':'.$row->period] = $this->counter($row->last_number);
        }
        return $state;
    }

    private function assertDocumentReservations(array $before, array $sources): void
    {
        $expected = $before;
        $reservations = self::$current['document_reservations'];
        $fail = static fn () => throw new DomainException('financial_gate_document_sequence_mismatch');
        foreach (['INV' => ['invoices', 'bill_number'], 'REC' => ['payments', 'receipt_number']] as $kind => [$table, $column]) {
            $documents = DB::table($table)->where('id', '>', $sources[$table]['max'])->orderBy('id')->lockForUpdate()->get();
            $used = [];
            foreach ($documents as $row) {
                $number = $row->$column;
                $reservation = $reservations[$number] ?? null;
                if (! $reservation || $reservation['kind'] !== $kind || isset($used[$number])) $fail();
                $used[$number] = true;
            }
            foreach ($reservations as $number => $reservation) {
                if ($reservation['kind'] !== $kind) continue;
                if (! isset($used[$number])) $fail();
                $key = $kind.':'.$reservation['period'];
                $value = $reservation['number'];
                $prior = $expected[$key] ?? 0;
                if ($value <= $prior || ($prior > 0 && $value !== $prior + 1)
                    || $number !== $kind.'-'.$reservation['period'].'-'.str_pad((string) $value, 4, '0', STR_PAD_LEFT)) $fail();
                $expected[$key] = $value;
            }
        }
        ksort($expected);
        $after = $this->documentSequenceState();
        ksort($after);
        if ($expected !== $after) $fail();
    }

    /** The subscriber and meter balances are caches, not independent
     * financial sources. Validate touched projections and new ledger owners
     * without adopting or repairing untouched historical balances. */
    private function balanceProjectionState(): array
    {
        $state = [];
        foreach (['subscribers', 'meters'] as $table) {
            $state[$table] = [];
            foreach (DB::table($table)->orderBy('id')->get(['id', 'balance']) as $row) {
                $state[$table][(int) $row->id] = $row->balance;
            }
        }
        return $state;
    }

    private function assertBalanceProjections(array $before, array $sources): void
    {
        $after = $this->balanceProjectionState();
        $touched = ['subscribers' => [], 'meters' => []];
        $fail = static fn () => throw new DomainException('financial_gate_balance_projection_mismatch');
        foreach ($before as $table => $rows) {
            foreach ($rows as $id => $value) {
                if (! array_key_exists($id, $after[$table])) $fail();
            }
            foreach ($after[$table] as $id => $value) {
                if (! array_key_exists($id, $rows) || $rows[$id] !== $value) {
                    $touched[$table][$id] = true;
                }
            }
        }
        foreach (DB::table('transactions')->where('id', '>', $sources['transactions']['max'])
            ->orderBy('id')->lockForUpdate()->get(['subscriber_id', 'meter_id']) as $entry) {
            if ($entry->meter_id === null) $touched['subscribers'][(int) $entry->subscriber_id] = true;
            else $touched['meters'][(int) $entry->meter_id] = true;
        }
        $driver = DB::getDriverName();
        foreach ($touched as $table => $ids) {
            foreach (array_keys($ids) as $id) {
                if (! array_key_exists($id, $after[$table])) $fail();
                $stored = \App\Support\MoneyBoundary::readDecimal($after[$table][$id],
                    $table === 'meters' ? \App\Support\DecimalDomain::D10 : \App\Support\DecimalDomain::D12,
                    $driver, signed: true);
                $query = \App\Models\Transaction::query();
                if ($table === 'meters') $query->where('meter_id', $id);
                else $query->where('subscriber_id', $id)->whereNull('meter_id');
                $total = 0;
                foreach ($query->orderBy('id')->get() as $entry) {
                    $total = \App\Support\SignedMinor::add($total, \App\Support\AccountMoney::stored($entry));
                }
                if ($stored !== $total) $fail();
            }
        }
    }

    private function registryCounts(string $scope): array
    {
        return [
            'operations' => DB::table('financial_posting_operations')->where('scope_key', $scope)->count(),
            'events' => DB::table('financial_posting_events')->where('scope_key', $scope)->count(),
        ];
    }

    /** Scope lock serializes the two observations with registry INSERT guards.
     * Reject extra SQL writes, missing events or rolled-back tracked writes. */
    private function assertRegistryWrites(array $context, array $before): void
    {
        $writes = self::$current['registry_writes'];
        $after = $this->registryCounts($context['scope']);
        if ($after['operations'] !== $before['operations'] + count($writes)
            || $after['events'] !== $before['events'] + array_sum(array_column($writes, 'events'))) {
            throw new DomainException('financial_gate_registry_write_mismatch');
        }
        foreach ($writes as $uuid => $write) {
            $row = DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->lockForUpdate()->first();
            if (! $row || $row->scope_key !== $context['scope']
                || (string) $row->period_id !== (string) $context['period_id']
                || $row->effective_on !== $context['effective_on']
                || (string) $row->fence_epoch !== (string) $context['epoch']
                || (string) $row->period_version !== (string) $context['version']
                || ! hash_equals($write['hash'], $row->payload_hash)
                || ! hash_equals($write['hash'], hash('sha256', $row->canonical_payload))
                || DB::table('financial_posting_events')->where('operation_uuid', $uuid)
                    ->where('scope_key', $context['scope'])->count() !== $write['events']) {
                throw new DomainException('financial_gate_registry_write_mismatch');
            }
        }
    }

    /** Compare new immutable financial effects with the registry in both
     * directions. No adoption of an existing source row via a new operation.
     * Runtime IDs are generated by the database, never supplied by callers. */
    private function sourceWatermarks(): array
    {
        $result = [];
        foreach (['transactions', 'treasury_postings', 'treasury_accounts', 'invoices', 'payments',
            'payment_refunds', 'payment_account_transfers', 'treasury_transfers', 'treasury_transfer_receipts',
            'cash_session_fundings', 'cash_handovers', 'treasury_bank_fees', 'treasury_cash_adjustments',
            'treasury_held_cash_credits', 'treasury_held_cash_liabilities',
            'treasury_bank_collections', 'treasury_late_cash_receipts', 'custody_shortage_recoveries'] as $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) AS row_count, MAX(id) AS max_id')->first();
            $result[$table] = ['count' => $this->counter($row->row_count),
                'max' => $row->max_id === null ? 0 : $this->counter($row->max_id)];
        }
        foreach (['treasury_held_cash_assignments', 'treasury_held_cash_payouts'] as $table) {
            $result[$table] = ['count' => DB::table($table)->count()];
        }
        return $result;
    }

    private function assertSourceWrites(array $before): void
    {
        $expected = array_fill_keys(array_keys($before), []);
        $heldLots = [];
        foreach (array_keys(self::$current['registry_writes']) as $uuid) {
            $events = DB::table('financial_posting_events')->where('operation_uuid', $uuid)->lockForUpdate()->get();
            foreach ($events as $event) {
                // UUID-keyed documents are written after their two registry
                // legs. Require the document at the outer commit, not at
                // the registry savepoint.
                if (in_array($event->source_type, ['held_cash_assignment', 'held_cash_payout'], true)) {
                    $documentTable = $event->source_type === 'held_cash_assignment'
                        ? 'treasury_held_cash_assignments' : 'treasury_held_cash_payouts';
                    if ($event->source_id !== $uuid
                        || ! DB::table($documentTable)->where('operation_uuid', $uuid)->lockForUpdate()->first()) {
                        throw new DomainException('financial_gate_source_write_mismatch');
                    }
                    $expected[$documentTable][$uuid] = true;
                    $doc = DB::table($documentTable)->where('operation_uuid', $uuid)->lockForUpdate()->sole();
                    $assignment = $event->source_type === 'held_cash_assignment' ? $doc
                        : DB::table('treasury_held_cash_assignments')->where('operation_uuid', $doc->assignment_uuid)
                            ->lockForUpdate()->sole();
                    $heldLots[(int) $assignment->liability_id] = true;
                }
                $table = match ($event->source_type) {
                    'ledger_transaction' => 'transactions',
                    'treasury_posting' => 'treasury_postings',
                    'treasury_opening' => 'treasury_accounts',
                    'held_cash_credit' => 'treasury_held_cash_credits',
                    'held_cash_payout' => $event->leg === 'treasury' ? 'treasury_postings' : null,
                    default => null,
                };
                if ($table === null) continue;
                $id = $event->source_id;
                if ($event->source_type === 'held_cash_payout') {
                    $posting = DB::table('treasury_postings')->where('held_cash_payout_uuid', $id)
                        ->lockForUpdate()->first();
                    if (! $posting || $posting->kind !== 'held_cash_payout') {
                        throw new DomainException('financial_gate_source_write_mismatch');
                    }
                    $id = $posting->id;
                }
                $id = $this->counter($id);
                if ($id <= $before[$table]['max'] || isset($expected[$table][$id])
                    || ! DB::table($table)->where('id', $id)->lockForUpdate()->first()) {
                    throw new DomainException('financial_gate_source_write_mismatch');
                }
                $expected[$table][$id] = true;
                if ($event->source_type === 'held_cash_credit') {
                    $credit = DB::table('treasury_held_cash_credits')->where('id', $id)->lockForUpdate()->sole();
                    $assignment = DB::table('treasury_held_cash_assignments')->where('operation_uuid', $credit->assignment_uuid)
                        ->lockForUpdate()->sole();
                    $heldLots[(int) $assignment->liability_id] = true;
                }
                if ($table === 'treasury_postings') {
                    $posting = DB::table('treasury_postings')->where('id', $id)->lockForUpdate()->sole();
                    // Each of these custody or settlement documents has exactly
                    // one corresponding new treasury posting. Refund documents
                    // are tracked separately through their subscriber ledger.
                    foreach ([
                        'treasury_transfers' => 'treasury_transfer_id',
                        'treasury_transfer_receipts' => 'treasury_transfer_receipt_id',
                        'cash_session_fundings' => 'cash_session_funding_id',
                        'cash_handovers' => 'cash_handover_id',
                        'treasury_bank_fees' => 'treasury_bank_fee_id',
                        'treasury_cash_adjustments' => 'treasury_cash_adjustment_id',
                        'treasury_bank_collections' => 'treasury_bank_collection_id',
                        'treasury_late_cash_receipts' => 'treasury_late_cash_receipt_id',
                    ] as $documentTable => $column) {
                        if ($posting->{$column} === null) continue;
                        $documentId = $this->counter($posting->{$column});
                        if ($documentId <= $before[$documentTable]['max']
                            || isset($expected[$documentTable][$documentId])
                            || ! DB::table($documentTable)->where('id', $documentId)->lockForUpdate()->first()) {
                            throw new DomainException('financial_gate_source_write_mismatch');
                        }
                        $expected[$documentTable][$documentId] = true;
                    }
                    if ($posting->kind === 'custody_shortage_recovery') {
                        $recoveryTable = 'custody_shortage_recoveries';
                        $recovery = DB::table($recoveryTable)->where('treasury_posting_id', $id)
                            ->lockForUpdate()->first();
                        if (! $recovery || $this->counter($recovery->id) <= $before[$recoveryTable]['max']
                            || isset($expected[$recoveryTable][$recovery->id])
                            || $recovery->operation_uuid !== $uuid) {
                            throw new DomainException('financial_gate_source_write_mismatch');
                        }
                        $expected[$recoveryTable][$recovery->id] = true;
                    }
                    // A confirmed unattributed surplus creates a liability
                    // in the same operation. Cash alone is not the complete
                    // effect, and an earlier lot cannot satisfy this check.
                    if ($posting->treasury_cash_adjustment_id !== null) {
                        $adjustment = DB::table('treasury_cash_adjustments')
                            ->where('id', $posting->treasury_cash_adjustment_id)->lockForUpdate()->sole();
                        if ($adjustment->classification === 'unattributed_cash_held') {
                            $lot = DB::table('treasury_held_cash_liabilities')
                                ->where('treasury_cash_adjustment_id', $adjustment->id)->lockForUpdate()->first();
                            $lotTable = 'treasury_held_cash_liabilities';
                            if (! $lot || $this->counter($lot->id) <= $before[$lotTable]['max']
                                || isset($expected[$lotTable][$lot->id])
                                || (string) $lot->treasury_posting_id !== (string) $posting->id
                                || $lot->operation_uuid !== $uuid
                                || (string) $lot->amount_minor !== (string) $event->amount_minor
                                || ! hash_equals($event->source_hash, $lot->source_hash)) {
                                throw new DomainException('financial_gate_source_write_mismatch');
                            }
                            $expected[$lotTable][$lot->id] = true;
                        }
                    }
                }
                if ($event->source_type === 'treasury_opening') {
                    $this->assertSourceLeg($event, app(TreasuryOpeningFundingEvidence::class)
                        ->opening($id, self::$current['context']['effective_on']));
                }
                if ($event->source_type === 'treasury_posting') {
                    $actual = match ($posting->kind) {
                        'internal_transfer_out', 'internal_transfer_in' => app(TreasuryTransferEvidence::class)->leg($id),
                        'cash_handover', 'payment_refund' => app(TreasuryCustodyEvidence::class)->leg($id),
                        'collector_funding' => app(TreasuryOpeningFundingEvidence::class)
                            ->funding($id, self::$current['context']['effective_on']),
                        'custody_shortage_recovery' => app(CustodyShortageRecoveryWriter::class)->leg($id),
                        'bank_fee', 'cash_count_adjustment' => app(TreasuryAdjustmentEvidence::class)->leg($id),
                        'bank_collection', 'late_cash_receipt' => app(TreasuryCollectionEvidence::class)->leg($id),
                        default => throw new DomainException('financial_gate_source_family_unverified'),
                    };
                    $this->assertSourceLeg($event, $actual);
                }
                if ($table === 'transactions') {
                    $this->assertSourceLeg($event, app(FinancialLedgerEvidence::class)->leg($id));
                    $entry = DB::table('transactions')->where('id', $id)->lockForUpdate()->sole();
                    $documentTable = match ($entry->type) {
                        'invoice' => 'invoices',
                        'payment' => 'payments',
                        'payment_refund' => 'payment_refunds',
                        'payment_transfer_in' => 'payment_account_transfers',
                        default => null,
                    };
                    if ($documentTable !== null) {
                        $documentId = $this->counter($entry->reference_id);
                        if ($documentId <= $before[$documentTable]['max']
                            || isset($expected[$documentTable][$documentId])
                            || ! DB::table($documentTable)->where('id', $documentId)->lockForUpdate()->first()) {
                            throw new DomainException('financial_gate_source_write_mismatch');
                        }
                        $expected[$documentTable][$documentId] = true;
                    }
                }
            }
            $this->assertOperationMembers($events->all());
        }
        // Reconstruct the affected held lot, including exact registry hashes,
        // independent payout authorization and the remaining owner capacity.
        // Do not scan unrelated lots or treat this as whole-system coverage.
        foreach (array_keys($heldLots) as $lotId) {
            app(TreasuryHeldCashLiabilityService::class)->inspect($lotId);
        }
        $after = $this->sourceWatermarks();
        foreach ($expected as $table => $ids) {
            if ($after[$table]['count'] !== $before[$table]['count'] + count($ids)) {
                throw new DomainException('financial_gate_source_write_mismatch');
            }
        }
    }

    /** A valid individual source is not necessarily a complete operation.
     * Match the exact related document identities and distinct leg roles. */
    private function assertOperationMembers(array $events): void
    {
        $groups = [];
        foreach ($events as $event) {
            $id = $event->source_id;
            $type = $event->source_type;
            $group = $type.':'.$id;
            $role = $event->leg;
            $required = [$role];
            if ($type === 'held_cash_assignment') {
                $required = ['identified_liability', 'unidentified_liability'];
            } elseif ($type === 'held_cash_payout') {
                $required = ['identified_liability', 'treasury'];
            } elseif ($type === 'held_cash_credit') {
                $required = ['identified_liability', 'subscriber'];
            } elseif ($type === 'ledger_transaction') {
                $entry = DB::table('transactions')->where('id', $id)->lockForUpdate()->sole();
                $ref = $entry->reference_id;
                if ($entry->type === 'payment_refund') {
                    $group = 'refund:'.$ref;
                    $required = ['subscriber', 'treasury'];
                } elseif ($entry->type === 'held_cash_credit') {
                    $group = 'held_cash_credit:'.$ref;
                    $required = ['identified_liability', 'subscriber'];
                } elseif ($entry->type === 'payment_transfer_in') {
                    $group = 'transfer:'.$ref;
                    $role = 'destination';
                    $required = ['destination', 'origin'];
                } elseif ($entry->type === 'payment_reversal') {
                    $transfer = DB::table('payment_account_transfers')->where('payment_id', $ref)->lockForUpdate()->first();
                    if ($transfer !== null) {
                        $group = 'transfer:'.$transfer->id;
                        $role = 'origin';
                        $required = ['destination', 'origin'];
                    }
                } elseif ($entry->type === 'payment') {
                    $payment = DB::table('payments')->where('id', $ref)->lockForUpdate()->sole();
                    $late = DB::table('late_receipt_reviews')->where('payment_id', $ref)
                        ->where('status', 'approved')->where('settlement_method', 'separate_handover')
                        ->lockForUpdate()->first();
                    if (in_array($payment->payment_method, ['check', 'bank_transfer'], true) || $late !== null) {
                        $group = 'collection:'.$ref;
                        $required = ['subscriber', 'treasury'];
                    }
                }
            } elseif ($type === 'treasury_posting') {
                $posting = DB::table('treasury_postings')->where('id', $id)->lockForUpdate()->sole();
                if ($posting->kind === 'payment_refund') {
                    $group = 'refund:'.$posting->payment_refund_id;
                    $required = ['subscriber', 'treasury'];
                } elseif ($posting->kind === 'bank_collection') {
                    $doc = DB::table('treasury_bank_collections')->where('id', $posting->treasury_bank_collection_id)->lockForUpdate()->sole();
                    $group = 'collection:'.$doc->payment_id;
                    $required = ['subscriber', 'treasury'];
                } elseif ($posting->kind === 'late_cash_receipt') {
                    $doc = DB::table('treasury_late_cash_receipts')->where('id', $posting->treasury_late_cash_receipt_id)->lockForUpdate()->sole();
                    $review = DB::table('late_receipt_reviews')->where('id', $doc->late_receipt_review_id)->lockForUpdate()->sole();
                    $group = 'collection:'.$review->payment_id;
                    $required = ['subscriber', 'treasury'];
                }
            }
            sort($required, SORT_STRING);
            if (isset($groups[$group]['roles'][$role])
                || (isset($groups[$group]) && $groups[$group]['required'] !== $required)) {
                throw new DomainException('financial_gate_operation_membership_mismatch');
            }
            $groups[$group]['roles'][$role] = true;
            $groups[$group]['required'] = $required;
        }
        if (count($groups) !== 1) throw new DomainException('financial_gate_operation_membership_mismatch');
        $group = reset($groups);
        $roles = array_keys($group['roles']);
        sort($roles, SORT_STRING);
        if ($roles !== $group['required']) throw new DomainException('financial_gate_operation_membership_mismatch');
    }

    private function assertSourceLeg(object $event, array $actual): void
    {
        if ($actual['source_type'] !== $event->source_type
            || $actual['source_id'] !== $event->source_id || $actual['leg'] !== $event->leg
            || (string) $actual['amount_minor'] !== (string) $event->amount_minor
            || $actual['currency'] !== $event->currency
            || ! hash_equals($actual['source_hash'], $event->source_hash)) {
            throw new DomainException('financial_gate_source_write_mismatch');
        }
    }

    public function __construct(private readonly FinancialClosePolicy $policy)
    {
    }

    /**
     * The outer transaction must begin here, before any business-resource lock.
     * The callback may only perform work for the verified scope/date/period.
     */
    public function withinOpenPeriod(
        string $scope,
        string $effectiveOn,
        DateTimeImmutable $asOf,
        callable $writer,
    ): mixed {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new DomainException('financial_gate_must_be_first');
        }
        if (! preg_match('/\A[a-z0-9_-]{1,64}\z/', $scope)
            || ! preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $effectiveOn)) {
            throw new DomainException('invalid_financial_destination');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveOn, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $effectiveOn) {
            throw new DomainException('invalid_financial_destination');
        }

        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $role = $this->requireWriterIdentity();
        app(FinancialConnectionIntegrity::class)->requireActive();
        return $connection->transaction(function () use ($scope, $effectiveOn, $asOf, $writer, $connection, $pdo, $role): mixed {
            if (DB::connection() !== $connection || $connection->getPdo() !== $pdo
                || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()
                || $this->requireWriterIdentity() !== $role) {
                throw new DomainException('financial_gate_transaction_changed');
            }
            $gate = DB::table('financial_scopes')->where('scope_key', $scope)->lockForUpdate()->first();
            if (! $gate || $gate->scope_key !== $scope || $gate->mode !== 'ACTIVE'
                || $gate->active_freeze_uuid !== null || $gate->currency !== 'YER'
                || $gate->timezone !== 'Asia/Aden' || $this->counter($gate->calendar_version) !== 1) {
                throw new DomainException('financial_scope_not_active');
            }
            $epoch = $this->counter($gate->fence_epoch);
            $month = substr($effectiveOn, 0, 7);
            $expected = $this->policy->open($scope, $month, $gate->timezone);
            $period = DB::table('financial_periods')->where('scope_key', $scope)
                ->where('month', $month)->lockForUpdate()->first();
            if (! $period || $period->scope_key !== $scope || $period->month !== $month
                || $period->state !== 'OPEN' || $period->start_on !== $expected['start']
                || $period->next_on !== $expected['next']) {
                throw new DomainException('financial_period_not_open');
            }
            // Even if the mutable projection were reopened by a privileged
            // bypass, terminal evidence must never be treated as an open period.
            if (DB::table('financial_period_closures')->where('period_id', $period->id)->lockForUpdate()->first()
                || DB::table('financial_close_commands')->where('period_id', $period->id)
                    ->where('action', 'approve')->lockForUpdate()->first()) {
                throw new DomainException('financial_period_permanently_closed');
            }
            $version = $this->counter($period->version);
            $id = $this->counter($period->id);
            if ($id === 0 || $effectiveOn > $asOf->setTimezone(new DateTimeZone($gate->timezone))->format('Y-m-d')) {
                throw new DomainException('invalid_financial_destination');
            }

            $context = ['period_id' => $id, 'scope' => $scope, 'effective_on' => $effectiveOn,
                'epoch' => $epoch, 'version' => $version];
            if (self::$current !== null) throw new DomainException('financial_gate_context_conflict');
            // Actual trigger definitions, not merely grants or enabled switches,
            // are prerequisites for a bound financial posting transaction.
            if ($role === 'runtime') {
                $guards = app(FinancialGuardInventory::class)->inspect();
                if ($guards === [] || in_array(false, $guards, true)) {
                    throw new DomainException('financial_gate_guard_inventory_unverified');
                }
            }
            $registryBefore = $role === 'runtime' ? $this->registryCounts($scope) : null;
            $sourcesBefore = $role === 'runtime' ? $this->sourceWatermarks() : null;
            $authorityBefore = $role === 'runtime' ? $this->heldAuthorityCounts() : null;
            $heldReleaseBefore = $role === 'runtime' ? $this->heldReleaseCounts() : null;
            $cashBefore = $role === 'runtime' ? $this->cashObservationWatermarks() : null;
            $bankBefore = $role === 'runtime' ? $this->bankEvidenceWatermarks() : null;
            $collectionBefore = $role === 'runtime' ? $this->collectionEvidenceState() : null;
            $sessionBefore = $role === 'runtime' ? $this->cashSessionState() : null;
            $shortageBefore = $role === 'runtime' ? $this->shortageDocumentWatermark() : null;
            $refundBefore = $role === 'runtime' ? $this->refundDocumentWatermark() : null;
            $allocationBefore = $role === 'runtime' ? $this->allocationWatermarks() : null;
            $voidBefore = $role === 'runtime' ? $this->receiptVoidState() : null;
            $invoiceDetailBefore = $role === 'runtime' ? $this->invoiceDetailState() : null;
            $sequenceBefore = $role === 'runtime' ? $this->documentSequenceState() : null;
            $balanceBefore = $role === 'runtime' ? $this->balanceProjectionState() : null;
            self::$current = ['context' => $context, 'connection' => $connection, 'pdo' => $pdo, 'role' => $role,
                'registry_writes' => [], 'held_authority_writes' => [], 'held_release_documents' => [], 'cash_observation_writes' => [], 'bank_evidence_writes' => [], 'collection_writes' => [], 'session_writes' => [], 'shortage_documents' => [], 'refund_documents' => [], 'allocation_revisions' => [], 'void_projections' => [], 'void_audits' => [], 'invoice_details' => [], 'document_reservations' => []];
            try {
                $result = $writer($context);
                $this->assertUnchanged($context, $expected);
                app(FinancialConnectionIntegrity::class)->requireActive();
                if ($this->requireWriterIdentity() !== $role) throw new DomainException('financial_gate_writer_role_changed');
                if ($registryBefore !== null) {
                    $this->assertRegistryWrites($context, $registryBefore);
                    $this->assertSourceWrites($sourcesBefore);
                    $this->assertHeldAuthorityWrites($context, $authorityBefore);
                    $this->assertHeldReleaseDocuments($heldReleaseBefore);
                    $this->assertCashObservationWrites($context, $cashBefore);
                    $this->assertBankEvidenceWrites($context, $bankBefore);
                    $this->assertCollectionWrites($collectionBefore);
                    $this->assertCashSessionWrites($sessionBefore);
                    $this->assertShortageDocuments($context, $shortageBefore);
                    $this->assertRefundDocuments($context, $refundBefore);
                    $this->assertAllocationWrites($allocationBefore);
                    $this->assertReceiptVoidWrites($voidBefore);
                    $this->assertInvoiceDetails($invoiceDetailBefore);
                    $this->assertDocumentReservations($sequenceBefore, $sourcesBefore);
                    $this->assertBalanceProjections($balanceBefore, $sourcesBefore);
                    // Reconstruct active-release reserves only after the
                    // ledger, source, allocation and projection checks. Each
                    // newly appended revision is checked in the same transaction.
                    foreach (self::$current['allocation_revisions'] as $revisionId => $write) {
                        $subscriber = \App\Models\Subscriber::query()->lockForUpdate()
                            ->findOrFail((int) $write['revision']['subscriber_id']);
                        app(ActiveHeldCashRelease::class)->afterAllocation($subscriber, (int) $revisionId, true);
                    }
                }
                return $result;
            } finally {
                self::$current = null;
            }
        }, 1);
    }

    /** The callback must not mutate the financial control plane, including
     * via an internal service on the same locked connection. Recheck before
     * commit, not only when recording an individual posting.
     */
    private function assertUnchanged(array $context, array $expected): void
    {
        if (DB::transactionLevel() !== 1 || self::$current === null
            || self::$current['connection'] !== DB::connection()
            || self::$current['pdo'] !== DB::connection()->getPdo()
            || ! self::$current['pdo']->inTransaction()) {
            throw new DomainException('financial_gate_transaction_changed');
        }
        $gate = DB::table('financial_scopes')->where('scope_key', $context['scope'])->lockForUpdate()->first();
        if (! $gate || $gate->mode !== 'ACTIVE' || $gate->active_freeze_uuid !== null
            || $gate->currency !== 'YER' || $gate->timezone !== 'Asia/Aden'
            || $this->counter($gate->calendar_version) !== 1
            || $this->counter($gate->fence_epoch) !== $context['epoch']) {
            throw new DomainException('financial_gate_scope_changed');
        }
        $period = DB::table('financial_periods')->where('id', $context['period_id'])->lockForUpdate()->first();
        if (! $period || $period->scope_key !== $context['scope'] || $period->month !== substr($context['effective_on'], 0, 7)
            || $period->state !== 'OPEN' || $period->start_on !== $expected['start']
            || $period->next_on !== $expected['next'] || $this->counter($period->version) !== $context['version']
            || DB::table('financial_period_closures')->where('period_id', $context['period_id'])->lockForUpdate()->first()
            || DB::table('financial_close_commands')->where('period_id', $context['period_id'])
                ->where('action', 'approve')->lockForUpdate()->first()) {
            throw new DomainException('financial_gate_period_changed');
        }
    }

    /** Configured isolation cannot be bypassed by an ordinary posting caller.
     * Unconfigured disposable fixtures retain their existing gate behavior.
     * This check does not certify entry-point exclusivity or raw SQL provenance. */
    private function requireWriterIdentity(): string
    {
        if (config('database.financial_refund_verifier_worker') === true) {
            $issuer = app(RefundSourcePermitIssuer::class);
            if (DB::transactionLevel() === 0) $issuer->enter();
            else $issuer->assertLocked(spl_object_id(DB::connection()->getPdo()));
            return 'verifier';
        }
        $review = config('database.financial_review_worker') === true;
        if (config('database.financial_front_read_worker') === true
            || ($review && config('database.financial_http_write_worker') === true)) {
            throw new DomainException('financial_gate_writer_identity_unverified');
        }
        if (config('database.financial_close_worker') === true) {
            throw new DomainException('financial_gate_close_worker_forbidden');
        }
        $runtime = config('database.financial_runtime_identity');
        $reviewIdentity = config('database.financial_review_worker_identity');
        $closeIdentity = config('database.financial_close_worker_identity');
        $identities = [$runtime, $reviewIdentity, $closeIdentity];
        if (! $review && count(array_filter($identities, static fn ($identity): bool =>
            $identity !== null && $identity !== '')) === 0 && app()->environment('testing')) {
            return 'unbound';
        }
        foreach ($identities as $identity) {
            if (! is_string($identity) || preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity) !== 1) {
                throw new DomainException('financial_gate_writer_identity_unverified');
            }
        }
        if (count(array_unique(array_map(static fn (string $identity): string =>
            explode('@', $identity, 2)[0], $identities))) !== 3) {
            throw new DomainException('financial_gate_writer_identity_unverified');
        }
        $report = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
        $role = $review ? 'review' : 'runtime';
        if ($report['observed_role'] !== $role || ($report[$role]['accepted'] ?? false) !== true
            || ($role === 'runtime' && (($report[$role]['close_control_write_isolated'] ?? false) !== true
                || ($report[$role]['review_document_write_isolated'] ?? false) !== true
                || ($report[$role]['authority_write_isolated'] ?? false) !== true
                || ($report[$role]['append_only_write_isolated'] ?? false) !== true))) {
            throw new DomainException('financial_gate_writer_identity_unverified');
        }
        return $role;
    }

    private function counter(mixed $raw): int
    {
        if (! is_int($raw) && ! is_string($raw)) {
            throw new DomainException('invalid_financial_counter');
        }
        $digits = (string) $raw;
        $max = (string) PHP_INT_MAX;
        if (! preg_match('/\A(?:0|[1-9][0-9]*)\z/', $digits)
            || strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new DomainException('invalid_financial_counter');
        }
        return (int) $digits;
    }
}
