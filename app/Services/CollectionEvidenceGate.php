<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Scope-first transaction for evidence-only collection submissions and rejections.
 * The observed instrument/receipt date is provenance, not a posting date.
 * Financial approvals remain with their dedicated posting writers.
 */
final class CollectionEvidenceGate
{
    /**
     * The legacy unbound path exists only for isolated tests and local
     * development. A missing financial scope must never silently turn a
     * staging/production evidence write into an ordinary database transaction.
     */
    public static function legacyFallbackAllowed(string $environment, bool $candidate, bool $scopeExists): bool
    {
        return ! $candidate && ! $scopeExists && in_array($environment, ['testing', 'local'], true);
    }

    public function run(User $actor, callable $authorize, callable $work,?int $verifier=null): array
    {
        $candidate = $verifier!==null || config('database.financial_http_write_worker') === true
            || config('financial_candidate.collection_evidence') === true;
        $scopeExists = DB::table('financial_scopes')->where('scope_key', 'water')->exists();
        if (self::legacyFallbackAllowed(app()->environment(), $candidate, $scopeExists)) {
            return DB::transaction(function () use ($actor, $work): array {
                if (DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->first()) {
                    throw new ConflictHttpException('financial_scope_configured_retry');
                }
                return $work($actor);
            }, 3);
        }
        if (! $scopeExists) {
            throw new ConflictHttpException('financial_scope_not_configured');
        }
        abort_unless(app()->environment(['testing', 'staging']), 503);
        $now = now()->toDateTimeImmutable();
        try {
            $day=$now->setTimezone(new \DateTimeZone('Asia/Aden'))->format('Y-m-d');
            $action=function () use ($actor,$authorize,$work): array {
                    try {
                        $active = app(CollectionEvidenceAuditProtection::class)->active()
                            && app(CollectionEvidencePeriodProtection::class)->active()
                            && app(FinancialEvidenceDestinationProtection::class)->active();
                    } catch (\LogicException $error) {
                        throw new \DomainException('collection_evidence_write_protection_missing', 0, $error);
                    }
                    if (! $active) throw new \DomainException('collection_evidence_write_protection_missing');
                    if (! DB::table('payment_issuance_locks')->where('id', 1)->lockForUpdate()->first()) {
                        throw new \LogicException('Payment issuance lock missing.');
                    }
                    $current = FinancialActorBoundary::lock($actor);
                    abort_if($current->isDisabled(), 403);
                    $current->setRelation('roles', $current->roles()->lockForUpdate()->get());
                    $current->setRelation('permissions', $current->permissions()->lockForUpdate()->get());
                    $authorize($current);
                    return $work($current);
                };
            if ($verifier!==null && DB::transactionLevel()===1) {
                app(RefundSourcePermitIssuer::class)->assertLocked($verifier);
                $context=FinancialWriteGate::currentContext();
                if ($context['scope']!=='water' || $context['effective_on']!==$day)
                    throw new DomainException('collection_evidence_permit_context');
                return $action();
            }
            return app(FinancialWriteGate::class)->withinOpenPeriod('water',$day,$now,$action);
        } catch (DomainException $error) {
            throw new ConflictHttpException($error->getMessage(), $error);
        }
    }
}
