<?php

namespace App\Filament\Resources\CashSessions\Tables;

use App\Models\CashSession;
use App\Services\CashSessionService;
use App\Services\ProspectiveSettlementEntry;
use App\Services\ProspectiveHandoverEntry;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Throwable;

class CashSessionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('#')
                    ->sortable(),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('المحصّل')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('session_date')
                    ->label('تاريخ الصندوق')
                    ->date()
                    ->sortable(),
                Tables\Columns\TextColumn::make('square.name')
                    ->label('المربع')
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('state')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        CashSession::STATE_OPEN => 'مفتوح',
                        CashSession::STATE_CLOSED => 'بانتظار الاعتماد',
                        CashSession::STATE_APPROVED => 'معتمد',
                        CashSession::STATE_REJECTED => 'مرفوض',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CashSession::STATE_OPEN => 'info',
                        CashSession::STATE_CLOSED => 'warning',
                        CashSession::STATE_APPROVED => 'success',
                        CashSession::STATE_REJECTED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('expected_amount')
                    ->label('المتوقع للتسوية')
                    ->getStateUsing(fn (CashSession $record): float => app(CashSessionService::class)->expectedAmount($record))
                    ->numeric(2)
                    ->sortable(),
                Tables\Columns\TextColumn::make('counted_amount')
                    ->label('المعدود')
                    ->numeric(2)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('variance_amount')
                    ->label('الفرق')
                    ->numeric(2)
                    ->placeholder('—')
                    ->color(fn (?string $state): string => match (true) {
                        $state === null => 'gray',
                        abs((float) $state) < 0.01 => 'success',
                        default => 'danger',
                    }),
                Tables\Columns\TextColumn::make('treasury_handover')
                    ->label('التسليم للخزينة')
                    ->getStateUsing(fn (CashSession $record): string => match (app(\App\Services\CashHandoverService::class)->summary($record)['status']) {
                        'not_eligible' => 'غير قابل للتسوية',
                        'not_required' => 'لا نقد معدود',
                        'pending' => 'لم يوثق التسليم',
                        'partial' => 'تسليم جزئي',
                        'complete' => 'اكتمل التسليم',
                        default => 'خلل يتطلب المراجعة',
                    })
                    ->badge(),
                Tables\Columns\TextColumn::make('closing_notes')
                    ->label('ملاحظات الإغلاق')
                    ->limit(40)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('closed_at')
                    ->label('أُغلق في')
                    ->dateTime()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('approver.name')
                    ->label('اعتمده')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('state')
                    ->label('الحالة')
                    ->options([
                        CashSession::STATE_OPEN => 'مفتوح',
                        CashSession::STATE_CLOSED => 'بانتظار الاعتماد',
                        CashSession::STATE_APPROVED => 'معتمد',
                        CashSession::STATE_REJECTED => 'مرفوض',
                    ]),
                Tables\Filters\SelectFilter::make('user_id')
                    ->label('المحصّل')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ...CustodyShortageActions::make(),
                Action::make('record_treasury_handover')
                    ->label('توثيق استلام الخزينة')
                    ->icon('heroicon-o-banknotes')
                    ->visible(function (CashSession $record): bool {
                        $user = Auth::user();
                        $service = app(\App\Services\CashHandoverService::class);
                        return $user && $service->canRecord($user)
                            && (int) $record->user_id !== (int) $user->id
                            && in_array($service->summary($record)['status'], ['pending', 'partial'], true);
                    })
                    ->form([
                        \Filament\Forms\Components\Hidden::make('operation_uuid')
                            ->default(fn () => (string) \Illuminate\Support\Str::uuid())
                            ->dehydrated(fn () => app(ProspectiveHandoverEntry::class)->enabled())
                            ->required(fn () => app(ProspectiveHandoverEntry::class)->enabled())
                            ->rules(['nullable', 'uuid']),
                        \Filament\Forms\Components\Select::make('treasury_account_id')
                            ->label('الخزينة المستلمة')
                            ->options(fn (): array => \Illuminate\Support\Facades\DB::table('treasury_accounts')
                                ->where('channel', 'cash')->orderBy('id')->get()
                                ->mapWithKeys(fn ($account) => [$account->id => $account->code.' — '.$account->name])->all())
                            ->visible(fn () => app(ProspectiveHandoverEntry::class)->enabled())
                            ->dehydrated(fn () => app(ProspectiveHandoverEntry::class)->enabled())
                            ->required(fn () => app(ProspectiveHandoverEntry::class)->enabled()),
                        \Filament\Forms\Components\TextInput::make('amount')
                            ->label('النقد المستلم فعلياً')->numeric()->minValue(0.01)->required()
                            ->helperText(fn (CashSession $record): string => 'المتبقي للتسليم: '.(app(\App\Services\CashHandoverService::class)->summary($record)['remaining_amount'] ?? '—')),
                        \Filament\Forms\Components\TextInput::make('reference')
                            ->label('مرجع سند التسليم')->required()->maxLength(150),
                        \Filament\Forms\Components\DatePicker::make('received_on')
                            ->label('تاريخ الاستلام الفعلي')->default(now())->maxDate(now())->required(),
                        Textarea::make('evidence')->label('دليل الاستلام الفعلي')->required()->minLength(10)->maxLength(2000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CashSession $record, array $data): void {
                        try {
                            if (config('database.financial_admin_bridge_worker')===true) {
                                abort_unless(Auth::user()?->hasRole('super_admin'),403);
                                app(\App\Services\FinancialAdminBridge::class)->execute('cash_handover',(int)$record->id,[
                                    'operation_uuid'=>$data['operation_uuid'],'amount'=>(string)$data['amount'],
                                    'reference'=>$data['reference'],'received_on'=>$data['received_on'],'evidence'=>$data['evidence'],
                                    'treasury_account_id'=>(int)$data['treasury_account_id']]);
                            } else {
                                app(ProspectiveHandoverEntry::class)->receive(Auth::user(), $record, $data);
                            }
                        } catch (\DomainException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException $error) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['data' => $error->getMessage()]);
                        }
                        Notification::make()->title('تم توثيق الاستلام الفعلي')->success()->send();
                    }),
                Action::make('late_receipt_review')
                    ->label('مراجعة سند مؤجل')
                    ->color('warning')
                    ->visible(function (CashSession $record): bool {
                        $user = Auth::user();
                        return ! $record->isOpen() && $user
                            && (int) $record->user_id !== (int) $user->id
                            && app(\App\Services\LateReceiptReviewService::class)->canDecide($user)
                            && \Illuminate\Support\Facades\DB::table('late_receipt_reviews')
                                ->where('cash_session_id', $record->id)->where('status', 'pending')->exists();
                    })
                    ->form([
                        \Filament\Forms\Components\Select::make('review_id')
                            ->label('المطالبة المعلقة (المشترك، المبلغ، الطريقة، التاريخ)')
                            ->options(fn (CashSession $record): array => \Illuminate\Support\Facades\DB::table('late_receipt_reviews')
                                ->join('subscribers', 'subscribers.id', '=', 'late_receipt_reviews.subscriber_id')
                                ->where('cash_session_id', $record->id)->where('late_receipt_reviews.status', 'pending')
                                ->select('late_receipt_reviews.*', 'subscribers.name as subscriber_name')
                                ->orderBy('late_receipt_reviews.id')->get()
                                ->mapWithKeys(fn ($row) => [$row->id => '#'.$row->id.' | '.$row->subscriber_name.' | '.$row->amount.' | '.$row->payment_method.' | '.$row->payment_date])->all())
                            ->searchable()->required(),
                        \Filament\Forms\Components\Radio::make('decision')
                            ->label('القرار')->options(fn (): array => config('database.financial_admin_bridge_worker')===true
                                ?['reject'=>'رفض']:['approve'=>'اعتماد','reject'=>'رفض'])->required(),
                        \Filament\Forms\Components\Select::make('settlement_method')
                            ->label('طريقة الإثبات عند الاعتماد')
                            ->helperText(fn (CashSession $record): string => 'الفائض الأصلي غير المخصص: '.number_format(app(\App\Services\LateReceiptReviewService::class)->countedCashAllocation($record)['available_minor'] / 100, 2, '.', ''))
                            ->options(['separate_handover' => 'تسليم نقدي مستقل خارج المبلغ المعدود', 'verified_non_cash' => 'إثبات تحصيل غير نقدي', 'already_counted' => 'ضمن فائض النقد المعدود المثبت']),
                        \Filament\Forms\Components\TextInput::make('evidence_reference')
                            ->label('مرجع التسوية المستقل عند الاعتماد')->maxLength(150),
                        Textarea::make('evidence')->label('الدليل وسبب القرار')->required()->minLength(10)->maxLength(2000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CashSession $record, array $data): void {
                        $review = \Illuminate\Support\Facades\DB::table('late_receipt_reviews')
                            ->where('cash_session_id', $record->id)->find((int) $data['review_id']);
                        abort_unless($review, 404);
                        try {
                            if (config('database.financial_admin_bridge_worker')===true) {
                                abort_unless($data['decision']==='reject' && Auth::user()?->hasRole('super_admin'),403);
                                app(\App\Services\FinancialAdminBridge::class)->execute('collection_late_reject',(int)$review->id,[
                                    'approve'=>false,'evidence'=>$data['evidence']]);
                            } else {
                            app(ProspectiveSettlementEntry::class)->decide(Auth::user(), (int) $review->id, [
                                'approve' => $data['decision'] === 'approve',
                                'evidence' => $data['evidence'],
                                'evidence_reference' => $data['evidence_reference'] ?? null,
                                'settlement_method' => $data['settlement_method'] ?? null,
                            ]);
                            }
                        } catch (\DomainException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException $error) {
                            // Preserve the mounted review and evidence; never fall back.
                            throw \Illuminate\Validation\ValidationException::withMessages(['data' => $error->getMessage()]);
                        }
                        Notification::make()->title('تم تسجيل قرار المراجعة')->success()->send();
                    }),
                self::signedCashSettlementAction(false,true),
                self::signedCashSettlementAction(false,false),
                self::signedCashSettlementAction(true,true),
                self::signedCashSettlementAction(true,false),
                Action::make('correct_duplicate')
                    ->label('تصحيح سند مكرر')
                    ->color('warning')
                    ->visible(function (CashSession $record): bool {
                        $user = Auth::user();
                        return config('database.financial_admin_bridge_worker')!==true && $record->isApproved() && $user
                            && (int) $record->user_id !== (int) $user->id
                            && ($user->hasRole('super_admin') ||
                                ($user->can('cash_sessions.approve') && $user->can('payments.void.approve')));
                    })
                    ->form([
                        \Filament\Forms\Components\TextInput::make('payment_id')->label('معرّف السند المكرر')->integer()->required(),
                        \Filament\Forms\Components\TextInput::make('duplicate_of_id')->label('معرّف السند الأصلي الصحيح')->integer()->required(),
                        Textarea::make('reason')->label('سبب التصحيح')->required()->minLength(10)->maxLength(1000),
                        Textarea::make('evidence')->label('دليل عدم استلام مبلغ إضافي')->required()->minLength(10)->maxLength(2000),
                        \Filament\Forms\Components\Checkbox::make('no_second_cash_receipt')
                            ->label('أؤكد عدم استلام دفعة ثانية فعلياً')->accepted()->required(),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CashSession $record, array $data): void {
                        abort_if(config('database.financial_admin_bridge_worker')===true,403);
                        abort_unless($data['no_second_cash_receipt'] ?? false, 422);
                        $payment = \App\Models\Payment::where('cash_session_id', $record->id)->findOrFail($data['payment_id']);
                        app(\App\Services\ClosedCashCorrectionService::class)->correctDuplicate(
                            $payment, (int) $data['duplicate_of_id'], Auth::user(), $data['reason'], $data['evidence']
                        );
                        Notification::make()->title('تم التصحيح دون تغيير التسوية الأصلية')->success()->send();
                    }),
                Action::make('approve')
                    ->label('اعتماد')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('اعتماد صندوق المحصّل')
                    ->modalDescription('سيُثبَّت الفرق المحسوب ويصبح الصندوق مقفلاً نهائياً.')
                    ->visible(fn (CashSession $record): bool => self::canDecide($record))
                    ->form([
                        Textarea::make('notes')
                            ->label('ملاحظات الاعتماد (اختياري)')
                            ->rows(2)
                            ->maxLength(1000),
                    ])
                    ->action(function (CashSession $record, array $data): void {
                        self::decide($record, true, $data['notes'] ?? null);
                    }),

                Action::make('reject')
                    ->label('رفض')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('رفض صندوق المحصّل')
                    ->modalDescription('يُعاد الصندوق للمحصّل مع سبب الرفض ليُصحّح الفرق.')
                    ->visible(fn (CashSession $record): bool => self::canDecide($record))
                    ->form([
                        Textarea::make('notes')
                            ->label('سبب الرفض')
                            ->rows(2)
                            ->required()
                            ->rules(['min:10'])
                            ->maxLength(1000),
                    ])
                    ->action(function (CashSession $record, array $data): void {
                        self::decide($record, false, $data['notes'] ?? null);
                    }),
            ])
            // لا حذف جماعي ولا إجراءات كتلية: الصندوق أثر مالي لا يُمحى.
            ->toolbarActions([]);
    }

    /** Independent evidence export and settlement on the read-only admin worker. */
    private static function signedCashSettlementAction(bool $counted,bool $preview): Action
    {
        $action=$counted?'collection_counted_':'collection_late_cash_';
        $name=$action.($preview?'preview':'clear');
        $label=$counted?'تخصيص فائض النقد المعدود':'استلام النقد المتأخر في الخزينة';
        $fields=[
            \Filament\Forms\Components\Select::make('review_id')->label('السند النقدي المؤجل')
                ->options(fn(CashSession $record):array=>\Illuminate\Support\Facades\DB::table('late_receipt_reviews')
                    ->where('cash_session_id',$record->id)->where('payment_method','cash')
                    ->where(function($q) use($counted,$preview){
                        $q->where('status','pending');
                        if (!$preview) $q->orWhere(fn($r)=>$r->where('status','approved')
                            ->where('settlement_method',$counted?'already_counted':'separate_handover')
                            ->where('decided_by',Auth::id()));
                    })->orderBy('id')->get()->mapWithKeys(fn($r)=>[$r->id=>'#'.$r->id.' | '.$r->amount.' | '.$r->payment_date])->all())
                ->searchable()->required(),
            \Filament\Forms\Components\TextInput::make('evidence_reference')->label('مرجع التسوية المستقل')->required()->minLength(3)->maxLength(150),
            Textarea::make('evidence')->label('الدليل المستقل')->required()->minLength(10)->maxLength(2000),
            \Filament\Forms\Components\TextInput::make('settlement_issuer')->label('معرف مصدر الدليل المستقل')
                ->required()->rules(['regex:/\A[a-z0-9][a-z0-9_-]{2,63}\z/']),
        ];
        if (!$counted) {
            $fields[]=\Filament\Forms\Components\Select::make('treasury_account_id')->label('الخزينة المستلمة')
                ->options(fn()=>\Illuminate\Support\Facades\DB::table('treasury_accounts')->where('channel','cash')
                    ->orderBy('id')->get()->mapWithKeys(fn($r)=>[$r->id=>$r->code.' — '.$r->name])->all())->searchable()->required();
            $fields[]=\Filament\Forms\Components\DatePicker::make('received_on')->label('تاريخ الاستلام الفعلي')->required()->maxDate(today());
        }
        if (!$preview) $fields[]=Textarea::make('settlement_signature')->label('التوقيع المستقل للوثيقة')->required()->rules(['size:88']);
        return Action::make($name)->label(($preview?'تصدير وثيقة ':'اعتماد ').$label)
            ->visible(fn(CashSession $record):bool=>config('database.financial_admin_bridge_worker')===true
                && $record->isApproved() && (Auth::user()?->hasRole('super_admin')??false)
                && (int)$record->user_id!==(int)Auth::id())
            ->form($fields)->requiresConfirmation()
            ->action(function(CashSession $record,array $data) use($counted,$preview,$name){
                abort_unless(config('database.financial_admin_bridge_worker')===true && $record->isApproved()
                    && (Auth::user()?->hasRole('super_admin')??false) && (int)$record->user_id!==(int)Auth::id(),403);
                $review=\Illuminate\Support\Facades\DB::table('late_receipt_reviews')->where('cash_session_id',$record->id)
                    ->where('payment_method','cash')->find((int)$data['review_id']);
                abort_unless($review,404);
                $payload=['evidence_reference'=>$data['evidence_reference'],'evidence'=>$data['evidence'],
                    'authorization'=>['issuer'=>$data['settlement_issuer']]];
                if (!$counted) $payload+=['treasury_account_id'=>(int)$data['treasury_account_id'],'received_on'=>$data['received_on']];
                if (!$preview) $payload['authorization']['signature']=$data['settlement_signature'];
                try {
                    $result=app(\App\Services\FinancialAdminBridge::class)->execute($name,(int)$review->id,$payload);
                } catch (\DomainException $error) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['data'=>$error->getMessage()]);
                }
                if ($preview) return response()->streamDownload(fn()=>print($result['statement']),
                    'water-settlement-'.$result['operation_uuid'].'.txt',['Content-Type'=>'text/plain; charset=UTF-8','Cache-Control'=>'no-store']);
                Notification::make()->title('تم اعتماد التسوية النقدية')->success()->send();
                return null;
            });
    }

    private static function canDecide(CashSession $record): bool
    {
        if (! $record->isClosed()) {
            return false;
        }

        $user = Auth::user();
        if ($user === null) {
            return false;
        }

        return $user->isAdmin()
            || $user->can('cash_sessions.approve')
            || $user->can('Approve:CashSession');
    }

    private static function decide(CashSession $record, bool $approve, ?string $notes): void
    {
        $user = Auth::user();
        if ($user === null) {
            return;
        }

        try {
            if (config('database.financial_admin_bridge_worker')===true) {
                app(\App\Services\FinancialAdminBridge::class)->execute('cash_session_decision',(int)$record->id,[
                    'approve'=>$approve,'notes'=>$notes]);
            } else {
                app(CashSessionService::class)->decide($record, $approve, $user, $notes);
            }

            Notification::make()
                ->title($approve ? 'تم اعتماد الصندوق' : 'تم رفض الصندوق')
                ->success()
                ->send();
        } catch (Throwable $error) {
            Notification::make()
                ->title('تعذر تنفيذ العملية')
                ->body($error->getMessage())
                ->danger()
                ->send();
        }
    }
}
