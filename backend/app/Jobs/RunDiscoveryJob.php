<?php

namespace App\Jobs;

use App\Models\DiscoveryRun;
use App\Models\Operation;
use App\Services\Audit\Audit;
use App\Services\Discovery\DiscoveryRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RunDiscoveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // discovery is read only, but running it twice at once just wastes time
    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(public string $operationId, public int $runId)
    {
    }

    public function handle(DiscoveryRunner $runner): void
    {
        $op = Operation::findOrFail($this->operationId)->running();
        $run = DiscoveryRun::findOrFail($this->runId);

        try {
            $run = $runner->run($run, $op);
            $result = ['run_id' => $run->id, 'status' => $run->status, 'summary' => $run->summary];
            if ($run->status === 'failed') {
                // the scan itself worked but found a config nginx can't load. that's a
                // failed discovery, the UI must not show it as a success
                $op->fail($run->error ?? 'Discovery failed', $result);
            } else {
                $op->line('Done: ' . ($run->summary['server_blocks'] ?? 0) . ' server blocks, ' . ($run->summary['php_versions'] ?? 0) . ' PHP installs');
                $op->succeed($result);
            }
            Audit::record('discovery.completed', $run, ['status' => $run->status], $run->status === 'failed' ? 'failure' : 'success', $op->user_id);
        } catch (\Throwable $e) {
            Log::error('discovery failed', ['run' => $this->runId, 'error' => $e->getMessage()]);
            $run->refresh();
            if ($run->status === 'running') {
                $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
            }
            $op->fail($e->getMessage(), ['run_id' => $run->id]);
            Audit::record('discovery.completed', $run, ['error' => $e->getMessage()], 'failure', $op->user_id);
        }
    }
}
