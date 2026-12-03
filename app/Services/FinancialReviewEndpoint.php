<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Fixed signed review-document transport. No general routing, token activity,
 * direct financial posting, or close capability. Writers retain their locks,
 * actor checks, and independent review rules. */
final class FinancialReviewEndpoint
{
    public const PATH = 'api/financial-review/documents';
    public const ACTIONS = ['carry_transit_propose', 'carry_custody_propose',
        'carry_liability_propose', 'carry_approve', 'recoverable_propose', 'recoverable_approve'];

    public static function intent(string $action, int $id, array $data): array
    {
        if ($id <= 0) throw new DomainException('review_action_id');
        $keys = match ($action) {
            'carry_transit_propose', 'carry_custody_propose', 'recoverable_propose' =>
                ['due_on', 'reference', 'document_hash'],
            'carry_liability_propose' => ['source_key', 'due_on', 'reference', 'document_hash'],
            'carry_approve', 'recoverable_approve' => ['proposal_hash'],
            default => throw new DomainException('review_action_kind'),
        };
        if (array_diff($keys, array_keys($data)) !== [] || array_diff(array_keys($data), $keys) !== [])
            throw new DomainException('review_action_fields');
        foreach ($data as $key => $value) {
            if (!is_string($value) || strlen($value)>1024) throw new DomainException('review_action_fields');
            if (in_array($key,['document_hash','proposal_hash'],true) && !preg_match('/\A[0-9a-f]{64}\z/',$value))
                throw new DomainException('review_action_fields');
            if ($key==='due_on' && !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$value))
                throw new DomainException('review_action_fields');
            if ($key==='source_key' && !str_starts_with($value,'liability:'))
                throw new DomainException('review_action_fields');
        }
        return ['path'=>self::PATH,'body'=>['action'=>$action,'id'=>$id,'data'=>$data],
            'authority'=>[],'review_worker'=>true];
    }

    public function respond(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['testing','staging'])
            && config('database.financial_review_worker')===true,503);
        foreach (['financial_refund_verifier_worker','financial_bank_import_worker',
            'financial_front_read_worker','financial_http_write_worker','financial_admin_bridge_worker',
            'financial_close_worker'] as $flag) {
            abort_if(config('database.'.$flag)===true,503);
        }
        try {
            $id=FinancialAdminActionProof::reviewActor($request);
            $body=$request->json()->all();
            if (count($body)!==3 || !is_string($body['action']??null)
                || !is_int($body['id']??null) || !is_array($body['data']??null))
                throw new DomainException('review_action_fields');
            $intent=self::intent($body['action'],$body['id'],$body['data']);
        } catch (\Throwable) {
            abort(403);
        }
        try {
            app(FinancialReviewExecutionBoundary::class)->enter();
        } catch (\Throwable) {
            abort(503);
        }
        $actor=User::query()->find($id);
        abort_unless($actor && !$actor->isDisabled() && $actor->hasRole('super_admin'),403);
        $data=$intent['body']['data'];
        $target=$body['id'];
        auth('sanctum')->setUser($actor);
        try {
            $terms=app(FinancialTransitCarryTermsWriter::class);
            $recoverable=app(CustodyRecoverableWriter::class);
            $result=match($body['action']) {
                'carry_transit_propose'=>$terms->propose($actor,$target,$data['due_on'],$data['reference'],$data['document_hash']),
                'carry_custody_propose'=>$terms->proposeCustody($actor,$target,$data['due_on'],$data['reference'],$data['document_hash']),
                'carry_liability_propose'=>$terms->proposeLiability($actor,$data['source_key'],$target,$data['due_on'],$data['reference'],$data['document_hash']),
                'carry_approve'=>$terms->approve($actor,$target,$data['proposal_hash']),
                'recoverable_propose'=>$recoverable->propose($actor,$target,$data['due_on'],$data['reference'],$data['document_hash']),
                'recoverable_approve'=>$recoverable->approve($actor,$target,$data['proposal_hash']),
            };
            return response()->json($result);
        } catch (DomainException) {
            return response()->json(['message'=>'Review document rejected.'],409);
        } finally {
            app('auth')->forgetGuards();
        }
    }
}
