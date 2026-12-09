<?php

namespace Tests\Unit;

use App\NetworkMonitoring\QualityClassifier;
use Tests\TestCase;

class NetworkQualityClassifierTest extends TestCase
{
    public function test_outcome_is_distinct_from_quality(): void
    {
        $classifier = app(QualityClassifier::class);

        $this->assertSame('unknown', $classifier->classify(['status' => 'error']));
        $this->assertSame('bad', $classifier->classify(['status' => 'down']));
        $this->assertSame('good', $classifier->classify(['status' => 'up', 'latency_ms' => 20, 'packet_loss_pct' => 0]));
        $this->assertSame('degraded', $classifier->classify(['status' => 'up', 'latency_ms' => 200]));
        $this->assertSame('bad', $classifier->classify(['status' => 'up', 'packet_loss_pct' => 30]));
        $this->assertSame('unknown', $classifier->classify(['status' => 'unknown']));
    }
    public function test_configured_thresholds_and_ports_control_classification_and_target_guard(): void
    {
        config(['network_quality.quality.latency_degraded_ms'=>25,
            'network_quality.quality.latency_bad_ms'=>50,
            'network_quality.allowed_cidrs'=>['192.0.2.0/24'],
            'network_quality.allowed_tcp_ports'=>[9443],
            'network_quality.allowed_domains'=>['example.test'],
            'network_quality.allowed_https_ports'=>[9443]]);
        $classifier = app(QualityClassifier::class);
        $this->assertSame('degraded',$classifier->classify(['status'=>'up','latency_ms'=>30]));
        $this->assertSame('bad',$classifier->classify(['status'=>'up','latency_ms'=>50]));
        $guard = new \App\NetworkMonitoring\TargetGuard();
        $this->assertTrue($guard->allows('tcp','192.0.2.10',9443));
        $this->assertFalse($guard->allows('tcp','192.0.2.10',443));
        $this->assertTrue($guard->allows('https','https://example.test:9443/health'));
        $this->assertFalse($guard->allows('https','https://example.test/health'));
    }

}
