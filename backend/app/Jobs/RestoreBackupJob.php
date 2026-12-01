<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\Operation;
use App\Services\Backups\BackupService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RestoreBackupJob implements ShouldQueue
{
    use Queueable;

    // a restore is never retried on its own
    public int $tries = 1;

    public int $timeout = 900;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $operationId, public int $backupId, public string $component, public bool $dryRun)
    {
    }

    /**
     * Execute the job.
     */
    public function handle(BackupService $backups): void
    {
        $backups->restore(Backup::findOrFail($this->backupId), $this->component, $this->dryRun, Operation::findOrFail($this->operationId));
    }

    public function failed(\Throwable $e): void
    {
        Operation::find($this->operationId)?->fail('The restore job crashed: ' . $e->getMessage());
    }
}
