<?php

namespace Tests\Unit;

use App\Support\FingerprintControlClient;
use App\Support\FingerprintCommKey;
use App\Support\FingerprintProtocolException;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Rats\Zkteco\Lib\Helper\Util;
use RuntimeException;

class FingerprintControlSocketTest extends TestCase
{
    /**
     * A UDP fixture restricted to localhost and an ephemeral port.
     * The child checks the actual wire command, payload, session and sequence.
     * It never accesses a physical device or a configured device address.
     */
    private function withFixture(array $steps, callable $test, ?string $key = null): void
    {
        if (! extension_loaded('sockets') || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('UDP loopback fixture requires sockets and pcntl.');
        }
        $server = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server);
        $this->assertTrue(socket_bind($server, '127.0.0.1', 0));
        $this->assertTrue(socket_set_option($server, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 3, 'usec' => 0]));
        socket_getsockname($server, $ip, $port);
        $pid = pcntl_fork();
        if ($pid === -1) {
            socket_close($server);
            $this->fail('Unable to fork UDP fixture.');
        }
        if ($pid === 0) {
            try {
                $reply = Util::USHRT_MAX - 1;
                $session = 0;
                foreach ($steps as $step) {
                    [$command, $payload, $ack, $response] = $step;
                    $request = '';
                    $peer = '';
                    $peerPort = 0;
                    $received = @socket_recvfrom($server, $request, 1024, 0, $peer, $peerPort);
                    if ($received === false || $received < 8 || $peer !== '127.0.0.1') {
                        exit(10);
                    }
                    $expected = Util::createHeader($command, 0, $session, $reply, $payload);
                    if ($request !== $expected) {
                        exit(11);
                    }
                    $header = unpack('vcommand/vchecksum/vsession/vreply', substr($request, 0, 8));
                    // Optional reply offset or explicit seed models alternate firmware.
                    $reply = $step[4] ?? $header['reply'];
                    if ($reply === 'next') {
                        $reply = ($header['reply'] + 1) % Util::USHRT_MAX;
                    }
                    $session = $step[5] ?? 1234;
                    $packet = pack('vvvv', $ack, 0, $session, $reply).$response;
                    if (@socket_sendto($server, $packet, strlen($packet), 0, $peer, $peerPort) !== strlen($packet)) {
                        exit(12);
                    }
                }
                exit(0);
            } finally {
                socket_close($server);
            }
        }
        socket_close($server);
        $client = new FingerprintControlClient('127.0.0.1', $port, $key);
        try {
            $test($client);
        } finally {
            $client->close(false);
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status), 'UDP fixture rejected command/session/payload.');
        }
    }

    public function test_loopback_clock_read_write_and_readback(): void
    {
        $old = new DateTimeImmutable('2026-12-04 03:00:00+07:00');
        $new = new DateTimeImmutable('2026-12-04 03:00:12+07:00');
        $oldPayload = pack('V', FingerprintControlClient::encodeClock($old));
        $newPayload = pack('V', FingerprintControlClient::encodeClock($new));
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, ''],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $oldPayload],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $oldPayload],
            [Util::CMD_SET_TIME, $newPayload, Util::CMD_ACK_OK, ''],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_OK, $newPayload],
            [Util::CMD_EXIT, '', Util::CMD_ACK_OK, ''],
        ], function (FingerprintControlClient $client) use ($old, $new): void {
            $client->connect();
            $this->assertSame($old->getTimestamp(), $client->readTime()->getTimestamp());
            $client->writeTime($new);
            $this->assertSame($new->getTimestamp(), $client->readTime()->getTimestamp());
            $client->close();
        });
    }

    public function test_negative_reboot_ack_is_not_reported_as_success(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, ''],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, pack('V', FingerprintControlClient::encodeClock(new DateTimeImmutable('2026-12-04 03:00:00+07:00')))],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, pack('V', FingerprintControlClient::encodeClock(new DateTimeImmutable('2026-12-04 03:00:00+07:00')))],
            [Util::CMD_RESTART, "\0\0", Util::CMD_ACK_ERROR, ''],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            try {
                $client->restart();
                $this->fail('Negative reboot ACK must fail closed.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Acknowledgement', $e->getMessage());
            }
        });
    }

    public function test_invalid_clock_payload_is_rejected(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, ''],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, "\0\0"],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            try {
                $client->readTime();
                $this->fail('Truncated clock must fail closed.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Panjang respons', $e->getMessage());
            }
        });
    }

    public function test_connect_accepts_firmware_reply_seed_without_requiring_clock(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, '', 17],
            [Util::CMD_EXIT, '', Util::CMD_ACK_OK, ''],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            $client->close();
        });
    }

    public function test_successor_reply_mode_is_confirmed_before_writing_and_readback(): void
    {
        $old = new DateTimeImmutable('2026-12-04 03:00:00+07:00');
        $new = new DateTimeImmutable('2026-12-04 03:00:12+07:00');
        $oldPayload = pack('V', FingerprintControlClient::encodeClock($old));
        $newPayload = pack('V', FingerprintControlClient::encodeClock($new));
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, '', 13],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $oldPayload, 'next'],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $oldPayload, 'next'],
            [Util::CMD_SET_TIME, $newPayload, Util::CMD_ACK_OK, '', 'next'],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_OK, $newPayload, 'next'],
            [Util::CMD_EXIT, '', Util::CMD_ACK_OK, '', 'next'],
        ], function (FingerprintControlClient $client) use ($old, $new): void {
            $client->connect();
            $this->assertSame($old->getTimestamp(), $client->readTime()->getTimestamp());
            $client->writeTime($new);
            $this->assertSame($new->getTimestamp(), $client->readTime()->getTimestamp());
            $client->close();
        });
    }

    public function test_unauthorized_connect_does_not_establish_session_or_send_write(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_UNAUTH, '', 9],
        ], function (FingerprintControlClient $client): void {
            try {
                $client->connect();
                $this->fail('Unauthorized device must not establish a session.');
            } catch (\App\Support\FingerprintProtocolException $e) {
                $this->assertSame('CONNECT', $e->phase);
                $this->assertSame('unauthorized', $e->reason);
                $this->assertStringContainsString('ACK=2005', $e->getMessage());
            }
        });
    }

    public function test_inconsistent_reply_convention_blocks_reboot_before_any_write(): void
    {
        $payload = pack('V', FingerprintControlClient::encodeClock(new DateTimeImmutable('2026-12-04 03:00:00+07:00')));
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, '', 17],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload, 'next'],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            try {
                $client->restart();
                $this->fail('An inconsistent read-only reply convention must block reboot.');
            } catch (\App\Support\FingerprintProtocolException $e) {
                $this->assertSame('GET_TIME', $e->phase);
                $this->assertStringContainsString('Reply ID', $e->getMessage());
            }
        });
    }

    public function test_wrong_session_blocks_clock_read(): void
    {
        $payload = pack('V', FingerprintControlClient::encodeClock(new DateTimeImmutable('2026-12-04 03:00:00+07:00')));
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, '', 17],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload, 'next', 4444],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            try {
                $client->readTime();
                $this->fail('Unexpected session must be rejected.');
            } catch (\App\Support\FingerprintProtocolException $e) {
                $this->assertSame('rejected', $e->reason);
                $this->assertStringContainsString('Session ID', $e->getMessage());
            }
        });
    }

    public function test_alternate_reply_mode_does_not_accept_negative_write_ack(): void
    {
        $date = new DateTimeImmutable('2026-12-04 03:00:00+07:00');
        $payload = pack('V', FingerprintControlClient::encodeClock($date));
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, '', 17],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload, 'next'],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload, 'next'],
            [Util::CMD_SET_TIME, $payload, Util::CMD_ACK_ERROR, '', 'next'],
        ], function (FingerprintControlClient $client) use ($date): void {
            $client->connect();
            try {
                $client->writeTime($date);
                $this->fail('Negative set-time ACK must fail closed.');
            } catch (\App\Support\FingerprintProtocolException $e) {
                $this->assertSame('SET_TIME', $e->phase);
                $this->assertStringContainsString('ACK=2001', $e->getMessage());
            }
        });
    }

    public function test_authorized_challenge_uses_one_auth_and_preserves_session_for_control(): void
    {
        $time = new DateTimeImmutable('2026-12-04 03:00:00+07:00');
        $payload = pack('V', FingerprintControlClient::encodeClock($time));
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_UNAUTH, '', 0],
            [FingerprintCommKey::CMD_AUTH, hex2bin('4136327d'), Util::CMD_ACK_OK, ''],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload],
            [Util::CMD_SET_TIME, $payload, Util::CMD_ACK_OK, ''],
            [Util::CMD_GET_TIME, '', Util::CMD_ACK_DATA, $payload],
            [Util::CMD_EXIT, '', Util::CMD_ACK_OK, ''],
        ], function (FingerprintControlClient $client) use ($time): void {
            $client->connect();
            $this->assertSame($time->getTimestamp(), $client->readTime()->getTimestamp());
            $client->writeTime($time);
            $this->assertSame($time->getTimestamp(), $client->readTime()->getTimestamp());
            $client->close();
        }, '1234');
    }

    public function test_configured_key_is_not_sent_without_challenge(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_OK, ''],
            [Util::CMD_EXIT, '', Util::CMD_ACK_OK, ''],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            $client->close();
        }, '1234');
    }

    public function test_invalid_key_does_not_retry_or_open_reader(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_UNAUTH, '', 0],
            [FingerprintCommKey::CMD_AUTH, hex2bin('4136327d'), Util::CMD_ACK_UNAUTH, ''],
        ], function (FingerprintControlClient $client): void {
            try {
                $client->connect();
                $this->fail('Wrong key must be rejected.');
            } catch (FingerprintProtocolException $e) {
                $this->assertSame('AUTH', $e->phase);
                $this->assertSame('unauthorized', $e->reason);
                $this->assertStringContainsString('ACK=2005', $e->getMessage());
            }
            try {
                $client->vendorReader();
                $this->fail('Rejected session must not attach bulk reader.');
            } catch (FingerprintProtocolException $e) {
                $this->assertSame('unauthorized', $e->reason);
            }
        }, '1234');
    }

    public function test_auth_ack_from_wrong_session_is_rejected(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_UNAUTH, '', 0],
            [FingerprintCommKey::CMD_AUTH, hex2bin('4136327d'), Util::CMD_ACK_OK, '', 'next', 4444],
        ], function (FingerprintControlClient $client): void {
            try {
                $client->connect();
                $this->fail('AUTH ACK must match the challenge session.');
            } catch (FingerprintProtocolException $e) {
                $this->assertSame('AUTH', $e->phase);
                $this->assertSame('rejected', $e->reason);
                $this->assertStringContainsString('Session ID', $e->getMessage());
            }
        }, '1234');
    }

    public function test_vendor_reads_share_authorized_socket_session_and_port(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_UNAUTH, '', 0],
            [FingerprintCommKey::CMD_AUTH, hex2bin('4136327d'), Util::CMD_ACK_OK, ''],
            [Util::CMD_VERSION, '', Util::CMD_ACK_OK, 'fixture firmware'],
            [Util::CMD_USER_TEMP_RRQ, chr(Util::FCT_USER), Util::CMD_ACK_OK, ''],
            [Util::CMD_ATT_LOG_RRQ, '', Util::CMD_ACK_OK, ''],
            [Util::CMD_EXIT, '', Util::CMD_ACK_OK, ''],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            $reader = $client->vendorReader();
            $this->assertSame('fixture firmware', $reader->version());
            $this->assertSame([], $reader->getUser());
            $this->assertSame([], $reader->getAttendance());
            $this->assertTrue($reader->disconnect());
            $client->close(false);
        }, '1234');
    }

    public function test_vendor_reader_rejects_negative_data_ack_instead_of_empty_success(): void
    {
        $this->withFixture([
            [Util::CMD_CONNECT, '', Util::CMD_ACK_UNAUTH, '', 0],
            [FingerprintCommKey::CMD_AUTH, hex2bin('4136327d'), Util::CMD_ACK_OK, ''],
            [Util::CMD_USER_TEMP_RRQ, chr(Util::FCT_USER), Util::CMD_ACK_UNAUTH, ''],
        ], function (FingerprintControlClient $client): void {
            $client->connect();
            try {
                $client->vendorReader()->getUser();
                $this->fail('A negative data reply must not become an empty result.');
            } catch (FingerprintProtocolException $e) {
                $this->assertSame('READ', $e->phase);
                $this->assertSame('unauthorized', $e->reason);
            }
        }, '1234');
    }
}
