<?php

namespace App\Jobs;

use App\Models\Certificate;
use App\Models\Operation;
use App\Services\Certificates\CertificateManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class IssueCertificateJob implements ShouldQueue
{
    use Queueable;

    // an ACME order is not something to retry blindly (rate limits)
    public int $tries = 1;

    public int $timeout = 900;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $operationId,
        public int $certificateId,
        public bool $renew = false,
        public array $assign = [],
        public bool $redirect = false,
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(CertificateManager $manager): void
    {
        $manager->run(Certificate::findOrFail($this->certificateId), Operation::findOrFail($this->operationId), $this->renew, $this->assign, $this->redirect);
    }

    public function failed(\Throwable $e): void
    {
        Operation::find($this->operationId)?->fail('The certificate job crashed: ' . $e->getMessage());
    }
}
