<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\Enums\Unit;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-document-text';

    protected static string | \UnitEnum | null $navigationGroup = 'العمليات';

    protected static ?string $modelLabel = 'فاتورة';

    protected static ?string $pluralModelLabel = 'الفواتير';

    protected static ?int $navigationSort = 2;

    public static function form(\Filament\Schemas\Schema $form): \Filament\Schemas\Schema
    {
        return $form->schema([
            \Filament\Schemas\Components\Section::make('بيانات الفاتورة')
                ->columns(2)
                ->schema([
                    \App\Filament\Actions\ProspectiveInvoiceAction::identity()
                        ->visible(fn (?Invoice $record) => $record === null)
                        ->dehydrated(fn (?Invoice $record) => $record === null && app(\App\Services\ProspectiveInvoiceEntry::class)->enabled())
                        ->required(fn (?Invoice $record) => $record === null && app(\App\Services\ProspectiveInvoiceEntry::class)->enabled()),
                    Forms\Components\Select::make('subscriber_id')
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('المشترك')
                        ->helperText(fn (?Invoice $record) => $record === null ? 'تُصدر الفاتورة من القراءات غير المفوترة للعداد الحالي، وتحسب الفترة والمبالغ آلياً بالتعرفات المعتمدة.' : null)
                        ->relationship('subscriber', 'name')
                        ->required()
                        ->searchable()
                        ->preload()
                        ->live()
                        ->afterStateUpdated(function (\Filament\Schemas\Components\Utilities\Set $set, ?string $state) {
                            if (!$state) return;

                            $subscriber = Subscriber::find($state);
                            if (!$subscriber) return;

                            // Auto-fill outstanding balance
                            $set('previous_balance', $subscriber->getAccountDebt());

                        }),

                    Forms\Components\TextInput::make('bill_number')
                        ->visible(fn (?Invoice $record) => $record !== null)
                        ->label('رقم الفاتورة')
                        ->disabled()
                        ->dehydrated(false),

                    Forms\Components\DatePicker::make('bill_date')
                        ->visible(fn (?Invoice $record) => $record !== null)
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('تاريخ الفاتورة')
                        ->default(now())
                        ->required(),

                    Forms\Components\DatePicker::make('billing_period_start')
                        ->visible(fn (?Invoice $record) => $record !== null)
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('بداية فترة استهلاك المياه')
                        ->readOnly(fn (?Invoice $record) => $record !== null && $record->readings()->exists())
                        ->helperText('فترة الاستهلاك مستقلة عن تاريخ إصدار الفاتورة.'),

                    Forms\Components\DatePicker::make('billing_period_end')
                        ->visible(fn (?Invoice $record) => $record !== null)
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('نهاية فترة استهلاك المياه')
                        ->readOnly(fn (?Invoice $record) => $record !== null && $record->readings()->exists())
                        ->rules(['after_or_equal:billing_period_start'])
                        ->helperText('يجب ألا تسبق بداية الفترة.'),

                    Forms\Components\Select::make('status')
                        ->visible(fn (?Invoice $record) => $record !== null)
                        ->label('الحالة')
                        ->options([
                            'draft' => 'مسودة',
                            'issued' => 'صادرة',
                            'partially_paid' => 'مسددة جزئياً',
                            'paid' => 'مسددة',
                            'overdue' => 'متأخرة',
                        'cancelled' => 'ملغاة',
                        ])
                        ->default('issued')
                        ->disabled()
                        ->dehydrated(false),
                ]),

            \Filament\Schemas\Components\Section::make('تفاصيل المبالغ')
                ->visible(fn (?Invoice $record) => $record !== null)
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('consumption_fee')
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('قيمة الاستهلاك')
                        ->numeric()
                        ->default(0)
                        ->prefix('ريال'),

                    Forms\Components\TextInput::make('previous_balance')
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('المتأخرات السابقة')
                        ->numeric()
                        ->default(0)
                        ->prefix('ريال'),


                    Forms\Components\TextInput::make('credit_applied')
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('خصم رصيد دائن')
                        ->numeric()
                        ->default(0)
                        ->prefix('ريال'),

                    Forms\Components\TextInput::make('total_amount')
                        ->disabled(fn (?Invoice $record) => $record?->isFinanciallyLocked() ?? false)
                        ->label('الإجمالي')
                        ->numeric()
                        ->default(0)
                        ->prefix('ريال'),

                    Forms\Components\TextInput::make('amount_paid')
                        ->label('المسدد')
                        ->numeric()
                        ->default(0)
                        ->prefix('ريال')
                        ->disabled()
                        ->dehydrated(false),
                ]),

            \Filament\Schemas\Components\Section::make('ملاحظات')
                ->schema([
                    Forms\Components\Textarea::make('notes')
                        ->label('ملاحظات')
                        ->rows(2),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('bill_number')
                    ->label('رقم الفاتورة')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('beneficiary_name')
                    ->label('المشترك')
                    ->state(fn (\App\Models\Invoice $record) => $record->subscriber->name ?? '-')
                    ->searchable(query: function (\Illuminate\Database\Eloquent\Builder $query, string $search): \Illuminate\Database\Eloquent\Builder {
                        return $query->whereHas('subscriber', function ($q) use ($search) {
                            $q->where('name', 'like', "%{$search}%");
                        });
                    })
                    ->sortable(query: function (\Illuminate\Database\Eloquent\Builder $query, string $direction): \Illuminate\Database\Eloquent\Builder {
                        return $query->orderBy(
                            \App\Models\Subscriber::select('name')->whereColumn('subscribers.id', 'invoices.subscriber_id'),
                            $direction
                        );
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('bill_date')
                    ->label('التاريخ')
                    ->date('Y-m-d')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('billing_period_start')
                    ->label('بداية الفترة')
                    ->date('Y-m-d')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('billing_period_end')
                    ->label('نهاية الفترة')
                    ->date('Y-m-d')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('consumption_fee')
                    ->label('الاستهلاك')
                    ->numeric(2)->suffix(' ريال')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('previous_balance')
                    ->label('متأخرات سابقة')
                    ->numeric(2)->suffix(' ريال')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('total_amount')
                    ->label('قيمة الفاتورة')
                    ->numeric(2)->suffix(' ريال')
                    ->sortable()
                    ->weight('bold')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('total_due')
                    ->label('إجمالي عند الإصدار (تاريخي)')
                    ->state(fn($record) => $record->total_amount + $record->previous_balance)
                    ->numeric(2)->suffix(' ريال')
                    ->sortable()
                    ->color('danger')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('amount_paid')
                    ->label('المسدد من الفاتورة')
                    ->numeric(2)->suffix(' ريال')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('own_remaining_amount')
                    ->label('متبقي الفاتورة نفسها')
                    ->state(fn (Invoice $record) => $record->getRemainingAmount())
                    ->numeric(2)->suffix(' ريال')->toggleable(),

                Tables\Columns\TextColumn::make('remaining_amount')
                    ->label('متبقي الحساب (الأحدث فقط)')
                    ->state(function (\App\Models\Invoice $record) {
                        if ($record->isLatestInvoice()) {
                            $trueRemaining = $record->getTrueRemainingAmount();
                            return $trueRemaining > 0 ? $trueRemaining : 0;
                        }
                        return null;
                    })
                    ->formatStateUsing(fn($state) => $state !== null ? number_format($state, 2) . ' ريال' : '-')
                    ->color(fn($state) => $state > 0 ? 'danger' : 'success')
                    ->weight('bold')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('حالة سداد الفاتورة')
                    ->badge()
                    ->formatStateUsing(fn(string $state): string => match ($state) {
                        'draft' => 'مسودة',
                        'issued' => 'صادرة',
                        'partially_paid' => 'مسددة جزئياً',
                        'paid' => 'مسددة',
                        'overdue' => 'متأخرة',
                        'cancelled' => 'ملغاة',
                        default => $state,
                    })
                    ->colors([
                        'gray' => 'draft',
                        'info' => 'issued',
                        'warning' => 'partially_paid',
                        'success' => 'paid',
                        'danger' => 'overdue',
                    ])
                    ->toggleable(),
            ])
            ->defaultSort('bill_date', 'desc')
            ->filters([
                Tables\Filters\Filter::make('billing_period')
                    ->form([
                        Forms\Components\Select::make('period')
                            ->label('الفترة')
                            ->options(function () {
                                $periods = \App\Models\Invoice::select('billing_period_start', 'billing_period_end')
                                    ->distinct()
                                    ->orderBy('billing_period_start', 'desc')
                                    ->get();

                                $options = [];
                                foreach ($periods as $period) {
                                    if ($period->billing_period_start && $period->billing_period_end) {
                                        $key = $period->billing_period_start->format('Y-m-d') . '|' . $period->billing_period_end->format('Y-m-d');
                                        // Format as Y-m
                                        $label = 'من: ' . \Carbon\Carbon::parse($period->billing_period_start)->format('Y-m-d') . ' إلى: ' . \Carbon\Carbon::parse($period->billing_period_end)->format('Y-m-d');
                                        $options[$key] = $label;
                                    }
                                }
                                return $options;
                            })
                            ->searchable()
                            ->preload(),
                    ])
                    ->query(function (\Illuminate\Database\Eloquent\Builder $query, array $data): \Illuminate\Database\Eloquent\Builder {
                        if (isset($data['period']) && $data['period']) {
                            $parts = explode('|', $data['period']);
                            if (count($parts) === 2) {
                                $query->whereDate('billing_period_start', $parts[0])
                                      ->whereDate('billing_period_end', $parts[1]);
                            }
                        }
                        return $query;
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (isset($data['period']) && $data['period']) {
                            $parts = explode('|', $data['period']);
                            if (count($parts) === 2) {
                                $label = 'من ' . \Carbon\Carbon::parse($parts[0])->format('Y-m-d') . ' إلى ' . \Carbon\Carbon::parse($parts[1])->format('Y-m-d');
                                $indicators[] = Tables\Filters\Indicator::make('الفترة: ' . $label)
                                    ->removeField('period');
                            }
                        }
                        return $indicators;
                    }),

                Tables\Filters\SelectFilter::make('square')
                    ->label('المربع السكني')
                    ->relationship('subscriber.square', 'name')
                    ->getOptionLabelFromRecordUsing(fn (\App\Models\Square $record): string => $record->display_name)
                    ->searchable(['name', 'code'])
                    ->preload(),

                Tables\Filters\SelectFilter::make('status')
                    ->label('الحالة')
                    ->options([
                        'draft' => 'مسودة',
                        'issued' => 'صادرة',
                        'partially_paid' => 'مسددة جزئياً',
                        'paid' => 'مسددة',
                        'overdue' => 'متأخرة',
                        'cancelled' => 'ملغاة',
                    ]),

                Tables\Filters\SelectFilter::make('subscriber_id')
                    ->label('المشترك')
                    ->relationship('subscriber', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                \Filament\Actions\Action::make('generate_pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('primary')
                    ->action(function (Invoice $record) {
                        $record->load(['subscriber.square', 'items']);

                        $tempDir = storage_path('app/temp');
                        if (!is_dir($tempDir)) mkdir($tempDir, 0755, true);
                        $filePath = $tempDir . "/invoice-{$record->bill_number}.pdf";

                        Pdf::view('pdf.invoice', [
                            'invoice' => $record,
                        ])
                            ->withBrowsershot(function ($browsershot) {
                                $browsershot->noSandbox();
                            })
                            ->margins(0, 0, 0, 0, Unit::Millimeter)
                            ->format('A5')
                            ->landscape()
                            ->save($filePath);

                        return response()->download($filePath)->deleteFileAfterSend(true);
                    }),

                \Filament\Actions\Action::make('send_whatsapp_link')
                    ->label('إرسال واتساب')
                    ->icon('heroicon-o-chat-bubble-oval-left-ellipsis')
                    ->color('success')
                    ->url(fn(Invoice $record) => app(\App\Services\WhatsAppService::class)->getInvoiceMessageUrl($record))
                    ->openUrlInNewTab()
                    ->visible(fn(Invoice $record) => app(\App\Services\WhatsAppService::class)->isEnabled() && app(\App\Services\WhatsAppService::class)->getMethod() === 'click_to_chat' && app(\App\Services\WhatsAppService::class)->getInvoiceMessageUrl($record) !== null),

                \Filament\Actions\Action::make('send_whatsapp_api')
                    ->label('إرسال واتساب (PDF)')
                    ->icon('heroicon-o-document-arrow-up')
                    ->color('success')
                    ->action(function (Invoice $record) {
                        \App\Jobs\SendWhatsAppInvoiceJob::dispatch($record);
                        \Filament\Notifications\Notification::make()
                            ->title('جاري الإرسال')
                            ->body('تمت إضافة الفاتورة لطابور الإرسال إلى واتساب كملف PDF.')
                            ->success()
                            ->send();
                    })
                    ->visible(fn(Invoice $record) => app(\App\Services\WhatsAppService::class)->isEnabled() && in_array(app(\App\Services\WhatsAppService::class)->getMethod(), ['meta_api', 'local_api'])),

                \Filament\Actions\Action::make('print')
                    ->label('طباعة')
                    ->icon('heroicon-o-printer')
                    ->color('secondary')
                    ->url(fn(Invoice $record) => route('invoices.print', $record))
                    ->openUrlInNewTab(),

                \Filament\Actions\Action::make('view_tariff_lines')
                    ->label('تفاصيل التسعير')
                    ->icon('heroicon-o-calculator')
                    ->visible(fn (Invoice $record) => auth()->user()?->can('view', $record))
                    ->modalHeading('تفاصيل التعرفات التاريخية للفاتورة')
                    ->modalContent(function (Invoice $record) {
                        \Illuminate\Support\Facades\Gate::authorize('view', $record);

                        return view('filament.accounting.tariff-lines', [
                            'lines' => \Illuminate\Support\Facades\DB::table('invoice_tariff_lines')
                                ->where('invoice_id', $record->id)->orderBy('period_start')->orderBy('id')->get(),
                        ]);
                    })->modalSubmitAction(false)->modalCancelActionLabel('إغلاق'),
                \Filament\Actions\Action::make('view_allocations')
                    ->label('تخصيصات الفاتورة')
                    ->icon('heroicon-o-list-bullet')
                    ->visible(fn (Invoice $record) => auth()->user()?->can('view', $record))
                    ->modalHeading('المدفوعات المخصصة للفاتورة')
                    ->modalContent(function (Invoice $record) {
                        \Illuminate\Support\Facades\Gate::authorize('view', $record);
                        return view('filament.accounting.allocation-snapshot', [
                            'snapshot' => app(\App\Services\PaymentAllocationReadService::class)->forInvoice($record),
                        ]);
                    })->modalSubmitAction(false)->modalCancelActionLabel('إغلاق'),
                \Filament\Actions\Action::make('cancel_invoice')
                    ->label('إلغاء الفاتورة')
                    ->color('danger')
                    ->visible(fn (Invoice $record) => ! $record->retired_meter_id && in_array($record->status, ['issued', 'partially_paid', 'paid', 'overdue'], true)
                        && auth()->user()?->can('delete', $record))
                    ->action(function (Invoice $record, array $data) {
                        \Illuminate\Support\Facades\Gate::authorize('delete', $record);
                        \App\Filament\Actions\ProspectiveInvoiceAction::cancel($record, $data);
                    })
                    ->form([
                        \App\Filament\Actions\ProspectiveInvoiceAction::identity(),
                        Forms\Components\Textarea::make('reason')->label('سبب الإلغاء')->required()->minLength(10)->maxLength(1000),
                    ])
                    ->requiresConfirmation(),
                \Filament\Actions\Action::make('collect_payment')
                    ->label('تحصيل')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (Invoice $record) => $record->canCollect() && auth()->user()?->can('create', Payment::class))
                    ->form([
                        ...\App\Filament\Actions\ProspectiveCashReceiptAction::fields(),
                        Forms\Components\TextInput::make('amount')
                            ->label('المبلغ')
                            ->default(fn (Invoice $record) => $record->getCollectibleAmount())
                            ->numeric()
                            ->required()
                            ->minValue(0.01)
                            ->prefix('ريال'),

                        Forms\Components\Select::make('payment_method')
                            ->label('طريقة الدفع')
                            ->options(fn () => \App\Filament\Actions\ProspectiveCashReceiptAction::methods())
                            ->default('cash')
                            ->reactive()
                            ->required(),

                        Forms\Components\TextInput::make('reference_number')
                            ->label('رقم الحوالة / الشيك')
                            ->visible(fn(callable $get) => in_array($get('payment_method'), ['bank_transfer', 'check']))
                            ->required(fn(callable $get) => in_array($get('payment_method'), ['bank_transfer', 'check'])),

                        Forms\Components\TextInput::make('reason')
                            ->label('وذلك مقابل')
                            ->nullable(),

                        Forms\Components\Textarea::make('notes')
                            ->label('ملاحظات')
                            ->rows(2),
                    ])
                    ->action(function (Invoice $record, array $data): void {
                        \Illuminate\Support\Facades\Gate::authorize('create', Payment::class);
                        $payment = \App\Filament\Actions\ProspectiveCashReceiptAction::collect($record->subscriber, $data, (int) $record->id);

                        Notification::make()
                            ->title('تم التحصيل بنجاح')
                            ->body("سند قبض: {$payment->receipt_number}")
                            ->success()
                            ->send();
                    }),

            ])
            ->headerActions([])
            ->bulkActions([
                \Filament\Actions\BulkActionGroup::make([

                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
        ];
    }
}
