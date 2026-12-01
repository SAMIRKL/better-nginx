<?php

namespace App\Console\Commands;

use App\Services\Certificates\CertificateManager;
use Illuminate\Console\Command;

class RenewCertificates extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'certificates:renew';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Renew ACME certificates that are due and update certificate statuses';

    /**
     * Execute the console command.
     */
    public function handle(CertificateManager $manager): int
    {
        $stats = $manager->renewDue();
        $this->info("renewed {$stats['renewed']}, failed {$stats['failed']}, newly expiring {$stats['expiring']}");
        return $stats['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
