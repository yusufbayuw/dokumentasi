<?php

namespace App\Support;

use Rats\Zkteco\Lib\ZKTeco;
use Rats\Zkteco\Lib\Helper\Util;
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

    /**
     * Retain the vendor data parsers, but reject failed/unauthorized first
     * replies instead of letting the old generic parser turn them into [].
     * The inherited bulk fragment parser remains unchanged.
     */
    public function _command($command, $command_string, $type = Util::COMMAND_TYPE_GENERAL)
    {
        // Only the read operations used by FingerprintService are exposed
        // through this bridge. Control writes use FingerprintControlClient.
        $phase = 'READ';
        if (! in_array($command, [Util::CMD_VERSION, Util::CMD_DEVICE, Util::CMD_GET_TIME,
            Util::CMD_USER_TEMP_RRQ, Util::CMD_ATT_LOG_RRQ], true)) {
            throw new FingerprintProtocolException($phase, 'rejected', 'Perintah pembacaan tidak diizinkan.');
        }
        $header = unpack('vcommand/vchecksum/vsession/vreply', substr($this->_data_recv, 0, 8));
        $packet = Util::createHeader($command, 0, $this->_session_id, $header['reply'], $command_string);
        if (@socket_send($this->_zkclient, $packet, strlen($packet), 0) !== strlen($packet)) {
            throw new FingerprintProtocolException($phase, 'local_error', 'Perintah pembacaan tidak dapat dikirim.');
        }
        $response = '';
        $bytes = @socket_recv($this->_zkclient, $response, 1024, 0);
        if ($bytes === false) {
            throw new FingerprintProtocolException($phase, 'no_response', 'Tidak ada respons pembacaan UDP.');
        }
        $expected = unpack('vreply', substr($packet, 6, 2))['reply'];
        $accepted = $type === Util::COMMAND_TYPE_DATA
            ? [Util::CMD_PREPARE_DATA, Util::CMD_ACK_OK] : [Util::CMD_ACK_OK, Util::CMD_ACK_DATA];
        $reply = FingerprintControlClient::validateReply($response, $accepted, $this->_session_id, $expected, false, true, $phase);
        $this->_data_recv = $response;
        if ($type === Util::COMMAND_TYPE_DATA) {
            // The vendor parser understands PREPARE_DATA and an empty ACK.
            // Reject unsupported payloads rather than silently losing records.
            if (($reply['command'] === Util::CMD_PREPARE_DATA && $bytes < 12)
                || ($reply['command'] === Util::CMD_ACK_OK && $bytes !== 8)) {
                throw new FingerprintProtocolException($phase, 'rejected', 'Format awal data fingerprint tidak valid.');
            }
            return $this->_session_id;
        }
        return substr($response, 8);
    }
}
