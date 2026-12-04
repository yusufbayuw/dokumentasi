<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Rats\Zkteco\Lib\Helper\Util;
use RuntimeException;
use Socket;

/**
 * Small, bounded UDP client for control commands only.
 * rats/zkteco V002 Time::set() contains die($t); never call that method.
 * Its generic command parser also accepts stale/negative replies. Here the
 * connected socket filters the peer, and each reply must match the session
 * and sequence and carry an expected acknowledgement.
 */
class FingerprintControlClient
{
    private ?Socket $socket = null;
    private int $session = 0;
    private int $reply = Util::USHRT_MAX - 1;

    public function __construct(private readonly string $ip, private readonly int $port = 4370)
    {
    }

    public function connect(): void
    {
        if (! extension_loaded('sockets')) {
            throw new RuntimeException('Ekstensi PHP sockets belum aktif.');
        }
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            throw new RuntimeException('Socket fingerprint tidak dapat dibuat.');
        }
        $this->socket = $socket;
        try {
            if (! socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 3, 'usec' => 0])
                || ! socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 3, 'usec' => 0])
                || ! @socket_connect($socket, $this->ip, $this->port)) {
                throw new RuntimeException('Socket fingerprint tidak siap.');
            }
            $this->exchange(Util::CMD_CONNECT, '', [Util::CMD_ACK_OK]);
        } catch (\Throwable $e) {
            $this->close(false);
            throw $e;
        }
    }

    public function readTime(): DateTimeImmutable
    {
        $payload = $this->exchange(Util::CMD_GET_TIME, '', [Util::CMD_ACK_OK, Util::CMD_ACK_DATA]);
        if (strlen($payload) !== 4) {
            throw new RuntimeException('Panjang respons waktu fingerprint tidak valid.');
        }
        return self::decodeClock(unpack('Vclock', $payload)['clock']);
    }

    public function writeTime(DateTimeInterface $time): void
    {
        $this->exchange(Util::CMD_SET_TIME, pack('V', self::encodeClock($time)), [Util::CMD_ACK_OK]);
    }

    public function restart(): void
    {
        $this->exchange(Util::CMD_RESTART, "\0\0", [Util::CMD_ACK_OK]);
    }

    public function close(bool $disconnect = true): void
    {
        if (! $this->socket) {
            return;
        }
        try {
            if ($disconnect && $this->session !== 0) {
                $this->exchange(Util::CMD_EXIT, '', [Util::CMD_ACK_OK]);
            }
        } catch (\Throwable) {
            // The device may already be rebooting.
        } finally {
            socket_close($this->socket);
            $this->socket = null;
            $this->session = 0;
            $this->reply = Util::USHRT_MAX - 1;
        }
    }

    protected function exchange(int $command, string $payload, array $accepted): string
    {
        if (! $this->socket) {
            throw new RuntimeException('Koneksi fingerprint belum dibuka.');
        }
        $packet = Util::createHeader($command, 0, $this->session, $this->reply, $payload);
        $expectedReply = unpack('vreply', substr($packet, 6, 2))['reply'];
        if (@socket_send($this->socket, $packet, strlen($packet), 0) !== strlen($packet)) {
            throw new RuntimeException('Perintah fingerprint tidak dapat dikirim.');
        }
        $response = '';
        $bytes = @socket_recv($this->socket, $response, 1024, 0);
        if ($bytes === false || $bytes < 8) {
            throw new RuntimeException('Fingerprint tidak memberikan respons UDP yang lengkap.');
        }
        $header = self::validateReply($response, $accepted, $this->session, $expectedReply, $command === Util::CMD_CONNECT);
        $this->session = $header['session'];
        $this->reply = $header['reply'];

        return substr($response, 8);
    }

    public static function validateReply(string $response, array $accepted, int $session, int $reply, bool $connecting = false): array
    {
        if (strlen($response) < 8) {
            throw new RuntimeException('Header fingerprint tidak lengkap.');
        }
        $header = unpack('vcommand/vchecksum/vsession/vreply', substr($response, 0, 8));
        if (! in_array($header['command'], $accepted, true)
            || $header['reply'] !== $reply
            || $header['session'] === 0
            || (! $connecting && $header['session'] !== $session)) {
            throw new RuntimeException('Acknowledgement, sesi, atau urutan respons fingerprint tidak valid.');
        }
        return $header;
    }

    public static function encodeClock(DateTimeInterface $time): int
    {
        $local = DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('Asia/Jakarta'));
        $year = (int) $local->format('Y');
        if ($year < 2000 || $year > 2099) {
            throw new RuntimeException('Tahun di luar rentang jam fingerprint.');
        }
        return ((($year - 2000) * 12 + (int) $local->format('n') - 1) * 31 + (int) $local->format('j') - 1) * 86400
            + (int) $local->format('G') * 3600 + (int) $local->format('i') * 60 + (int) $local->format('s');
    }

    public static function decodeClock(int $value): DateTimeImmutable
    {
        $days = intdiv($value, 86400);
        $year = 2000 + intdiv($days, 372);
        $month = intdiv($days % 372, 31) + 1;
        $day = $days % 31 + 1;
        if ($value < 0 || $year > 2099 || ! checkdate($month, $day, $year)) {
            throw new RuntimeException('Tanggal fingerprint tidak valid.');
        }
        $seconds = $value % 86400;
        $date = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);

        return new DateTimeImmutable($date, new DateTimeZone('Asia/Jakarta'));
    }
}
