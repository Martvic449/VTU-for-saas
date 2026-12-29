<?php

namespace App\Http\Controllers;

use App\Services\Accounting\WalletBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DeveloperApiController
{
    public function account(Request $request): JsonResponse
    {
        $client = $request->attributes->get('api_client');
        $key = $request->attributes->get('api_key');
        return response()->json(['data' => [
            'client' => [
                'id' => (int) $client->id,
                'tenant_id' => $client->tenant_id ? (int) $client->tenant_id : null,
                'name' => $client->name,
                'environment' => $client->environment,
                'status' => $client->status,
            ],
            'scopes' => $key->scopes ?? [],
        ]]);
    }

    public function balance(Request $request, WalletBalanceService $balances): JsonResponse
    {
        $client = $request->attributes->get('api_client');
        $wallet = $this->walletFor($client);
        abort_unless($wallet, 404, 'API credit wallet is not provisioned.');
        return response()->json(['data' => ['available_minor' => $balances->availableMinor((int) $wallet->id), 'currency' => $wallet->currency]]);
    }

    public function services(Request $request): JsonResponse
    {
        $client = $request->attributes->get('api_client');
        $tenantId = $client->tenant_id ? (int) $client->tenant_id : null;
        $services = DB::table('service_catalogue')->where('status', 'active')->orderBy('category')->orderBy('name')->get();
        $data = [];
        foreach ($services as $service) {
            $mapping = DB::table('provider_services')->join('providers', 'providers.id', '=', 'provider_services.provider_id')
                ->where('provider_services.service_catalogue_id', $service->id)
                ->where('provider_services.status', 'active')->where('providers.status', 'active')
                ->where('providers.environment', $client->environment)
                ->orderBy('provider_services.priority')->orderBy('provider_services.id')
                ->select('provider_services.id')->first();
            if (! $mapping) continue;
            $active = DB::table('pricing_rules')->where('service_catalogue_id', $service->id)->where('status', 'active')
                ->where('currency', 'NGN')->where('effective_from', '<=', now())
                ->where(function ($q) { $q->whereNull('effective_until')->orWhere('effective_until', '>', now()); })
                ->where(function ($q) use ($mapping) { $q->where('provider_service_id', $mapping->id)->orWhereNull('provider_service_id'); });
            $platform = (clone $active)->whereNull('tenant_id')
                ->orderByRaw('CASE WHEN provider_service_id IS NULL THEN 1 ELSE 0 END')->orderByDesc('effective_from')->first();
            if (! $platform) continue;
            $tenantPrice = $tenantId ? (clone $active)->where('tenant_id', $tenantId)
                ->orderByRaw('CASE WHEN provider_service_id IS NULL THEN 1 ELSE 0 END')->orderByDesc('effective_from')->first() : null;
            $price = $tenantPrice ?: $platform;
            $data[] = [
                'service_code' => $service->service_code,
                'category' => $service->category,
                'name' => $service->name,
                'sell_minor' => (int) $price->sell_minor,
                'currency' => $price->currency,
                'validation_schema' => json_decode($service->validation_schema ?: '{}', true) ?: [],
            ];
        }
        return response()->json(['data' => $data]);
    }

    public function transaction(Request $request, string $reference): JsonResponse
    {
        $client = $request->attributes->get('api_client');
        $query = DB::table('transactions')->where('reference', $reference)->where('currency', 'NGN');
        if ($client->tenant_id) {
            $query->where('tenant_id', $client->tenant_id);
        } else {
            $wallet = $this->walletFor($client);
            abort_unless($wallet, 404);
            $query->where('wallet_id', $wallet->id)->whereNull('tenant_id');
        }
        $transaction = $query->first();
        abort_unless($transaction, 404);
        $fulfilment = null;
        if (! empty($transaction->fulfilment_data) && $transaction->status === 'successful') {
            try {
                $decoded = decrypt($transaction->fulfilment_data);
                $fulfilment = is_string($decoded) ? json_decode($decoded, true) : $decoded;
                if (! is_array($fulfilment)) $fulfilment = null;
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        return response()->json(['data' => [
            'reference' => $transaction->reference, 'status' => $transaction->status,
            'amount_minor' => (int) $transaction->sell_minor, 'currency' => $transaction->currency,
            'provider_reference' => $transaction->provider_reference,
            'fulfilment' => $fulfilment,
            'created_at' => $transaction->created_at, 'completed_at' => $transaction->completed_at,
        ]]);
    }

    private function walletFor(object $client): ?object
    {
        $query = DB::table('wallets')->where('currency', 'NGN')->where('status', 'active');
        if ($client->tenant_id) $query->where('owner_type', 'tenant')->where('owner_id', $client->tenant_id)->where('tenant_id', $client->tenant_id);
        else $query->where('owner_type', 'user')->where('owner_id', $client->user_id)->whereNull('tenant_id');
        return $query->first();
    }
}
