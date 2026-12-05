<?php

namespace App\Filament\Resources\ReadingResource\Pages;

use App\Filament\Resources\ReadingResource;
use App\Models\Meter;
use App\Models\Reading;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\ProspectiveReadingAutoInvoice;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ListReadings extends ListRecords
{
    protected static string $resource = ReadingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->mutateFormDataUsing(function (array $data): array {
                    $data['created_by'] = auth()->id();
                    $data['reading_date'] = now('Asia/Aden')->toDateString();
                    return $data;
                })
                ->using(function (array $data): Reading {
                    Gate::authorize('create', Reading::class);
                    if (config('database.financial_admin_bridge_worker')===true) return CreateReading::delegate($data);
                    $actor = auth()->user();
                    return DB::transaction(function () use ($data, $actor): Reading {
                        app(\App\Services\ReadingObservationFence::class)->lock();
                        $meter = Meter::findOrFail($data['meter_id']);
                        Subscriber::query()->lockForUpdate()->findOrFail($meter->subscriber_id);
                        $locked = Meter::query()->lockForUpdate()->findOrFail($meter->id);
                        abort_unless((int) $locked->subscriber_id === (int) $meter->subscriber_id, 409);
                        $data['created_by'] = $actor->id;
                        $data['previous_reading'] = $locked->getLastReadingValue();
                        $data['actual_reading_date'] = $data['reading_date'];
                        $period = app(\App\Services\ReadingService::class)
                            ->calculateReadingPeriod($locked->id, $data['actual_reading_date']);
                        $data['period_start'] = $period['period_start'];
                        $data['period_end'] = $period['period_end'];
                        $data['period_basis'] = 'observation';
                        $reading = Reading::create($data);
                        app(ProspectiveReadingAutoInvoice::class)->capture($reading, $actor, null);
                        return $reading;
                    }, 3);
                })
                ->after(function (Reading $record) {
                    if (config('database.financial_admin_bridge_worker')===true) return;
                    $actorId = (int) auth()->id();
                    $readingId = (int) $record->id;
                    $issue = static function () use ($actorId, $readingId): void {
                        try {
                            $reading = Reading::with('meter.subscriber')->findOrFail($readingId);
                            $auto = app(ProspectiveReadingAutoInvoice::class);
                            if (app(\App\Services\ProspectiveInvoiceEntry::class)->enabled() || $auto->hasIntent($reading)) {
                                $invoice = $auto->attempt($reading, User::findOrFail($actorId), null);
                            } elseif (\App\Models\Setting::get('auto_issue_invoice_on_reading', '0') == '1') {
                                $invoice = app(\App\Services\InvoiceService::class)->generateInvoice(
                                    $reading->meter->subscriber, $reading->meter);
                            } else {
                                return;
                            }
                            if ($invoice !== null && $invoice->status !== 'cancelled') {
                                Notification::make()->title('تم إصدار الفاتورة تلقائياً')->success()->send();
                            }
                        } catch (\Throwable $error) {
                            Notification::make()->title('تم حفظ القراءة، وتعذر إصدار الفاتورة تلقائياً')
                                ->body($error->getMessage())->danger()->send();
                        }
                    };
                    // FinancialWriteGate must start at transaction level zero.
                    if (DB::transactionLevel() > 0) {
                        DB::afterCommit($issue);
                    } else {
                        $issue();
                    }
                }),
        ];
    }
}
