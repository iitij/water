<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Meter;
use App\Models\Reading;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\FinancialAmount;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Independent authority for an exact prospective invoice, never an
 * authorization to create arbitrary charges or modify old readings. */
final class InvoiceIssuePermitIssuer
{
    public const OPERATION = 'invoice_issue';

    public static function payload(array $document): string
    {
        ksort($document, SORT_STRING);
        return "water.invoice-issue.v1\n".json_encode($document,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function prepare(User $actor, int $subscriberId, int $meterId, string $uuid,
        ?string $notes, ?array $selected, ?int $autoReadingId = null): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $issuer = app(RefundSourcePermitIssuer::class);
        $connection = $issuer->enter();
        return DB::transaction(function () use ($actor, $subscriberId, $meterId, $uuid, $notes, $selected, $autoReadingId, $issuer, $connection): string {
            $document = $this->locked($actor, $subscriberId, $meterId, $uuid, $notes, $selected, $autoReadingId, $connection);
            return $issuer->issueLocked($connection, $document['actor_id'], $document['period_id'],
                self::payload($document), self::OPERATION);
        });
    }

    public function locked(User $actor, int $subscriberId, int $meterId, string $uuid,
        ?string $notes, ?array $selected, ?int $autoReadingId = null, ?int $connection = null): array
    {
        if (DB::transactionLevel() !== 1 || ! DB::connection()->getPdo()->inTransaction()
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid)) {
            throw new DomainException('invoice_issue_permit_context');
        }
        if ($connection !== null) app(RefundSourcePermitIssuer::class)->assertLocked($connection);
        else FinancialWriteGate::currentContext();
        $day = now('Asia/Aden')->toDateString();
        $scope = DB::table('financial_scopes')->where('scope_key','water')->lockForUpdate()->first();
        $period = DB::table('financial_periods')->where('scope_key','water')->where('start_on','<=',$day)
            ->where('next_on','>',$day)->lockForUpdate()->first();
        if (! $scope || $scope->mode !== 'ACTIVE' || $scope->active_freeze_uuid !== null || $scope->currency !== 'YER'
            || $scope->timezone !== 'Asia/Aden' || (int) $scope->calendar_version !== 1 || ! $period || $period->state !== 'OPEN'
            || DB::table('financial_period_closures')->where('period_id',$period->id)->exists()
            || DB::table('financial_close_commands')->where('period_id',$period->id)->where('action','approve')->exists()
            || ! DB::table('payment_issuance_locks')->where('id',1)->lockForUpdate()->first()
            || DB::table('financial_posting_operations')->where('operation_uuid',$uuid)->exists()) {
            throw new DomainException('invoice_issue_permit_period');
        }
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_if($actor->isDisabled(),403);
        $actor->setRelation('roles',$actor->roles()->lockForUpdate()->get());
        abort_unless($actor->hasRole('super_admin') || $actor->can('Create:Invoice'),403);
        $subscriber = Subscriber::query()->lockForUpdate()->findOrFail($subscriberId);
        $meter = Meter::query()->where('subscriber_id',$subscriberId)->lockForUpdate()->findOrFail($meterId);
        app(CurrentMeterBillingGuard::class)->resolve($subscriber,$meter);
        $readings = Reading::query()->where('meter_id',$meterId)->where('is_invoiced',false)
            ->orderBy('period_start')->orderBy('period_end')->orderBy('id')->lockForUpdate()->get();
        if ($readings->isEmpty() || $readings->contains(fn (Reading $r) => $r->invoice_id !== null)) {
            throw new DomainException('invoice_issue_permit_readings');
        }
        $ids = array_map('intval',$readings->modelKeys());
        $all = $ids;
        sort($all,SORT_NUMERIC);
        if ($selected !== null) {
            foreach ($selected as $id) if (! is_int($id) || $id <= 0) throw new DomainException('invoice_issue_permit_readings');
            sort($selected,SORT_NUMERIC);
            if ($selected !== $all) throw new DomainException('invoice_issue_permit_readings');
        }
        if ($autoReadingId !== null) {
            app(ProspectiveReadingAutoInvoice::class)->assertIntent($actor,$autoReadingId,$meterId,$uuid,$notes,$selected,false);
        }
        if ($readings->contains(fn (Reading $reading) => $reading->period_basis !== 'legacy_calendar')) {
            \App\Support\ObservationBillingChain::assertValid(
                Reading::query()->where('meter_id',$meterId)->orderBy('id')->lockForUpdate()->get()
                    ->map(fn (Reading $reading) => $reading->getRawOriginal())->all(),
                $ids,$meter->getRawOriginal('installed_at') ?? $subscriber->getRawOriginal('subscription_start_date'),
                $meter->getRawOriginal('initial_reading'));
        }
        $pricing = app(HistoricalTariffService::class)->quote($readings);
        $lines = array_map(fn ($line) => [(int) $line['reading_id'],(int) $line['tariff_id'],$line['tariff_name'],
            $line['period_start'],$line['period_end'],$line['units'],$line['unit_price'],$line['amount']],$pricing['lines']);
        $minor = FinancialAmount::parse($pricing['total'])->minor;
        $previous = 0;
        foreach (Invoice::query()->where('subscriber_id',$subscriberId)->whereNotIn('status',['draft','cancelled'])
            ->whereColumn('total_amount','>','amount_paid')->orderBy('id')->lockForUpdate()->get() as $invoice) {
            $previous = FinancialAmount::add($previous,FinancialAmount::parse($invoice->total_amount)->minor
                - FinancialAmount::parse($invoice->amount_paid)->minor);
        }
        $credit = min($minor,max(0,app(TransactionService::class)->accountBalanceMinor($subscriber)));
        return ['operation'=>self::OPERATION,'scope'=>'water','currency'=>'YER','actor_id'=>(int) $actor->id,
            'subscriber_id'=>$subscriberId,'meter_id'=>$meterId,'operation_uuid'=>$uuid,'effective_on'=>$day,
            'notes'=>$notes,'selected_reading_ids'=>$selected,'reading_ids'=>$ids,'tariff_lines'=>$lines,
            'total_minor'=>$minor,'previous_minor'=>$previous,'credit_minor'=>$credit,'auto_reading_id'=>$autoReadingId,
            'period_id'=>(int) $period->id,'period_version'=>(int) $period->version,'fence_epoch'=>(int) $scope->fence_epoch];
    }
}
