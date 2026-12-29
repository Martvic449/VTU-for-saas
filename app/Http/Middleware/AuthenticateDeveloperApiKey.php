<?php

namespace App\Http\Middleware;

use App\Services\Developers\ApiKeyService;
use App\Services\Developers\IpAllowlist;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

final class AuthenticateDeveloperApiKey
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $presented = (string) $request->header('X-API-Key', '');
        $failureKey = 'developer-api-invalid:'.hash('sha256', (string) $request->ip().'|'.substr($presented, 0, 24));
        if (RateLimiter::tooManyAttempts($failureKey, 30)) {
            return response()->json(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Too many invalid API key attempts.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($failureKey));
        }
        $key = app(ApiKeyService::class)->verify($presented);
        if (! $key) {
            RateLimiter::hit($failureKey, 60);
            abort(401, 'Invalid API key.');
        }
        abort_unless($scope === null || in_array($scope, $key->scopes, true), 403, 'API key lacks the required scope.');

        $client = DB::table('api_clients')->where('id', $key->api_client_id)->where('status', 'active')->first();
        abort_unless($client, 401, 'API client is inactive.');

        $clientScopes = json_decode($client->scopes ?: '[]', true) ?: [];
        abort_unless($scope === null || in_array($scope, $clientScopes, true), 403, 'API client lacks the required scope.');

        $owner = DB::table('users')->where('id', $client->user_id)->where('status', 'active')->exists();
        abort_unless($owner, 401, 'API client owner account is inactive.');

        if ($client->tenant_id) {
            $tenantActive = DB::table('tenants')->where('id', $client->tenant_id)->where('status', 'active')->exists();
            abort_unless($tenantActive, 403, 'Tenant is suspended or inactive.');

            // API credentials belong to the user who created the client. Revoking
            // that user's tenant membership must revoke the credential's effective
            // access immediately, without relying on a manual key rotation.
            $activeMembership = DB::table('tenant_user')
                ->where('tenant_id', $client->tenant_id)
                ->where('user_id', $client->user_id)
                ->where('status', 'active')
                ->exists();
            abort_unless($activeMembership, 403, 'API client owner is no longer an active tenant member.');
        }

        if ($client->ip_allowlist) {
            $allowlist = json_decode($client->ip_allowlist, true) ?: [];
            abort_unless(app(IpAllowlist::class)->allows($request->ip(), is_array($allowlist) ? $allowlist : []), 403, 'Source IP is not allowed.');
        }
        $rateKey = 'developer-api-key:'.(int) $key->id;
        if (RateLimiter::tooManyAttempts($rateKey, 60)) {
            return response()->json(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'API key request limit exceeded.']], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
        }
        RateLimiter::hit($rateKey, 60);

        $request->attributes->set('api_client', $client);
        $request->attributes->set('api_key', $key);
        $requestId = (string) Str::uuid();
        $started = microtime(true);
        $statusCode = 500;
        try {
            $response = $next($request);
            $statusCode = $response->getStatusCode();
            $response->headers->set('X-Request-ID', $requestId);
            return $response;
        } catch (Throwable $exception) {
            $statusCode = method_exists($exception, 'getStatusCode') ? (int) $exception->getStatusCode() : 500;
            throw $exception;
        } finally {
            try {
                DB::table('api_requests')->insert([
                    'api_client_id' => $client->id, 'api_key_id' => $key->id, 'request_id' => $requestId,
                    'method' => $request->method(), 'path' => substr('/'.$request->path(), 0, 255), 'status_code' => $statusCode,
                    'duration_ms' => (int) ((microtime(true) - $started) * 1000), 'ip_address' => $request->ip(), 'created_at' => now(),
                ]);
            } catch (Throwable $auditException) {
                // Audit storage failure must not turn a completed purchase
                // into a misleading 500 that invites a duplicate retry.
                report($auditException);
            }
        }
    }
}
