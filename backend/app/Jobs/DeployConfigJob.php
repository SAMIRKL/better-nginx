<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Models\Operation;
use App\Models\PhpPool;
use App\Models\Upstream;
use App\Models\Website;
use App\Services\Php\PoolManager;
use App\Services\Proxy\UpstreamManager;
use App\Services\Websites\WebsiteManager;
use App\Services\Config\DeploymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DeployConfigJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // never retry a deploy on its own, the admin decides what happens after a failure
    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(public string $operationId, public int $deploymentId)
    {
    }

    public function handle(DeploymentService $service): void
    {
        $op = Operation::findOrFail($this->operationId)->running();
        $deployment = Deployment::findOrFail($this->deploymentId);

        try {
            $deployment = $service->execute($deployment, $op);
            if ($deployment->subject instanceof Website) {
                app(WebsiteManager::class)->deployed($deployment->subject, $deployment);
            } elseif ($deployment->subject instanceof Upstream) {
                app(UpstreamManager::class)->deployed($deployment->subject, $deployment);
            } elseif ($deployment->subject instanceof PhpPool) {
                app(PoolManager::class)->deployed($deployment->subject, $deployment);
            }
            $result = ['deployment_id' => $deployment->id, 'status' => $deployment->status, 'restore_status' => $deployment->restore_status];
            if ($deployment->succeeded()) {
                $op->succeed($result);
            } else {
                $op->fail($this->message($deployment), $result);
            }
        } catch (\Throwable $e) {
            Log::error('deployment crashed', ['deployment' => $this->deploymentId, 'error' => $e->getMessage()]);
            $deployment->refresh();
            if (! $deployment->isFinished()) {
                // we don't know whether the agent got to write anything, say so
                $deployment->update(['status' => 'failed', 'diagnostics' => [...($deployment->diagnostics ?? []), 'errors' => [$e->getMessage()], 'unknown_state' => true], 'finished_at' => now()]);
            }
            $op->fail($e->getMessage(), ['deployment_id' => $deployment->id]);
        }
    }

    protected function message(Deployment $d): string
    {
        return match ($d->status) {
            'failed_test' => 'nginx -t rejected the new configuration, the previous files are back',
            'failed_reload' => 'The reload failed, the previous configuration was restored',
            'conflict' => 'A file was changed by someone else in the meantime, nothing was written',
            'failed_write' => 'Writing the files failed, the previous files are back',
            default => $d->diagnostics['errors'][0] ?? 'Deployment failed',
        };
    }
}
