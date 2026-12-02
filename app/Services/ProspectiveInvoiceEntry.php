<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Meter;
use App\Models\Subscriber;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ProspectiveInvoiceEntry
{
    public function enabled(): bool
    {
        if (config('database.financial_http_write_worker') === true) {
            abort_unless(app()->environment(['testing', 'staging']), 503);
            return true;
        }
        if (config('financial_candidate.invoices') !== true
            && ! DB::table('financial_scopes')->where('scope_key', 'water')->exists()) return false;
        abort_unless(app()->environment(['testing', 'staging']), 503);
        return true;
    }

    public function authorizeActor(?User $actor, string $ability, string $snakePermission, mixed $subject): void
    {
        if (! $actor || $actor->isCurrentlyDisabled()) {
            throw new AuthorizationException('ليست لديك صلاحية لتنفيذ هذا الإجراء.');
        }
        if ($this->isAdminUser($actor) || $actor->can($snakePermission)) {
            return;
        }
        Gate::forUser($actor)->authorize($ability, $subject);
    }

    private function isAdminUser(User $actor): bool
    {
        if ($actor->hasAnyRole(['super_admin', 'admin'])) {
            return true;
        }

        return $actor->roles()->doesntExist()
            && in_array($actor->role ?? null, ['super_admin', 'admin'], true);
    }

    public function issue(User $actor, Subscriber $subscriber, ?Meter $meter, ?string $notes, ?string $uuid, ?array $selectedReadingIds = null, ?string $permit = null): Invoice
    {
        $this->authorizeActor($actor, 'create', 'create_invoice', Invoice::class);
        try {
            $meter = app(CurrentMeterBillingGuard::class)->resolve($subscriber, $meter);
            if ($this->enabled()) {
                Validator::make(['operation_uuid' => $uuid], ['operation_uuid' => ['required', 'uuid']])->validate();
                return app(GatedInvoiceTransferWriter::class)->issue($actor, (int) $subscriber->id,
                    (int) $meter->id, strtolower($uuid), now()->toDateTimeImmutable(), $notes, $selectedReadingIds, permit:$permit)['invoice'];
            }
            if ($uuid !== null) throw new DomainException('gated_invoice_entry_disabled');
            return app(InvoiceService::class)->generateInvoice($subscriber, $meter, $notes);
        } catch (DomainException $error) {
            throw new ConflictHttpException($error->getMessage(), $error);
        }
    }

    public function cancel(User $actor, Invoice $invoice, string $reason, ?string $uuid, string $source, ?string $permit=null): Invoice
    {
        $this->authorizeActor($actor, 'delete', 'delete_invoice', $invoice);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:10', 'max:1000']])->validate();
        try {
            if ($this->enabled()) {
                Validator::make(['operation_uuid' => $uuid], ['operation_uuid' => ['required', 'uuid']])->validate();
                $permit=app(ReadingInvoiceAuthorityClient::class)->forNewOperation($actor,'invoice_cancel',[
                    'id'=>(int)$invoice->id,'uuid'=>strtolower($uuid),'reason'=>$reason,
                ],$permit);
                return app(GatedInvoiceTransferWriter::class)->cancel($actor, (int) $invoice->id,
                    $reason, strtolower($uuid), now()->toDateTimeImmutable(),$permit)['invoice'];
            }
            if ($uuid !== null) throw new DomainException('gated_invoice_entry_disabled');
            return app(InvoiceCancellationService::class)->cancel($invoice, $reason, (int) $actor->id, $source);
        } catch (DomainException $error) {
            throw new ConflictHttpException($error->getMessage(), $error);
        }
    }
}
