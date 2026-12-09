<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Rats\Zkteco\Lib\Helper\Util;
use RuntimeException;
use Socket;

/**
 * Bounded UDP control client. Never invokes the broken vendor Time::set().
 * Adopt the reply seed from an authorized CONNECT on a fresh connected socket,
 * like the vendor reader. Subsequent replies must preserve the device session.
 * An alternate next-sequence convention is learned only through read-only
 * GET_TIME replies and must be confirmed before any mutating command.
 */
class FingerprintControlClient
{
    private ?Socket $socket = null;
    private int $session = 0;
    private int $reply = Util::USHRT_MAX - 1;
    private ?int $replyOffset = null;
    private int $validClockReads = 0;
    private bool $authorized = false;
    private int $lastCommand = 0;
    private string $lastHeader = '';

    public function __construct(
        private readonly string $ip,
        private readonly int $port = 4370,
        #[\SensitiveParameter] private readonly ?string $commKey = null,
    ) {
        if ($this->port < 1 || $this->port > 65535) {
            throw new RuntimeException('Port UDP fingerprint tidak valid.');
        }
        if ($this->commKey !== null && ! FingerprintCommKey::valid($this->commKey)) {
            throw new RuntimeException('Format COMM Key fingerprint tidak valid.');
        }
    }

    public function connect(): void
    {
        if ($this->socket !== null) {
            throw new RuntimeException('Sesi fingerprint masih terbuka.');
        }
        if (! extension_loaded('sockets')) {
            throw new FingerprintProtocolException('CONNECT', 'local_error', 'Ekstensi PHP sockets belum aktif.');
        }
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            throw new FingerprintProtocolException('CONNECT', 'local_error', 'Socket fingerprint tidak dapat dibuat.');
        }
        $this->socket = $socket;
        try {
            if (! socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 3, 'usec' => 0])
                || ! socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 3, 'usec' => 0])
                || ! @socket_connect($socket, $this->ip, $this->port)) {
                throw new FingerprintProtocolException('CONNECT', 'local_error', 'Socket fingerprint tidak siap.');
            }
            $this->exchange(Util::CMD_CONNECT, '', [Util::CMD_ACK_OK, Util::CMD_ACK_UNAUTH]);
            if ($this->lastCommand === Util::CMD_ACK_UNAUTH) {
                if ($this->commKey === null) {
                    throw new FingerprintProtocolException('CONNECT', 'unauthorized',
                        'COMM Key belum diatur. ACK=2005, session='.$this->session.', reply='.$this->reply.'.');
                }
                // One explicit challenge response using only the configured
                // key. Never try a default or alternative key on failure.
                $this->exchange(FingerprintCommKey::CMD_AUTH, FingerprintCommKey::payload($this->commKey, $this->session), [Util::CMD_ACK_OK]);
            }
            $this->authorized = true;
        } catch (\Throwable $e) {
            $this->close(false);
            throw $e;
        }
    }

    /** The legacy parser may only attach after a positive handshake. */
    public function vendorReader(): FingerprintVendorReader
    {
        if (! $this->socket || ! $this->authorized) {
            throw new FingerprintProtocolException('CONNECT', 'unauthorized', 'Sesi belum diotorisasi.');
        }
        if (! socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 10, 'usec' => 0])
            || ! socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 5, 'usec' => 0])) {
            throw new FingerprintProtocolException('CONNECT', 'local_error', 'Timeout pembacaan data tidak dapat diatur.');
        }
        return new FingerprintVendorReader($this->socket, $this->ip, $this->port, $this->session, $this->lastHeader);
    }

    public function readTime(): DateTimeImmutable
    {
        $payload = $this->exchange(Util::CMD_GET_TIME, '', [Util::CMD_ACK_OK, Util::CMD_ACK_DATA]);
        if (strlen($payload) !== 4) {
            throw new FingerprintProtocolException('GET_TIME', 'rejected', 'Panjang respons waktu fingerprint tidak valid: '.strlen($payload).' byte (harus 4).');
        }
        try {
            $time = self::decodeClock(unpack('Vclock', $payload)['clock']);
        } catch (RuntimeException $e) {
            throw new FingerprintProtocolException('GET_TIME', 'rejected', $e->getMessage());
        }
        $this->validClockReads++;
        return $time;
    }

    public function prepareWrite(): void
    {
        // Two successive, valid read-only replies must agree on the convention.
        // No fallback, automatic retry or loosened ACK for a write/reboot.
        while ($this->validClockReads < 2) {
            $this->readTime();
        }
    }

    public function writeTime(DateTimeInterface $time): void
    {
        $this->prepareWrite();
        $this->exchange(Util::CMD_SET_TIME, pack('V', self::encodeClock($time)), [Util::CMD_ACK_OK]);
    }

    public function restart(): void
    {
        $this->prepareWrite();
        $this->exchange(Util::CMD_RESTART, "\0\0", [Util::CMD_ACK_OK]);
    }

    public function close(bool $disconnect = true): void
    {
        if (! $this->socket) {
            return;
        }
        try {
            if ($disconnect && $this->authorized && $this->session !== 0) {
                $this->exchange(Util::CMD_EXIT, '', [Util::CMD_ACK_OK]);
            }
        } catch (\Throwable) {
            // The device may already have disconnected.
        } finally {
            socket_close($this->socket);
            $this->socket = null;
            $this->session = 0;
            $this->reply = Util::USHRT_MAX - 1;
            $this->replyOffset = null;
            $this->validClockReads = 0;
            $this->authorized = false;
            $this->lastCommand = 0;
            $this->lastHeader = '';
        }
    }

    protected function exchange(int $command, #[\SensitiveParameter] string $payload, array $accepted): string
    {
        $phase = match ($command) {
            Util::CMD_CONNECT => 'CONNECT', Util::CMD_GET_TIME => 'GET_TIME',
            Util::CMD_SET_TIME => 'SET_TIME', Util::CMD_RESTART => 'RESTART',
            Util::CMD_EXIT => 'EXIT', FingerprintCommKey::CMD_AUTH => 'AUTH', default => 'COMMAND',
        };
        if (! $this->socket) {
            throw new FingerprintProtocolException($phase, 'local_error', 'Koneksi fingerprint belum dibuka.');
        }
        if (! $this->authorized && ! in_array($command, [Util::CMD_CONNECT, FingerprintCommKey::CMD_AUTH], true)) {
            throw new FingerprintProtocolException($phase, 'unauthorized', 'Sesi belum diotorisasi.');
        }
        $packet = Util::createHeader($command, 0, $this->session, $this->reply, $payload);
        $expectedReply = unpack('vreply', substr($packet, 6, 2))['reply'];
        if (@socket_send($this->socket, $packet, strlen($packet), 0) !== strlen($packet)) {
            throw new FingerprintProtocolException($phase, 'local_error', 'Perintah fingerprint tidak dapat dikirim.');
        }
        $response = '';
        $bytes = @socket_recv($this->socket, $response, 1024, 0);
        if ($bytes === false) {
            throw new FingerprintProtocolException($phase, 'no_response', 'Tidak ada respons UDP dalam 3 detik.');
        }
        $connecting = $command === Util::CMD_CONNECT;
        $learning = $command === Util::CMD_GET_TIME && $this->replyOffset === null;
        $expected = $this->replyOffset === 1 ? self::nextReply($expectedReply) : $expectedReply;
        $header = self::validateReply($response, $accepted, $this->session, $expected, $connecting,
            $learning || $command === FingerprintCommKey::CMD_AUTH, $phase);
        $this->lastCommand = $header['command'];
        $this->lastHeader = substr($response, 0, 8);
        if ($learning) {
            $this->replyOffset = $header['reply'] === $expectedReply ? 0 : 1;
        }
        $this->session = $header['session'];
        $this->reply = $header['reply'];

        return substr($response, 8);
    }

    private static function nextReply(int $reply): int
    {
        return ($reply + 1) % Util::USHRT_MAX;
    }

    public static function validateReply(string $response, array $accepted, int $session, int $reply, bool $connecting = false, bool $learning = false, string $phase = 'COMMAND'): array
    {
        if (strlen($response) < 8) {
            throw new FingerprintProtocolException($phase, 'rejected', 'Header fingerprint tidak lengkap: '.strlen($response).' byte.');
        }
        $header = unpack('vcommand/vchecksum/vsession/vreply', substr($response, 0, 8));
        $detail = sprintf('ACK=%d, session=%d (expected=%d), reply=%d (expected=%d), bytes=%d.',
            $header['command'], $header['session'], $session, $header['reply'], $reply, strlen($response));
        if ($header['command'] === Util::CMD_ACK_UNAUTH && ! ($connecting && in_array(Util::CMD_ACK_UNAUTH, $accepted, true))) {
            throw new FingerprintProtocolException($phase, 'unauthorized', 'Autentikasi ditolak (COMM Key/password perangkat diperlukan atau tidak sesuai). '.$detail);
        }
        if (! in_array($header['command'], $accepted, true)) {
            throw new FingerprintProtocolException($phase, 'rejected', 'Acknowledgement tidak valid. '.$detail);
        }
        if ($header['session'] === 0 || (! $connecting && $header['session'] !== $session)) {
            throw new FingerprintProtocolException($phase, 'rejected', 'Session ID tidak valid. '.$detail);
        }
        // CONNECT is a new, authorized handshake on a fresh peer-bound socket.
        // Its reply number is the seed, not necessarily the transmitted zero.
        // Only the first read-only GET_TIME may learn the successor convention.
        if (! $connecting && $header['reply'] !== $reply
            && ! ($learning && $header['reply'] === self::nextReply($reply))) {
            throw new FingerprintProtocolException($phase, 'rejected', 'Reply ID tidak valid. '.$detail);
        }
        return $header;
    }

    public static function encodeClock(DateTimeInterface $time): int
    {
        $local = DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone(config('app.timezone')));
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

        return new DateTimeImmutable($date, new DateTimeZone(config('app.timezone')));
    }
}
