<?php
namespace App\Console\Commands;
use App\Services\Outbox\OutboxProcessor;
use Illuminate\Console\Command;
final class ProcessOutboxEvents extends Command
{
    protected $signature = 'outbox:process {--limit=100}';
    protected $description = 'Process durable outbox events into operational risk/manual-review queues';
    public function handle(OutboxProcessor $processor): int
    {
        $counts = $processor->process((int) $this->option('limit'));
        $this->info("Outbox processed {$counts['processed']}, failed {$counts['failed']}, skipped {$counts['skipped']}.");
        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
