<?php
namespace App\Console\Commands;
use App\Services\Subscriptions\SubscriptionBillingService;
use Illuminate\Console\Command;
final class SubscriptionLifecycle extends Command
{
    protected $signature = 'subscriptions:lifecycle';
    protected $description = 'Move subscriptions through grace/expiry and supersede replaced plans';
    public function handle(SubscriptionBillingService $billing): int
    {
        $counts = $billing->runLifecycle();
        $this->info('Subscription lifecycle: '.json_encode($counts));
        return self::SUCCESS;
    }
}
