<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\User;
use App\Support\CustodyRecoverablePolicy;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Staging-only candidate recognition documents.
 * Neither a document hash nor a review establishes legal entitlement by itself.
 * No cash posting, subscriber posting or close authority is granted here.
 */
final class CustodyRecoverableWriter
{
    public function propose(User $actor, int $sessionId, string $dueOn, string $reference, string $entitlementHash): array
    {
        $reference = trim($reference);
        $due = DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn, new DateTimeZone('Asia/Aden'));
        if (! $due || $due->format('Y-m-d') !== $dueOn || mb_strlen($reference) < 3
            || mb_strlen($reference) > 255 || ! preg_match('/\A[0-9a-f]{64}\z/', $entitlementHash)) {
            throw new DomainException('recoverable_document_input');
        }
        return $this->execute($actor, $sessionId, function ($actor, $source, $context, $now)
            use ($dueOn, $reference, $entitlementHash): array {
            $payload = $source + ['proposed_by' => (int) $actor->id, 'proposed_on' => $context['effective_on'],
                'due_on' => $dueOn, 'document_reference' => $reference, 'entitlement_hash' => $entitlementHash];
            $json = $this->canonical($payload);
            $hash = hash('sha256', $json);
            $old = DB::table('custody_recoverable_proposals')->where('cash_session_id', $source['session_id'])
                ->lockForUpdate()->first();
            if ($old) {
                if ($this->decode($old) !== $payload || (int) $old->period_id !== $context['period_id']) {
                    throw new DomainException('recoverable_proposal_conflict');
                }
                return ['created' => false, 'proposal_id' => (int) $old->id, 'proposal_hash' => $hash,
                    'amount_minor' => $source['remaining_minor'], 'closure_authorized' => false];
            }
            $id = DB::table('custody_recoverable_proposals')->insertGetId([
                'period_id' => $context['period_id'], 'cash_session_id' => $source['session_id'],
                'count_approval_id' => $source['count_approval_id'], 'collector_id' => $source['collector_id'],
                'proposed_by' => $actor->id, 'amount_minor' => $source['remaining_minor'],
                'proposal_hash' => $hash, 'proposal_json' => $json, 'proposed_on' => $context['effective_on'],
                'recorded_at_utc' => $this->utc($now),
            ]);
            return ['created' => true, 'proposal_id' => (int) $id, 'proposal_hash' => $hash,
                'amount_minor' => $source['remaining_minor'], 'closure_authorized' => false];
        });
    }

    public function approve(User $actor, int $sessionId, string $expectedHash): array
    {
        return $this->execute($actor, $sessionId, function ($actor, $source, $context, $now) use ($expectedHash): array {
            $doc = DB::table('custody_recoverable_proposals')->where('cash_session_id', $source['session_id'])
                ->lockForUpdate()->first();
            if (! $doc || ! hash_equals($doc->proposal_hash, $expectedHash)
                || (int) $doc->period_id !== $context['period_id']) {
                throw new DomainException('recoverable_proposal_missing_or_changed');
            }
            $payload = $this->decode($doc);
            foreach ($source as $key => $value) {
                if (($payload[$key] ?? null) !== $value) throw new DomainException('recoverable_source_changed');
            }
            if ($payload['proposed_by'] === (int) $actor->id) throw new DomainException('recoverable_review_independence');
            if (new DateTimeImmutable($doc->recorded_at_utc, new DateTimeZone('UTC')) > $now) {
                throw new DomainException('recoverable_proposal_not_yet_recorded');
            }
            $period = DB::table('financial_periods')->where('id', $context['period_id'])->lockForUpdate()->sole();
            $events = [];
            foreach ($source['prior_recovery']['recoveries'] ?? ($source['prior_recovery'] === null ? [] : [$source['prior_recovery']]) as $recovery) {
                $r = DB::table('custody_shortage_recoveries')->where('id', $recovery['recovery_id'])->lockForUpdate()->sole();
                $events[] = ['source' => 'recovery:'.$r->id, 'kind' => 'cash_recovery', 'minor' => $recovery['recovered_minor'],
                    'treasury_minor' => $recovery['recovered_minor'], 'effective_on' => $recovery['effective_on'],
                    'session_id' => $source['session_id'], 'collector_id' => $source['collector_id'],
                    'proposed_by' => (int) $r->proposed_by, 'approved_by' => (int) $r->approved_by,
                    'evidence_hash' => $recovery['posting_hash']];
            }
            $events[] = ['source' => 'recognize:'.$doc->id, 'kind' => 'recognize_receivable', 'minor' => $source['remaining_minor'],
                'treasury_minor' => 0, 'effective_on' => $context['effective_on'], 'session_id' => $source['session_id'],
                'collector_id' => $source['collector_id'], 'proposed_by' => $payload['proposed_by'],
                'approved_by' => (int) $actor->id, 'evidence_hash' => $expectedHash, 'due_on' => $payload['due_on'],
                'entitlement_hash' => $payload['entitlement_hash']];
            $candidate = app(CustodyRecoverablePolicy::class)->reconcile($source['session_id'], $source['collector_id'],
                $source['shortage_minor'], $source['count_on'], $period->start_on, $period->next_on, $events);
            $old = DB::table('custody_recoverable_approvals')->where('proposal_id', $doc->id)->lockForUpdate()->first();
            if ($old && ((int) $old->approved_by !== (int) $actor->id || $old->proposal_hash !== $expectedHash
                || $old->approved_on !== $context['effective_on'] || (int) $old->period_id !== $context['period_id'])) {
                throw new DomainException('recoverable_review_conflict');
            }
            $id = $old?->id ?? DB::table('custody_recoverable_approvals')->insertGetId([
                'period_id' => $context['period_id'], 'proposal_id' => $doc->id,
                'approved_by' => $actor->id, 'proposal_hash' => $expectedHash, 'approved_on' => $context['effective_on'],
                'recorded_at_utc' => $this->utc($now),
            ]);
            return ['created' => $old === null, 'approval_id' => (int) $id, 'candidate' => $candidate,
                'financial_recognition_authorized' => false, 'closure_authorized' => false];
        });
    }

    private function execute(User $actor, int $sessionId, callable $action): array
    {
        CompletedCashRefundRequest::authenticated($actor);
        abort_unless(app()->environment(['testing', 'staging']), 503);
        $boundary = app(FinancialReviewExecutionBoundary::class);
        $connection = $boundary->enter();
        $now = now()->toDateTimeImmutable();
        $date = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        return app(FinancialWriteGate::class)->withinOpenPeriod('water', $date, $now,
            function (array $context) use ($actor, $sessionId, $action, $now, $boundary, $connection): array {
                $boundary->assertLocked($connection);
                if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()
                    || ! app(CustodyRecoverableProtection::class)->active()
                    || ! app(CustodyShortageDecisionProtection::class)->active()
                    || ! app(CustodyShortagePeriodProtection::class)->active()
                    || ! app(CustodyShortageRecoveryProtection::class)->active()
                    || ! app(CustodyShortageRecoveryProposalProtection::class)->active()) {
                    throw new DomainException('recoverable_protection_required');
                }
                $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
                CompletedCashRefundRequest::authenticated($actor);
                $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
                app(TreasuryRegisterService::class)->authorize($actor);
                $session = CashSession::query()->lockForUpdate()->findOrFail($sessionId);
                if ((int) $session->user_id === (int) $actor->id) throw new DomainException('recoverable_collector_independence');
                $source = app(FinancialOutstandingPeriodEvidence::class)->prospectiveRecoverableSource($session, $now);
                $result = $action($actor, $source, $context, $now);
                $boundary->assertLocked($connection);
                return $result;
            });
    }

    private function decode(object $doc): array
    {
        $p = json_decode($doc->proposal_json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($p) || ! hash_equals($doc->proposal_hash, hash('sha256', $this->canonical($p)))
            || ($p['session_id'] ?? null) !== (int) $doc->cash_session_id
            || ($p['count_approval_id'] ?? null) !== (int) $doc->count_approval_id
            || ($p['collector_id'] ?? null) !== (int) $doc->collector_id
            || ($p['proposed_by'] ?? null) !== (int) $doc->proposed_by
            || ($p['proposed_on'] ?? null) !== $doc->proposed_on
            || ($p['remaining_minor'] ?? null) !== SignedMinor::parseUnsigned($doc->amount_minor)) {
            throw new DomainException('recoverable_persisted_document_mismatch');
        }
        return $p;
    }

    private function canonical(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function utc(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
