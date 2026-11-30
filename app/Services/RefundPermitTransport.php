<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Only the configured, separately deployed verifier receives a request.
 * User authentication is repeated there; the capability never reaches the client.
 * Private routing and TLS termination must be enforced by deployment. */
final class RefundPermitTransport
{
    public static function isPrivatePath(string $path): bool
    {
        return preg_match('/\Aapi\/internal\/refund-verification(?:\/|\z)/', $path) === 1;
    }

    private static function validAction(string $action): bool
    {
        return $action === 'batch' || preg_match('/\Asource\/[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $action) === 1;
    }

    private function secret(): string
    {
        $value = config('financial_candidate.refund_verifier_transport_secret');
        if (! is_string($value) || ! preg_match('/\A[0-9a-f]{64}\z/', $value)) {
            throw new DomainException('refund_verifier_transport_unconfigured');
        }
        return $value;
    }

    public function admit(Request $request): void
    {
        abort_unless(app()->environment(['testing', 'staging'])
            && config('database.financial_refund_verifier_worker') === true
            && $request->isSecure() && $request->getRealMethod() === 'POST' && $request->method() === 'POST'
            && self::isPrivatePath($request->path())
            && self::validAction(substr($request->path(), strlen('api/internal/refund-verification/')))
            && $request->isJson() && $request->query->count() === 0
            && is_string($request->bearerToken()), 403);
        $secret = $request->header('X-Water-Refund-Verifier');
        abort_unless(is_string($secret) && hash_equals($this->secret(), $secret), 403);
        app(RefundSourcePermitIssuer::class)->enter();
    }

    public function obtain(Request $request, string $action, array $payload): string
    {
        if (! app()->environment(['testing', 'staging'])
            || config('database.financial_http_write_worker') !== true
            || config('database.financial_refund_verifier_worker') === true
            || DB::transactionLevel() !== 0 || ! self::validAction($action)) {
            throw new DomainException('refund_verifier_transport_context');
        }
        $actor = $request->user();
        if (! $actor instanceof \App\Models\User) throw new DomainException('refund_verifier_transport_actor');
        CompletedCashRefundRequest::authenticated($actor);
        $origin = config('financial_candidate.refund_verifier_origin');
        $token = $request->bearerToken();
        if (! is_string($origin) || ! preg_match('/\Ahttps:\/\/[A-Za-z0-9.-]+(?::[0-9]{1,5})?\z/', $origin)
            || ! is_string($token) || $token === '') {
            throw new DomainException('refund_verifier_transport_unconfigured');
        }
        try {
            $headers = ['X-Water-Refund-Verifier' => $this->secret()];
            $device = $request->header('X-Device-Id');
            if (is_string($device) && $device !== '') $headers['X-Device-Id'] = $device;
            $response = Http::asJson()->acceptJson()->withToken($token)->withHeaders($headers)
                ->withoutRedirecting()->connectTimeout(3)->timeout(20)
                ->post($origin.'/api/internal/refund-verification/'.$action, $payload);
            $data = $response->json();
            if ($response->status() !== 200 || ! is_array($data) || array_keys($data) !== ['permit']
                || ! is_string($data['permit']) || ! preg_match('/\A[0-9a-f]{64}\z/', $data['permit'])) {
                throw new DomainException('refund_verifier_transport_rejected');
            }
            return $data['permit'];
        } catch (\Throwable) {
            // Never propagate HTTP bodies, bearer credentials or capability bytes.
            throw new DomainException('refund_verifier_transport_rejected');
        }
    }
}
