<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\CashHandover;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Transaction;
use App\Support\CashCustodyAmounts as Cash;
use App\Support\DecimalDomain;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Cutoff evidence for distinct transit, physical custody and held liabilities.
 * No inferred predecessor, historical repair, due date or close authority.
 */
final class FinancialOutstandingPeriodEvidence
{
    private array $checkedPeriods = [];
    private ?DateTimeImmutable $prospectiveAt = null;

    public function __construct(private FinancialPostingRegistry $registry,
        private TreasuryTransferEvidence $transfers,
        private TreasuryCustodyEvidence $custody,
        private FinancialHeldLiabilityPeriodDiagnostic $held) {}

    public function inspect(int $periodId): array
    {
        if (DB::transactionLevel() <= 0) throw new DomainException('outstanding_period_requires_gate');
        $this->checkedPeriods = [];
        $this->registry->verifyPeriod('water', $periodId);
        $period = DB::table('financial_periods')->where('scope_key', 'water')->where('id', $periodId)->lockForUpdate()->sole();
        $start = $period->start_on;
        $next = $period->next_on;
        $base = ['period_id' => $periodId, 'period_ended' => now('Asia/Aden')->toDateString() >= $next,
            'carry_evidence_verified' => false, 'closure_authorized' => false];
        if (! $base['period_ended']) return $base + ['transit' => null, 'custody' => null, 'liability' => null];
        if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('outstanding_period_issuance_lock');
        }
        $transit = $this->transit($start, $next);
        $custody = $this->custody($start, $next);
        $held = $this->held->inspect($periodId);
        $totals = $held['totals'];
        $liability = ['rows' => $held['rows'],
            'identified_minor' => $totals['recorded_closing_identified_minor'],
            'unidentified_minor' => $totals['recorded_closing_unidentified_minor'],
            'pending_payout_subset_minor' => $totals['recorded_closing_pending_payout_minor'],
            'closing_minor' => SignedMinor::add($totals['recorded_closing_identified_minor'],
                $totals['recorded_closing_unidentified_minor']),
            'recorded_rollforward_verified' => $held['registered_held_subledger_rollforward_verified'],
            'all_liabilities_verified' => false];
        $variance = $this->varianceExposure($custody, $start);
        return $base + ['transit' => $transit, 'custody' => $custody, 'liability' => $liability,
            'variance_exposure' => $variance,
            'recoverable_recognition' => $this->recoverableRecognition($custody, $variance),
            'recoverable_document_evidence' => app(CustodyRecoverableEvidence::class)->inspect($custody, $start, $next),
            'carry_source_inventory' => $this->carrySourceInventory($transit, $custody, $liability),
            'adjacent_carry' => $this->adjacentCarry($period, $transit, $custody, $held, $variance)];
    }


    /** Read one outstanding transit source in the current open writer gate.
     * No user-supplied amount, identity or source digest is accepted.
     */
    public function prospectiveTransitCarry(int $transferId, DateTimeImmutable $now): array
    {
        $context = FinancialWriteGate::currentContext();
        $today = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        if ($transferId <= 0 || $context['scope'] !== 'water' || $context['effective_on'] !== $today
            || ! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('carry_transit_requires_current_gate');
        }
        $this->checkedPeriods = [];
        $period = DB::table('financial_periods')->where('id', $context['period_id'])
            ->where('scope_key', 'water')->lockForUpdate()->sole();
        $transfer = DB::table('treasury_transfers')->where('id', $transferId)->lockForUpdate()->first();
        if (! $transfer || $transfer->dispatched_on > $today
            || DB::table('treasury_transfer_receipts')->where('treasury_transfer_id', $transferId)->lockForUpdate()->first()) {
            throw new DomainException('carry_transit_not_outstanding');
        }
        $dispatch = DB::table('treasury_postings')->where('treasury_transfer_id', $transferId)->lockForUpdate()->first();
        if (! $dispatch) throw new DomainException('transit_dispatch_missing');
        $leg = $this->transfers->leg((int) $dispatch->id);
        $hash = $this->registered($dispatch, $leg);
        $operation = DB::table('financial_posting_events as e')
            ->join('financial_posting_operations as o', 'o.operation_uuid', '=', 'e.operation_uuid')
            ->where('e.scope_key', 'water')->where('e.source_type', $leg['source_type'])
            ->where('e.source_id', $leg['source_id'])->where('e.leg', $leg['leg'])
            ->select('o.recorded_at_utc')->lockForUpdate()->sole();
        if (new DateTimeImmutable($operation->recorded_at_utc, new DateTimeZone('UTC')) > $now) {
            throw new DomainException('carry_transit_source_not_yet_recorded');
        }
        $amount = SignedMinor::parseUnsigned($transfer->amount_minor);
        $opening = $transfer->dispatched_on < $period->start_on ? $amount : 0;
        // Match the exact period-end row representation if nothing changes.
        $row = ['transfer_id' => $transferId, 'from_account_id' => (int) $transfer->from_account_id,
            'to_account_id' => (int) $transfer->to_account_id, 'sender_id' => (int) $transfer->dispatched_by,
            'opening_minor' => $opening, 'dispatched_minor' => $opening === 0 ? $amount : 0,
            'received_minor' => 0, 'closing_minor' => $amount, 'dispatch_hash' => $hash,
            'receipt_hash' => null, 'dispatch_posting_id' => (int) $dispatch->id, 'receipt_posting_id' => null];
        return ['row' => 'transit:'.$transferId, 'amount_minor' => $amount,
            'source_identity' => ['sender_user_id' => $row['sender_id'], 'from_account_id' => $row['from_account_id'],
                'to_account_id' => $row['to_account_id']],
            'source_hash' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR))];
    }


    /** Bounded prospective custody evidence: independently counted, variance-free
     * physical cash only. Exceptional surplus/shortage dispositions are not
     * implicitly certified. Reconstruct the same row as the cutoff diagnostic.
     */
    public function prospectiveCustodyCarry(int $sessionId, DateTimeImmutable $now): array
    {
        $context = FinancialWriteGate::currentContext();
        $local = $now->setTimezone(new DateTimeZone('Asia/Aden'));
        $today = $local->format('Y-m-d');
        if ($sessionId <= 0 || $context['scope'] !== 'water' || $context['effective_on'] !== $today
            || ! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('carry_custody_requires_current_gate');
        }
        $period = DB::table('financial_periods')->where('id', $context['period_id'])
            ->where('scope_key', 'water')->lockForUpdate()->sole();
        $session = CashSession::query()->lockForUpdate()->find($sessionId);
        if (! $session || ! $session->isApproved() || $session->settlement_basis !== 'physical_cash'
            || ! $session->getRawOriginal('approved_at')) {
            throw new DomainException('carry_custody_not_outstanding');
        }
        $approved = new DateTimeImmutable($session->getRawOriginal('approved_at'), new DateTimeZone('UTC'));
        if ($approved > $now || $session->session_date->toDateString() > $today) {
            throw new DomainException('carry_custody_not_yet_recorded');
        }
        if (Cash::stored($session->getRawOriginal('variance_amount'), $session->getConnection()->getDriverName(),
                signed: true) !== 0) {
            throw new DomainException('carry_custody_variance_requires_proof');
        }
        $audit = AuditEvent::query()->where('event', 'cash_session.approved')->where('entity_type', CashSession::class)
            ->where('entity_id', (string) $sessionId)->lockForUpdate()->get();
        if ($audit->count() !== 1 || new DateTimeImmutable($audit[0]->getRawOriginal('occurred_at'), new DateTimeZone('UTC')) > $now) {
            throw new DomainException('carry_custody_not_yet_recorded');
        }
        // Reject future handovers rather than silently ignoring inconsistent
        // current source state. Same-day registry recording is checked below.
        foreach (CashHandover::query()->where('cash_session_id', $sessionId)->lockForUpdate()->get() as $handover) {
            if ($handover->received_on->toDateString() > $today) {
                throw new DomainException('carry_custody_not_yet_recorded');
            }
        }
        $this->checkedPeriods = [];
        $this->prospectiveAt = $now;
        try {
            $section = $this->custody($period->start_on, $local->modify('+1 day')->format('Y-m-d'), $sessionId);
        } finally {
            $this->prospectiveAt = null;
        }
        if (! $section['recorded_rollforward_verified']) {
            throw new DomainException($section['issues'][0]['code']);
        }
        $row = $section['rows'][0] ?? null;
        if ($row === null || $row['closing_minor'] <= 0) {
            throw new DomainException('carry_custody_not_outstanding');
        }
        return ['row' => 'custody:'.$sessionId, 'amount_minor' => $row['closing_minor'],
            'source_identity' => ['collector_user_id' => $row['collector_id']],
            'source_hash' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR))];
    }

    /** Resolve a positive held-liability row from the registered subledger.
     * The creditor identity is not a staff user ID. Staff responsibility is
     * explicitly designated in the separate independently reviewed terms.
     */
    public function prospectiveLiabilityCarry(string $key, DateTimeImmutable $now): array
    {
        $context = FinancialWriteGate::currentContext();
        $today = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        if ($context['scope'] !== 'water' || $context['effective_on'] !== $today
            || ! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('carry_liability_requires_current_gate');
        }
        if (! preg_match('/\Aliability:(?:lot-[1-9][0-9]*|assignment-[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\z/', $key)) {
            throw new DomainException('carry_liability_source_invalid');
        }
        $held = $this->held->inspect($context['period_id'], $now);
        $empty = ['rows' => [], 'recorded_rollforward_verified' => true];
        $inventory = $this->carrySourceInventory($empty, $empty, [
            'rows' => $held['rows'], 'recorded_rollforward_verified' => $held['registered_held_subledger_rollforward_verified'],
        ]);
        foreach ($inventory['rows'] as $row) {
            if ($row['row'] === $key) return $row;
        }
        throw new DomainException('carry_liability_not_outstanding');
    }

    /**
     * Enumerate positive outstanding balances from registered cutoff sources.
     * Source identities are typed: a subscriber or treasury account is not
     * an actor ID. A cutoff date is not evidence of a contractual due date.
     */
    private function carrySourceInventory(array $transit, array $custody, array $liability): array
    {
        $base = ['recorded_sources_matched' => false, 'due_dates_verified' => false,
            'carry_evidence_verified' => false, 'closure_authorized' => false,
            'uncovered_sectors' => ['recoverable']];
        foreach (['transit' => $transit, 'custody' => $custody, 'liability' => $liability] as $sector => $section) {
            if ($section['recorded_rollforward_verified'] !== true) {
                return $base + ['rows' => [], 'rows_hash' => null,
                    'issues' => [['code' => 'carry_source_section_unverified', 'sector' => $sector]]];
            }
        }
        $rows = $issues = [];
        $hash = static fn (array $source): string => hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
        $add = static function (string $sector, string $key, int $amount, array $identity, string $sourceHash)
            use (&$rows, &$issues): void {
            if ($amount === 0) return;
            $id = $sector.':'.$key;
            if ($amount < 0 || isset($rows[$id]) || min($identity) <= 0) {
                throw new DomainException('carry_source_identity_or_amount_invalid');
            }
            $rows[$id] = ['row' => $id, 'amount_minor' => $amount, 'source_identity' => $identity,
                'source_hash' => $sourceHash, 'due_on' => null, 'due_date_evidence_hash' => null];
            $issues[] = ['code' => 'carry_due_date_source_missing', 'row' => $id];
        };
        foreach ($transit['rows'] as $row) {
            $add('transit', (string) $row['transfer_id'], $row['closing_minor'],
                ['sender_user_id' => $row['sender_id'], 'from_account_id' => $row['from_account_id'],
                    'to_account_id' => $row['to_account_id']], $hash($row));
        }
        foreach ($custody['rows'] as $row) {
            $add('custody', (string) $row['session_id'], $row['closing_minor'],
                ['collector_user_id' => $row['collector_id']], $hash($row));
        }
        foreach ($liability['rows'] as $lot) {
            $add('liability', 'lot-'.$lot['liability_id'], $lot['recorded_closing_unidentified_minor'],
                ['treasury_account_id' => $lot['account_id']], $hash($lot));
            foreach ($lot['owners'] as $owner) {
                $add('liability', 'assignment-'.$owner['assignment_uuid'], $owner['recorded_closing_minor'],
                    ['liability_id' => $lot['liability_id'], 'treasury_account_id' => $lot['account_id'],
                        'subscriber_id' => $owner['subscriber_id']],
                    $hash(['liability_id' => $lot['liability_id'], 'account_id' => $lot['account_id'], 'owner' => $owner]));
            }
        }
        ksort($rows, SORT_STRING);
        usort($issues, static fn (array $a, array $b): int => strcmp($a['row'], $b['row']));
        $rows = array_values($rows);
        $base['recorded_sources_matched'] = true;
        return $base + ['rows' => $rows, 'rows_hash' => $hash($rows), 'issues' => $issues];
    }

    /** Recovery writers record actual cash and loss decisions only. A proposal,
     * shortage or partial recovery does not itself recognize a debtor asset.
     * Never certify zero recoverable balance or adopt an unsupported opening.
     */
    private function recoverableRecognition(array $custody, array $variance): array
    {
        $rows = [];
        foreach ($variance['rows'] as $row) {
            if ($row['shortage_minor'] === 0) continue;
            $rows[] = ['session_id' => $row['session_id'], 'collector_id' => $row['collector_id'],
                'opening_unresolved_minor' => $row['opening_unresolved_shortage_minor'],
                'new_shortage_minor' => $row['new_shortage_minor'],
                'cash_recovered_minor' => $row['recovered_minor'],
                'confirmed_loss_minor' => $row['confirmed_loss_minor'],
                'unresolved_minor' => $row['unresolved_shortage_minor'],
                'recognized_receivable_minor' => null];
        }
        return ['policy' => 'cash_recovery_and_confirmed_loss_only',
            'recorded_shortage_rollforward_verified' => $custody['recorded_rollforward_verified'],
            'rows' => $rows, 'unresolved_shortage_minor' => $variance['unresolved_shortage_minor'],
            'recoverable_recognition_supported' => false, 'recoverable_balance_verified' => false,
            'closure_authorized' => false];
    }

    private function varianceExposure(array $custody, string $start): array
    {
        // Expose gross unresolved variances separately. A count shortage is
        // not by itself an enforceable receivable, and a liquidity restriction
        // is not a second liability. Never net a shortage against a surplus.
        $variance = ['opening_unresolved_shortage_minor' => 0, 'new_shortage_minor' => 0,
            'unresolved_shortage_minor' => 0, 'confirmed_loss_minor' => 0, 'recovered_minor' => 0, 'unallocated_surplus_minor' => 0,
            'surplus_liquidity_reserve_minor' => 0, 'rows' => [], 'settlement_coverage_verified' => false];
        foreach ($custody['rows'] as $row) {
            $source = $row['source_evidence'];
            if ($source['variance_minor'] === 0) continue;
            $disposition = $source['surplus_disposition'] ?? null;
            $shortage = $source['shortage_minor'];
            $surplus = $disposition['unallocated_minor'] ?? $source['surplus_minor'];
            $reserved = $disposition['liquidity_reserve']['reserved_minor'] ?? 0;
            $loss = $source['loss_disposition'] ?? null;
            $recovery = $source['recovery_disposition'] ?? null;
            $priorLoss = $loss !== null && $loss['approved_on'] < $start;
            $priorRecovered = $recovered = 0;
            foreach ($recovery['recoveries'] ?? ($recovery === null ? [] : [$recovery]) as $installment) {
                if ($installment['effective_on'] < $start) {
                    $priorRecovered = SignedMinor::add($priorRecovered, $installment['recovered_minor']);
                } else {
                    $recovered = SignedMinor::add($recovered, $installment['recovered_minor']);
                }
            }
            $shortageOpening = $row['approval_before_period']
                ? SignedMinor::subtract(SignedMinor::subtract($shortage, $priorRecovered),
                    $priorLoss ? $loss['confirmed_loss_minor'] : 0) : 0;
            $shortageNew = $row['approval_before_period'] ? 0 : $shortage;
            $classified = $loss !== null && ! $priorLoss ? $loss['confirmed_loss_minor'] : 0;
            $remaining = SignedMinor::subtract(SignedMinor::subtract(SignedMinor::add($shortageOpening, $shortageNew), $classified), $recovered);
            if (min($shortageOpening, $shortageNew, $classified, $recovered, $remaining) < 0) {
                throw new DomainException('custody_shortage_rollforward_mismatch');
            }
            $variance['recovered_minor'] = SignedMinor::add($variance['recovered_minor'], $recovered);
            $variance['confirmed_loss_minor'] = SignedMinor::add($variance['confirmed_loss_minor'], $classified);
            $variance['opening_unresolved_shortage_minor'] = SignedMinor::add($variance['opening_unresolved_shortage_minor'], $shortageOpening);
            $variance['new_shortage_minor'] = SignedMinor::add($variance['new_shortage_minor'], $shortageNew);
            $variance['unresolved_shortage_minor'] = SignedMinor::add($variance['unresolved_shortage_minor'], $remaining);
            $variance['unallocated_surplus_minor'] = SignedMinor::add($variance['unallocated_surplus_minor'], $surplus);
            $variance['surplus_liquidity_reserve_minor'] = SignedMinor::add($variance['surplus_liquidity_reserve_minor'], $reserved);
            $variance['rows'][] = ['session_id' => $row['session_id'], 'collector_id' => $row['collector_id'],
                'shortage_minor' => $shortage, 'opening_unresolved_shortage_minor' => $shortageOpening,
                'new_shortage_minor' => $shortageNew, 'confirmed_loss_minor' => $classified, 'recovered_minor' => $recovered,
                'unresolved_shortage_minor' => $remaining, 'unallocated_surplus_minor' => $surplus,
                'reserved_liquidity_minor' => $reserved, 'recoverable_recognized' => false];
        }
        if (SignedMinor::subtract(SignedMinor::add($variance['opening_unresolved_shortage_minor'], $variance['new_shortage_minor']),
            SignedMinor::add($variance['confirmed_loss_minor'], $variance['recovered_minor'])) !== $variance['unresolved_shortage_minor']) {
            throw new DomainException('custody_shortage_rollforward_mismatch');
        }
        return $variance;
    }

    /** Compare independently reconstructed cutoffs, by source and owner.
     * This is not proof of legal due dates, a root opening, or a close journal. */
    private function adjacentCarry(object $period, array $transit, array $custody, array $held, array $variance): array
    {
        $prior = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('next_on', $period->start_on)->lockForUpdate()->get();
        $base = ['predecessor_period_id' => null, 'recorded_adjacent_rollforward_verified' => false,
            'matched_sources' => 0, 'matched_shortage_sources' => 0, 'prior_source_hash' => null, 'closure_authorized' => false];
        if ($prior->count() !== 1) {
            return $base + ['issues' => [['code' => 'outstanding_adjacent_period_missing_or_ambiguous']]];
        }
        $p = $prior->first();
        $base['predecessor_period_id'] = (int) $p->id;
        $oldTransit = $this->transit($p->start_on, $p->next_on);
        $oldCustody = $this->custody($p->start_on, $p->next_on);
        $oldHeld = $this->held->inspect((int) $p->id);
        $oldVariance = $this->varianceExposure($oldCustody, $p->start_on);
        $issues = [];
        foreach (['transit' => [$oldTransit, $transit], 'custody' => [$oldCustody, $custody]] as $sector => [$before, $after]) {
            if (! $before['recorded_rollforward_verified'] || ! $after['recorded_rollforward_verified']) {
                $issues[] = ['code' => 'outstanding_adjacent_sector_unverified', 'sector' => $sector];
            }
        }
        // Flatten only distinct financial balances. Pending payout authority
        // is checked separately as a subset, never added to liability totals.
        $flatten = static function (array $transit, array $custody, array $held, bool $opening): array {
            $rows = [];
            $field = $opening ? 'opening_minor' : 'closing_minor';
            foreach ($transit['rows'] as $r) {
                $rows['transit:'.$r['transfer_id']] = [
                    'minor' => $r[$field], 'owner' => [$r['sender_id'], $r['from_account_id'], $r['to_account_id']]];
            }
            foreach ($custody['rows'] as $r) {
                $rows['custody:'.$r['session_id']] = ['minor' => $r[$field], 'owner' => [$r['collector_id']]];
            }
            $prefix = $opening ? 'recorded_opening_' : 'recorded_closing_';
            foreach ($held['rows'] as $r) {
                $rows['liability:lot-'.$r['liability_id']] = [
                    'minor' => $r[$prefix.'unidentified_minor'], 'owner' => [$r['account_id']]];
                foreach ($r['owners'] as $owner) {
                    $key = $owner['assignment_uuid'];
                    $identity = [$r['liability_id'], $r['account_id'], $owner['subscriber_id']];
                    $rows['liability:assignment-'.$key] = ['minor' => $owner[$prefix.'minor'], 'owner' => $identity];
                    $rows['payout_subset:'.$key] = [
                        'minor' => $owner[$prefix.'pending_payout_minor'], 'owner' => $identity];
                }
            }
            ksort($rows, SORT_STRING);
            return $rows;
        };
        $before = $flatten($oldTransit, $oldCustody, $oldHeld, false);
        $after = $flatten($transit, $custody, $held, true);
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if (($old['minor'] ?? 0) !== ($new['minor'] ?? 0)
                || ($old !== null && $new !== null && $old['owner'] !== $new['owner'])) {
                $issues[] = ['code' => 'outstanding_adjacent_source_mismatch', 'row' => $key];
            } elseif (($old['minor'] ?? 0) > 0) {
                $base['matched_sources']++;
            }
        }
        // Unresolved count shortages are tracked as exposure, not booked
        // receivables or physical cash. Compare each session independently.
        $shortages = static function (array $variance, bool $opening): array {
            $result = [];
            foreach ($variance['rows'] as $r) {
                if ($r['shortage_minor'] === 0) continue;
                $result[$r['session_id']] = [
                    'minor' => $r[$opening ? 'opening_unresolved_shortage_minor' : 'unresolved_shortage_minor'],
                    'collector_id' => $r['collector_id'], 'original_minor' => $r['shortage_minor']];
            }
            ksort($result, SORT_NUMERIC);
            return $result;
        };
        $oldShortages = $shortages($oldVariance, false);
        $newShortages = $shortages($variance, true);
        foreach (array_unique(array_merge(array_keys($oldShortages), array_keys($newShortages))) as $id) {
            $old = $oldShortages[$id] ?? null;
            $new = $newShortages[$id] ?? null;
            if (($old['minor'] ?? 0) !== ($new['minor'] ?? 0)
                || ($old !== null && $new !== null
                    && ($old['collector_id'] !== $new['collector_id'] || $old['original_minor'] !== $new['original_minor']))) {
                $issues[] = ['code' => 'outstanding_adjacent_shortage_mismatch', 'session_id' => $id];
            } elseif (($old['minor'] ?? 0) > 0) {
                $base['matched_shortage_sources']++;
            }
        }
        if ($issues === []) {
            $base['recorded_adjacent_rollforward_verified'] = true;
            // A fully settled, zero-balance physical source can disappear
            // from the active period inventory. Bind its exact previous
            // cutoff source bytes before permitting structural retirement.
            $retired = [];
            foreach (['transit' => [$oldTransit, 'transfer_id'], 'custody' => [$oldCustody, 'session_id']] as $sector => [$section, $field]) {
                foreach ($section['rows'] as $row) {
                    $key = $sector.':'.$row[$field];
                    if ($row['closing_minor'] === 0 && ! isset($after[$key])) {
                        $retired[$key] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
                    }
                }
            }
            ksort($retired, SORT_STRING);
            $base['retired_zero_source_hashes'] = $retired;
            $base['prior_source_hash'] = hash('sha256', json_encode([
                'period_id' => (int) $p->id, 'transit' => $oldTransit, 'custody' => $oldCustody,
                'held' => $oldHeld, 'variance_exposure' => $oldVariance], JSON_THROW_ON_ERROR));
        }
        return $base + ['issues' => $issues];
    }

    private function registered(object $posting, array $leg): string
    {
        return $this->registeredLeg($posting->effective_on, $leg);
    }

    private function registeredLeg(string $date, array $leg): string
    {
        $event = DB::table('financial_posting_events as e')
            ->join('financial_posting_operations as o', 'o.operation_uuid', '=', 'e.operation_uuid')
            ->where('e.scope_key', 'water')->where('e.source_type', $leg['source_type'])
            ->where('e.source_id', $leg['source_id'])->where('e.leg', $leg['leg'])
            ->select('e.*', 'o.period_id', 'o.effective_on', 'o.recorded_at_utc')->lockForUpdate()->first();
        if (! $event || $event->effective_on !== $date
            || SignedMinor::parse($event->amount_minor) !== $leg['amount_minor']
            || $event->currency !== $leg['currency'] || ! hash_equals($leg['source_hash'], $event->source_hash)) {
            throw new DomainException('outstanding_source_unregistered');
        }
        $id = (int) $event->period_id;
        $sourcePeriod = DB::table('financial_periods')->where('scope_key', 'water')->where('id', $id)->lockForUpdate()->sole();
        $end = (new DateTimeImmutable($sourcePeriod->next_on, new DateTimeZone('Asia/Aden')))
            ->setTimezone(new DateTimeZone('UTC'));
        if (new DateTimeImmutable($event->recorded_at_utc, new DateTimeZone('UTC')) >= $end) {
            // A late recorded operation cannot retrospectively establish the
            // original physical custody/transit cutoff. Explicit review needed.
            throw new DomainException('outstanding_source_recorded_after_cutoff');
        }
        if ($this->prospectiveAt !== null
            && new DateTimeImmutable($event->recorded_at_utc, new DateTimeZone('UTC')) > $this->prospectiveAt) {
            throw new DomainException('carry_custody_not_yet_recorded');
        }
        if (! isset($this->checkedPeriods[$id])) {
            $this->registry->verifyPeriod('water', $id);
            $this->checkedPeriods[$id] = true;
        }
        return $event->source_hash;
    }

    private function transit(string $start, string $next): array
    {
        $rows = $issues = [];
        foreach (DB::table('treasury_transfers')->where('dispatched_on', '<', $next)
            ->orderBy('id')->lockForUpdate()->get() as $transfer) {
            $id = (int) $transfer->id;
            $receipt = DB::table('treasury_transfer_receipts')->where('treasury_transfer_id', $id)->lockForUpdate()->first();
            if ($receipt && $receipt->received_on < $start && $transfer->dispatched_on < $start) continue;
            try {
                $dispatch = DB::table('treasury_postings')->where('treasury_transfer_id', $id)->lockForUpdate()->first();
                if (! $dispatch) throw new DomainException('transit_dispatch_missing');
                $hash = $this->registered($dispatch, $this->transfers->leg((int) $dispatch->id));
                $amount = SignedMinor::parseUnsigned($transfer->amount_minor);
                $received = $receipt && $receipt->received_on < $next;
                $receiptHash = null;
                $receiptPostingId = null;
                if ($received) {
                    $posting = DB::table('treasury_postings')->where('treasury_transfer_receipt_id', $receipt->id)->lockForUpdate()->first();
                    if (! $posting) throw new DomainException('transit_receipt_missing');
                    $receiptHash = $this->registered($posting, $this->transfers->leg((int) $posting->id));
                    $receiptPostingId = (int) $posting->id;
                }
                $opening = $transfer->dispatched_on < $start ? $amount : 0;
                $sent = $opening === 0 ? $amount : 0;
                $arrived = $received ? $amount : 0;
                $closing = SignedMinor::subtract(SignedMinor::add($opening, $sent), $arrived);
                $rows[] = ['transfer_id' => $id, 'from_account_id' => (int) $transfer->from_account_id,
                    'to_account_id' => (int) $transfer->to_account_id, 'sender_id' => (int) $transfer->dispatched_by,
                    'opening_minor' => $opening, 'dispatched_minor' => $sent, 'received_minor' => $arrived,
                    'closing_minor' => $closing, 'dispatch_hash' => $hash, 'receipt_hash' => $receiptHash,
                    'dispatch_posting_id' => (int) $dispatch->id, 'receipt_posting_id' => $receiptPostingId];
            } catch (DomainException $error) {
                $issues[] = ['code' => $error->getMessage(), 'transfer_id' => $id];
            }
        }
        return $this->section($rows, $issues);
    }

    private function custody(string $start, string $next, ?int $sessionId = null): array
    {
        $rows = $issues = [];
        $zone = new DateTimeZone('Asia/Aden');
        $utc = new DateTimeZone('UTC');
        $from = (new DateTimeImmutable($start, $zone))->setTimezone($utc)->format('Y-m-d H:i:s');
        $until = (new DateTimeImmutable($next, $zone))->setTimezone($utc)->format('Y-m-d H:i:s');
        foreach (CashSession::query()->where('session_date', '<', $next)
            ->when($sessionId !== null, fn ($query) => $query->where('id', $sessionId))
            ->orderBy('id')->lockForUpdate()->get() as $session) {
            $id = (int) $session->id;
            $driver = $session->getConnection()->getDriverName();
            $handovers = CashHandover::query()->where('cash_session_id', $id)->orderBy('id')->lockForUpdate()->get();
            $priorReceived = 0;
            foreach ($handovers as $handover) {
                if ($handover->received_on->toDateString() < $start) {
                    $priorReceived = SignedMinor::add($priorReceived, Cash::positiveStored(
                        $handover->getRawOriginal('amount'), $driver, DecimalDomain::D14));
                }
            }
            try {
                $approved = $session->getRawOriginal('approved_at');
                $closed = $session->getRawOriginal('closed_at');
                if (! $session->isApproved() || $session->settlement_basis !== 'physical_cash'
                    || ! $approved || ! $closed || $approved >= $until || $closed > $approved
                    || (int) $session->approved_by <= 0 || (int) $session->approved_by === (int) $session->user_id) {
                    throw new DomainException('custody_period_independent_count_missing');
                }
                $target = Cash::stored($session->getRawOriginal('counted_amount'), $driver, DecimalDomain::D14);
                if ($approved < $from && $priorReceived === $target
                    && Cash::stored($session->getRawOriginal('variance_amount'), $driver, signed: true) === 0) continue;
                $audits = AuditEvent::query()->where('event', 'cash_session.approved')->where('entity_type', CashSession::class)
                    ->where('entity_id', (string) $id)->lockForUpdate()->get();
                if ($audits->count() !== 1 || (int) $audits[0]->actor_user_id !== (int) $session->approved_by
                    || ($audits[0]->after['counted_amount'] ?? null) !== SignedMinor::decimal($target)
                    || ($audits[0]->after['state'] ?? null) !== CashSession::STATE_APPROVED
                    || $audits[0]->getRawOriginal('occurred_at') >= $until) {
                    throw new DomainException('custody_period_approval_unverified');
                }
                $source = $this->sessionSources($session, $audits[0], $target, $next);
                $received = 0;
                $hashes = $periodHandovers = [];
                foreach ($handovers as $handover) {
                    $date = $handover->received_on->toDateString();
                    if ($date >= $next) continue;
                    $posting = DB::table('treasury_postings')->where('cash_handover_id', $handover->id)->lockForUpdate()->first();
                    if (! $posting) throw new DomainException('custody_period_handover_unposted');
                    $hashes[] = $this->registered($posting, $this->custody->leg((int) $posting->id));
                    if ($date >= $start) {
                        $periodHandovers[] = ['kind' => 'cash_handover', 'posting_id' => (int) $posting->id,
                            'account_id' => (int) $posting->treasury_account_id,
                            'amount_minor' => Cash::positiveStored($handover->getRawOriginal('amount'), $driver, DecimalDomain::D14),
                            'source_hash' => end($hashes)];
                    }
                    if ($date >= $start) $received = SignedMinor::add($received, Cash::positiveStored(
                        $handover->getRawOriginal('amount'), $driver, DecimalDomain::D14));
                }
                $opening = $approved < $from ? SignedMinor::subtract($target, $priorReceived) : 0;
                $recognized = $approved < $from ? 0 : $target;
                if ($approved >= $from && $priorReceived !== 0) throw new DomainException('custody_period_date_conflict');
                $closing = SignedMinor::subtract(SignedMinor::add($opening, $recognized), $received);
                if (min($opening, $closing) < 0) throw new DomainException('custody_period_conservation');
                if ($source['variance_minor'] > 0) {
                    $source['surplus_disposition'] = $this->surplusDisposition($session, $audits[0],
                        $handovers, $source['variance_minor'], $target, $next);
                    $source['variance_disposition_verified'] =
                        $source['surplus_disposition']['unallocated_minor'] === 0;
                }
                if ($source['variance_minor'] < 0) {
                    // A rejected settlement cannot erase an independently
                    // reconstructed shortage. Retain its gross exposure and
                    // mark the failed disposition explicitly.
                    try {
                        $recovery = $this->recoveryDisposition($session, $audits[0], $source, $next);
                        $loss = app(CustodyShortageLossDecision::class)
                            ->verifiedThrough($session, $audits[0], $source['shortage_minor'], $next, $recovery);
                        $source['loss_disposition'] = $loss;
                        $source['recovery_disposition'] = $recovery;
                        $source['variance_disposition_verified'] = $loss !== null
                            || ($recovery !== null && $recovery['recovered_minor'] === $source['shortage_minor']);
                    } catch (DomainException $error) {
                        $source['loss_disposition'] = null;
                        $source['recovery_disposition'] = null;
                        $source['variance_disposition_verified'] = false;
                        $source['disposition_issue'] = $error->getMessage();
                        $issues[] = ['code' => $error->getMessage(), 'session_id' => $id];
                    }
                }
                $rows[] = ['session_id' => $id, 'collector_id' => (int) $session->user_id,
                    'approval_audit_id' => (int) $audits[0]->id, 'approval_before_period' => $approved < $from,
                    'opening_minor' => $opening,
                    'recognized_counted_minor' => $recognized, 'received_minor' => $received,
                    'closing_minor' => $closing, 'handover_hashes' => $hashes, 'period_handovers' => $periodHandovers,
                    'collection_coverage_verified' => true, 'source_evidence' => $source];
            } catch (DomainException $error) {
                $issues[] = ['code' => $error->getMessage(), 'session_id' => $id];
            }
        }
        return $this->section($rows, $issues) + ['all_count_variances_resolved' => $issues === [] && ! array_filter($rows,
            fn ($row) => ! $row['source_evidence']['variance_disposition_verified'])];
    }


    /** Recovery is a new treasury inflow, not a change to counted custody. */
    private function recoveryDisposition(CashSession $session, AuditEvent $approval, array $source, string $next): ?array
    {
        $rows = DB::table('custody_shortage_recoveries')->where('cash_session_id', $session->id)
            ->where('effective_on', '<', $next)->orderBy('effective_on')->orderBy('id')->lockForUpdate()->get();
        if ($rows->isEmpty()) return null;
        $recoveries = [];
        $total = 0;
        foreach ($rows as $r) {
        $proposal = AuditEvent::query()->where('id', $r->proposal_id)->lockForUpdate()->first();
        $posting = DB::table('treasury_postings')->where('id', $r->treasury_posting_id)->lockForUpdate()->first();
        $p = $proposal?->after;
        $sourceHash = hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
        if (! $posting || ! is_array($p) || (int) $r->count_approval_id !== (int) $approval->id
            || ($p['original_source_hash'] ?? null) !== $sourceHash
            || SignedMinor::parseUnsigned($r->amount_minor) > $source['shortage_minor']) {
            throw new DomainException('shortage_recovery_source_changed');
        }
        $leg = app(CustodyShortageRecoveryWriter::class)->leg((int) $posting->id);
        $hash = $this->registered($posting, $leg);
        $op = DB::table('financial_posting_operations')->where('operation_uuid', $r->operation_uuid)->lockForUpdate()->first();
        $event = DB::table('financial_posting_events')->where('scope_key', 'water')
            ->where('source_type', 'treasury_posting')->where('source_id', (string) $posting->id)
            ->where('leg', 'treasury')->lockForUpdate()->first();
        if (! $op || ! $event || $event->operation_uuid !== $r->operation_uuid
            || $op->effective_on !== $r->effective_on || $leg['amount_minor'] !== SignedMinor::parseUnsigned($r->amount_minor)) {
            throw new DomainException('shortage_recovery_registry_mismatch');
        }
        $total = SignedMinor::add($total, $leg['amount_minor']);
        if ($total > $source['shortage_minor']) throw new DomainException('shortage_recovery_amount_invalid');
        $recoveries[] = ['recovery_id' => (int) $r->id, 'effective_on' => $r->effective_on,
            'recovered_minor' => $leg['amount_minor'], 'posting_hash' => $hash];
        }
        if (count($recoveries) === 1) return $recoveries[0];
        return ['effective_on' => $recoveries[count($recoveries) - 1]['effective_on'],
            'recovered_minor' => $total, 'recoveries' => $recoveries,
            'posting_hash' => hash('sha256', json_encode($recoveries, JSON_THROW_ON_ERROR))];
    }

    /** For a gated residual loss decision, reconstruct the already posted
     * recovery independently rather than trusting its stored amount alone. */
    /** Rebuild residual shortage before any candidate recognition document.
     * Pending settlements and confirmed loss decisions cannot be silently
     * reclassified. Only actual registered recoveries reduce the amount.
     */
    public function prospectiveRecoverableSource(CashSession $session, DateTimeImmutable $now): array
    {
        $context = FinancialWriteGate::currentContext();
        $local = $now->setTimezone(new DateTimeZone('Asia/Aden'));
        if ($context['scope'] !== 'water' || $context['effective_on'] !== $local->format('Y-m-d')
            || ! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('recoverable_requires_current_gate');
        }
        $id = (int) $session->id;
        if (AuditEvent::query()->where('entity_type', 'custody_shortage_loss')
            ->where('entity_id', (string) $id)->lockForUpdate()->first()) {
            throw new DomainException('recoverable_loss_conflict');
        }
        foreach (CustodyShortageRecoveryProposal::forSession($id)->lockForUpdate()->get() as $proposal) {
            if (! DB::table('custody_shortage_recoveries')->where('proposal_id', $proposal->id)->lockForUpdate()->first()) {
                throw new DomainException('recoverable_pending_recovery');
            }
        }
        $next = $local->modify('+1 day')->format('Y-m-d');
        $this->prospectiveAt = $now;
        try {
            $source = $this->verifiedShortageSource($session, $next);
            $approval = AuditEvent::query()->where('id', $source['count_approval_id'])->lockForUpdate()->sole();
            foreach ([$session->getRawOriginal('approved_at'), $approval->getRawOriginal('occurred_at')] as $at) {
                if (! is_string($at) || new DateTimeImmutable($at, new DateTimeZone('UTC')) > $now) {
                    throw new DomainException('recoverable_count_not_yet_recorded');
                }
            }
            $recovery = $this->verifiedPriorRecovery($session, $next);
            foreach (DB::table('custody_shortage_recoveries')->where('cash_session_id', $id)->lockForUpdate()->get() as $item) {
                if ($item->effective_on >= $next) throw new DomainException('recoverable_recovery_not_yet_recorded');
            }
            $remaining = SignedMinor::subtract($source['shortage_minor'], $recovery['recovered_minor'] ?? 0);
            if ($remaining <= 0) throw new DomainException('recoverable_no_remaining_shortage');
            return $source + ['prior_recovery' => $recovery, 'remaining_minor' => $remaining,
                'count_on' => (new DateTimeImmutable($approval->getRawOriginal('occurred_at'), new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d')];
        } finally {
            $this->prospectiveAt = null;
        }
    }

    public function verifiedPriorRecovery(CashSession $session, string $next): ?array
    {
        FinancialWriteGate::currentContext();
        $this->verifiedShortageSource($session, $next);
        $approval = AuditEvent::query()->where('event', 'cash_session.approved')
            ->where('entity_type', CashSession::class)->where('entity_id', (string) $session->id)
            ->lockForUpdate()->sole();
        $counted = Cash::stored($session->getRawOriginal('counted_amount'),
            $session->getConnection()->getDriverName(), DecimalDomain::D14);
        return $this->recoveryDisposition($session, $approval,
            $this->sessionSources($session, $approval, $counted, $next), $next);
    }

    /** Revalidate the original cash-only till, including funded opening and
     * ordinary pre-close voids. Unsupported settlements remain explicit
     * blockers; an approved count alone is not collection coverage.
     */
    /** Reuse actual registered collection/funding evidence before any new
     * recovery proposal. The caller must hold the scope and issuance locks. */
    public function verifiedShortageSource(CashSession $session, string $next): array
    {
        if (DB::transactionLevel() <= 0) throw new DomainException('outstanding_period_requires_gate');
        FinancialWriteGate::currentContext();
        $this->checkedPeriods = [];
        $id = (int) $session->id;
        $driver = $session->getConnection()->getDriverName();
        $until = (new DateTimeImmutable($next, new DateTimeZone('Asia/Aden')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $approved = $session->getRawOriginal('approved_at');
        $closed = $session->getRawOriginal('closed_at');
        if (! $session->isApproved() || $session->settlement_basis !== 'physical_cash'
            || ! $approved || ! $closed || $approved >= $until || $closed > $approved
            || (int) $session->approved_by <= 0 || (int) $session->approved_by === (int) $session->user_id) {
            throw new DomainException('custody_period_independent_count_missing');
        }
        $counted = Cash::stored($session->getRawOriginal('counted_amount'), $driver, DecimalDomain::D14);
        $audits = AuditEvent::query()->where('event', 'cash_session.approved')->where('entity_type', CashSession::class)
            ->where('entity_id', (string) $id)->lockForUpdate()->get();
        if ($audits->count() !== 1 || (int) $audits[0]->actor_user_id !== (int) $session->approved_by
            || ($audits[0]->after['counted_amount'] ?? null) !== SignedMinor::decimal($counted)
            || ($audits[0]->after['state'] ?? null) !== CashSession::STATE_APPROVED
            || $audits[0]->getRawOriginal('occurred_at') >= $until) {
            throw new DomainException('custody_period_approval_unverified');
        }
        $source = $this->sessionSources($session, $audits[0], $counted, $next);
        if ($source['shortage_minor'] <= 0) throw new DomainException('shortage_recovery_no_shortage');
        return ['session_id' => $id, 'collector_id' => (int) $session->user_id,
            'count_approval_id' => (int) $audits[0]->id, 'shortage_minor' => $source['shortage_minor'],
            'original_source_hash' => hash('sha256', json_encode($source, JSON_THROW_ON_ERROR))];
    }

    private function sessionSources(CashSession $session, AuditEvent $approval, int $counted, string $next): array
    {
        $id = (int) $session->id;
        $driver = $session->getConnection()->getDriverName();
        $expected = Cash::stored($session->getRawOriginal('expected_amount'), $driver, nullable: true);
        $variance = Cash::stored($session->getRawOriginal('variance_amount'), $driver, signed: true, nullable: true);
        $opening = Cash::stored($session->getRawOriginal('opening_amount'), $driver);
        if (! Cash::consistent($counted, $expected, $variance)
            || ($approval->after['expected_amount'] ?? null) !== SignedMinor::decimal($expected)
            || ($approval->after['variance_amount'] ?? null) !== SignedMinor::decimal($variance)) {
            throw new DomainException('custody_period_count_sources_mismatch');
        }
        // Only an approved allocation of already-counted cash consumes
        // original till surplus. Pending/rejected claims and independently
        // settled receipts outside the till are not changes to its count.
        // Their document, audit and posting proof is reconciled separately
        // by FinancialCollectionPeriodEvidence at the accounting cutoff.
        $unsupportedLateAllocation = $variance <= 0 && DB::table('late_receipt_reviews')
            ->where('cash_session_id', $id)->where('status', 'approved')
            ->where(fn ($query) => $query->whereNull('settlement_method')
                ->orWhereNotIn('settlement_method', ['separate_handover', 'verified_non_cash']))
            ->lockForUpdate()->first();
        if (DB::table('closed_cash_corrections')->where('cash_session_id', $id)->lockForUpdate()->first()
            || $unsupportedLateAllocation) {
            throw new DomainException('custody_period_special_settlement_requires_proof');
        }
        $fundings = DB::table('cash_session_fundings')->where('cash_session_id', $id)->lockForUpdate()->get();
        if ($fundings->count() !== ($opening > 0 ? 1 : 0)) {
            throw new DomainException('custody_period_funding_unverified');
        }
        $fundingHash = null;
        if ($opening > 0) {
            $fund = $fundings->first();
            $posting = DB::table('treasury_postings')->where('cash_session_funding_id', $fund->id)->lockForUpdate()->first();
            if (! $posting || $fund->issued_on >= $next) throw new DomainException('custody_period_funding_unverified');
            $leg = app(TreasuryOpeningFundingEvidence::class)->funding((int) $posting->id, $fund->issued_on);
            if ($leg['amount_minor'] !== -$opening) throw new DomainException('custody_period_funding_unverified');
            $fundingHash = $this->registered($posting, $leg);
        }
        $total = $opening;
        $collections = $voids = 0;
        $hashes = [];
        $zone = new DateTimeZone('Asia/Aden');
        $utc = new DateTimeZone('UTC');
        $closed = new DateTimeImmutable($session->getRawOriginal('closed_at'), $utc);
        foreach (Payment::withTrashed()->where('cash_session_id', $id)->orderBy('id')->lockForUpdate()->get() as $payment) {
            $date = $payment->payment_date->toDateString();
            if ($payment->trashed() || $payment->hasPendingVoidRequest() || $payment->payment_method !== 'cash'
                || (int) $payment->user_id !== (int) $session->user_id
                || $date < $session->session_date->toDateString() || $date > $closed->setTimezone($zone)->format('Y-m-d')
                || $date >= $next) {
                throw new DomainException('custody_period_collection_unverified');
            }
            $entries = Transaction::withTrashed()->where('reference_type', Payment::class)
                ->where('reference_id', $payment->id)->where('type', 'payment')->lockForUpdate()->get();
            if ($entries->count() !== 1) throw new DomainException('custody_period_collection_unverified');
            $leg = app(FinancialLedgerEvidence::class)->leg((int) $entries[0]->id);
            $hashes[] = $this->registeredLeg($date, $leg);
            $collections = SignedMinor::add($collections, $leg['amount_minor']);
            if ($payment->isVoided()) {
                $void = new DateTimeImmutable($payment->getRawOriginal('voided_at'), $utc);
                if (! in_array($payment->voided_via, ['gated', 'approval'], true) || $void > $closed
                    || $void->setTimezone($zone)->format('Y-m-d') < $date) {
                    throw new DomainException('custody_period_void_unverified');
                }
                $reversals = Transaction::withTrashed()->where('reference_type', Payment::class)
                    ->where('reference_id', $payment->id)->where('type', 'payment_reversal')->lockForUpdate()->get();
                if ($reversals->count() !== 1) throw new DomainException('custody_period_void_unverified');
                $reverse = app(FinancialLedgerEvidence::class)->leg((int) $reversals[0]->id);
                if ($reverse['amount_minor'] !== -$leg['amount_minor']) throw new DomainException('custody_period_void_unverified');
                $hashes[] = $this->registeredLeg($void->setTimezone($zone)->format('Y-m-d'), $reverse);
                $voids = SignedMinor::add($voids, $leg['amount_minor']);
            }
        }
        $total = SignedMinor::add($total, SignedMinor::subtract($collections, $voids));
        if ($total !== $expected) throw new DomainException('custody_period_count_sources_mismatch');
        return ['funding_minor' => $opening, 'gross_collections_minor' => $collections, 'voided_minor' => $voids,
            'expected_minor' => $expected, 'variance_minor' => $variance,
            'shortage_minor' => $variance < 0 ? SignedMinor::negate($variance) : 0,
            'surplus_minor' => max(0, $variance), 'funding_hash' => $fundingHash, 'collection_hashes' => $hashes,
            'variance_disposition_verified' => $variance === 0];
    }

    /** Surplus attribution changes ownership, not the physical cash total.
     * A conservative reserve remains a restriction on liquidity, not an
     * additional liability once the same cash has been attributed.
     */
    private function surplusDisposition(CashSession $session, AuditEvent $approval, iterable $handovers,
        int $variance, int $counted, string $next): array
    {
        $allocation = app(GatedCountedCashWriter::class)->verifySessionThrough((int) $session->id, $next);
        if ($allocation['capacity_minor'] !== $variance) throw new DomainException('custody_period_surplus_capacity_mismatch');
        $received = [];
        foreach ($handovers as $handover) {
            if ($handover->received_on->toDateString() < $next) $received[] = $handover;
        }
        $reserve = null;
        if ($received !== []) {
            if (count($received) !== 1) throw new DomainException('custody_period_surplus_handover_mismatch');
            $handover = $received[0];
            $posting = DB::table('treasury_postings')->where('cash_handover_id', $handover->id)->lockForUpdate()->sole();
            $audit = AuditEvent::query()->where('event', 'financial.handover_surplus_reserved')
                ->where('entity_type', CashHandover::class)->where('entity_id', (string) $handover->id)
                ->lockForUpdate()->first();
            $until = (new DateTimeImmutable($next, new DateTimeZone('Asia/Aden')))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            if (! $audit || $audit->getRawOriginal('occurred_at') >= $until
                || ($audit->after['approval_id'] ?? null) !== (int) $approval->id
                || ($audit->after['reserved_minor'] ?? null) !== $variance
                || SignedMinor::parse($posting->amount_minor) !== $counted
                || app(HandoverSurplusReservation::class)->forAccount((int) $posting->treasury_account_id) < $variance) {
                throw new DomainException('custody_period_surplus_reserve_unverified');
            }
            $reserve = ['account_id' => (int) $posting->treasury_account_id,
                'handover_id' => (int) $handover->id, 'audit_id' => (int) $audit->id, 'reserved_minor' => $variance];
        }
        return ['capacity_minor' => $variance, 'allocated_minor' => $allocation['allocated_minor'],
            'unallocated_minor' => $allocation['unallocated_minor'], 'allocations' => $allocation['allocations'],
            'liquidity_reserve' => $reserve, 'new_cash_movement' => false, 'reserve_release_authorized' => false];
    }

    private function section(array $rows, array $issues): array
    {
        return ['recorded_rollforward_verified' => $issues === [],
            'rows' => $rows, 'issues' => $issues,
            'recorded_closing_minor' => SignedMinor::sum(array_column($rows, 'closing_minor')),
            'independent_opening_verified' => false, 'carry_evidence_verified' => false];
    }
}
