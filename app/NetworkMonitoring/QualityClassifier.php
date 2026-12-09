<?php

namespace App\NetworkMonitoring;

class QualityClassifier
{
    public function classify(array $result): string
    {
        if (($result['status'] ?? 'error') === 'error') {
            return 'unknown';
        }

        if (($result['status'] ?? 'error') === 'down') {
            return 'bad';
        }

        if (($result['status'] ?? 'error') !== 'up') {
            return 'unknown';
        }

        if (($result['latency_ms'] ?? null) === null
            && ($result['packet_loss_pct'] ?? null) === null
            && ($result['rtt_variation_ms'] ?? null) === null) {
            return 'unknown';
        }

        $limits = config('network_quality.quality', []);
        $loss = $result['packet_loss_pct'] ?? null;
        $latency = $result['latency_ms'] ?? null;
        $variation = $result['rtt_variation_ms'] ?? null;

        if (($loss !== null && $loss >= $limits['loss_bad_pct'])
            || ($latency !== null && $latency >= $limits['latency_bad_ms'])
            || ($variation !== null && $variation >= $limits['variation_bad_ms'])) {
            return 'bad';
        }

        if (($loss !== null && $loss >= $limits['loss_degraded_pct'])
            || ($latency !== null && $latency >= $limits['latency_degraded_ms'])
            || ($variation !== null && $variation >= $limits['variation_degraded_ms'])) {
            return 'degraded';
        }

        return 'good';
    }
}
