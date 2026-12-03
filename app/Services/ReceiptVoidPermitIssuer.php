<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\User;
use App\Support\AccountMoney;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Candidate independent authority for a complete monetary void. */
final class ReceiptVoidPermitIssuer
{
    public const OPERATION = 'receipt_void';

    public static function payload(array $document): string
    {
        ksort($document, SORT_STRING);
        return "water.receipt-void.v1\n".json_encode($document,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function prepare(User $actor, int $id, string $uuid, string $reason,
        ?string $notes, ?int $requestId): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer = app(RefundSourcePermitIssuer::class);
        $connection = $issuer->enter();
        return DB::transaction(function () use ($actor, $id, $uuid, $reason, $notes, $requestId, $issuer, $connection): string {
            $document = $this->locked($actor, $id, $uuid, $reason, $notes, $requestId, $connection);
            return $issuer->issueLocked($connection, $document['actor_id'], $document['period_id'],
                self::payload($document), self::OPERATION);
        });
    }

    public function locked(User $actor, int $id, string $uuid, string $reason, ?string $notes,
        ?int $requestId, ?int $connection = null): array
    {
        if (DB::transactionLevel() !== 1 || ! DB::connection()->getPdo()->inTransaction()
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid)
            || mb_strlen(trim($reason)) < 10 || mb_strlen(trim($reason)) > 1000
            || ($notes !== null && mb_strlen(trim($notes)) > 1000)) {
            throw new DomainException('receipt_void_permit_context');
        }
        if ($connection !== null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::currentContext();
        $day = now('Asia/Aden')->toDateString();
        $scope = DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->first();
        $period = DB::table('financial_periods')->where('scope_key', 'water')->where('start_on', '<=', $day)
            ->where('next_on', '>', $day)->lockForUpdate()->first();
        if (! $scope || $scope->mode !== 'ACTIVE' || $scope->active_freeze_uuid !== null || $scope->currency !== 'YER'
            || $scope->timezone !== 'Asia/Aden' || (int) $scope->calendar_version !== 1 || ! $period || $period->state !== 'OPEN'
            || DB::table('financial_period_closures')->where('period_id', $period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id', $period->id)->where('action', 'approve')->exists()
            || ! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
            throw new DomainException('receipt_void_permit_period');
        }
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(), 403);
        $actor->setRelation('roles', $actor->roles()->lockForUpdate()->get());
        $via = $requestId === null ? 'gated' : 'approval';
        abort_unless($actor->hasAnyRole(['super_admin','admin']) || ($requestId === null
            ? ($actor->can('Void:Payment') || $actor->can('void_payment'))
            : ($actor->can('payments.void.approve') || $actor->can('Approve:Payment') || $actor->can('approve_payment'))), 403);
        $candidate = Payment::query()->findOrFail($id);
        \App\Models\Subscriber::query()->lockForUpdate()->findOrFail($candidate->subscriber_id);
        $payment = Payment::query()->lockForUpdate()->findOrFail($id);
        $reason = trim($reason);
        $notes = $notes === null ? null : trim($notes);
        if ($payment->payment_method !== 'cash' || $payment->isVoided() || AccountMoney::stored($payment) <= 0
            || DB::table('financial_posting_operations')->where('operation_uuid', $uuid)->exists()
            || ($payment->cash_session_id && ! DB::table('cash_sessions')->where('id', $payment->cash_session_id)
                ->where('state','open')->lockForUpdate()->first())) {
            throw new DomainException('receipt_void_permit_source');
        }
        if ($requestId === null) {
            if ($notes !== null || $payment->hasPendingVoidRequest() || app(PaymentService::class)->requiresVoidApproval($payment)) {
                throw new DomainException('receipt_void_permit_request');
            }
        } else {
            abort_if((int) $payment->void_requested_by === (int) $actor->id, 403);
            $latest = DB::table('audit_events')->where('entity_type', Payment::class)->where('entity_id', (string) $id)
                ->whereIn('event', ['financial.void_request_gated','payment.void_requested','payment.void_rejected','payment.void_approved'])
                ->orderByDesc('id')->lockForUpdate()->first();
            if (! $payment->hasPendingVoidRequest() || $payment->void_request_reason !== $reason
                || ! $latest || $latest->event !== 'financial.void_request_gated' || (int) $latest->id !== $requestId) {
                throw new DomainException('receipt_void_permit_request');
            }
        }
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int) $actor->id,
            'receipt_id'=>$id,'subscriber_id'=>(int) $payment->subscriber_id,'amount_minor'=>AccountMoney::stored($payment),
            'source_uuid'=>$payment->sync_uuid,'operation_uuid'=>$uuid,'effective_on'=>$day,'via'=>$via,
            'reason'=>$reason,'notes'=>$notes,'request_id'=>$requestId,'period_id'=>(int) $period->id,
            'period_version'=>(int) $period->version,'fence_epoch'=>(int) $scope->fence_epoch];
    }
}
