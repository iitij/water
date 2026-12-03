<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\FinancialAdminBridge;
use App\Services\FinancialReviewEndpoint;
use App\Support\SignedMinor;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only admin UI. Every mutation is delegated to the review worker. */
final class FinancialReviewDocuments extends Page
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-document-check';
    protected static string | \UnitEnum | null $navigationGroup = 'الفوترة والتحصيل';
    protected static ?string $title = 'مستندات المراجعة المالية';
    protected static ?string $slug = 'financial-review-documents';
    protected string $view = 'filament.pages.financial-review-documents';

    public static function canAccess(): bool
    {
        $actor=Auth::guard('web')->user();
        return app()->environment(['testing','staging'])
            && config('database.financial_admin_bridge_worker')===true
            && is_string(config('financial_candidate.admin_action_review_origin'))
            && config('financial_candidate.admin_action_review_origin')!==''
            && $actor instanceof User && !$actor->isCurrentlyDisabled() && $actor->hasRole('super_admin');
    }

    protected function getHeaderActions(): array
    {
        $labels=['carry_transit_propose'=>'اقتراح ترحيل الأموال في الطريق',
            'carry_custody_propose'=>'اقتراح ترحيل العهد النقدية',
            'carry_liability_propose'=>'اقتراح ترحيل الالتزامات المحتجزة',
            'carry_approve'=>'اعتماد مستند الترحيل',
            'recoverable_propose'=>'اقتراح مستند العجز المستحق',
            'recoverable_approve'=>'مراجعة مستند العجز المستحق'];
        $actions=[];
        foreach (FinancialReviewEndpoint::ACTIONS as $operation) {
            $approval=in_array($operation,['carry_approve','recoverable_approve'],true);
            $form=$approval?[
                Select::make('proposal')->label('المستند وبصمته والمرجع والمبلغ')
                    ->options(fn()=> $this->proposalOptions($operation))->searchable()->required(),
            ]: [
                Select::make('target_id')->label(match($operation) {
                    'carry_transit_propose'=>'التحويل المرسل',
                    'carry_liability_propose'=>'المسؤول عن متابعة الالتزام',
                    default=>'جلسة الصندوق',
                })->options(fn()=> $this->sourceOptions($operation))->searchable()->required(),
                ...($operation==='carry_liability_propose'?[
                    Select::make('source_key')->label('مصدر الالتزام الأصلي')
                        ->options(fn()=> $this->liabilityOptions())->searchable()->required(),
                ]:[]),
                DatePicker::make('due_on')->label('تاريخ الاستحقاق المثبت في المستند')->required(),
                TextInput::make('reference')->label('مرجع المستند الخارجي')->required()->minLength(3)->maxLength(255),
                TextInput::make('document_hash')->label('بصمة SHA-256 للمستند الأصلي')->required()
                    ->rules(['regex:/\A[0-9a-f]{64}\z/']),
            ];
            $actions[]=Action::make($operation)->label($labels[$operation])->visible(fn()=>self::canAccess())
                ->form($form)->requiresConfirmation()
                ->modalDescription('تسجيل مستند مراجعة فقط؛ لا ينشئ قيداً أو يعترف بذمة مالية أو يغلق الفترة.')
                ->action(function(array $data) use($operation,$approval):void {
                    abort_unless(self::canAccess(),403);
                    try {
                        if ($approval) {
                            if (!is_string($data['proposal']??null)
                                || !preg_match('/\A([1-9][0-9]*):([0-9a-f]{64})\z/',$data['proposal'],$parts))
                                throw new DomainException('review_action_fields');
                            $target=SignedMinor::parseUnsigned($parts[1]);
                            $body=['proposal_hash'=>$parts[2]];
                        } else {
                            $target=SignedMinor::parseUnsigned((string)$data['target_id']);
                            $body=['due_on'=>(string)$data['due_on'],'reference'=>(string)$data['reference'],
                                'document_hash'=>(string)$data['document_hash']];
                            if ($operation==='carry_liability_propose') $body['source_key']=(string)$data['source_key'];
                        }
                        $result=app(FinancialAdminBridge::class)->execute($operation,$target,$body);
                        if (($result['closure_authorized']??null)!==false || !is_bool($result['created']??null)
                            || ($operation==='recoverable_approve' && ($result['financial_recognition_authorized']??null)!==false))
                            throw new DomainException('review_response_unconfirmed');
                    } catch (DomainException $error) {
                        throw ValidationException::withMessages(['data'=>$error->getMessage()]);
                    }
                    Notification::make()->success()->title($result['created']?'تم تسجيل مستند المراجعة':'المستند مسجل مسبقاً')
                        ->body('لم يُنشأ قيد مالي ولم تُغلق الفترة.')->send();
                });
        }
        return $actions;
    }

    private function sourceOptions(string $operation): array
    {
        abort_unless(self::canAccess(),403);
        if ($operation==='carry_transit_propose') {
            return DB::table('treasury_transfers as t')
                ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('treasury_transfer_receipts as r')->whereColumn('r.treasury_transfer_id','t.id'))
                ->orderByDesc('t.id')->limit(500)->get(['t.id','t.dispatched_on','t.amount_minor','t.from_account_id','t.to_account_id'])
                ->mapWithKeys(fn($r)=>[$r->id=>'#'.$r->id.' | '.$r->dispatched_on.' | أصل المبلغ: '
                    .SignedMinor::decimal(SignedMinor::parse($r->amount_minor)).' | '.$r->from_account_id.' → '.$r->to_account_id])->all();
        }
        if ($operation==='carry_liability_propose') {
            return User::role('super_admin')->whereNull('disabled_at')->orderBy('name')->limit(500)
                ->get(['id','name'])->mapWithKeys(fn($r)=>[$r->id=>$r->name.' #'.$r->id])->all();
        }
        $query=DB::table('cash_sessions')->where('state','approved')->where('settlement_basis','physical_cash');
        $query=$operation==='recoverable_propose'?$query->where('variance_amount','<',0):$query->where('variance_amount',0);
        return $query->orderByDesc('id')->limit(500)->get(['id','user_id','session_date','counted_amount','variance_amount'])
            ->mapWithKeys(fn($r)=>[$r->id=>'#'.$r->id.' | '.$r->session_date.' | المحصل #'.$r->user_id
                .' | المعدود: '.$r->counted_amount.' | الفرق الأصلي: '.$r->variance_amount])->all();
    }

    private function liabilityOptions(): array
    {
        abort_unless(self::canAccess(),403);
        $options=[];
        foreach (DB::table('treasury_held_cash_liabilities')->orderByDesc('id')->limit(500)->get(['id','amount_minor']) as $row) {
            $options['liability:lot-'.$row->id]='التزام #'.$row->id.' | أصل المبلغ: '.SignedMinor::decimal(SignedMinor::parse($row->amount_minor));
        }
        foreach (DB::table('treasury_held_cash_assignments')->orderByDesc('id')->limit(500)->get(['operation_uuid','liability_id','subscriber_id','amount_minor']) as $row) {
            $options['liability:assignment-'.$row->operation_uuid]='ملكية الالتزام #'.$row->liability_id
                .' | المشترك #'.$row->subscriber_id.' | أصل المبلغ: '.SignedMinor::decimal(SignedMinor::parse($row->amount_minor))
                .' | '.$row->operation_uuid;
        }
        return $options;
    }

    private function proposalOptions(string $operation): array
    {
        abort_unless(self::canAccess(),403);
        $carry=$operation==='carry_approve';
        $actor=Auth::guard('web')->id();
        $query=DB::table(($carry?'financial_carry_terms':'custody_recoverable_proposals').' as p')
            ->join('financial_periods as f','f.id','=','p.period_id')
            ->where('f.scope_key','water')->where('f.state','OPEN')
            ->where('f.start_on','<=',now('Asia/Aden')->toDateString())->where('f.next_on','>',now('Asia/Aden')->toDateString())
            ->where('p.proposed_by','!=',$actor);
        $query=$carry?$query->where('p.responsible_user_id','!=',$actor):$query->where('p.collector_id','!=',$actor);
        $options=[];
        foreach ($query->orderByDesc('p.id')->limit(500)->get(['p.*']) as $row) {
            $payload=json_decode($row->proposal_json,true);
            if (!is_array($payload) || !preg_match('/\A[0-9a-f]{64}\z/',(string)$row->proposal_hash)) continue;
            $key=($carry?$row->id:$row->cash_session_id).':'.$row->proposal_hash;
            $options[$key]='#'.$row->id.' | '.($carry?$row->source_key:'جلسة #'.$row->cash_session_id)
                .' | '.SignedMinor::decimal(SignedMinor::parse($row->amount_minor))
                .' | الاستحقاق: '.($payload['due_on']??'')
                .' | المرجع: '.($payload['document_reference']??'')
                .' | بصمة الدليل: '.($payload[$carry?'document_hash':'entitlement_hash']??'')
                .' | بصمة المقترح: '.$row->proposal_hash;
        }
        return $options;
    }
}
