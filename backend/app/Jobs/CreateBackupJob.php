<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\Operation;
use App\Services\Backups\BackupService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CreateBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $operationId, public int $backupId)
    {
    }

    /**
     * Execute the job.
     */
    public function handle(BackupService $backups): void
    {
        $backups->run(Backup::findOrFail($this->backupId), Operation::findOrFail($this->operationId));
    }

    public function failed(\Throwable $e): void
    {
        Backup::whereKey($this->backupId)->where('status', 'pending')->update(['status' => 'failed', 'error' => $e->getMessage()]);
        Operation::find($this->operationId)?->fail('The backup job crashed: ' . $e->getMessage());
    }
}
