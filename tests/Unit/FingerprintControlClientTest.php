<?php

namespace Tests\Unit;

use App\Support\FingerprintControlClient;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Rats\Zkteco\Lib\Helper\Util;
use RuntimeException;

class FingerprintControlClientTest extends TestCase
{
    public function test_clock_encoding_round_trips_in_wib(): void
    {
        foreach (['2026-12-04 03:00:00', '2028-02-29 23:59:59', '2000-01-01 00:00:00', '2099-12-31 23:59:59'] as $value) {
            $time = new DateTimeImmutable($value, new \DateTimeZone('Asia/Jakarta'));
            $this->assertSame($value, FingerprintControlClient::decodeClock(FingerprintControlClient::encodeClock($time))->format('Y-m-d H:i:s'));
        }
    }

    public function test_invalid_calendar_date_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        FingerprintControlClient::decodeClock(((26 * 12 + 1) * 31 + 29) * 86400);
    }

    public function test_acknowledgement_requires_expected_session_and_sequence(): void
    {
        $header = FingerprintControlClient::validateReply(pack('vvvv', Util::CMD_ACK_OK, 0, 12, 4), [Util::CMD_ACK_OK], 12, 4);
        $this->assertSame(12, $header['session']);
        $this->expectException(RuntimeException::class);
        FingerprintControlClient::validateReply(pack('vvvv', Util::CMD_ACK_ERROR, 0, 12, 4), [Util::CMD_ACK_OK], 12, 4);
    }

    public function test_stale_reply_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        FingerprintControlClient::validateReply(pack('vvvv', Util::CMD_ACK_OK, 0, 12, 3), [Util::CMD_ACK_OK], 12, 4);
    }
}
