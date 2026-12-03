<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\Invoice;
use App\Models\Meter;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\FinancialAmount;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Candidate independent authorization for a new current-day cash receipt.
 * No ledger writes, no legacy adoption, and no public activation. The executor
 * must revalidate the same canonical request and consume the permit as part of
 * the complete monetary operation before this authorization becomes mandatory. */
final class OrdinaryCashReceiptPermitIssuer
{
    public const OPERATION = 'cash_receipt';

    public static function payload(array $document): string
    {
        ksort($document, SORT_STRING);
        return "water.cash-receipt.v1\n".json_encode($document,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function prepare(User $actor, int $subscriberId, string $amount, string $uuid, string $day,
        ?int $sessionId, ?int $invoiceId, ?int $meterId, ?string $reference, ?string $reason,
        ?string $notes, bool $deferred = false): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer = app(RefundSourcePermitIssuer::class);
        $connection = $issuer->enter();
        return DB::transaction(function () use ($actor, $subscriberId, $amount, $uuid, $day, $sessionId,
            $invoiceId, $meterId, $reference, $reason, $notes, $deferred, $issuer, $connection): string {
            $issuer->assertLocked($connection);
            $document = $this->locked($actor, $subscriberId, $amount, $uuid, $day, $sessionId,
                $invoiceId, $meterId, $reference, $reason, $notes, $deferred, $connection);
            $issuer->assertLocked($connection);
            return $issuer->issueLocked($connection, $document['actor_id'], $document['period_id'],
                self::payload($document), self::OPERATION);
        });
    }

    public function locked(User $actor, int $subscriberId, string $amount, string $uuid, string $day,
        ?int $sessionId, ?int $invoiceId, ?int $meterId, ?string $reference, ?string $reason,
        ?string $notes, bool $deferred, ?int $issuerConnection = null): array
    {
        if (DB::transactionLevel() !== 1 || ! DB::connection()->getPdo()->inTransaction()
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid)
            || $day !== now('Asia/Aden')->toDateString() || ($deferred && $sessionId === null)) {
            throw new DomainException('cash_receipt_permit_context');
        }
        if ($issuerConnection !== null) app(RefundSourcePermitIssuer::class)->assertLocked($issuerConnection);
        else FinancialWriteGate::currentContext();
        $minor = FinancialAmount::validated($amount)->minor;
        if ($minor <= 0 || $subscriberId <= 0) throw new DomainException('cash_receipt_permit_amount');
        $scope = DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->first();
        $period = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('start_on', '<=', $day)->where('next_on', '>', $day)->lockForUpdate()->first();
        if (! $scope || $scope->mode !== 'ACTIVE' || $scope->active_freeze_uuid !== null
            || $scope->currency !== 'YER' || $scope->timezone !== 'Asia/Aden' || (int) $scope->calendar_version !== 1
            || ! $period || $period->state !== 'OPEN'
            || DB::table('financial_period_closures')->where('period_id', $period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id', $period->id)->where('action', 'approve')->exists()
            || ! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('cash_receipt_permit_period');
        }
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(), 403);
        $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
        abort_unless($actor->hasRole('super_admin') || $actor->can('Create:Payment'), 403);
        Subscriber::query()->lockForUpdate()->findOrFail($subscriberId);
        if (DB::table('payments')->where('sync_uuid', $uuid)->exists()
            || DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->exists()
            || DB::table('noncash_collection_claims')->where('sync_uuid', $uuid)->exists()
            || DB::table('late_receipt_reviews')->where('sync_uuid', $uuid)->exists()) {
            throw new DomainException('cash_receipt_permit_source_conflict');
        }
        $session = CashSession::query()->where('user_id', $actor->id)->where('state', 'open')
            ->latest('id')->lockForUpdate()->first();
        if (($session ? (int) $session->id : null) !== $sessionId
            || ($session && $session->session_date->toDateString() > $day)) {
            throw new DomainException('cash_receipt_permit_session');
        }
        if ($invoiceId !== null) {
            $invoice = Invoice::query()->where('subscriber_id', $subscriberId)->whereNotIn('status', ['draft', 'cancelled'])
                ->lockForUpdate()->findOrFail($invoiceId);
            $resolvedMeter = $invoice->meter_id === null ? null : (int) $invoice->meter_id;
            if ($meterId !== null && $meterId !== $resolvedMeter) throw new DomainException('cash_receipt_permit_destination');
            $meterId = $resolvedMeter;
        }
        if ($meterId !== null) {
            Meter::query()->where('subscriber_id', $subscriberId)->lockForUpdate()->findOrFail($meterId);
        }
        return ['operation' => self::OPERATION, 'scope' => 'water', 'currency' => 'YER',
            'actor_id' => (int) $actor->id, 'subscriber_id' => $subscriberId, 'amount_minor' => $minor,
            'source_uuid' => $uuid, 'effective_on' => $day, 'cash_session_id' => $sessionId,
            'invoice_id' => $invoiceId, 'meter_id' => $meterId, 'reference' => $reference,
            'reason' => $reason, 'notes' => $notes, 'deferred' => $deferred,
            'period_id' => (int) $period->id, 'period_version' => (int) $period->version,
            'fence_epoch' => (int) $scope->fence_epoch];
    }
}
