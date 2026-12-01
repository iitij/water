<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\DecimalDomain;
use App\Support\MoneyBoundary;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Reconstruct the signed document from database facts, never request-supplied
 * source data. Call inside the issuer or executor transaction, before effects.
 * This service does not issue a permit and does not authorize posting by itself. */
final class CollectionSettlementDocument
{
    public function locked(User $actor, string $kind, int $id, int $destination, ?int $lineId,
        string $day, string $reference, ?string $bankReference, string $evidence, ?int $verifierConnection = null): array
    {
        if (DB::transactionLevel() !== 1 || ! DB::connection()->getPdo()->inTransaction()
            || ! in_array($kind, ['claim', 'late_bank', 'late_cash', 'already_counted'], true)) {
            throw new DomainException('settlement_document_context');
        }
        if ($verifierConnection !== null) {
            app(RefundSourcePermitIssuer::class)->assertLocked($verifierConnection);
        } else {
            FinancialWriteGate::currentContext();
        }
        $reference = mb_strtoupper(trim($reference));
        $bankReference = $bankReference === null ? null : mb_strtoupper(trim($bankReference));
        $evidence = trim($evidence);
        if (mb_strlen($evidence) < 10 || mb_strlen($evidence) > 2000
            || ($kind === 'late_bank' && $reference === $bankReference)) {
            throw new DomainException('settlement_document_input');
        }
        $scope = DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->first();
        $period = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('start_on', '<=', $day)->where('next_on', '>', $day)->lockForUpdate()->first();
        if (! $scope || $scope->mode !== 'ACTIVE' || $scope->active_freeze_uuid !== null
            || $scope->currency !== 'YER' || $scope->timezone !== 'Asia/Aden'
            || (int) $scope->calendar_version !== 1 || ! $period || $period->state !== 'OPEN'
            || DB::table('financial_period_closures')->where('period_id', $period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id', $period->id)->where('action', 'approve')->exists()
            || $day > now('Asia/Aden')->toDateString()) {
            throw new DomainException('settlement_document_period');
        }
        DB::table('financial_periods')->where('scope_key', 'water')->orderBy('id')->lockForUpdate()->get();
        if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('settlement_document_issuance');
        }
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(), 403);
        $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
        app(TreasuryRegisterService::class)->authorize($actor);
        $table = $kind === 'claim' ? 'noncash_collection_claims' : 'late_receipt_reviews';
        $candidate = DB::table($table)->find($id);
        if (! $candidate || ! DB::table('subscribers')->where('id', $candidate->subscriber_id)->lockForUpdate()->first()) {
            throw new DomainException('settlement_document_source');
        }
        $source = DB::table($table)->where('id', $id)->lockForUpdate()->first();
        if (! $source || (int) $source->subscriber_id !== (int) $candidate->subscriber_id
            || $source->status !== 'pending' || $source->payment_id !== null
            || (int) ($kind === 'claim' ? $source->submitted_by : $source->collector_id) === (int) $actor->id) {
            throw new DomainException('settlement_document_source');
        }
        $minor = $kind === 'claim'
            ? MoneyBoundary::readMinor($source->amount_minor, true, DecimalDomain::D12)
            : MoneyBoundary::readDecimal($source->amount, DecimalDomain::D12, DB::getDriverName());
        $sourceDay = $kind === 'claim' ? $source->instrument_on : $source->payment_date;
        if ($minor <= 0 || DB::table('payments')->where('sync_uuid', $source->sync_uuid)->exists()
            || DB::table('financial_posting_operations')->where('operation_uuid', $source->sync_uuid)->exists()) {
            throw new DomainException('settlement_document_source');
        }
        if ($kind !== 'claim') {
            $session = DB::table('cash_sessions')->where('id', $source->cash_session_id)->lockForUpdate()->first();
            if (! $session || $session->state !== 'approved' || (int) $session->user_id !== (int) $source->collector_id
                || ! $session->closed_at) {
                throw new DomainException('settlement_document_session');
            }
        }
        $counted = $kind === 'already_counted';
        $cash = in_array($kind, ['late_cash', 'already_counted'], true);
        if ($counted) {
            if ($lineId !== null || $bankReference !== null || $source->payment_method !== 'cash'
                || $sourceDay !== $day || (int) $session->id !== $destination) {
                throw new DomainException('settlement_document_destination');
            }
            $capacity = app(GatedCountedCashWriter::class)->verifySession($destination);
            if ($capacity['available_minor'] < $minor) throw new DomainException('gated_counted_capacity_exceeded');
            $accountId = null;
        } elseif ($cash) {
            if ($lineId !== null || $source->payment_method !== 'cash' || $sourceDay !== $day) {
                throw new DomainException('settlement_document_destination');
            }
            $accountId = $destination;
        } else {
            $statement = DB::table('bank_statements')->where('id', $destination)->lockForUpdate()->first();
            $line = DB::table('bank_statement_lines')->where('bank_statement_id', $destination)
                ->where('id', $lineId)->lockForUpdate()->first();
            if (! $statement || ! $line || $line->booked_on !== $day || $sourceDay > $day
                || (int) $statement->imported_by === (int) $actor->id
                || (int) $line->treasury_account_id !== (int) $statement->treasury_account_id
                || MoneyBoundary::readMinor($line->amount_minor, false) !== $minor
                || ! in_array($source->payment_method, ['bank_transfer', 'check'], true)
                || DB::table('bank_statement_matches')->where('bank_statement_line_id', $lineId)->exists()) {
                throw new DomainException('settlement_document_destination');
            }
            $bank = app(BankReconciliationService::class);
            if ($verifierConnection !== null) {
                $bank->assertVerifierEvidenceRangeOpen($statement->from_date, $statement->to_date, $verifierConnection);
            } else {
                $bank->assertEvidenceRangeOpen($statement->from_date, $statement->to_date);
            }
            if (! $bank->inspect($actor, $destination)['statement_integrity_matches']) {
                throw new DomainException('settlement_document_destination');
            }
            $accountId = (int) $statement->treasury_account_id;
        }
        $account = $counted ? null : DB::table('treasury_accounts')->where('id', $accountId)->lockForUpdate()->first();
        if (! $counted && (! $account || $account->channel !== ($cash ? 'cash' : 'bank') || $account->opening_on > $day)) {
            throw new DomainException('settlement_document_destination');
        }
        $identity = [
            'id' => (int) $source->id, 'uuid' => $source->sync_uuid, 'subscriber_id' => (int) $source->subscriber_id,
            'invoice_id' => $source->invoice_id === null ? null : (int) $source->invoice_id,
            'submitted_by' => (int) ($kind === 'claim' ? $source->submitted_by : $source->collector_id),
            'amount_minor' => $minor, 'method' => $source->payment_method, 'source_day' => $sourceDay,
            'instrument_reference' => $kind === 'claim' ? $source->instrument_reference : $source->reference_number,
            'session_id' => $kind === 'claim' ? null : (int) $source->cash_session_id,
            'meter_id' => $kind === 'claim' || $source->submitted_meter_id === null ? null : (int) $source->submitted_meter_id,
            'reason' => $kind === 'claim' ? null : $source->reason, 'notes' => $source->notes,
            'created_at' => $source->created_at,
        ];
        $identity['destination_account_id'] = $accountId;
        $identity['destination_opening_on'] = $account?->opening_on;
        if ($counted) {
            $identity['counted_session_id'] = $destination;
            $identity['counted_capacity'] = $capacity;
            $identity['counted_session_closed_at'] = $session->closed_at;
        }
        $identity['statement_hash'] = $cash ? null : $statement->content_hash;
        $identity['bank_line_reference'] = $cash ? null : $line->bank_reference;
        ksort($identity, SORT_STRING);
        return [
            'operation' => $kind, 'actor_id' => (int) $actor->id, 'source_id' => $id,
            'source_uuid' => $source->sync_uuid,
            'source_hash' => hash('sha256', "water.collection-source.v1\n".json_encode($identity,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'amount_minor' => $minor, 'destination_id' => $destination, 'line_id' => $lineId,
            'effective_on' => $day, 'period_id' => (int) $period->id,
            'period_version' => (int) $period->version, 'fence_epoch' => (int) $scope->fence_epoch,
            'reference' => $reference, 'bank_reference' => $bankReference,
            'evidence_hash' => hash('sha256', $evidence),
        ];
    }
}
