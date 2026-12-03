<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CollectionSettlementSignature;
use DomainException;
use Tests\TestCase;

final class CollectionSettlementSignatureTest extends TestCase
{
    private function document(): array
    {
        return ['operation' => 'late_bank', 'actor_id' => 7, 'source_id' => 10,
            'source_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'source_hash' => str_repeat('a', 64), 'amount_minor' => 500,
            'destination_id' => 11, 'line_id' => 12, 'effective_on' => '2026-11-30',
            'period_id' => 13, 'period_version' => 2, 'fence_epoch' => 3,
            'reference' => 'REVIEW-1', 'bank_reference' => 'BANK-1',
            'evidence_hash' => hash('sha256', 'Synthetic evidence')];
    }

    public function test_exact_settlement_binding_and_current_key_trust(): void
    {
        $document = $this->document();
        $issuer = 'settlement-issuer';
        $pair = sodium_crypto_sign_seed_keypair(str_repeat('S', SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $key = sodium_crypto_sign_publickey($pair);
        config(['financial_candidate.settlement_source_public_keys' => [$issuer => base64_encode($key)]]);
        $statement = CollectionSettlementSignature::statement($document, $issuer);
        $signature = base64_encode(sodium_crypto_sign_detached($statement, sodium_crypto_sign_secretkey($pair)));
        $verifier = app(CollectionSettlementSignature::class);
        $this->assertSame($statement, CollectionSettlementSignature::statement(array_reverse($document, true), $issuer));
        $this->assertSame(hash('sha256', $key), $verifier->verifyCurrent($document, $issuer, $signature)['fingerprint']);
        foreach ([
            ['operation' => 'claim', 'bank_reference' => null],
            ['operation' => 'late_cash', 'line_id' => null, 'bank_reference' => null],
            ['actor_id' => 8], ['source_id' => 20],
            ['source_uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'],
            ['source_hash' => str_repeat('b', 64)], ['amount_minor' => 501],
            ['destination_id' => 20], ['line_id' => 21], ['effective_on' => '2026-11-29'],
            ['period_id' => 14], ['period_version' => 3], ['fence_epoch' => 4],
            ['reference' => 'REVIEW-2'], ['bank_reference' => 'BANK-2'],
            ['evidence_hash' => hash('sha256', 'Altered evidence')],
        ] as $changed) {
            try {
                $verifier->verifyCurrent(array_replace($document, $changed), $issuer, $signature);
                $this->fail('Changed settlement accepted.');
            } catch (DomainException $error) {
                $this->assertSame('settlement_signature_invalid', $error->getMessage());
            }
        }
        config(['financial_candidate.settlement_source_public_keys' => [],
            'financial_candidate.refund_source_public_keys' => [$issuer => base64_encode($key)]]);
        $this->expectExceptionMessage('settlement_signature_untrusted');
        $verifier->verifyCurrent($document, $issuer, $signature);
    }

    public function test_deployment_public_key_configuration_rejects_private_keys_and_malformed_maps(): void
    {
        $pair=sodium_crypto_sign_keypair();
        $public=base64_encode(sodium_crypto_sign_publickey($pair));
        $this->assertSame([],CollectionSettlementSignature::configuredPublicKeys('{}'));
        $this->assertSame(['independent-issuer'=>$public],CollectionSettlementSignature::configuredPublicKeys(
            json_encode(['independent-issuer'=>$public],JSON_THROW_ON_ERROR)));
        foreach (['[]','null','bad json','{"issuer":123}',json_encode(['BAD'=>$public]),
            json_encode(['issuer'=>base64_encode(sodium_crypto_sign_secretkey($pair))]),
            json_encode(['issuer'=>rtrim($public,'=')]),false] as $invalid) {
            try {
                CollectionSettlementSignature::configuredPublicKeys($invalid);
                $this->fail('Invalid settlement deployment key configuration accepted.');
            } catch (DomainException $error) {
                $this->assertSame('settlement_key_configuration',$error->getMessage());
            }
        }
    }

    public function test_malformed_documents_rejected_before_verification(): void
    {
        $document = $this->document();
        foreach ([
            array_replace($document, ['amount_minor' => '500']),
            array_replace($document, ['amount_minor' => 0]),
            array_replace($document, ['effective_on' => '2026-02-30']),
            array_replace($document, ['operation' => 'late_cash']),
            array_replace($document, ['operation' => 'unknown']),
            array_replace($document, ['line_id' => null]),
            array_replace($document, ['fence_epoch' => -1]),
            array_replace($document, ['reference' => ' REVIEW-1']),
            array_replace($document, ['evidence_hash' => 'wrong']),
            $document + ['unexpected' => true],
            array_diff_key($document, ['source_hash' => true]),
        ] as $invalid) {
            try {
                CollectionSettlementSignature::statement($invalid, 'settlement-issuer');
                $this->fail('Malformed settlement accepted.');
            } catch (DomainException $error) {
                $this->assertSame('settlement_signature_document', $error->getMessage());
            }
        }
    }
}
