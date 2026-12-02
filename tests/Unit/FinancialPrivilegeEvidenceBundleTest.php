<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinancialPrivilegeEvidenceBundle;
use Tests\TestCase;

final class FinancialPrivilegeEvidenceBundleTest extends TestCase
{
    public function test_challenge_journal_refuses_non_durable_settings_and_preserves_consumption(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'water_challenge_');
        $this->assertNotFalse($path);
        $open = static fn () => new \PDO('sqlite:'.$path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $reject = function (callable $action): void {
            try {
                $action();
                $this->fail('Unsafe challenge journal accepted.');
            } catch (\DomainException $error) {
                $this->assertSame('privilege_challenge_store_not_durable', $error->getMessage());
            }
        };
        $context = ['deployment' => 'staging', 'revision' => str_repeat('a', 40),
            'server_uuid' => '11111111-2222-3333-4444-555555555555', 'database' => 'water'];
        $now = 1795880000;
        try {
            $pdo = $open();
            foreach (['OFF', 'MEMORY'] as $mode) {
                $this->assertSame(strtolower($mode), $pdo->query('PRAGMA journal_mode = '.$mode)->fetchColumn());
                $reject(fn () => new \App\Services\FinancialPrivilegeChallengeJournal($pdo));
            }
            $pdo->query('PRAGMA journal_mode = DELETE')->fetchColumn();
            $journal = new \App\Services\FinancialPrivilegeChallengeJournal($pdo);
            $challenge = $journal->issue($context, $now);
            $bound = $context + ['challenge' => $challenge];
            $envelopes = $identities = $keys = [];
            foreach (FinancialPrivilegeEvidenceBundle::ROLES as $role) {
                $pair = sodium_crypto_sign_keypair();
                $keys[$role] = sodium_crypto_sign_publickey($pair);
                $identities[$role] = 'water_'.$role.'@%';
                $envelopes[] = app(FinancialPrivilegeEvidenceBundle::class)->sign(
                    $bound + ['role' => $role, 'identity' => $identities[$role], 'observed_at' => $now, 'accepted' => true],
                    sodium_crypto_sign_secretkey($pair));
            }
            $pdo->exec('PRAGMA synchronous = OFF');
            $reject(fn () => $journal->issue($context, $now));
            $reject(fn () => $journal->consume($envelopes, $bound, $identities, $keys, $now));
            $pdo->exec('PRAGMA synchronous = FULL');
            $pdo->query('PRAGMA journal_mode = MEMORY')->fetchColumn();
            $reject(fn () => $journal->consume($envelopes, $bound, $identities, $keys, $now));
            $pdo->query('PRAGMA journal_mode = DELETE')->fetchColumn();
            $this->assertTrue($journal->consume($envelopes, $bound, $identities, $keys, $now)['challenge_consumed']);
            unset($journal, $pdo);
            $pdo = $open();
            $journal = new \App\Services\FinancialPrivilegeChallengeJournal($pdo);
            $result = $journal->consume($envelopes, $bound, $identities, $keys, $now);
            $this->assertFalse($result['challenge_consumed']);
            $this->assertSame(['privilege_challenge_already_consumed'], $result['issues']);
        } finally {
            unset($journal, $pdo);
            unlink($path);
        }
    }

    public function test_independent_signatures_bind_challenge_deployment_revision_identity_and_freshness(): void
    {
        $service = app(FinancialPrivilegeEvidenceBundle::class);
        $context = ['deployment' => 'staging', 'revision' => str_repeat('a', 40),
            'challenge' => str_repeat('b', 64), 'server_uuid' => '11111111-2222-3333-4444-555555555555',
            'database' => 'water'];
        $now = 1795880000;
        $envelopes = $identities = $keys = $secrets = [];
        foreach (FinancialPrivilegeEvidenceBundle::ROLES as $role) {
            $pair = sodium_crypto_sign_keypair();
            $keys[$role] = sodium_crypto_sign_publickey($pair);
            $secrets[$role] = sodium_crypto_sign_secretkey($pair);
            $identities[$role] = 'water_'.$role.'@%';
            $envelopes[] = $service->sign($context + ['role' => $role, 'identity' => $identities[$role],
                'observed_at' => $now, 'accepted' => true], $secrets[$role]);
        }
        $verify = fn ($e, $c = null, $t = null, $k = null, $i = null) =>
            $service->verify($e, $c ?? $context, $i ?? $identities, $k ?? $keys, $t ?? $now);
        $result = $verify($envelopes);
        $this->assertTrue($result['bundle_verified']);
        $this->assertFalse($result['closure_authorized']);
        $this->assertFalse($result['exclusive_entrypoints_verified']);
        $this->assertTrue($verify(array_reverse($envelopes))['bundle_verified']);
        $boundContext = $context + ['close_intent_hash' => str_repeat('e', 64)];
        $bound = array_map(fn ($e) => $service->sign($e['observation'] + [
            'close_intent_hash' => $boundContext['close_intent_hash']], $secrets[$e['observation']['role']]), $envelopes);
        $this->assertTrue($verify($bound, $boundContext)['bundle_verified']);
        $this->assertFalse($verify($envelopes, $boundContext)['bundle_verified']);
        $this->assertFalse($verify($bound, $context)['bundle_verified']);
        $this->assertFalse($verify($bound, array_replace($boundContext, ['close_intent_hash' => str_repeat('f', 64)]))['bundle_verified']);
        foreach (['deployment' => 'other', 'revision' => str_repeat('c', 40),
            'challenge' => str_repeat('d', 64), 'database' => 'other',
            'server_uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'] as $field => $value) {
            $this->assertContains('privilege_evidence_context_mismatch',
                $verify($envelopes, array_replace($context, [$field => $value]))['issues']);
        }
        $this->assertTrue($verify($envelopes, null, $now + 300)['bundle_verified']);
        $this->assertContains('privilege_evidence_stale_or_future', $verify($envelopes, null, $now + 301)['issues']);
        $this->assertContains('privilege_evidence_stale_or_future', $verify($envelopes, null, $now - 1)['issues']);
        $bad = $envelopes;
        $bad[0]['observation']['accepted'] = false;
        $this->assertContains('privilege_evidence_signature_invalid', $verify($bad)['issues']);
        $bad[0] = $service->sign($bad[0]['observation'], $secrets['runtime']);
        $this->assertContains('privilege_evidence_policy_rejected', $verify($bad)['issues']);
        $bad = $envelopes;
        $bad[0] = $service->sign($bad[0]['observation'], $secrets['review']);
        $this->assertContains('privilege_evidence_signature_invalid', $verify($bad)['issues']);
        $bad = $envelopes;
        $bad[1] = $bad[0];
        $this->assertContains('privilege_evidence_duplicate_role', $verify($bad)['issues']);
        $this->assertFalse($verify(array_slice($envelopes, 0, 2))['bundle_verified']);
        $this->assertFalse($verify($envelopes, null, null, array_replace($keys, ['review' => $keys['runtime']]))['bundle_verified']);
        $this->assertFalse($verify($envelopes, null, null, null, array_replace($identities, ['close' => 'other@%']))['bundle_verified']);
    }

    public function test_configured_public_keys_parser_requires_canonical_distinct_three_role_map(): void
    {
        $this->assertSame([], FinancialPrivilegeEvidenceBundle::configuredPublicKeys('{}'));
        $raw = [];
        $encoded = [];
        foreach (FinancialPrivilegeEvidenceBundle::ROLES as $role) {
            $pair = sodium_crypto_sign_keypair();
            $raw[$role] = sodium_crypto_sign_publickey($pair);
            $encoded[$role] = base64_encode($raw[$role]);
        }
        $parsed = FinancialPrivilegeEvidenceBundle::configuredPublicKeys(json_encode($encoded, JSON_THROW_ON_ERROR));
        ksort($raw, SORT_STRING);
        $this->assertSame($raw, $parsed);

        foreach ([
            ['not-json', 'privilege_evidence_trust_roots_invalid'],
            ['[]', 'privilege_evidence_trust_roots_invalid'],
            [json_encode(['close' => $encoded['close']], JSON_THROW_ON_ERROR), 'privilege_evidence_trust_roles_invalid'],
            [json_encode(array_replace($encoded, ['review' => $encoded['runtime']]), JSON_THROW_ON_ERROR), 'privilege_evidence_trust_roots_not_distinct'],
            [json_encode(array_replace($encoded, ['runtime' => base64_encode('short')]), JSON_THROW_ON_ERROR), 'privilege_evidence_public_key_invalid'],
            [json_encode(array_replace($encoded, ['runtime' => $encoded['runtime'].'=']), JSON_THROW_ON_ERROR), 'privilege_evidence_public_key_invalid'],
        ] as [$json, $expected]) {
            try {
                FinancialPrivilegeEvidenceBundle::configuredPublicKeys($json);
                $this->fail('Accepted invalid close trust root JSON: '.$expected);
            } catch (\DomainException $error) {
                $this->assertSame($expected, $error->getMessage());
            }
        }
    }
}
