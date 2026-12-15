<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class IpAuditProbe
{
    /** @param list<string> $ips
     * @return array<string,array{status:string,latency:?float,message:?string}>
     */
    public function probe(array $ips): array
    {
        $out = [];
        // One audit worker, at most 12 concurrent ICMP requests.
        foreach (array_chunk($ips, 12) as $wave) {
            $processes = [];
            foreach ($wave as $ip) {
                if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $out[$ip] = $this->error('IPv4 tidak valid.');
                    continue;
                }
                try {
                    $process = new Process(['ping', '-n', '-c', '1', '-W', '2', $ip], null, ['LC_ALL' => 'C']);
                    $process->setTimeout(5);
                    $process->start();
                    $processes[$ip] = $process;
                } catch (\Throwable) {
                    $out[$ip] = $this->error('Proses ping tidak dapat dijalankan.');
                }
            }
            foreach ($processes as $ip => $process) {
                try {
                    $process->wait();
                    $out[$ip] = self::interpret($process->getExitCode(), $process->getOutput().' '.$process->getErrorOutput());
                } catch (\Throwable) {
                    $process->stop(0);
                    $out[$ip] = $this->error('Proses ping gagal atau melebihi batas waktu eksekusi.');
                }
            }
        }
        return $out;
    }

    private function error(string $message): array
    {
        return ['status' => 'error', 'latency' => null, 'message' => $message];
    }

    public static function interpret(?int $exitCode, string $output): array
    {
        if ($exitCode === 0) {
            preg_match('/time[=<]([0-9.]+)\s*ms/i', $output, $matches);
            return ['status' => 'reply', 'latency' => isset($matches[1]) ? (float) $matches[1] : null, 'message' => null];
        }
        if ($exitCode === 1 && ! preg_match('/unreachable|prohibited|no route|network is down|permission denied/i', $output)) {
            return ['status' => 'no_reply', 'latency' => null, 'message' => 'Tidak ada balasan ICMP.'];
        }
        return ['status' => 'error', 'latency' => null, 'message' => 'Ping gagal: '.mb_substr(trim(preg_replace('/\s+/', ' ', $output) ?? ''), 0, 450)];
    }
}
