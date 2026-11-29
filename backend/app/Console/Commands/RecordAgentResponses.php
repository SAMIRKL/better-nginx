<?php

namespace App\Console\Commands;

use App\Models\DiscoveryRun;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Discovery\DiscoveryRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Dev only: runs a discovery against the sandbox agent and saves every agent
 * response, so the test suite can replay real data without docker.
 */
class RecordAgentResponses extends Command
{
    protected $signature = 'bn:record-agent {name=sandbox}';

    protected $description = 'Record agent responses from the dev sandbox into tests/Fixtures/agent';

    public function handle(AgentClient $agent): int
    {
        if (app()->isProduction()) {
            $this->error('Not in production.');
            return self::FAILURE;
        }

        $recorded = [];
        $recorder = new class($agent, $recorded) extends AgentClient {
            public function __construct(protected AgentClient $inner, public array &$out)
            {
            }

            public function call(string $op, array $params = [], ?int $timeout = null): array
            {
                ksort($params);
                $key = $op . ' ' . json_encode($params, JSON_UNESCAPED_SLASHES);
                try {
                    return $this->out[$key] = $this->inner->call($op, $params, $timeout);
                } catch (AgentException $e) {
                    $this->out[$key] = ['__error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details]];
                    throw $e;
                }
            }
        };

        // run inside a transaction we roll back, we only want the responses
        DB::beginTransaction();
        try {
            (new DiscoveryRunner($recorder))->run(DiscoveryRun::create(['status' => 'running']));
            $recorder->call('ping');
            $recorder->call('nginx.status');
        } finally {
            DB::rollBack();
        }

        $path = base_path('tests/Fixtures/agent/' . $this->argument('name') . '.json');
        file_put_contents($path, json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->info(count($recorded) . ' responses written to ' . $path);
        return self::SUCCESS;
    }
}
