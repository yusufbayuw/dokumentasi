<?php

namespace App\Support;

use Rats\Zkteco\Lib\ZKTeco;
use Socket;

/**
 * Attach the existing bulk-read parser to the already authorized,
 * peer-bound UDP socket. Do not start a second unauthenticated session.
 * Socket ownership stays with FingerprintControlClient.
 */
final class FingerprintVendorReader extends ZKTeco
{
    public function __construct(Socket $socket, string $ip, int $port, int $session, string $header)
    {
        $this->_zkclient = $socket;
        $this->_ip = $ip;
        $this->_port = $port;
        $this->_session_id = $session;
        $this->_data_recv = $header;
    }
}
