<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use App\Support\CctvDevice;
use App\Support\CctvProtocolException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class CctvStream
{
    private const API = 'http://127.0.0.1:9997/v3/config/paths/';
    private const HLS = 'http://127.0.0.1:8888/';
    private const SESSION = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';

    public function revision(Device $device): string
    {
        $p = CctvDevice::profile($device, true);
        return substr(hash_hmac('sha256', $p->revision.'|'.CctvDevice::address($device), config('app.key')), 0, 32);
    }

    private function path(Device $device, string $quality, string $revision): string
    {
        abort_unless(in_array($quality, ['sd','hd'], true), 404);
        return 'cctv-'.(int) $device->id.'-'.$quality.'-'.$revision;
    }

    private function client(int $timeout = 5)
    {
        return Http::connectTimeout(2)->timeout($timeout)->withOptions(['allow_redirects' => false, 'proxy' => '']);
    }

    public function prepare(Device $device, User $user, string $quality): string
    {
        CctvDevice::authorize($device, $user);
        $p = CctvDevice::profile($device, true);
        $revision = $this->revision($device);
        $path = $this->path($device, $quality, $revision);
        $credential = CctvDevice::credential($device);
        $source = 'rtsp://'.rawurlencode($credential->username).':'.rawurlencode($credential->secret).'@'
            .CctvDevice::address($device).':'.$p->rtsp_port.'/Streaming/Channels/'.CctvDevice::streamId($p, $quality);
        $config = [
            'source' => $source, 'sourceOnDemand' => true, 'sourceOnDemandStartTimeout' => '10s',
            'sourceOnDemandCloseAfter' => '10s', 'rtspTransport' => 'tcp', 'record' => false,
        ];

        try {
            Cache::lock('cctv-gateway-'.$path, 15)->block(3, function () use ($path, $config): void {
                $existing = $this->client()->get(self::API.'get/'.$path);
                if ($existing->status() === 404) {
                    $response = $this->client()->post(self::API.'add/'.$path, $config);
                } elseif ($existing->successful()) {
                    $matches = true;
                    foreach ($config as $key => $value) {
                        if ($existing->json($key) !== $value) {
                            $matches = false;
                        }
                    }
                    if ($matches) {
                        return;
                    }
                    $response = $this->client()->patch(self::API.'patch/'.$path, $config);
                } else {
                    throw new CctvProtocolException('Gateway streaming tidak tersedia.');
                }
                if (! $response->successful()) {
                    throw new CctvProtocolException('Gateway menolak konfigurasi streaming.');
                }
            });
        } catch (Throwable) {
            throw new CctvProtocolException('Gateway MediaMTX belum tersedia atau tidak dapat dikonfigurasi.');
        }

        // A config change during preparation must invalidate the stream.
        if (! hash_equals($revision, $this->revision($device->fresh()))) {
            throw new CctvProtocolException('Konfigurasi kamera berubah. Mulai ulang Live View.');
        }
        app(ActivityLogger::class)->log('cctv.live_started', $device, [], ['quality' => $quality], 'Live View dimulai.', $user->id);

        return route('cctv.hls', ['device' => $device->id, 'quality' => $quality, 'revision' => $revision, 'asset' => 'index.m3u8'], false);
    }

    public function asset(Device $device, User $user, string $quality, string $revision, string $asset, mixed $session = null): array
    {
        CctvDevice::authorize($device, $user);
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{1,120}\.(m3u8|ts|mp4|m4s)\z/D', $asset), 404);
        abort_unless(hash_equals($this->revision($device), $revision), 404);
        $path = $this->path($device, $quality, $revision);
        // MediaMTX v1.22 uses short-lived HLS sessions. Skip its cookie-probe
        // redirect on the private HTTP connection, and forward only its UUID.
        if ($asset === 'index.m3u8') {
            $query = ['cookieCheck' => '1'];
        } else {
            abort_unless(is_string($session) && preg_match('/\A'.self::SESSION.'\z/D', $session), 404);
            $query = ['session' => $session];
        }
        $playlist = str_ends_with($asset, '.m3u8');
        $limit = $playlist ? 524288 : 16 * 1024 * 1024;
        try {
            $response = $this->client(15)->withOptions([
                'progress' => static function ($total, $downloaded) use ($limit): void {
                    if ($total > $limit || $downloaded > $limit) {
                        throw new CctvProtocolException('Segmen terlalu besar.');
                    }
                },
            ])->get(self::HLS.$path.'/'.$asset, $query);
            if (! $response->successful()) {
                throw new CctvProtocolException('Stream belum siap atau kamera tidak terhubung.');
            }
            $body = $response->body();
            if (strlen($body) > $limit || $body === '') {
                throw new CctvProtocolException('Segmen tidak valid.');
            }
            if ($playlist) {
                $this->validatePlaylist($body);
            }
        } catch (Throwable) {
            throw new CctvProtocolException('Stream belum siap atau gateway tidak dapat dijangkau.');
        }

        return [$body, match (pathinfo($asset, PATHINFO_EXTENSION)) {
            'm3u8' => 'application/vnd.apple.mpegurl', 'ts' => 'video/mp2t', default => 'video/mp4',
        }];
    }

    public function validatePlaylist(string $body): void
    {
        if (! str_starts_with($body, '#EXTM3U')) {
            throw new CctvProtocolException('Playlist tidak valid.');
        }
        foreach (preg_split('/\r?\n/', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $uris = [];
            if (! str_starts_with($line, '#')) {
                $uris[] = $line;
            } elseif (preg_match_all('/\bURI="([^"]*)"/i', $line, $matches)) {
                $uris = $matches[1];
            }
            foreach ($uris as $uri) {
                if (! preg_match('/\A[a-zA-Z0-9_-]{1,120}\.(m3u8|ts|mp4|m4s)(?:\?session='.self::SESSION.')?\z/D', $uri)) {
                    throw new CctvProtocolException('Playlist berisi URI yang tidak diizinkan.');
                }
            }
        }
    }
}
