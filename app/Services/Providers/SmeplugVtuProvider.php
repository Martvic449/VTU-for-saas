<?php

namespace App\Services\Providers;

use App\Contracts\Providers\VtuProvider;
use App\Models\Provider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** SMEPlug v1 adapter based on the supplied official Postman collection. */
final class SmeplugVtuProvider implements VtuProvider
{
    private const BASE_URL = 'https://smeplug.ng/api/v1';

    public function __construct(private readonly Provider $provider) {}

    public function purchase(string $serviceCode, array $payload, string $idempotencyReference): array
    {
        $mapping = (array) ($payload['_provider_mapping'] ?? []);
        $sellMinor = isset($payload['_sell_minor']) ? (int) $payload['_sell_minor'] : null;
        $platformSellMinor = isset($payload['_platform_sell_minor']) ? (int) $payload['_platform_sell_minor'] : $sellMinor;
        unset($payload['_provider_mapping'], $payload['_sell_minor'], $payload['_platform_sell_minor']);
        $endpoint = (string) ($mapping['smeplug_endpoint'] ?? $this->endpointFor($serviceCode));
        if (! in_array($endpoint, ['data/purchase', 'airtime/purchase', 'vtu'], true)) {
            throw new ProviderDispatchException('SMEPlug endpoint must be data/purchase, airtime/purchase or vtu.');
        }

        $body = [
            'network_id' => $this->requiredInteger($mapping['network_id'] ?? null, 'network_id'),
            'phone' => (string) ($payload['phone'] ?? ''),
            'customer_reference' => $idempotencyReference,
        ];
        if ($body['phone'] === '') throw new ProviderDispatchException('SMEPlug purchase requires a recipient phone number.');

        if ($endpoint === 'data/purchase') {
            $body['plan_id'] = $this->requiredInteger($mapping['plan_id'] ?? null, 'plan_id');
        } else {
            $amount = $payload['amount'] ?? null;
            if ($platformSellMinor !== null && $platformSellMinor > 0) {
                if ($platformSellMinor % 100 !== 0) throw new ProviderDispatchException('SMEPlug airtime sell price must be a whole-naira amount.');
                $expectedNaira = intdiv($platformSellMinor, 100);
                if ($amount !== null && (! is_numeric($amount) || ((int) $amount !== $expectedNaira && (int) $amount !== $platformSellMinor))) {
                    throw new ProviderDispatchException('SMEPlug amount does not match the reserved sell price.');
                }
                $body['amount'] = $expectedNaira;
            } else {
                if (! is_numeric($amount) || (float) $amount <= 0 || floor((float) $amount) !== (float) $amount) {
                    throw new ProviderDispatchException('SMEPlug airtime purchase requires a positive whole-naira amount.');
                }
                $body['amount'] = (int) $amount;
            }
        }

        return $this->send('POST', self::BASE_URL.'/'.$endpoint, $body, true);
    }

    public function requery(string $providerReference, string $idempotencyReference): array
    {
        if ($providerReference === '') return ['outcome' => 'pending', 'message' => 'SMEPlug transaction reference is not available yet.'];
        $url = self::BASE_URL.'/transactions/'.rawurlencode($providerReference);
        return $this->send('GET', $url, [], false);
    }

    private function send(string $method, string $url, array $body, bool $purchase): array
    {
        $credentials = $this->provider->credentials_encrypted;
        $token = is_array($credentials) ? (string) ($credentials['private_key'] ?? $credentials['api_token'] ?? '') : '';
        if ($token === '') throw new ProviderDispatchException('SMEPlug private key is not configured.');

        try {
            $request = Http::withoutRedirecting()->withToken($token)->acceptJson()->asJson()->connectTimeout(5)->timeout(25);
            $response = $method === 'POST' ? $request->post($url, $body) : $request->get($url);
        } catch (ConnectionException) {
            return ['outcome' => 'pending', 'message' => 'SMEPlug connection outcome is unknown.'];
        }

        $data = $response->json();
        if (! is_array($data)) return ['outcome' => 'pending', 'message' => 'SMEPlug returned a non-JSON or unrecognized response.'];
        $settings = is_array($this->provider->settings) ? $this->provider->settings : [];
        $statusPath = $settings['response_status_path'] ?? null;
        $referencePath = $settings['response_reference_path'] ?? null;
        $messagePath = $settings['response_message_path'] ?? null;
        // The collection has no saved response examples. Status/reference paths and terminal values
        // must therefore be supplied from an actual SMEPlug sandbox response before activation.
        if (! is_string($statusPath) || $statusPath === '' || ! is_string($referencePath) || $referencePath === '') {
            return ['outcome' => 'pending', 'message' => 'SMEPlug response mapping is incomplete; transaction requires requery/manual review.',
                'data' => ['http_status' => $response->status()]];
        }
        $rawStatusValue = data_get($data, $statusPath, '');
        $rawStatus = is_scalar($rawStatusValue) ? strtolower(trim((string) $rawStatusValue)) : '';
        $success = array_map('strtolower', (array) ($settings['success_statuses'] ?? []));
        $failed = array_map('strtolower', (array) ($settings['failed_statuses'] ?? []));
        $outcome = ! $response->successful() ? 'pending'
            : ($rawStatus !== '' && in_array($rawStatus, $success, true) ? 'successful'
                : ($rawStatus !== '' && in_array($rawStatus, $failed, true) ? 'failed' : 'pending'));
        $referenceValue = data_get($data, $referencePath, '');
        $providerReference = is_scalar($referenceValue) ? trim((string) $referenceValue) : '';
        $costValue = isset($settings['response_cost_path']) ? data_get($data, $settings['response_cost_path']) : null;
        $costMinor = $this->nairaToMinor($costValue);

        return [
            'outcome' => $outcome,
            'provider_reference' => $providerReference !== '' ? $providerReference : null,
            'message' => substr(is_scalar($messageValue = ($messagePath ? data_get($data, $messagePath, 'SMEPlug response') : 'SMEPlug response')) ? (string) $messageValue : 'SMEPlug response', 0, 500),
            'data' => ['http_status' => $response->status(), 'provider_status' => $rawStatus, 'actual_cost_minor' => $costMinor,
                'response' => ['keys' => array_slice(array_keys($data), 0, 30)]],
        ];
    }

    private function endpointFor(string $serviceCode): string
    {
        $normalized = strtolower($serviceCode);
        return str_contains($normalized, 'data') ? 'data/purchase' : 'airtime/purchase';
    }

    private function requiredInteger(mixed $value, string $field): int
    {
        if (! is_numeric($value) || (string) (int) $value !== (string) $value || (int) $value < 1) {
            throw new ProviderDispatchException('SMEPlug mapping requires a positive integer '.$field.'.');
        }
        return (int) $value;
    }

    private function nairaToMinor(mixed $amount): ?int
    {
        if (! is_numeric($amount)) return null;
        $parts = explode('.', (string) $amount, 2);
        if (! ctype_digit(ltrim($parts[0], '+')) || (isset($parts[1]) && (! ctype_digit($parts[1]) || strlen($parts[1]) > 2))) return null;
        return ((int) $parts[0] * 100) + (int) str_pad($parts[1] ?? '0', 2, '0');
    }
}
