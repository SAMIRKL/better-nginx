<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\Backups\BackupService;
use Illuminate\Console\Command;

class RunScheduledBackup extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'backups:scheduled {--force : run even if one was made today}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Make the scheduled backup when it is due (runs every few minutes, does nothing otherwise)';

    /**
     * Execute the console command.
     */
    public function handle(BackupService $backups): int
    {
        if (! $this->option('force') && ! $backups->scheduledDue()) {
            return self::SUCCESS;
        }
        $backup = $backups->createNow(Setting::get('backups.components'), 'scheduled');
        if ($backup->status !== 'completed') {
            $this->error('Scheduled backup failed: ' . $backup->error);
            return self::FAILURE;
        }
        $this->info("Backup {$backup->archive_id} created");
        return self::SUCCESS;
    }
}
