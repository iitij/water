<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\FinancialCarryTermsPolicy;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Bounded staging writer for transit, variance-free physical custody and held liabilities.
 * The original class name and transit entry point are retained for compatibility.
 * Document reference/digest is an attestation, not independent validation
 * of an external document. Never grants close authority.
 */
final class FinancialTransitCarryTermsWriter
{
    public function __construct(private FinancialCarryTermsPolicy $policy,
        private FinancialOutstandingPeriodEvidence $sources) {}

    public function propose(User $actor, int $transferId, string $dueOn, string $reference, string $documentHash): array
    {
        return $this->proposeFor($actor, 'transit', $transferId, $dueOn, $reference, $documentHash);
    }

    public function proposeCustody(User $actor, int $sessionId, string $dueOn, string $reference, string $documentHash): array
    {
        return $this->proposeFor($actor, 'custody', $sessionId, $dueOn, $reference, $documentHash);
    }

    public function proposeLiability(User $actor, string $sourceKey, int $responsibleUserId,
        string $dueOn, string $reference, string $documentHash): array
    {
        return $this->proposeFor($actor, 'liability', $sourceKey, $dueOn, $reference, $documentHash, $responsibleUserId);
    }

    private function proposeFor(User $actor, string $sector, int|string $sourceId, string $dueOn, string $reference,
        string $documentHash, ?int $designatedUser = null): array
    {
        return $this->execute($actor, function (User $actor, array $context, DateTimeImmutable $now, object $period)
            use ($sector, $sourceId, $dueOn, $reference, $documentHash, $designatedUser): array {
            $row = $this->source($sector, $sourceId, $now);
            $owner = $this->lockedResponsible($row, $designatedUser);
            if ($owner->isDisabled()) throw new DomainException('carry_terms_responsible_user_disabled');
            $proposal = $this->policy->proposal($row, (int) $owner->id, $dueOn, $reference,
                $documentHash, (int) $actor->id, $context['effective_on']);
            $hash = $this->policy->proposalHash($proposal);
            $existing = DB::table('financial_carry_terms')->where('period_id', $period->id)
                ->where('source_key', $row['row'])->lockForUpdate()->first();
            if ($existing) {
                if ($this->decode($existing) !== $proposal) throw new DomainException('carry_terms_proposal_conflict');
                return ['created' => false, 'proposal_id' => (int) $existing->id,
                    'proposal_hash' => $hash, 'closure_authorized' => false];
            }
            $id = DB::table('financial_carry_terms')->insertGetId([
                'period_id' => $period->id, 'source_key' => $row['row'], 'amount_minor' => $row['amount_minor'],
                'proposal_hash' => $hash, 'proposal_json' => json_encode($proposal,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'responsible_user_id' => $owner->id, 'proposed_by' => $actor->id,
                'proposed_on' => $context['effective_on'], 'recorded_at_utc' => $this->utc($now),
            ]);
            return ['created' => true, 'proposal_id' => (int) $id,
                'proposal_hash' => $hash, 'closure_authorized' => false];
        });
    }

    public function approve(User $actor, int $proposalId, string $expectedHash): array
    {
        return $this->execute($actor, function (User $actor, array $context, DateTimeImmutable $now, object $period)
            use ($proposalId, $expectedHash): array {
            $stored = DB::table('financial_carry_terms')->where('id', $proposalId)
                ->where('period_id', $period->id)->lockForUpdate()->first();
            if (! $stored || ! hash_equals($stored->proposal_hash, $expectedHash)) {
                throw new DomainException('carry_terms_proposal_missing_or_changed');
            }
            $proposal = $this->decode($stored);
            if (str_starts_with($proposal['row'], 'liability:')) {
                $row = $this->source('liability', $proposal['row'], $now);
                $owner = $this->lockedResponsible($row, $proposal['responsible_user_id']);
            } elseif (preg_match('/\A(transit|custody):([1-9][0-9]*)\z/', $proposal['row'], $match)) {
                $row = $this->source($match[1], SignedMinor::parseUnsigned($match[2]), $now);
                $owner = $this->lockedResponsible($row, null);
            } else {
                throw new DomainException('carry_terms_unsupported_source');
            }
            if ($proposal['responsible_user_id'] !== (int) $owner->id) {
                throw new DomainException('carry_terms_source_changed');
            }
            $approval = ['proposal_hash' => $expectedHash, 'approved_by' => (int) $actor->id,
                'approved_on' => $context['effective_on']];
            $check = $this->policy->inspect($row, $proposal, $approval, $period->next_on);
            if (! $check['document_terms_matched']) throw new DomainException($check['issues'][0]['code']);
            if ($check['overdue_at_cutoff']) throw new DomainException('carry_terms_overdue_requires_disposition');
            $existing = DB::table('financial_carry_reviews')->where('proposal_id', $proposalId)->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->approved_by !== (int) $actor->id || $existing->approved_on !== $approval['approved_on']
                    || $existing->proposal_hash !== $expectedHash || (int) $existing->period_id !== (int) $period->id) {
                    throw new DomainException('carry_terms_review_conflict');
                }
                return ['created' => false, 'review_id' => (int) $existing->id, 'closure_authorized' => false];
            }
            $id = DB::table('financial_carry_reviews')->insertGetId([
                'period_id' => $period->id, 'proposal_id' => $proposalId, 'proposal_hash' => $expectedHash,
                'approved_by' => $actor->id, 'approved_on' => $context['effective_on'], 'recorded_at_utc' => $this->utc($now),
            ]);
            return ['created' => true, 'review_id' => (int) $id, 'closure_authorized' => false];
        });
    }

    private function source(string $sector, int|string $id, DateTimeImmutable $now): array
    {
        return match ($sector) {
            'transit' => $this->sources->prospectiveTransitCarry($id, $now),
            'custody' => $this->sources->prospectiveCustodyCarry($id, $now),
            'liability' => $this->sources->prospectiveLiabilityCarry($id, $now),
            default => throw new DomainException('carry_terms_unsupported_source'),
        };
    }

    private function lockedResponsible(array $row, ?int $designatedUser): User
    {
        $sector = explode(':', $row['row'], 2)[0];
        $id = match ($sector) {
            'transit' => $row['source_identity']['sender_user_id'],
            'custody' => $row['source_identity']['collector_user_id'],
            'liability' => $designatedUser ?? 0,
            default => throw new DomainException('carry_terms_unsupported_source'),
        };
        if ($id <= 0) throw new DomainException('carry_terms_responsible_user_required');
        $owner = User::query()->lockForUpdate()->find($id);
        if (! $owner || $owner->isDisabled()) throw new DomainException('carry_terms_responsible_user_disabled');
        if ($sector === 'liability') {
            $owner->setRelation('roles', $owner->roles()->lockForUpdate()->get());
            if (! $owner->hasRole('super_admin')) throw new DomainException('carry_terms_liability_responsible_unauthorized');
        }
        return $owner;
    }

    private function execute(User $actor, callable $action): array
    {
        CompletedCashRefundRequest::authenticated($actor);
        abort_unless(app()->environment(['testing', 'staging']), 503);
        $boundary = app(FinancialReviewExecutionBoundary::class);
        $connection = $boundary->enter();
        $now = now()->toDateTimeImmutable();
        $date = $now->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d');
        return app(FinancialWriteGate::class)->withinOpenPeriod('water', $date, $now,
            function (array $context) use ($actor, $now, $action, $boundary, $connection): array {
                $boundary->assertLocked($connection);
                if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()
                    || ! app(FinancialCarryTermsProtection::class)->active()) {
                    throw new DomainException('carry_terms_protection_required');
                }
                $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
                CompletedCashRefundRequest::authenticated($actor);
                $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
                app(TreasuryRegisterService::class)->authorize($actor);
                $period = DB::table('financial_periods')->where('id', $context['period_id'])->lockForUpdate()->sole();
                $result = $action($actor, $context, $now, $period);
                $boundary->assertLocked($connection);
                return $result;
            });
    }

    private function decode(object $stored): array
    {
        $proposal = json_decode($stored->proposal_json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($proposal) || ! hash_equals($stored->proposal_hash, $this->policy->proposalHash($proposal))
            || ($proposal['row'] ?? null) !== $stored->source_key
            || ($proposal['amount_minor'] ?? null) !== SignedMinor::parseUnsigned($stored->amount_minor)
            || ($proposal['responsible_user_id'] ?? null) !== (int) $stored->responsible_user_id
            || ($proposal['proposed_by'] ?? null) !== (int) $stored->proposed_by
            || ($proposal['proposed_on'] ?? null) !== $stored->proposed_on) {
            throw new DomainException('carry_terms_persisted_proposal_mismatch');
        }
        return $proposal;
    }

    private function utc(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
