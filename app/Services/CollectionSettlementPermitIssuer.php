<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Internal candidate issuer. No public route or runtime credentials.
 * The signed statement is the permit payload; a financial executor must
 * reconstruct it independently and consume it atomically before posting. */
final class CollectionSettlementPermitIssuer
{
    public const OPERATION = 'collection_settlement';

    public function prepare(User $actor, string $kind, int $id, int $destination, ?int $lineId,
        string $day, string $reference, ?string $bankReference, string $evidence,
        string $issuer, string $signature): string
    {
        CompletedCashRefundRequest::authenticated($actor);
        $boundary = app(RefundSourcePermitIssuer::class);
        $connection = $boundary->enter();

        return DB::transaction(function () use ($actor, $kind, $id, $destination, $lineId, $day,
            $reference, $bankReference, $evidence, $issuer, $signature, $boundary, $connection): string {
            $boundary->assertLocked($connection);
            $document = app(CollectionSettlementDocument::class)->locked($actor, $kind, $id,
                $destination, $lineId, $day, $reference, $bankReference, $evidence, $connection);
            $proof = app(CollectionSettlementSignature::class)->verifyCurrent($document, $issuer, $signature);
            $boundary->assertLocked($connection);
            return $boundary->issueLocked($connection, $document['actor_id'], $document['period_id'],
                self::payload($proof), self::OPERATION);
        });
    }

    public static function payload(array $proof): string
    {
        foreach (['statement', 'issuer', 'fingerprint', 'signature'] as $key) {
            if (! is_string($proof[$key] ?? null) || $proof[$key] === '') {
                throw new DomainException('settlement_permit_payload');
            }
        }
        return json_encode([$proof['statement'], $proof['issuer'], $proof['fingerprint'], $proof['signature']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
