<?php

namespace App\Services\Providers;

use App\Contracts\Providers\VtuProvider;
use App\Models\Provider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use InvalidArgumentException;
use App\Services\Webhooks\WebhookUrlPolicy;

/** Generic JSON transport; it is not a claim of compatibility with any named supplier. */
class ConfiguredHttpVtuProvider implements VtuProvider
{
    public function __construct(private readonly Provider $provider) {}

    public function purchase(string $serviceCode, array $payload, string $idempotencyReference): array
    {
        $settings = $this->settings();
        $url = $settings['purchase_url'] ?? null;
        if (! is_string($url) || ! $this->isAllowedUrl($url)) throw new ProviderDispatchException('Provider purchase URL is missing or is not HTTPS.');
        $urlOptions = $this->urlOptions($url);
        $sellMinor = isset($payload['_sell_minor']) ? (int) $payload['_sell_minor'] : null;
        $platformSellMinor = isset($payload['_platform_sell_minor']) ? (int) $payload['_platform_sell_minor'] : $sellMinor;
        $context = ['service_code' => $serviceCode, 'product_code' => $payload['product_code'] ?? $serviceCode,
            'customer' => array_diff_key($payload, ['product_code' => true, '_provider_mapping' => true, '_sell_minor' => true, '_platform_sell_minor' => true]),
            'reference' => $idempotencyReference, 'amount_minor' => $platformSellMinor,
            'amount_naira' => $platformSellMinor !== null ? $platformSellMinor / 100 : null,
            'sell_minor' => $sellMinor, 'platform_sell_minor' => $platformSellMinor];
        $body = $this->mappedBody((array) ($settings['purchase_fields'] ?? []), $context)
            ?: ['service_code' => $serviceCode, 'product_code' => $context['product_code'], 'customer' => $context['customer'], 'reference' => $idempotencyReference];
        try {
            $request = Http::withOptions($urlOptions)->withoutRedirecting()->withHeaders($this->headers($idempotencyReference))->acceptJson()->asJson()
                ->connectTimeout($this->clampTimeout($settings['connect_timeout_seconds'] ?? 5, 10))->timeout($this->clampTimeout($settings['timeout_seconds'] ?? 20, (int) config('providers.max_response_timeout_seconds', 30)));
            $response = strtoupper((string) ($settings['purchase_method'] ?? 'POST')) === 'GET'
                ? $request->get($url, $body) : $request->post($url, $body);
        } catch (ConnectionException) {
            return ['outcome' => 'pending', 'message' => 'Provider connection outcome is unknown.'];
        }
        return $this->normalize($response->json() ?? [], $response->status());
    }

    public function requery(string $providerReference, string $idempotencyReference): array
    {
        $settings = $this->settings();
        $url = $settings['requery_url'] ?? null;
        if (! is_string($url) || ! $this->isAllowedUrl($url)) throw new ProviderDispatchException('Provider requery URL is missing or is not HTTPS.');
        $urlOptions = $this->urlOptions($url);
        $context = ['provider_reference' => $providerReference, 'reference' => $idempotencyReference];
        $body = $this->mappedBody((array) ($settings['requery_fields'] ?? []), $context)
            ?: [(string) ($settings['requery_reference_parameter'] ?? 'reference') => $providerReference, 'client_reference' => $idempotencyReference];
        try {
            $request = Http::withOptions($urlOptions)->withoutRedirecting()->withHeaders($this->headers($idempotencyReference))->acceptJson()->asJson()
                ->connectTimeout($this->clampTimeout($settings['connect_timeout_seconds'] ?? 5, 10))->timeout($this->clampTimeout($settings['timeout_seconds'] ?? 20, (int) config('providers.max_response_timeout_seconds', 30)));
            $response = strtoupper((string) ($settings['requery_method'] ?? 'GET')) === 'POST'
                ? $request->post($url, $body) : $request->get($url, $body);
        } catch (ConnectionException) {
            return ['outcome' => 'pending', 'message' => 'Provider requery outcome is unknown.'];
        }
        return $this->normalize($response->json() ?? [], $response->status());
    }

    private function mappedBody(array $fields, array $context): array
    {
        $body = [];
        foreach ($fields as $target => $source) {
            if (! is_string($target) || $target === '') continue;
            if (is_string($source)) {
                $value = data_get($context, $source);
                if ($value !== null) $body[$target] = $value;
            } elseif (is_scalar($source) || $source === null) $body[$target] = $source;
        }
        return $body;
    }

    private function normalize(array $body, int $httpStatus): array
    {
        $settings = $this->settings();
        $rawValue = data_get($body, $settings['response_status_path'] ?? 'status', '');
        $raw = is_scalar($rawValue) ? strtolower((string) $rawValue) : '';
        $success = $this->statusList($settings['success_statuses'] ?? ['success', 'successful', 'completed']);
        $failed = $this->statusList($settings['failed_statuses'] ?? ['failed', 'failure', 'rejected']);
        $httpIsSuccessful = $httpStatus >= 200 && $httpStatus < 300;
        $outcome = ! $httpIsSuccessful ? 'pending' : (in_array($raw, $success, true) ? 'successful' : (in_array($raw, $failed, true) ? 'failed' : 'pending'));
        $cost = data_get($body, $settings['response_cost_path'] ?? 'cost_minor');
        $actualCostMinor = ($settings['response_cost_unit'] ?? 'kobo') === 'naira' ? $this->nairaToMinor($cost) : (is_numeric($cost) && (int) $cost >= 0 ? (int) $cost : null);
        $reference = data_get($body, $settings['response_reference_path'] ?? 'reference', '');
        $message = data_get($body, $settings['response_message_path'] ?? 'message', 'HTTP '.$httpStatus);
        return ['outcome' => $outcome,
            'provider_reference' => is_scalar($reference) ? (string) $reference : '',
            'message' => substr(is_scalar($message) ? (string) $message : 'HTTP '.$httpStatus, 0, 500),
            'data' => ['http_status' => $httpStatus, 'provider_status' => $raw,
                'actual_cost_minor' => $actualCostMinor]];
    }

    private function nairaToMinor(mixed $amount): ?int
    {
        if (! is_numeric($amount)) return null;
        $parts = explode('.', (string) $amount, 2);
        if (! ctype_digit(ltrim($parts[0], '+')) || (isset($parts[1]) && (! ctype_digit($parts[1]) || strlen($parts[1]) > 2))) return null;
        return ((int) $parts[0] * 100) + (int) str_pad($parts[1] ?? '0', 2, '0');
    }

    private function clampTimeout(mixed $value, int $max): int
    {
        return max(1, min($max, is_numeric($value) ? (int) $value : 20));
    }

    private function statusList(mixed $value): array
    {
        if (! is_array($value)) return [];
        return array_values(array_map(fn ($item) => strtolower((string) $item), array_filter($value, 'is_scalar')));
    }

    private function settings(): array { return is_array($this->provider->settings) ? $this->provider->settings : []; }

    private function headers(?string $idempotencyReference = null): array
    {
        $credentials = is_array($this->provider->credentials_encrypted) ? $this->provider->credentials_encrypted : [];
        $settings = $this->settings();
        $token = (string) ($credentials['api_token'] ?? '');
        if ($token === '') throw new ProviderDispatchException('Provider credentials are not configured.');
        $authHeader = (string) ($settings['auth_header'] ?? 'Authorization');
        $authPrefix = (string) ($settings['auth_prefix'] ?? 'Bearer ');
        $idempotencyHeader = (string) ($settings['idempotency_header'] ?? 'Idempotency-Key');
        foreach ([$authHeader, $idempotencyHeader] as $headerName) {
            if (! preg_match('/^[A-Za-z0-9-]+$/', $headerName)) throw new ProviderDispatchException('Configured HTTP header name is invalid.');
        }
        if (preg_match('/[\r\n]/', $authPrefix.$token)) throw new ProviderDispatchException('Configured HTTP credential contains invalid characters.');
        $headers = [$authHeader => $authPrefix.$token];
        if ($idempotencyReference !== null) $headers[$idempotencyHeader] = $idempotencyReference;
        return $headers;
    }

    private function isAllowedUrl(string $url): bool
    {
        try { app(WebhookUrlPolicy::class)->assertPublicHttps($url); return true; }
        catch (InvalidArgumentException $exception) { return false; }
    }

    private function urlOptions(string $url): array
    {
        try {
            return app(WebhookUrlPolicy::class)->assertPublicHttps($url);
        } catch (InvalidArgumentException $exception) {
            throw new ProviderDispatchException('Provider URL must resolve to a public HTTPS destination.', 0, $exception);
        }
    }
}
