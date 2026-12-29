<?php
namespace App\Console\Commands;
use App\Services\Reconciliation\LedgerReconciliationService;
use Illuminate\Console\Command;
final class RunLedgerReconciliation extends Command
{
    protected $signature = 'ledger:reconcile';
    protected $description = 'Run internal ledger, wallet, deposit and suspense reconciliation';
    public function handle(LedgerReconciliationService $reconciliation): int
    {
        $result = $reconciliation->run();
        $this->info('Reconciliation run '.$result['run_id'].' checked '.$result['journals_checked'].' journals; exceptions: '.($result['has_exceptions'] ? 'yes' : 'no').'.');
        return $result['has_exceptions'] ? self::FAILURE : self::SUCCESS;
    }
}
