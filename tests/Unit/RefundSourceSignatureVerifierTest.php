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

    public function test_private_refund_routes_reject_public_and_mixed_processes_before_dispatch(): void
    {
        $middleware = app(\App\Http\Middleware\FinancialHttpProcessBoundary::class);
        $roles = ['financial_refund_verifier_worker', 'financial_bank_import_worker', 'financial_front_read_worker',
            'financial_http_write_worker', 'financial_review_worker', 'financial_close_worker'];
        foreach ([
            [[], '/api/internal/refund-verification/batch'],
            [['financial_http_write_worker'], '/api/internal/refund-verification/batch'],
            [['financial_front_read_worker'], '/api/internal/refund-verification/batch'],
            [['financial_refund_verifier_worker'], '/api/completed-cash-refund-settlements/settle'],
            [['financial_refund_verifier_worker', 'financial_http_write_worker'], '/api/internal/refund-verification/batch'],
            [['financial_refund_verifier_worker'], '/api/internal/refund-verification/batch'],
        ] as [$enabled, $uri]) {
            foreach ($roles as $role) config(['database.'.$role => in_array($role, $enabled, true)]);
            $request = \Illuminate\Http\Request::create($uri, 'POST');
            try {
                $middleware->handle($request, fn () => $this->fail('Forbidden request was dispatched.'));
                $this->fail('Forbidden request was accepted.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
    }

    public function test_private_permit_response_is_not_written_to_api_request_logs(): void
    {
        \Illuminate\Support\Facades\File::shouldReceive('append')->never();
        \Illuminate\Support\Facades\File::shouldReceive('put')->never();
        $request = \Illuminate\Http\Request::create('/api/internal/refund-verification/batch', 'POST');
        $response = response()->json(['synthetic' => 'private-response'], 200, ['Cache-Control' => 'no-store']);
        $actual = app(\App\Http\Middleware\LogApiRequests::class)->handle($request, fn () => $response);
        $this->assertSame($response, $actual);
        $this->assertTrue($actual->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($actual->headers->has('X-Request-Id'));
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
