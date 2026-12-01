<?php

namespace App\Services\Monitoring;

use App\Models\MonitoringMetric;

/**
 * Stored samples -> chart series. Long ranges are averaged into buckets so a
 * chart gets ~240 points, whatever the range.
 */
class MetricSeries
{
    const RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    const POINTS = 240;

    /**
     * @return array<int, array{label: ?string, points: array<int, array{0: int, 1: float}>}>
     */
    public function get(string $metric, string $range): array
    {
        $seconds = self::RANGES[$range];
        $bucket = max(60, intdiv($seconds, self::POINTS));
        $from = now()->subSeconds($seconds);

        $groups = [];
        MonitoringMetric::where('metric', $metric)->where('recorded_at', '>=', $from)->orderBy('recorded_at')
            ->select(['label', 'value', 'recorded_at'])
            ->chunk(5000, function ($rows) use (&$groups, $bucket) {
                foreach ($rows as $r) {
                    $b = intdiv($r->recorded_at->getTimestamp(), $bucket) * $bucket;
                    $g = &$groups[$r->label ?? ''][$b];
                    $g[0] = ($g[0] ?? 0) + $r->value;
                    $g[1] = ($g[1] ?? 0) + 1;
                    unset($g);
                }
            });

        $out = [];
        foreach ($groups as $label => $buckets) {
            $points = [];
            foreach ($buckets as $ts => [$sum, $n]) {
                $points[] = [$ts * 1000, round($sum / $n, 3)];
            }
            $out[] = ['label' => $label === '' ? null : $label, 'points' => $points];
        }
        return $out;
    }
}
