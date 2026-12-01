<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/**
 * Domain-separated settlement evidence. The caller must reconstruct the document
 * from authenticated actor, locked source, destination and open-period rows.
 * Verification alone does not issue/consume a permit or authorize a write.
 */
final class CollectionSettlementSignature
{
    /** Deployment input only. Fail closed on malformed or private key material. */
    public static function configuredPublicKeys(mixed $json): array
    {
        if (!is_string($json) || strlen($json)>32768) throw new DomainException('settlement_key_configuration');
        try {
            $decoded=json_decode($json,false,8,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('settlement_key_configuration');
        }
        if (!$decoded instanceof \stdClass) throw new DomainException('settlement_key_configuration');
        $keys=(array)$decoded;
        foreach ($keys as $issuer=>$encoded) {
            $key=is_string($encoded)?base64_decode($encoded,true):false;
            if (!is_string($issuer) || !preg_match('/\A[a-z0-9][a-z0-9_-]{2,63}\z/',$issuer)
                || $key===false || strlen($key)!==32 || base64_encode($key)!==$encoded)
                throw new DomainException('settlement_key_configuration');
        }
        return $keys;
    }

    public static function statement(array $document, string $issuer): string
    {
        $fields = ['operation', 'actor_id', 'source_id', 'source_uuid', 'source_hash',
            'amount_minor', 'destination_id', 'line_id', 'effective_on', 'period_id',
            'period_version', 'fence_epoch', 'reference', 'bank_reference', 'evidence_hash'];
        $keys = array_keys($document);
        sort($keys, SORT_STRING);
        sort($fields, SORT_STRING);
        if ($keys !== $fields || ! preg_match('/\A[a-z0-9][a-z0-9_-]{2,63}\z/', $issuer)
            || ! in_array($document['operation'], ['claim', 'late_bank', 'late_cash', 'already_counted'], true)) {
            throw new DomainException('settlement_signature_document');
        }
        foreach (['actor_id', 'source_id', 'destination_id', 'period_id', 'amount_minor'] as $field) {
            if (! is_int($document[$field]) || $document[$field] <= 0) {
                throw new DomainException('settlement_signature_document');
            }
        }
        foreach (['period_version', 'fence_epoch'] as $field) {
            if (! is_int($document[$field]) || $document[$field] < 0) {
                throw new DomainException('settlement_signature_document');
            }
        }
        $cash = in_array($document['operation'], ['late_cash', 'already_counted'], true);
        $lateBank = $document['operation'] === 'late_bank';
        if (($cash ? $document['line_id'] !== null : (! is_int($document['line_id']) || $document['line_id'] <= 0))
            || ($lateBank ? ! self::referenceValid($document['bank_reference']) : $document['bank_reference'] !== null)
            || ! self::referenceValid($document['reference'])
            || ! is_string($document['source_uuid'])
            || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $document['source_uuid'])) {
            throw new DomainException('settlement_signature_document');
        }
        foreach (['source_hash', 'evidence_hash'] as $field) {
            if (! is_string($document[$field]) || ! preg_match('/\A[0-9a-f]{64}\z/', $document[$field])) {
                throw new DomainException('settlement_signature_document');
            }
        }
        $date = $document['effective_on'];
        if (! is_string($date) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new DomainException('settlement_signature_document');
        }
        ksort($document, SORT_STRING);
        return "water.collection-settlement.v1\n".json_encode([
            'issuer' => $issuer, 'scope' => 'water', 'currency' => 'YER', 'document' => $document,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function referenceValid(mixed $reference): bool
    {
        return is_string($reference) && trim($reference) === $reference
            && mb_strlen($reference) >= 3 && mb_strlen($reference) <= 150;
    }

    public function verifyCurrent(array $document, string $issuer, string $signature): array
    {
        $statement = self::statement($document, $issuer);
        // Settlement keys are distinct from refund/close keys and never supplied
        // by the requester. No archive fallback for new authorization.
        $keys = config('financial_candidate.settlement_source_public_keys', []);
        $encoded = is_array($keys) ? ($keys[$issuer] ?? null) : null;
        if (! function_exists('sodium_crypto_sign_verify_detached') || ! is_string($encoded)) {
            throw new DomainException('settlement_signature_untrusted');
        }
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($key) !== $encoded) {
            throw new DomainException('settlement_signature_untrusted');
        }
        $sig = strlen($signature) === 88 ? base64_decode($signature, true) : false;
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || base64_encode($sig) !== $signature
            || ! sodium_crypto_sign_verify_detached($sig, $statement, $key)) {
            throw new DomainException('settlement_signature_invalid');
        }
        return ['statement' => $statement, 'fingerprint' => hash('sha256', $key),
            'signature' => $signature, 'issuer' => $issuer];
    }
}
