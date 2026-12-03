<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\FinancialCarryTermsPolicy;
use App\Support\SignedMinor;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Read-only replay of independently reviewed persisted terms against cutoff
 * sources. A recorded reference/digest is not external document authentication.
 * No close authority, including on an empty inventory.
 */
final class FinancialCarryTermsEvidence
{
    public function __construct(private FinancialCarryTermsPolicy $policy) {}

    public function inspect(int $periodId, array $inventory): array
    {
        if (DB::transactionLevel() !== 1) throw new DomainException('carry_terms_evidence_requires_gate');
        DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->sole();
        $period = DB::table('financial_periods')->where('id', $periodId)
            ->where('scope_key', 'water')->lockForUpdate()->sole();
        if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()
            || now('Asia/Aden')->toDateString() < $period->next_on) {
            throw new DomainException('carry_terms_evidence_requires_cutoff');
        }
        $base = ['period_id' => $periodId, 'recorded_documents_matched' => false,
            'external_documents_verified' => false, 'actor_authority_verified' => false,
            'carry_evidence_verified' => false, 'closure_authorized' => false,
            'uncovered_sectors' => ['recoverable']];
        if (! app(FinancialCarryTermsProtection::class)->active()
            || ($inventory['recorded_sources_matched'] ?? false) !== true) {
            return $base + ['rows' => [], 'candidate_carries' => [], 'issues' => [
                ['code' => 'carry_terms_evidence_sources_or_guards_unverified']]];
        }
        $documents = DB::table('financial_carry_terms')->where('period_id', $periodId)
            ->orderBy('source_key')->lockForUpdate()->get()->keyBy('source_key');
        $reviews = DB::table('financial_carry_reviews')->where('period_id', $periodId)
            ->orderBy('proposal_id')->lockForUpdate()->get()->keyBy('proposal_id');
        $rows = $carries = $issues = [];
        foreach ($inventory['rows'] as $row) {
            $key = $row['row'];
            $doc = $documents->get($key);
            if (! $doc) {
                $issues[] = ['code' => 'carry_terms_document_missing', 'row' => $key];
                continue;
            }
            $documents->forget($key);
            $review = $reviews->get($doc->id);
            if (! $review) {
                $issues[] = ['code' => 'carry_terms_review_missing', 'row' => $key];
                continue;
            }
            $reviews->forget($doc->id);
            try {
                $proposal = json_decode($doc->proposal_json, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($proposal) || ! hash_equals($doc->proposal_hash, $this->policy->proposalHash($proposal))
                    || ($proposal['row'] ?? null) !== $doc->source_key
                    || ($proposal['amount_minor'] ?? null) !== SignedMinor::parseUnsigned($doc->amount_minor)
                    || ($proposal['responsible_user_id'] ?? null) !== (int) $doc->responsible_user_id
                    || ($proposal['proposed_by'] ?? null) !== (int) $doc->proposed_by
                    || ($proposal['proposed_on'] ?? null) !== $doc->proposed_on
                    || $review->proposal_hash !== $doc->proposal_hash) {
                    throw new DomainException('carry_terms_persisted_document_mismatch');
                }
                $proposed = $this->recorded($doc->recorded_at_utc, $doc->proposed_on, $period);
                $approved = $this->recorded($review->recorded_at_utc, $review->approved_on, $period);
                if ($approved < $proposed) throw new DomainException('carry_terms_recording_order');
                $expectedOwner = $row['source_identity']['sender_user_id']
                    ?? $row['source_identity']['collector_user_id'] ?? null;
                if ($expectedOwner !== null && $proposal['responsible_user_id'] !== $expectedOwner) {
                    throw new DomainException('carry_terms_responsible_source_mismatch');
                }
                $approval = ['proposal_hash' => $review->proposal_hash, 'approved_by' => (int) $review->approved_by,
                    'approved_on' => $review->approved_on];
                $check = $this->policy->inspect($row, $proposal, $approval, $period->next_on);
                if (! $check['document_terms_matched'] || $check['overdue_at_cutoff']) {
                    throw new DomainException($check['issues'][0]['code']);
                }
                $evidence = ['row' => $key, 'proposal_id' => (int) $doc->id,
                    'review_id' => (int) $review->id, 'proposal' => $proposal, 'approval' => $approval,
                    'proposed_at_utc' => $doc->recorded_at_utc, 'approved_at_utc' => $review->recorded_at_utc,
                    'terms_hash' => $check['terms_hash']];
                $hash = hash('sha256', json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $rows[] = $evidence + ['evidence_hash' => $hash];
                [$sector, $rowKey] = explode(':', $key, 2);
                $carries[] = ['id' => 'terms-'.$doc->id, 'sector' => $sector, 'row_key' => $rowKey,
                    'amount' => $row['amount_minor'], 'owner' => $proposal['responsible_user_id'],
                    'due_on' => $proposal['due_on'], 'evidence_hash' => $hash];
            } catch (DomainException|\JsonException|\InvalidArgumentException|\OverflowException $error) {
                $issues[] = ['code' => $error instanceof DomainException ? $error->getMessage() : 'carry_terms_document_invalid', 'row' => $key];
            }
        }
        // A document for a now-settled source requires an explicit disposition
        // trail; do not erase it or manufacture a zero-valued carry.
        foreach ($documents as $key => $doc) {
            $issues[] = ['code' => 'carry_terms_unmatched_document_requires_disposition', 'row' => $key];
            $reviews->forget($doc->id);
        }
        foreach ($reviews as $review) {
            $issues[] = ['code' => 'carry_terms_unmatched_review', 'review_id' => (int) $review->id];
        }
        $base['recorded_documents_matched'] = $issues === [];
        return $base + ['rows' => $rows, 'candidate_carries' => $carries, 'issues' => $issues];
    }

    private function recorded(string $value, string $date, object $period): DateTimeImmutable
    {
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (! $at || $at->format('Y-m-d H:i:s') !== $value
            || $at->setTimezone(new DateTimeZone('Asia/Aden'))->format('Y-m-d') !== $date
            || $date < $period->start_on || $date >= $period->next_on) {
            throw new DomainException('carry_terms_recording_cutoff');
        }
        return $at;
    }
}
