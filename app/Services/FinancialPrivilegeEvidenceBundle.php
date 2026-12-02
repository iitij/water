<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/** Detached, short-lived privilege evidence. No business or close authority.
 * Trust roots and expected challenge must come from a separate deployment verifier.
 */
final class FinancialPrivilegeEvidenceBundle
{
    public const ROLES = ['runtime', 'review', 'close'];
    private const MAX_AGE_SECONDS = 300;

    /** Parse deployment-pinned Ed25519 public keys. Empty means close is disabled. */
    public static function configuredPublicKeys(string $json): array
    {
        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('privilege_evidence_trust_roots_invalid');
        }
        if (! $decoded instanceof \stdClass) {
            throw new DomainException('privilege_evidence_trust_roots_invalid');
        }
        $encoded = get_object_vars($decoded);
        if ($encoded === []) return [];

        $roles = self::ROLES;
        sort($roles, SORT_STRING);
        $providedRoles = array_keys($encoded);
        sort($providedRoles, SORT_STRING);
        if ($providedRoles !== $roles) {
            throw new DomainException('privilege_evidence_trust_roles_invalid');
        }

        $keys = [];
        foreach ($roles as $role) {
            $value = $encoded[$role];
            $binary = is_string($value) ? base64_decode($value, true) : false;
            if (! is_string($binary) || strlen($binary) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || base64_encode($binary) !== $value) {
                throw new DomainException('privilege_evidence_public_key_invalid');
            }
            $keys[$role] = $binary;
        }
        if (count(array_unique($keys)) !== count(self::ROLES)) {
            throw new DomainException('privilege_evidence_trust_roots_not_distinct');
        }
        return $keys;
    }

    public function sign(array $observation, string $secretKey): array
    {
        $this->validate($observation);
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new DomainException('privilege_evidence_signing_key_invalid');
        }
        return ['observation' => $observation,
            'signature' => sodium_bin2hex(sodium_crypto_sign_detached($this->bytes($observation), $secretKey))];
    }

    /** Expected context and role keys are trusted verifier inputs, not envelope data.
     * This validates one challenge, not durable consumption or continuing grants. */
    public function verify(array $envelopes, array $context, array $identities, array $publicKeys, int $now): array
    {
        $issues = [];
        $seen = [];
        if (count($envelopes) !== 3 || count($identities) !== 3 || count($publicKeys) !== 3) {
            $issues[] = 'privilege_evidence_role_set_invalid';
        }
        foreach (self::ROLES as $role) {
            if (! is_string($publicKeys[$role] ?? null) || strlen($publicKeys[$role]) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || ! is_string($identities[$role] ?? null)
                || ! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identities[$role])) {
                $issues[] = 'privilege_evidence_trust_root_invalid';
            }
        }
        if ($issues !== []) return $this->result($issues);
        if (count(array_unique($publicKeys)) !== 3 || count(array_unique(array_map(
            static fn (string $identity): string => explode('@', $identity, 2)[0], $identities))) !== 3) {
            return $this->result(['privilege_evidence_trust_roots_not_distinct']);
        }
        foreach ($envelopes as $envelope) {
            try {
                if (! is_array($envelope) || count($envelope) !== 2 || ! is_array($envelope['observation'] ?? null)
                    || ! is_string($envelope['signature'] ?? null)
                    || ! preg_match('/\A[0-9a-f]{128}\z/', $envelope['signature'])) {
                    throw new DomainException('privilege_evidence_envelope_invalid');
                }
                $o = $envelope['observation'];
                $this->validate($o);
                $role = $o['role'];
                if (isset($seen[$role])) throw new DomainException('privilege_evidence_duplicate_role');
                $seen[$role] = true;
                if (! sodium_crypto_sign_verify_detached(sodium_hex2bin($envelope['signature']),
                    $this->bytes($o), $publicKeys[$role])) {
                    throw new DomainException('privilege_evidence_signature_invalid');
                }
                foreach (['deployment', 'revision', 'challenge', 'server_uuid', 'database'] as $key) {
                    if (($context[$key] ?? null) !== $o[$key]) {
                        throw new DomainException('privilege_evidence_context_mismatch');
                    }
                }
                if (array_key_exists('close_intent_hash', $context) !== array_key_exists('close_intent_hash', $o)
                    || (array_key_exists('close_intent_hash', $context) && $context['close_intent_hash'] !== $o['close_intent_hash'])) {
                    throw new DomainException('privilege_evidence_context_mismatch');
                }
                if ($o['identity'] !== $identities[$role]) {
                    throw new DomainException('privilege_evidence_identity_mismatch');
                }
                if ($o['observed_at'] > $now || $o['observed_at'] < $now - self::MAX_AGE_SECONDS) {
                    throw new DomainException('privilege_evidence_stale_or_future');
                }
                if ($o['accepted'] !== true) throw new DomainException('privilege_evidence_policy_rejected');
            } catch (DomainException $e) {
                $issues[] = $e->getMessage();
            } catch (\Throwable) {
                $issues[] = 'privilege_evidence_unverifiable';
            }
        }
        if (array_diff(self::ROLES, array_keys($seen)) !== []) $issues[] = 'privilege_evidence_role_missing';
        return $this->result($issues);
    }

    private function validate(array $o): void
    {
        $keys = ['accepted', 'challenge', 'database', 'deployment', 'identity', 'observed_at', 'revision', 'role', 'server_uuid'];
        if (array_key_exists('close_intent_hash', $o)) {
            if (! is_string($o['close_intent_hash']) || ! preg_match('/\A[0-9a-f]{64}\z/', $o['close_intent_hash'])) {
                throw new DomainException('privilege_evidence_observation_invalid');
            }
            $keys[] = 'close_intent_hash';
            sort($keys, SORT_STRING);
        }
        $actual = array_keys($o);
        sort($actual, SORT_STRING);
        if ($actual !== $keys || ! is_bool($o['accepted']) || ! is_int($o['observed_at']) || $o['observed_at'] <= 0
            || ! in_array($o['role'], self::ROLES, true)) {
            throw new DomainException('privilege_evidence_observation_invalid');
        }
        foreach (['challenge' => '/\A[0-9a-f]{64}\z/', 'revision' => '/\A[0-9a-f]{40}\z/',
            'server_uuid' => '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/',
            'database' => '/\A[A-Za-z0-9_]{1,64}\z/', 'deployment' => '/\A[A-Za-z0-9_-]{1,64}\z/',
            'identity' => '/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/'] as $key => $pattern) {
            if (! is_string($o[$key]) || preg_match($pattern, $o[$key]) !== 1) {
                throw new DomainException('privilege_evidence_observation_invalid');
            }
        }
    }

    private function bytes(array $observation): string
    {
        ksort($observation, SORT_STRING);
        return "water.financial.privilege-evidence.v1\n".json_encode($observation, JSON_THROW_ON_ERROR);
    }

    private function result(array $issues): array
    {
        $issues = array_values(array_unique($issues));
        sort($issues, SORT_STRING);
        return ['bundle_verified' => $issues === [], 'issues' => $issues,
            'exclusive_entrypoints_verified' => false, 'closure_authorized' => false];
    }
}
