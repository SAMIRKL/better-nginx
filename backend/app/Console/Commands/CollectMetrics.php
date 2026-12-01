<?php

namespace App\Console\Commands;

use App\Services\Monitoring\MetricsCollector;
use Illuminate\Console\Command;

class CollectMetrics extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'metrics:collect';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Store one monitoring sample from the agent and drop samples past the retention';

    /**
     * Execute the console command.
     */
    public function handle(MetricsCollector $collector): int
    {
        $r = $collector->collect();
        $pruned = $collector->prune();
        $this->line("{$r['rows']} values stored, {$pruned} old ones removed");
        foreach ($r['availability'] as $source => $a) {
            if (! ($a['available'] ?? false)) {
                $this->warn("{$source}: " . ($a['reason'] ?? 'unavailable'));
            }
        }
        return self::SUCCESS;
    }
}
