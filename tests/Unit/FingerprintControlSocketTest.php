<?php

namespace Tests\Unit;

use App\Support\FingerprintControlClient;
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
    private function withFixture(array $steps, callable $test): void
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
                    $reply = $header['reply'];
                    $session = 1234;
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
        $client = new FingerprintControlClient('127.0.0.1', $port);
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
}
