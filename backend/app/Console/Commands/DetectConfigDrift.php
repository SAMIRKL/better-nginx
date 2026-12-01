<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Config\DriftDetector;
use Illuminate\Console\Command;

class DetectConfigDrift extends Command
{
    protected $signature = 'config:detect-drift';

    protected $description = 'Check managed config files for changes made outside Better Nginx';

    public function handle(AgentClient $agent, DriftDetector $detector): int
    {
        try {
            $result = $detector->run();
        } catch (AgentException $e) {
            // agent down: nothing we can check, the health widget already shows it
            $this->error('agent: ' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info("checked {$result['checked']}, changed " . count($result['changed']) . ', missing ' . count($result['missing']));
        return self::SUCCESS;
    }
}
