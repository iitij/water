<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/** Cryptographic verification only. The caller must authenticate the actor,
 * independently load the immutable source document and validate its financial
 * context. Live verification never accepts caller-supplied or archived keys. */
final class RefundSourceSignatureVerifier
{
    /** Deployment only. Reuse the same strict public-key shape, never a caller key. */
    public static function configuredPublicKeys(mixed $json): array
    {
        try {
            return CollectionSettlementSignature::configuredPublicKeys($json);
        } catch (DomainException) {
            throw new DomainException('refund_key_configuration');
        }
    }

    /** Archive is indexed by issuer and verified SHA-256 of the raw public key. */
    public static function configuredArchivedKeys(mixed $json):array
    {
        if (!is_string($json) || strlen($json)>131072) throw new DomainException('refund_key_configuration');
        try {
            $map=json_decode($json,false,8,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('refund_key_configuration');
        }
        if (!$map instanceof \stdClass) throw new DomainException('refund_key_configuration');
        $result=[];
        foreach ((array)$map as $issuer=>$entries) {
            if (!is_string($issuer) || !preg_match('/\A[a-z0-9][a-z0-9_-]{2,63}\z/',$issuer)
                || !$entries instanceof \stdClass) throw new DomainException('refund_key_configuration');
            $result[$issuer]=[];
            foreach ((array)$entries as $fingerprint=>$encoded) {
                $raw=is_string($encoded)?base64_decode($encoded,true):false;
                if (!is_string($fingerprint) || !preg_match('/\A[0-9a-f]{64}\z/',$fingerprint)
                    || $raw===false || strlen($raw)!==32 || base64_encode($raw)!==$encoded
                    || !hash_equals($fingerprint,hash('sha256',$raw)))
                    throw new DomainException('refund_key_configuration');
                $result[$issuer][$fingerprint]=$encoded;
            }
        }
        return $result;
    }

    public function verifyCurrent(array $document, string $issuer, string $sourceReference,
        string $signature): array
    {
        return $this->verify($document, $issuer, $sourceReference, $signature);
    }

    /** For reconstruction of already-approved evidence, never for new authority. */
    public function verifyHistorical(array $document, string $issuer, string $sourceReference,
        string $signature, string $fingerprint, ?string $approvalKey = null): array
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/', $fingerprint)) {
            throw new DomainException('completed_refund_source_evidence');
        }
        return $this->verify($document, $issuer, $sourceReference, $signature, $fingerprint, $approvalKey);
    }

    /** Validate the exact statement and key fingerprint before a separate
     * authorizer can bind its bytes to a one-use permit. No permit is issued here. */
    public function verifyCurrentBinding(array $document, array $binding): array
    {
        ksort($document, SORT_STRING);
        foreach (['document', 'statement', 'issuer', 'source_reference', 'signature', 'key_fingerprint'] as $field) {
            if (! is_string($binding[$field] ?? null)) throw new DomainException('completed_refund_source_evidence');
        }
        if ($binding['document'] !== json_encode($document, JSON_THROW_ON_ERROR)
            || ! preg_match('/\A[a-z0-9][a-z0-9_-]{2,63}\z/', $binding['issuer'])
            || ! preg_match('/\A[A-Z0-9][A-Z0-9._\\/-]{2,149}\z/', $binding['source_reference'])) {
            throw new DomainException('completed_refund_source_evidence');
        }
        $proof = $this->verifyCurrent($document, $binding['issuer'], $binding['source_reference'], $binding['signature']);
        if (! hash_equals($proof['statement'], $binding['statement'])
            || ! hash_equals($proof['fingerprint'], $binding['key_fingerprint'])) {
            throw new DomainException('completed_refund_source_evidence');
        }
        return $proof;
    }

    private function verify(array $document, string $issuer, string $sourceReference,
        string $signature, ?string $historicalFingerprint = null, ?string $approvalKey = null): array
    {
        $trusted = config('financial_candidate.refund_source_public_keys', []);
        $encodedKey = is_array($trusted) ? ($trusted[$issuer] ?? null) : null;
        if ($approvalKey !== null) {
            $encodedKey = $approvalKey;
        } elseif ($historicalFingerprint !== null) {
            $current = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;
            if ($current === false || ! hash_equals($historicalFingerprint, hash('sha256', $current))) {
                $archive = config('financial_candidate.refund_source_archived_public_keys', []);
                $encodedKey = is_array($archive) && is_array($archive[$issuer] ?? null)
                    ? ($archive[$issuer][$historicalFingerprint] ?? null) : null;
            }
        }
        if (! function_exists('sodium_crypto_sign_verify_detached') || ! is_string($encodedKey)) {
            throw new DomainException('completed_refund_source_untrusted');
        }
        $key = base64_decode($encodedKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($key) !== $encodedKey
            || ($historicalFingerprint !== null && ! hash_equals($historicalFingerprint, hash('sha256', $key)))) {
            throw new DomainException('completed_refund_source_untrusted');
        }
        $sig = strlen($signature) === 88 ? base64_decode($signature, true) : false;
        $statement = CompletedCashRefundRequest::sourceStatement($document, $issuer, $sourceReference);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || base64_encode($sig) !== $signature
            || ! sodium_crypto_sign_verify_detached($sig, $statement, $key)) {
            throw new DomainException('completed_refund_source_signature');
        }
        return ['encoded_key' => $encodedKey, 'fingerprint' => hash('sha256', $key), 'statement' => $statement];
    }
}
