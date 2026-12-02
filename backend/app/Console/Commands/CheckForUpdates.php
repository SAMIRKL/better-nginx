<?php

namespace App\Console\Commands;

use App\Services\ActionRefused;
use App\Services\Updates\UpdateService;
use Illuminate\Console\Command;

class CheckForUpdates extends Command
{
    protected $signature = 'updates:check';

    protected $description = 'Read the update feed and leave a notification when a newer version is out (nothing is installed)';

    public function handle(UpdateService $updates): int
    {
        try {
            $version = $updates->notifyIfNewer();
        } catch (ActionRefused $e) {
            // no network, GitHub down...: try again tomorrow, no notification for it
            $this->warn($e->getMessage());
            return self::FAILURE;
        }
        $this->info($version ? "{$version} is available, notification left" : 'nothing new');
        return self::SUCCESS;
    }
}
