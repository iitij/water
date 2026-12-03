<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\GatedCashCountAdjustmentWriter;
use App\Services\TreasuryRegisterService;
use App\Services\TreasuryCashCountService;
use App\Support\SignedMinor;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Candidate transport only; no second settlement implementation. */
final class TreasuryCashAdjustments extends Page
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-banknotes';
    protected static string | \UnitEnum | null $navigationGroup = 'الفوترة والتحصيل';
    protected static ?string $title = 'تسويات جرد الخزينة';
    protected string $view = 'filament.pages.treasury-cash-adjustments';

    public static function canAccess(): bool
    {
        $actor = Auth::guard('web')->user();
        return app()->environment(['testing', 'staging'])
            && (config('financial_candidate.cash_count_adjustments') === true
                || DB::table('financial_scopes')->where('scope_key', 'water')->exists())
            && $actor instanceof User && ! $actor->isCurrentlyDisabled() && $actor->hasRole('super_admin');
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->heldActions(),
            Action::make('record_cash_count')
                ->label('تسجيل جرد نقدي')
                ->visible(fn (): bool => self::canAccess())
                ->form([
                    Select::make('account_id')->label('الخزينة النقدية')
                        ->options(fn (): array => $this->accountOptions())->searchable()->required(),
                    TextInput::make('counted_amount')->label('النقد المعدود فعلياً')->required()
                        ->rules(['regex:/^\\d{1,12}(?:\\.\\d{1,2})?$/D']),
                    TextInput::make('reference')->label('مرجع الجرد')->required()->minLength(3)->maxLength(150),
                    Textarea::make('evidence')->label('دليل الجرد')->required()->minLength(10)->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    abort_unless(self::canAccess(), 403);
                    try {
                        if (config('database.financial_admin_bridge_worker')===true) {
                            app(\App\Services\FinancialAdminBridge::class)->execute('cash_count',(int)$data['account_id'],[
                                'counted_amount'=>(string)$data['counted_amount'],'reference'=>$data['reference'],'evidence'=>$data['evidence']]);
                        } else {
                            app(TreasuryCashCountService::class)->record(Auth::guard('web')->user(),
                                (int) $data['account_id'], (string) $data['counted_amount'], $data['reference'], $data['evidence']);
                        }
                    } catch (DomainException $error) {
                        throw ValidationException::withMessages(['data' => $error->getMessage()]);
                    }
                    Notification::make()->success()->title('تم تسجيل الجرد للمراجعة')->send();
                }),
            Action::make('review_cash_count')
                ->label('مراجعة الجرد')
                ->visible(fn (): bool => self::canAccess())
                ->form([
                    Select::make('count_id')->label('الجرد ونتيجة المقارنة والدليل')
                        ->options(fn (): array => $this->reviewOptions())->searchable()->required(),
                    Select::make('accept')->label('القرار')->options(['1' => 'قبول الجرد', '0' => 'رفض الجرد'])
                        ->required()->rules(['in:0,1']),
                    Textarea::make('evidence')->label('دليل المراجعة المستقلة')->required()->minLength(10)->maxLength(2000),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    abort_unless(self::canAccess(), 403);
                    try {
                        if (config('database.financial_admin_bridge_worker')===true) {
                            app(\App\Services\FinancialAdminBridge::class)->execute('cash_review',(int)$data['count_id'],[
                                'accept'=>(string)$data['accept']==='1','evidence'=>$data['evidence']]);
                        } else {
                            app(TreasuryCashCountService::class)->review(Auth::guard('web')->user(),
                                (int) $data['count_id'], (string) $data['accept'] === '1', $data['evidence']);
                        }
                    } catch (DomainException $error) {
                        throw ValidationException::withMessages(['data' => $error->getMessage()]);
                    }
                    Notification::make()->success()->title('تم تسجيل قرار المراجعة')->send();
                }),
            Action::make('adjust_cash_count')
                ->label('اعتماد تسوية الجرد')
                ->visible(fn (): bool => self::canAccess())
                ->form([
                    Hidden::make('operation_uuid')->default(fn () => (string) Str::uuid())->required()->rules(['uuid']),
                    Select::make('count_id')->label('الجرد المقبول — راجع الخزينة والفرق والدليل')
                        ->options(fn (): array => $this->countOptions())->searchable()->required()->rules(['integer', 'min:1']),
                    Select::make('classification')->label('تصنيف الفرق')->options([
                        'confirmed_cash_loss' => 'خسارة نقدية مثبتة',
                        'unattributed_cash_held' => 'فائض نقدي محتجز لغير معلوم المالك',
                    ])->required()->rules(['in:confirmed_cash_loss,unattributed_cash_held']),
                    TextInput::make('reference')->label('مرجع التسوية')->required()->minLength(3)->maxLength(150),
                    Textarea::make('reason')->label('سبب التسوية المثبت')->required()->minLength(20)->maxLength(500),
                    Textarea::make('evidence')->label('دليل التسوية')->required()->minLength(10)->maxLength(2000),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    abort_unless(self::canAccess(), 403);
                    $actor = Auth::guard('web')->user();
                    app(TreasuryRegisterService::class)->authorize($actor);
                    try {
                        if (config('database.financial_admin_bridge_worker')===true) {
                            app(\App\Services\FinancialAdminBridge::class)->execute('cash_adjustment',(int)$data['count_id'],[
                                'operation_uuid'=>strtolower($data['operation_uuid']),'reference'=>$data['reference'],
                                'classification'=>$data['classification'],'reason'=>$data['reason'],'evidence'=>$data['evidence']]);
                        } else {
                            app(GatedCashCountAdjustmentWriter::class)->adjust($actor, (int) $data['count_id'],
                                $data['reference'], $data['classification'], $data['reason'], $data['evidence'],
                                strtolower($data['operation_uuid']), now()->toDateTimeImmutable());
                        }
                    } catch (DomainException $error) {
                        throw ValidationException::withMessages(['data' => $error->getMessage()]);
                    }
                    Notification::make()->success()->title('تم اعتماد تسوية الجرد وترحيلها')->send();
                }),
        ];
    }

    private function heldActions():array
    {
        $labels=['held_assign'=>'إثبات ملكية النقد المحتجز','held_authorize'=>'تصريح صرف النقد المحتجز',
            'held_cancel'=>'إلغاء تصريح الصرف','held_payout'=>'إثبات الصرف الفعلي','held_credit'=>'تخصيص النقد لحساب المشترك',
            'held_release_propose'=>'اقتراح تحرير النقد','held_release_withdraw'=>'سحب اقتراح التحرير',
            'held_release_activation'=>'اعتماد تفعيل التحرير'];
        $actions=[];
        foreach ($labels as $operation=>$label) {
            $release=str_starts_with($operation,'held_release_');
            $existingUuid=in_array($operation,['held_cancel','held_payout','held_release_withdraw'],true);
            $form=[
                $release?Select::make('target_id')->label('الخزينة')->options(fn()=>$this->accountOptions())->searchable()->live()->required()
                    :Select::make('target_id')->label('الالتزام المحتجز')->options(fn()=>$this->heldLiabilityOptions())->searchable()->live()->required(),
                $existingUuid?Select::make('operation_uuid')->label($operation==='held_release_withdraw'?'اقتراح التحرير':'تصريح الصرف')
                    ->options(fn(\Filament\Schemas\Components\Utilities\Get $get)=>$this->heldDocumentOptions($operation,(int)$get('target_id')))
                    ->searchable()->required()->rules(['uuid'])
                    :Hidden::make('operation_uuid')->default(fn()=>(string)Str::uuid())->required()->rules(['uuid']),
            ];
            if (in_array($operation,['held_assign','held_authorize','held_payout','held_credit','held_release_propose'],true)) {
                $form[]=TextInput::make('amount_minor')->label('المبلغ بأصغر وحدة نقدية (100 = 1 ريال)')->integer()->minValue(1)->maxValue(999999999999)->required();
                $form[]=TextInput::make('reference')->label('مرجع المستند')->minLength(3)->maxLength(150)->required();
            }
            if ($operation==='held_assign') $form[]=TextInput::make('subscriber_id')->label('رقم المشترك')->integer()->minValue(1)->required();
            if (in_array($operation,['held_authorize','held_payout','held_credit'],true))
                $form[]=Select::make('assignment_uuid')->label('إثبات الملكية')
                    ->options(fn(\Filament\Schemas\Components\Utilities\Get $get)=>$this->heldDocumentOptions('assignment',(int)$get('target_id')))
                    ->searchable()->rules(['uuid'])->required();
            if ($operation==='held_authorize') $form[]=TextInput::make('executor_id')->label('رقم منفذ الصرف المستقل')->integer()->minValue(1)->required();
            if ($operation==='held_release_propose') $form[]=Select::make('credit_id')->label('مستند التخصيص')
                ->options(fn(\Filament\Schemas\Components\Utilities\Get $get)=>$this->heldDocumentOptions('credit',(int)$get('target_id')))
                ->searchable()->required();
            if ($operation==='held_release_activation') $form[]=Select::make('proposal_uuid')->label('اقتراح التحرير')
                ->options(fn(\Filament\Schemas\Components\Utilities\Get $get)=>$this->heldDocumentOptions('held_release_withdraw',(int)$get('target_id')))
                ->searchable()->rules(['uuid'])->required();
            $form[]=Textarea::make('evidence')->label('الدليل المستقل')->minLength(20)->maxLength(4000)->required();
            $actions[]=Action::make($operation)->label($label)
                ->visible(fn()=>self::canAccess() && config('database.financial_admin_bridge_worker')===true
                    && ($operation!=='held_release_activation' || config('financial_candidate.active_held_release')===true))
                ->form($form)->requiresConfirmation()->action(function(array $data) use($operation):void {
                    abort_unless(self::canAccess() && config('database.financial_admin_bridge_worker')===true,403);
                    $id=(int)$data['target_id'];
                    unset($data['target_id']);
                    foreach (['amount_minor','subscriber_id','executor_id','credit_id'] as $key)
                        if (isset($data[$key])) $data[$key]=(int)$data[$key];
                    foreach (['operation_uuid','assignment_uuid','proposal_uuid'] as $key)
                        if (isset($data[$key])) $data[$key]=strtolower($data[$key]);
                    try {
                        app(\App\Services\FinancialAdminBridge::class)->execute($operation,$id,$data);
                    } catch (DomainException $error) {
                        throw ValidationException::withMessages(['data'=>$error->getMessage()]);
                    }
                    Notification::make()->success()->title('تم تسجيل العملية المعتمدة')->body('معرّف العملية: '.$data['operation_uuid'])->send();
                });
        }
        return $actions;
    }

    private function heldLiabilityOptions():array
    {
        abort_unless(self::canAccess() && config('database.financial_admin_bridge_worker')===true,403);
        return DB::table('treasury_held_cash_liabilities as l')
            ->join('treasury_postings as p','p.id','=','l.treasury_posting_id')
            ->join('treasury_accounts as a','a.id','=','p.treasury_account_id')
            ->orderByDesc('l.id')->get(['l.id','l.amount_minor','a.code','a.name'])
            ->mapWithKeys(fn($row)=>[$row->id=>'#'.$row->id.' | '.$row->code.' — '.$row->name
                .' | أصل المبلغ: '.SignedMinor::decimal(SignedMinor::parse($row->amount_minor))])->all();
    }

    private function heldDocumentOptions(string $kind,int $id):array
    {
        abort_unless(self::canAccess() && config('database.financial_admin_bridge_worker')===true,403);
        if ($id<=0) return [];
        $query=match($kind) {
            'assignment'=>DB::table('treasury_held_cash_assignments as d')->where('d.liability_id',$id),
            'held_cancel','held_payout'=>DB::table('treasury_held_cash_payout_authorizations as d')
                ->join('treasury_held_cash_assignments as a','a.operation_uuid','=','d.assignment_uuid')
                ->where('a.liability_id',$id),
            'held_release_withdraw'=>DB::table('held_cash_release_proposals as d')->where('d.treasury_account_id',$id),
            'credit'=>DB::table('treasury_held_cash_credits as d')
                ->join('treasury_held_cash_assignments as a','a.operation_uuid','=','d.assignment_uuid')
                ->join('treasury_held_cash_liabilities as l','l.id','=','a.liability_id')
                ->join('treasury_postings as p','p.id','=','l.treasury_posting_id')->where('p.treasury_account_id',$id),
            default=>throw new DomainException('admin_held_selection'),
        };
        // Historical documents remain selectable for exact replay; availability
        // and independence are revalidated by the locked authority and writer.
        $key=$kind==='credit'?'id':'operation_uuid';
        $amount=$kind==='credit'?'d.amount':'d.amount_minor';
        return $query->orderByDesc('d.effective_on')->get(['d.'.$key.' as identity','d.reference','d.effective_on',$amount.' as displayed_amount'])
            ->mapWithKeys(fn($row)=>[$row->identity=>$row->reference.' | '.$row->effective_on.' | '
                .($kind==='credit'?(string)$row->displayed_amount:SignedMinor::decimal(SignedMinor::parse($row->displayed_amount)))
                .' | '.$row->identity])->all();
    }

    private function accountOptions(): array
    {
        abort_unless(self::canAccess(), 403);
        return DB::table('treasury_accounts')->where('channel', 'cash')
            ->where('opening_on', '<=', now('Asia/Aden')->toDateString())->orderBy('code')
            ->get(['id', 'code', 'name'])->mapWithKeys(fn ($row) => [$row->id => $row->code.' — '.$row->name])->all();
    }

    private function reviewOptions(): array
    {
        abort_unless(self::canAccess(), 403);
        $actor = Auth::guard('web')->user();
        $rows = DB::table('treasury_cash_counts as c')
            ->join('treasury_accounts as a', 'a.id', '=', 'c.treasury_account_id')
            ->leftJoin('treasury_cash_count_reviews as r', 'r.treasury_cash_count_id', '=', 'c.id')
            ->where('a.channel', 'cash')->where('c.counted_by', '!=', $actor->id)
            ->whereNull('r.id')->orderByDesc('c.id')
            ->get(['c.id', 'c.reference', 'c.counted_minor', 'c.recorded_minor', 'c.variance_minor',
                'c.observed_at', 'c.evidence', 'a.code', 'a.name']);
        $options = [];
        foreach ($rows as $row) {
            $options[$row->id] = '#'.$row->id.' | '.$row->code.' — '.$row->name.' | '.$row->reference
                .' | المعدود: '.SignedMinor::decimal(SignedMinor::parse($row->counted_minor))
                .' | المسجل: '.SignedMinor::decimal(SignedMinor::parse($row->recorded_minor))
                .' | الفرق: '.SignedMinor::decimal(SignedMinor::parse($row->variance_minor))
                .' | '.$row->observed_at.' | '.$row->evidence;
        }
        return $options;
    }

    private function countOptions(): array
    {
        abort_unless(self::canAccess(), 403);
        $actor = Auth::guard('web')->user();
        $rows = DB::table('treasury_cash_counts as c')
            ->join('treasury_cash_count_reviews as r', 'r.treasury_cash_count_id', '=', 'c.id')
            ->join('treasury_accounts as a', 'a.id', '=', 'c.treasury_account_id')
            ->where('a.channel', 'cash')->where('r.accepted', true)
            ->where('c.counted_by', '!=', $actor->id)->whereColumn('c.counted_by', '!=', 'r.reviewed_by')
            ->where('c.variance_minor', '!=', 0)->orderByDesc('c.id')
            ->get(['c.id', 'c.reference', 'c.variance_minor', 'c.observed_at', 'c.evidence',
                'r.evidence as review_evidence', 'a.code', 'a.name']);
        $options = [];
        foreach ($rows as $row) {
            $options[$row->id] = '#'.$row->id.' | '.$row->code.' — '.$row->name.' | '.$row->reference
                .' | '.SignedMinor::decimal(SignedMinor::parse($row->variance_minor))
                .' | '.$row->observed_at.' | '.$row->evidence.' | '.$row->review_evidence;
        }
        return $options;
    }
}
