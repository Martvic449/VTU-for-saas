<?php

use App\Http\Middleware\ResolveTenantFromHost;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withProviders()
    ->withCommands([\App\Console\Commands\MakePlatformAdmin::class, \App\Console\Commands\RequeryPendingTransactions::class, \App\Console\Commands\RetryDueWebhookDeliveries::class, \App\Console\Commands\DispatchReservedVtuTransactions::class, \App\Console\Commands\RequeryPendingDeposits::class, \App\Console\Commands\InspectSmeplugCatalogue::class, \App\Console\Commands\ProcessOutboxEvents::class, \App\Console\Commands\SubscriptionLifecycle::class, \App\Console\Commands\RunLedgerReconciliation::class, \App\Console\Commands\ExpireStaleDeposits::class])
    ->withMiddleware(function (Middleware $middleware): void {
        // Only trust X-Forwarded-* from explicitly configured proxies.
        // TRUSTED_PROXIES is a comma-separated list of IPs/CIDRs, or * when
        // the origin is reachable only through the proxy.
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies === ['*'] ? '*' : $trustedProxies);
        }
        $middleware->append(ResolveTenantFromHost::class);
        $middleware->append(SecurityHeaders::class);
        // Never flash credential fields back into the session on validation
        // failure (provider/gateway secrets are submitted through forms).
        $middleware->alias([
            'tenant.membership' => \App\Http\Middleware\RequireTenantMembership::class,
            'active.user' => \App\Http\Middleware\EnsureActiveUser::class,
            'developer.key' => \App\Http\Middleware\AuthenticateDeveloperApiKey::class,
            'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class,
            'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
            'privileged.mfa' => \App\Http\Middleware\EnsurePrivilegedMfa::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'password', 'password_confirmation', 'current_password',
            'api_key', 'secret_key', 'public_key', 'private_key', 'api_token',
            'credentials', 'credentials_json', 'settings_json', 'mfa_code', 'code',
        ]);
    })->create();

/*
|--------------------------------------------------------------------------
| Optional private production environment
|--------------------------------------------------------------------------
|
| Hostinger's Git deployment can update the application directory. Keep
| production secrets in a sibling directory outside that Git checkout so
| deployments cannot replace the .env file. Local development and CI keep
| using the normal project-root .env file.
|
*/
$privateEnvironmentPath = dirname(__DIR__, 2).'/private-config';

if (is_file($privateEnvironmentPath.'/.env')) {
    $app->useEnvironmentPath($privateEnvironmentPath);
}

return $app;
