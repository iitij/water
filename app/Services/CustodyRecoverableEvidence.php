<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\CustodyRecoverablePolicy;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Replay recorded recognition candidates and actual settlements at cutoff.
 * The document remains an attestation, not proof of enforceability.
 */
final class CustodyRecoverableEvidence
{
    public function inspect(array $custody, string $start, string $next): array
    {
        if (DB::transactionLevel() !== 1) throw new DomainException('recoverable_evidence_requires_gate');
        $base = ['recorded_documents_matched' => false, 'entitlement_verified' => false,
            'recoverable_balance_verified' => false, 'closure_authorized' => false];
        if (! $custody['recorded_rollforward_verified'] || ! app(CustodyRecoverableProtection::class)->active()) {
            return $base + ['rows' => [], 'issues' => [['code' => 'recoverable_evidence_sources_unverified']]];
        }
        $until = (new DateTimeImmutable($next, new DateTimeZone('Asia/Aden')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $docs = DB::table('custody_recoverable_proposals')->where('recorded_at_utc', '<', $until)
            ->orderBy('cash_session_id')->lockForUpdate()->get()->keyBy('cash_session_id');
        $rows = $issues = [];
        foreach ($custody['rows'] as $row) {
            $id = $row['session_id'];
            $doc = $docs->get($id);
            if (! $doc) continue;
            $docs->forget($id);
            try {
                $approval = DB::table('custody_recoverable_approvals')->where('proposal_id', $doc->id)
                    ->where('recorded_at_utc', '<', $until)->lockForUpdate()->first();
                if (! $approval) throw new DomainException('recoverable_approval_missing');
                $rows[] = $this->replay($row, $doc, $approval, $start, $next);
            } catch (DomainException|\JsonException|\InvalidArgumentException|\OverflowException $error) {
                $issues[] = ['code' => $error instanceof DomainException ? $error->getMessage() : 'recoverable_document_invalid',
                    'session_id' => $id];
            }
        }
        foreach ($docs as $doc) {
            $issues[] = ['code' => 'recoverable_original_source_missing', 'session_id' => (int) $doc->cash_session_id];
        }
        $base['recorded_documents_matched'] = $issues === [];
        return $base + ['rows' => $rows, 'issues' => $issues,
            'candidate_opening_minor' => SignedMinor::sum(array_column($rows, 'opening_minor')),
            'candidate_movement_minor' => SignedMinor::sum(array_column($rows, 'movement_minor')),
            'candidate_closing_minor' => SignedMinor::sum(array_column($rows, 'closing_minor'))];
    }

    private function replay(array $row, object $doc, object $approval, string $start, string $next): array
    {
        $source = $row['source_evidence'];
        $recovery = $source['recovery_disposition'] ?? null;
        $loss = $source['loss_disposition'] ?? null;
        foreach (['loss_disposition', 'recovery_disposition', 'disposition_issue'] as $key) unset($source[$key]);
        $source['variance_disposition_verified'] = false;
        $p = json_decode($doc->proposal_json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($p) || ! hash_equals($doc->proposal_hash, hash('sha256', json_encode($p,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))
            || $approval->proposal_hash !== $doc->proposal_hash || (int) $approval->period_id !== (int) $doc->period_id
            || ($p['session_id'] ?? null) !== $row['session_id']
            || ($p['collector_id'] ?? null) !== $row['collector_id']
            || ($p['collector_id'] ?? null) !== (int) $doc->collector_id
            || ($p['count_approval_id'] ?? null) !== $row['approval_audit_id']
            || ($p['count_approval_id'] ?? null) !== (int) $doc->count_approval_id
            || ($p['shortage_minor'] ?? null) !== $source['shortage_minor']
            || ($p['original_source_hash'] ?? null) !== hash('sha256', json_encode($source, JSON_THROW_ON_ERROR))
            || ($p['remaining_minor'] ?? null) !== SignedMinor::parseUnsigned($doc->amount_minor)
            || ($p['proposed_by'] ?? null) !== (int) $doc->proposed_by
            || ($p['proposed_on'] ?? null) !== $doc->proposed_on
            || ! is_string($p['document_reference'] ?? null) || mb_strlen($p['document_reference']) < 3
            || mb_strlen($p['document_reference']) > 255) {
            throw new DomainException('recoverable_persisted_document_mismatch');
        }
        $period = DB::table('financial_periods')->where('scope_key', 'water')->where('id', $doc->period_id)
            ->lockForUpdate()->sole();
        $proposedAt = $this->recorded($doc->recorded_at_utc, $doc->proposed_on, $period);
        $approvedAt = $this->recorded($approval->recorded_at_utc, $approval->approved_on, $period);
        $count = DB::table('audit_events')->where('id', $row['approval_audit_id'])->lockForUpdate()->sole();
        $countAt = new DateTimeImmutable($count->occurred_at, new DateTimeZone('UTC'));
        $countOn = $countAt->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        if ($countAt > $proposedAt || $proposedAt > $approvedAt || ($p['count_on'] ?? null) !== $countOn) {
            throw new DomainException('recoverable_recording_order');
        }
        $events = $before = $after = [];
        $prior = $p['prior_recovery'] ?? null;
        $priorItems = $prior['recoveries'] ?? ($prior === null ? [] : [$prior]);
        $actual = $recovery['recoveries'] ?? ($recovery === null ? [] : [$recovery]);
        // Prior recovery must be the exact verified prefix. Equality of
        // second-resolution timestamps alone cannot determine event order.
        if (array_slice($actual, 0, count($priorItems)) !== $priorItems) {
            throw new DomainException('recoverable_prior_recovery_changed');
        }
        $priorTotal = 0;
        foreach ($actual as $i => $item) {
            $r = DB::table('custody_shortage_recoveries')->where('id', $item['recovery_id'])->lockForUpdate()->sole();
            $op = DB::table('financial_posting_operations')->where('operation_uuid', $r->operation_uuid)->lockForUpdate()->sole();
            $at = new DateTimeImmutable($op->recorded_at_utc, new DateTimeZone('UTC'));
            $event = ['source' => 'recovery:'.$r->id, 'kind' => 'cash_recovery',
                'minor' => $item['recovered_minor'], 'treasury_minor' => $item['recovered_minor'],
                'effective_on' => $item['effective_on'], 'session_id' => $row['session_id'],
                'collector_id' => $row['collector_id'], 'proposed_by' => (int) $r->proposed_by,
                'approved_by' => (int) $r->approved_by, 'evidence_hash' => $item['posting_hash']];
            if ($i < count($priorItems)) {
                // The document stores seconds, but the posting registry stores
                // microseconds. Its exact, independently reconstructed prefix
                // binds prior recoveries even within the recorded proposal second.
                if ($at >= $proposedAt->modify('+1 second')) {
                    throw new DomainException('recoverable_prior_recovery_changed');
                }
                $priorTotal = SignedMinor::add($priorTotal, $item['recovered_minor']);
                $before[] = $event;
            } else {
                // A recovery outside the explicit prefix must be strictly
                // after the entire approval second; do not guess its order.
                if ($at < $approvedAt->modify('+1 second')) {
                    throw new DomainException('recoverable_settlement_order_unverified');
                }
                $after[] = $event;
            }
        }
        if (SignedMinor::subtract($source['shortage_minor'], $priorTotal) !== $p['remaining_minor']) {
            throw new DomainException('recoverable_prior_recovery_changed');
        }
        $events = $before;
        $events[] = ['source' => 'recognize:'.$doc->id, 'kind' => 'recognize_receivable',
            'minor' => $p['remaining_minor'], 'treasury_minor' => 0, 'effective_on' => $approval->approved_on,
            'session_id' => $row['session_id'], 'collector_id' => $row['collector_id'],
            'proposed_by' => $p['proposed_by'], 'approved_by' => (int) $approval->approved_by,
            'evidence_hash' => $doc->proposal_hash, 'due_on' => $p['due_on'], 'entitlement_hash' => $p['entitlement_hash']];
        array_push($events, ...$after);
        if ($loss !== null) {
            $decision = DB::table('audit_events')->where('id', $loss['decision_id'])->lockForUpdate()->sole();
            $data = json_decode($decision->after, true, 512, JSON_THROW_ON_ERROR);
            if (new DateTimeImmutable($decision->occurred_at, new DateTimeZone('UTC')) < $approvedAt->modify('+1 second')) {
                throw new DomainException('recoverable_settlement_order_unverified');
            }
            $events[] = ['source' => 'loss:'.$row['session_id'], 'kind' => 'confirmed_loss',
                'minor' => $loss['confirmed_loss_minor'], 'treasury_minor' => 0, 'effective_on' => $loss['approved_on'],
                'session_id' => $row['session_id'], 'collector_id' => $row['collector_id'],
                'proposed_by' => $data['proposed_by'], 'approved_by' => (int) $decision->actor_user_id,
                'evidence_hash' => $loss['evidence_hash']];
        }
        $result = app(CustodyRecoverablePolicy::class)->reconcile($row['session_id'], $row['collector_id'],
            $source['shortage_minor'], $countOn, $start, $next, $events);
        return $result + ['proposal_id' => (int) $doc->id, 'approval_id' => (int) $approval->id,
            'recorded_recognition_document_matched' => true];
    }

    private function recorded(string $value, string $date, object $period): DateTimeImmutable
    {
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (! $at || $at->format('Y-m-d H:i:s') !== $value
            || $at->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d') !== $date
            || $date < $period->start_on || $date >= $period->next_on) {
            throw new DomainException('recoverable_document_cutoff');
        }
        return $at;
    }
}
