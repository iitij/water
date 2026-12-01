<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CompletedCashRefundRequest;
use App\Services\RefundSourceSignatureVerifier;
use DomainException;
use Tests\TestCase;

final class RefundSourceSignatureVerifierTest extends TestCase
{
    public function test_current_binding_verifies_exact_bytes_and_rejects_substitutions(): void
    {
        $pair = sodium_crypto_sign_seed_keypair(str_repeat('A', SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $other = sodium_crypto_sign_seed_keypair(str_repeat('B', SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $key = sodium_crypto_sign_publickey($pair);
        config(['financial_candidate.refund_source_public_keys' => ['issuer-1' => base64_encode($key)]]);
        $document = ['document_reference' => 'REF-1', 'sha256' => str_repeat('a',64), 'claimed_amount' => '12.34'];
        ksort($document, SORT_STRING);
        $statement = CompletedCashRefundRequest::sourceStatement($document, 'issuer-1', 'REF-1');
        $binding = ['document' => json_encode($document, JSON_THROW_ON_ERROR), 'statement' => $statement,
            'issuer' => 'issuer-1', 'source_reference' => 'REF-1',
            'signature' => base64_encode(sodium_crypto_sign_detached($statement, sodium_crypto_sign_secretkey($pair))),
            'key_fingerprint' => hash('sha256', $key)];
        $verifier = app(RefundSourceSignatureVerifier::class);
        $this->assertSame(['encoded_key' => base64_encode($key), 'fingerprint' => hash('sha256', $key),
            'statement' => $statement], $verifier->verifyCurrentBinding($document, $binding));
        foreach ([
            ['document' => json_encode(array_reverse($document, true), JSON_THROW_ON_ERROR)],
            ['statement' => $statement.' '],
            ['issuer' => 'issuer-2'],
            ['source_reference' => 'REF-2'],
            ['key_fingerprint' => str_repeat('f',64)],
            ['signature' => base64_encode(sodium_crypto_sign_detached($statement, sodium_crypto_sign_secretkey($other))),
                'key_fingerprint' => hash('sha256', sodium_crypto_sign_publickey($other))],
        ] as $changed) {
            try {
                $verifier->verifyCurrentBinding($document, array_replace($binding, $changed));
                $this->fail('Altered binding accepted.');
            } catch (DomainException $error) {
                $this->assertStringStartsWith('completed_refund_source_', $error->getMessage());
            }
        }
        $this->expectException(DomainException::class);
        $verifier->verifyCurrentBinding(array_replace($document, ['claimed_amount' => '12.35']), $binding);
    }

    public function test_batch_permit_binds_canonical_members_and_confirmation(): void
    {
        $routine = \App\Services\FinancialReceiptCorrectionRoutine::class;
        $ids = ['bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' => 20, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' => 10];
        $binding = ['account_id' => 4, 'count_id' => 5, 'sources' => [
            ['proposal_id' => 10, 'attestation_id' => 30], ['proposal_id' => 20, 'attestation_id' => 40],
        ]];
        $confirmation = 'Synthetic independent group confirmation';
        $payload = $routine::signedBatchPayload(4, 5, $ids, $binding, $confirmation, '2026-11-25');
        $this->assertSame($payload, $routine::signedBatchPayload(4, 5, array_reverse($ids, true), $binding, $confirmation, '2026-11-25'));
        $changed = $binding;
        $changed['sources'][1]['attestation_id'] = 41;
        foreach ([
            $routine::signedBatchPayload(4, 5, $ids, $changed, $confirmation, '2026-11-25'),
            $routine::signedBatchPayload(4, 5, array_slice($ids, 1, null, true), $binding, $confirmation, '2026-11-25'),
            $routine::signedBatchPayload(4, 5, $ids, $binding, $confirmation.' changed', '2026-11-25'),
            $routine::signedBatchPayload(4, 5, $ids, $binding, $confirmation, '2026-11-26'),
            $routine::signedBatchPayload(6, 5, $ids, $binding, $confirmation, '2026-11-25'),
            $routine::signedBatchPayload(4, 6, $ids, $binding, $confirmation, '2026-11-25'),
        ] as $modified) {
            $this->assertNotSame(hash('sha256', $payload), hash('sha256', $modified));
        }
    }

    public function test_deployment_trust_configuration_requires_public_keys_and_exact_archive_fingerprints():void
    {
        $pair=sodium_crypto_sign_keypair();
        $key=sodium_crypto_sign_publickey($pair);
        $public=base64_encode($key);
        $private=base64_encode(sodium_crypto_sign_secretkey($pair));
        $fingerprint=hash('sha256',$key);
        $issuer='refund-issuer';
        $current=[$issuer=>$public];
        $archive=[$issuer=>[$fingerprint=>$public]];
        $this->assertSame([],RefundSourceSignatureVerifier::configuredPublicKeys('{}'));
        $this->assertSame([],RefundSourceSignatureVerifier::configuredArchivedKeys('{}'));
        $this->assertSame($current,RefundSourceSignatureVerifier::configuredPublicKeys(json_encode($current,JSON_THROW_ON_ERROR)));
        $this->assertSame($archive,RefundSourceSignatureVerifier::configuredArchivedKeys(json_encode($archive,JSON_THROW_ON_ERROR)));
        foreach ([
            [false,'[]'],[false,'bad'],[false,json_encode([$issuer=>$private])],
            [false,json_encode(['BAD'=>$public])],[false,json_encode([$issuer=>rtrim($public,'=')])],
            [true,'[]'],[true,'bad'],[true,json_encode([$issuer=>$public])],
            [true,json_encode([$issuer=>[$fingerprint=>$private]])],
            [true,json_encode([$issuer=>[str_repeat('a',64)=>$public]])],
            [true,json_encode(['BAD'=>[$fingerprint=>$public]])],
            [true,json_encode([$issuer=>[$fingerprint=>rtrim($public,'=')]])],
        ] as [$archived,$invalid]) {
            try {
                $archived?RefundSourceSignatureVerifier::configuredArchivedKeys($invalid)
                    :RefundSourceSignatureVerifier::configuredPublicKeys($invalid);
                $this->fail('Invalid refund trust material accepted.');
            } catch (DomainException $error) {
                $this->assertSame('refund_key_configuration',$error->getMessage());
            }
        }
        // Archive remains incapable of authorizing a new source assertion.
        config(['financial_candidate.refund_source_public_keys'=>[],
            'financial_candidate.refund_source_archived_public_keys'=>RefundSourceSignatureVerifier::configuredArchivedKeys(
                json_encode($archive,JSON_THROW_ON_ERROR))]);
        $document=['sha256'=>str_repeat('a',64)];
        $signature=base64_encode(sodium_crypto_sign_detached(CompletedCashRefundRequest::sourceStatement($document,$issuer,'REF-1'),
            sodium_crypto_sign_secretkey($pair)));
        $verifier=app(RefundSourceSignatureVerifier::class);
        $this->assertSame($fingerprint,$verifier->verifyHistorical($document,$issuer,'REF-1',$signature,$fingerprint)['fingerprint']);
        $this->expectExceptionMessage('completed_refund_source_untrusted');
        $verifier->verifyCurrent($document,$issuer,'REF-1',$signature);
    }

    public function test_archive_is_historical_only_and_revocation_blocks_live_verification(): void
    {
        $pair = sodium_crypto_sign_seed_keypair(str_repeat('C', SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $key = sodium_crypto_sign_publickey($pair);
        $fingerprint = hash('sha256', $key);
        $document = ['sha256' => str_repeat('a',64)];
        $statement = CompletedCashRefundRequest::sourceStatement($document, 'issuer-1', 'REF-1');
        $signature = base64_encode(sodium_crypto_sign_detached($statement, sodium_crypto_sign_secretkey($pair)));
        config(['financial_candidate.refund_source_public_keys' => [],
            'financial_candidate.refund_source_archived_public_keys' => ['issuer-1' => [$fingerprint => base64_encode($key)]]]);
        $verifier = app(RefundSourceSignatureVerifier::class);
        $this->assertSame($fingerprint, $verifier->verifyHistorical($document, 'issuer-1', 'REF-1', $signature, $fingerprint)['fingerprint']);
        $this->expectExceptionMessage('completed_refund_source_untrusted');
        $verifier->verifyCurrent($document, 'issuer-1', 'REF-1', $signature);
    }
}
