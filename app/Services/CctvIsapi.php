<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use App\Models\CctvProfile;
use App\Support\CctvDevice;
use App\Support\CctvProtocolException;
use App\Support\CctvRecorderHealth;
use App\Support\CctvRecordingAudit;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class CctvIsapi
{
    private const INFO = '/ISAPI/System/deviceInfo';
    private const TIME = '/ISAPI/System/time';
    private const NTP = '/ISAPI/System/time/ntpServers';
    private const STATUS = '/ISAPI/System/status';
    private const CAPABILITIES = '/ISAPI/System/capabilities';

    public function inspect(Device $device, User $actor, bool $details = false, bool $observeClock = false): void
    {
        CctvDevice::authorize($device, $actor);
        $this->inspectDevice($device, $actor, $details, $observeClock);
    }

    /** Server-side scheduled reads only; no actor impersonation or write capability. */
    public function inspectForMonitoring(Device $device): void
    {
        if (! config('cmdb.cctv.health_enabled') || ! CctvDevice::supported($device)
            || ! $device->cctvProfile?->enabled || $device->cctvProfile->state !== 'connected') {
            throw new CctvProtocolException('Pemeriksaan otomatis tidak memenuhi syarat.');
        }
        $this->inspectDevice($device, null, false, true);
    }

    private function inspectDevice(Device $device, ?User $actor, bool $details, bool $observeClock): void
    {
        $p = CctvDevice::profile($device);
        try {
            $info = $this->xml($device, $p, self::INFO, 'DeviceInfo');
            $identity = $this->fields($info, ['deviceName','model','serialNumber','firmwareVersion','macAddress']);
            if (! filled($identity['model'] ?? null) && ! filled($identity['serialNumber'] ?? null)) {
                throw new CctvProtocolException('Identitas kamera tidak terkonfirmasi.');
            }
            $summary = ['identity' => $identity];
            if ($details) {
                $queries = [
                    'health' => [self::STATUS, 'DeviceStatus', ['deviceUpTime','cpuUtilization','memoryUsage']],
                    'time' => [self::TIME, 'Time', ['timeMode','localTime','timeZone']],
                    'ntp' => [self::NTP, 'NTPServerList', ['hostName','ipAddress','portNo','synchronizeInterval']],
                    'video_sd' => [$this->videoPath($p, 'sd'), 'StreamingChannel', ['videoCodecType','videoResolutionWidth','videoResolutionHeight','maxFrameRate','constantBitRate','vbrUpperCap']],
                    'video_hd' => [$this->videoPath($p, 'hd'), 'StreamingChannel', ['videoCodecType','videoResolutionWidth','videoResolutionHeight','maxFrameRate','constantBitRate','vbrUpperCap']],
                    'image' => [$this->imagePath($p), 'Color', ['brightnessLevel','contrastLevel','saturationLevel']],
                    'capabilities' => [self::CAPABILITIES, 'DeviceCap', ['isSupportNTP','isSupportPTZ','isSupportSnapshot']],
                ];
                foreach ($queries as $key => [$path, $root, $fields]) {
                    try {
                        $summary[$key] = $this->fields($this->xml($device, $p, $path, $root), $fields);
                    } catch (CctvProtocolException $e) {
                        $this->throwOnAuthFailure($e);
                        $summary[$key] = ['status' => $e->getMessage()];
                    }
                }
            } else {
                $summary = array_replace($p->summary ?? [], $summary);
            }
            if ($observeClock) {
                $summary['clock_observation'] = $this->observeClock($device, $p);
            } elseif (isset($p->summary['clock_observation']) && $details) {
                $summary['clock_observation'] = $p->summary['clock_observation'];
            }
            $p->newQuery()->whereKey($p->device_id)->where('revision', $p->revision)
                ->update(['summary' => json_encode($summary, JSON_INVALID_UTF8_SUBSTITUTE), 'state' => 'connected', 'checked_at' => now()]);
        } catch (CctvProtocolException $e) {
            $p->newQuery()->whereKey($p->device_id)->where('revision', $p->revision)
                ->update(['state' => $e->getMessage(), 'checked_at' => now()]);
            throw $e;
        }
        if ($actor) {
            app(ActivityLogger::class)->log('cctv.inspect', $device, [], ['details' => $details], 'Pemeriksaan ISAPI berhasil.', $actor->id);
        }
    }

    /** Fixed read-only ISAPI endpoints. Never use an NVR as a proxy to another device. */
    public function inspectRecorder(Device $device, ?User $actor, bool $scheduled = false): void
    {
        if ($scheduled) {
            if ($actor || ! config('cmdb.cctv.health_enabled') || ! CctvDevice::isRecorder($device)
                || $device->cctvProfile?->state !== 'connected') {
                throw new CctvProtocolException('Pemeriksaan NVR otomatis tidak memenuhi syarat.');
            }
        } else {
            CctvDevice::authorizeRecorder($device,$actor);
        }
        $p = CctvDevice::profile($device);
        try {
            $info = $this->xml($device,$p,self::INFO,'DeviceInfo');
            $identity = $this->fields($info,['deviceName','model','serialNumber','firmwareVersion']);
            if (! filled($identity['model'] ?? null) && ! filled($identity['serialNumber'] ?? null)) {
                throw new CctvProtocolException('Identitas NVR tidak terkonfirmasi.');
            }
            $data = [
                'disks'=>null,'channels'=>null,'recording'=>null,'inventory'=>null,'streams'=>null,
            ];
            try {
                $doc = $this->xml($device,$p,'/ISAPI/ContentMgmt/Storage/hdd','hddList');
                $data['disks'] = \App\Support\CctvRecorderHealth::disks($doc);
            } catch (CctvProtocolException $e) {
                $this->throwOnAuthFailure($e);
            }
            try {
                $doc = $this->xml($device,$p,'/ISAPI/ContentMgmt/InputProxy/channels/status','InputProxyChannelStatusList');
                $data['channels'] = \App\Support\CctvRecorderHealth::channels($doc);
            } catch (CctvProtocolException $e) {
                $this->throwOnAuthFailure($e);
            }
            try {
                $raw = $this->request($device,$p,'GET','/ISAPI/System/workingstatus/chanStatus?format=json');
                $data['recording'] = \App\Support\CctvRecorderHealth::recording($raw);
            } catch (CctvProtocolException $e) {
                $this->throwOnAuthFailure($e);
            }
            foreach ([
                'inventory'=>['/ISAPI/ContentMgmt/InputProxy/channels','InputProxyChannelList','channelInventory'],
                'streams'=>['/ISAPI/ContentMgmt/StreamingProxy/channels','StreamingChannelList','streams'],
            ] as $key=>[$path,$root,$parser]) {
                try {
                    $doc = $this->xml($device,$p,$path,$root);
                    $data[$key] = \App\Support\CctvRecorderHealth::$parser($doc);
                } catch (CctvProtocolException $e) {
                    $this->throwOnAuthFailure($e);
                }
            }
            $summary = ['identity'=>$identity,'recorder'=>$data];
            $p->newQuery()->whereKey($p->device_id)->where('revision',$p->revision)
                ->update(['summary'=>json_encode($summary,JSON_INVALID_UTF8_SUBSTITUTE),'state'=>'connected','checked_at'=>now()]);
        } catch (CctvProtocolException $e) {
            $p->newQuery()->whereKey($p->device_id)->where('revision',$p->revision)
                ->update(['state'=>$e->getMessage(),'checked_at'=>now()]);
            throw $e;
        }
        if ($actor) {
            app(ActivityLogger::class)->log('cctv.nvr_inspect',$device,[],[],'Pemeriksaan NVR baca-saja selesai.',$actor->id);
        }
    }

    private function throwOnAuthFailure(CctvProtocolException $e): void
    {
        // Abort further requests when authentication/authorization fails.
        if ($e->getMessage() === 'Autentikasi atau izin kamera ditolak.') {
            throw $e;
        }
    }

    private function observeClock(Device $device, CctvProfile $profile): array
    {
        $observation = ['checked_at'=>now()->toISOString(), 'status'=>'unknown'];
        if (! app(ServerClockHealth::class)->status()['synchronized']) {
            return array_replace($observation, ['status'=>'untrusted']);
        }
        try {
            $started = microtime(true);
            $doc = $this->xml($device, $profile, self::TIME, 'Time');
            $finished = microtime(true);
            $value = trim($this->field($doc, 'localTime')?->textContent ?? '');
            if (! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $value)) {
                return $observation;
            }
            $camera = new \DateTimeImmutable($value);
            if (\DateTimeImmutable::getLastErrors() !== false) {
                return $observation;
            }
            return array_replace($observation, [
                'status'=>'measured',
                'seconds'=>(int) round($camera->getTimestamp() - (($started + $finished) / 2)),
            ]);
        } catch (CctvProtocolException $e) {
            $this->throwOnAuthFailure($e);
            return $observation;
        } catch (Throwable) {
            // Unsupported or unreadable time is not evidence of drift.
            return $observation;
        }
    }

    public function operate(Device $device, User $actor, array $input): void
    {
        CctvDevice::authorize($device, $actor);
        $p = CctvDevice::profile($device);
        $operation = $input['operation'] ?? '';
        abort_unless(in_array($operation, ['reboot','clock','ntp','video','image'], true) && ($input['confirm'] ?? false) === true, 422);
        if ($operation === 'reboot') {
            $this->write($device, $p, '/ISAPI/System/reboot');
        } elseif ($operation === 'clock') {
            $doc = $this->xml($device, $p, self::TIME, 'Time');
            if (strtolower($this->field($doc, 'timeMode')?->textContent ?? '') !== 'manual') {
                throw new CctvProtocolException('Jam kamera menggunakan NTP atau mode lain. Sinkronisasi manual tidak mengubah mode tersebut.');
            }
            $local = trim($this->field($doc, 'localTime')?->textContent ?? '');
            if (! preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $local, $offset)) {
                throw new CctvProtocolException('Offset zona waktu kamera tidak tersedia; sinkronisasi dibatalkan.');
            }
            $this->replace($doc, ['localTime' => now($offset[0] === 'Z' ? 'UTC' : $offset[0])->format('Y-m-d\TH:i:sP')]);
            $this->write($device, $p, self::TIME, $doc);
        } elseif ($operation === 'ntp') {
            $data = Validator::make($input, ['ntp_address' => 'required|ipv4', 'ntp_port' => 'required|integer|min:1|max:65535'])->validate();
            $doc = $this->xml($device, $p, self::NTP, 'NTPServerList');
            if ($this->field($doc, 'addressingFormatType')?->textContent !== 'ipaddress') {
                throw new CctvProtocolException('Konfigurasi NTP saat ini bukan mode IPv4; ubah melalui perangkat terlebih dahulu.');
            }
            // Update the existing single NTP server, never rewrite a multi-server list.
            if ((new DOMXPath($doc))->query('//*[local-name()="NTPServer"]')->length !== 1) {
                throw new CctvProtocolException('Konfigurasi multi-server NTP belum didukung.');
            }
            $this->replace($doc, ['ipAddress' => $data['ntp_address'], 'portNo' => $data['ntp_port']]);
            $this->write($device, $p, self::NTP, $doc);
        } elseif ($operation === 'video') {
            $data = Validator::make($input, [
                'quality' => 'required|in:sd,hd',
                'fps' => 'nullable|integer|min:1|max:60', 'bitrate' => 'nullable|integer|min:32|max:32768',
                'codec' => 'nullable|in:H.264,H.265',
                'width' => 'nullable|integer|min:160|max:8192', 'height' => 'nullable|integer|min:120|max:8192',
            ])->validate();
            if (filled($data['width'] ?? null) !== filled($data['height'] ?? null)) {
                throw new CctvProtocolException('Resolusi memerlukan lebar dan tinggi.');
            }
            $path = $this->videoPath($p, $data['quality']);
            $doc = $this->xml($device, $p, $path, 'StreamingChannel');
            $fields = [
                'videoCodecType' => $data['codec'] ?? null,
                'videoResolutionWidth' => $data['width'] ?? null,
                'videoResolutionHeight' => $data['height'] ?? null,
                'maxFrameRate' => isset($data['fps']) ? $data['fps'] * 100 : null,
            ];
            if (isset($data['bitrate'])) {
                $mode = strtoupper($this->field($doc, 'videoQualityControlType')?->textContent ?? '');
                $field = match ($mode) {
                    'CBR' => 'constantBitRate', 'VBR' => 'vbrUpperCap',
                    default => throw new CctvProtocolException('Mode bitrate perangkat tidak dikenali.'),
                };
                $fields[$field] = $data['bitrate'];
            }
            $this->replace($doc, $fields);
            $this->write($device, $p, $path, $doc);
        } else {
            $data = Validator::make($input, [
                'brightness' => 'nullable|integer|min:0|max:100',
                'contrast' => 'nullable|integer|min:0|max:100',
                'saturation' => 'nullable|integer|min:0|max:100',
            ])->validate();
            $path = $this->imagePath($p);
            $doc = $this->xml($device, $p, $path, 'Color');
            $this->replace($doc, ['brightnessLevel' => $data['brightness'] ?? null,
                'contrastLevel' => $data['contrast'] ?? null, 'saturationLevel' => $data['saturation'] ?? null]);
            $this->write($device, $p, $path, $doc);
        }
        $p->newQuery()->whereKey($p->device_id)->where('revision', $p->revision)->update(['summary' => null, 'state' => 'Periksa ulang setelah operasi', 'checked_at' => null]);
        app(ActivityLogger::class)->log('cctv.'.$operation, $device, [], [], 'Perintah ISAPI diterima kamera; periksa kembali kondisi perangkat.', $actor->id);
    }

    public function snapshot(Device $device, User $actor): string
    {
        CctvDevice::authorize($device, $actor);
        $p = CctvDevice::profile($device);
        $body = $this->request($device, $p, 'GET', $this->videoPath($p, 'hd').'/picture', null, 8 * 1024 * 1024);
        if (! str_starts_with($body, "\xFF\xD8\xFF") || ! str_ends_with($body, "\xFF\xD9")) {
            throw new CctvProtocolException('Kamera tidak mengembalikan snapshot JPEG yang valid.');
        }
        return $body;
    }

    /** Recorder snapshots never connect directly to a discovered camera IP. */
    public function recorderSnapshot(Device $device, User $actor, int $stream, string $revision): string
    {
        CctvDevice::authorizeRecorder($device,$actor);
        $p = CctvDevice::profile($device);
        $device->setRelation('cctvProfile',$p);
        abort_unless($p->revision === $revision
            && array_key_exists($stream, \App\Support\CctvRecorderHealth::snapshotOptions($device)),404);
        $ip = CctvDevice::address($device);
        $body = $this->request($device,$p,'GET','/ISAPI/ContentMgmt/StreamingProxy/channels/'.$stream.'/picture?videoResolutionWidth=1920&videoResolutionHeight=1080',null,8 * 1024 * 1024);
        if (! str_starts_with($body, "\xFF\xD8\xFF") || ! str_ends_with($body, "\xFF\xD9")) {
            throw new CctvProtocolException('NVR tidak mengembalikan snapshot JPEG yang valid.');
        }
        $fresh = $device->fresh();
        abort_unless($fresh && CctvDevice::canManageRecorder($fresh,$actor)
            && $fresh->cctvProfile?->revision === $revision
            && CctvDevice::inventoryAddress($fresh) === $ip
            && array_key_exists($stream, \App\Support\CctvRecorderHealth::snapshotOptions($fresh)),404);
        return $body;
    }

    /** Explicit administrator search. POST is the fixed ISAPI metadata search, not a configuration write. */
    public function recorderRecordingAudit(Device $device, User $actor, int $track, int $days): array
    {
        CctvDevice::authorizeRecorder($device,$actor);
        abort_unless(in_array($days,CctvRecordingAudit::DAYS,true),422);
        $device = $device->fresh();
        abort_unless($device && CctvDevice::canManageRecorder($device,$actor->fresh()),403);
        abort_unless(\App\Support\CctvHealth::isapi($device) === 'connected',422);
        $p = CctvDevice::profile($device);
        $device->setRelation('cctvProfile',$p);
        $options = CctvRecorderHealth::mainStreamOptions($device);
        abort_unless(array_key_exists($track,$options),422);
        $ip = CctvDevice::inventoryAddress($device);
        if (! CctvDevice::allowsAddress($ip)) {
            throw new CctvProtocolException('IP NVR di luar subnet yang diizinkan.');
        }
        if (! app(ServerClockHealth::class)->status()['synchronized']) {
            throw new CctvProtocolException('Jam server belum terverifikasi tersinkronisasi.');
        }
        $lock = Cache::lock('cctv:nvr-recording-search:'.$device->id,30);
        if (! $lock->get()) {
            throw new CctvProtocolException('Audit rekaman NVR sedang berjalan. Coba kembali nanti.');
        }
        try {
            $end = now()->timestamp;
            $start = $end-$days*86400;
            $id = (string) Str::uuid();
            $intervals = [];
            $seen = [];
            $position = 0;
            $complete = false;
            for ($page = 0; $page < CctvRecordingAudit::MAX_PAGES; $page++) {
                $fresh = $this->recordingTarget($device,$actor,$p,$ip,$track);
                $xml = CctvRecordingAudit::query($id,$track,$start,$end,$position);
                $result = CctvRecordingAudit::page(
                    $this->parse($this->request($fresh,$p,'POST','/ISAPI/ContentMgmt/search',$xml)),
                    $id,$track,$start,$end,$position
                );
                $repeated = false;
                foreach ($result['intervals'] as $interval) {
                    $key = implode(':',$interval);
                    if (isset($seen[$key])) {
                        $repeated = true;
                    }
                }
                if ($position > 0 && ($repeated || $result['empty'])) {
                    // Firmware may ignore pagination or its index may have changed.
                    break;
                }
                foreach ($result['intervals'] as $interval) {
                    $seen[implode(':',$interval)] = true;
                    $intervals[] = $interval;
                }
                $position += count($result['intervals']);
                if (! $result['more']) {
                    $complete = true;
                    break;
                }
            }
            $this->recordingTarget($device,$actor,$p,$ip,$track);
            $audit = CctvRecordingAudit::summarize($intervals,$start,$end,$complete);
            app(ActivityLogger::class)->log('cctv.nvr_recording_audit',$device,[],[
                'track'=>$track,'days'=>$days,'status'=>$audit['status'],'window_end'=>$audit['window_end'],
            ],'Pencarian indeks rekaman NVR baca-saja.',$actor->id);
            return $audit + [
                'device_id'=>$device->id,'device_name'=>$device->nama,'actor_id'=>$actor->id,
                'revision'=>$p->revision,'track'=>$track,'channel'=>$options[$track],'days'=>$days,
            ];
        } finally {
            $lock->release();
        }
    }

    private function recordingTarget(Device $device, User $actor, CctvProfile $profile, string $ip, int $track): Device
    {
        $fresh = $device->fresh();
        abort_unless($fresh && CctvDevice::canManageRecorder($fresh,$actor->fresh()),403);
        if ($fresh->cctvProfile?->revision !== $profile->revision || CctvDevice::inventoryAddress($fresh) !== $ip
            || ! array_key_exists($track,CctvRecorderHealth::mainStreamOptions($fresh))) {
            throw new CctvProtocolException('Konfigurasi atau hasil cek NVR berubah. Periksa kembali.');
        }
        return $fresh;
    }

    private function videoPath(CctvProfile $p, string $quality): string
    {
        return '/ISAPI/Streaming/channels/'.CctvDevice::streamId($p, $quality);
    }

    private function imagePath(CctvProfile $p): string
    {
        return '/ISAPI/Image/channels/'.$p->channel.'/color';
    }

    private function xml(Device $device, CctvProfile $p, string $path, string $root): DOMDocument
    {
        $doc = $this->parse($this->request($device, $p, 'GET', $path));
        if ($doc->documentElement?->localName !== $root) {
            throw new CctvProtocolException('Respons XML tidak sesuai kemampuan perangkat.');
        }
        return $doc;
    }

    private function write(Device $device, CctvProfile $p, string $path, ?DOMDocument $doc = null): void
    {
        $fresh = $device->fresh();
        if (! $fresh || ! CctvDevice::supported($fresh)
            || CctvDevice::inventoryAddress($fresh) !== CctvDevice::inventoryAddress($device)
            || ! $p->newQuery()->whereKey($p->device_id)->where('revision', $p->revision)->where('enabled', true)->exists()) {
            throw new CctvProtocolException('Konfigurasi berubah. Buka ulang pengelolaan CCTV.');
        }
        $response = $this->parse($this->request($fresh, $p, 'PUT', $path, $doc?->saveXML() ?: null));
        if ($response->documentElement?->localName !== 'ResponseStatus' || trim($this->field($response, 'statusCode')?->textContent ?? '') !== '1') {
            throw new CctvProtocolException('Kamera tidak mengonfirmasi keberhasilan operasi. Periksa kemampuan dan status perangkat.');
        }
    }

    /**
     * Verify a credential explicitly supplied by the server administrator.
     * Never infer success from an HTTP 200 alone, and never continue guessing
     * when the camera does not disclose a safe remaining login budget.
     */
    public function verifyCredential(Device $device, CctvProfile $p, string $username, #[\SensitiveParameter] string $password): array
    {
        try {
            [$status, $body] = $this->credentialRequest($device, $p, 'GET', '/ISAPI/Security/userCheck', $username, $password);
            $doc = $this->parse($body);
            if ($doc->documentElement?->localName !== 'userCheck') {
                return ['state' => 'unconfirmed'];
            }

            $value = trim($this->field($doc, 'statusValue')?->textContent ?? '');
            $lock = strtolower(trim($this->field($doc, 'lockStatus')?->textContent ?? ''));
            $remaining = trim($this->field($doc, 'retryLoginTime')?->textContent ?? '');
            $unlock = trim($this->field($doc, 'unlockTime')?->textContent ?? '');

            if (in_array($lock, ['locked', 'lock'], true)) {
                return ['state' => 'locked', 'unlock_seconds' => ctype_digit($unlock) ? (int) $unlock : 0];
            }
            if ($status === 401 && $value === '401') {
                return ['state' => 'rejected',
                    'can_continue' => $lock === 'unlock' && ctype_digit($remaining) && (int) $remaining > 2];
            }
            if ($status !== 200 || $value !== '200'
                || strtolower(trim($this->field($doc, 'isActivated')?->textContent ?? '')) === 'false') {
                return ['state' => 'unconfirmed'];
            }

            [$infoStatus, $infoBody] = $this->credentialRequest($device, $p, 'GET', self::INFO, $username, $password);
            $info = $this->parse($infoBody);
            if ($infoStatus !== 200 || $info->documentElement?->localName !== 'DeviceInfo') {
                return ['state' => 'unconfirmed'];
            }
            $identity = $this->fields($info, ['deviceName','model','serialNumber','firmwareVersion','macAddress']);
            if (! filled($identity['model'] ?? null) && ! filled($identity['serialNumber'] ?? null)) {
                return ['state' => 'unconfirmed'];
            }

            return ['state' => 'verified', 'identity' => $identity];
        } catch (Throwable) {
            // Do not reveal response bodies, exception context, or credentials.
            return ['state' => 'unconfirmed'];
        }
    }

    private function request(Device $device, CctvProfile $p, string $method, string $path, ?string $xml = null, int $limit = 524288): string
    {
        try {
            $credential = CctvDevice::credential($device);
            [$status, $body] = $this->credentialRequest($device, $p, $method, $path, $credential->username, $credential->secret, $xml, $limit);
            if ($status < 200 || $status >= 300) {
                throw new CctvProtocolException(match ($status) {
                    401, 403 => 'Autentikasi atau izin kamera ditolak.',
                    404, 405, 501 => 'Endpoint tidak didukung kamera.',
                    default => 'Respons kamera gagal (HTTP '.$status.').',
                });
            }
            return $body;
        } catch (CctvProtocolException $e) {
            throw $e;
        } catch (Throwable) {
            throw new CctvProtocolException('Koneksi ISAPI gagal. Periksa IP, port, TLS, kredensial dan jaringan.');
        }
    }

    private function credentialRequest(Device $device, CctvProfile $p, string $method, string $path, string $username, #[\SensitiveParameter] string $password, ?string $xml = null, int $limit = 524288): array
    {
        try {
            $ip = CctvDevice::address($device);
            if (! in_array($p->scheme, ['http','https'], true) || $p->port < 1 || $p->port > 65535) {
                throw new CctvProtocolException('Konfigurasi endpoint tidak valid.');
            }
            $client = Http::withDigestAuth($username, $password)
                ->connectTimeout(2)->timeout(4)->withOptions([
                    'allow_redirects' => false, 'proxy' => '', 'verify' => $p->verify_tls,
                    'progress' => static function ($total, $downloaded) use ($limit): void {
                        if ($total > $limit || $downloaded > $limit) {
                            throw new CctvProtocolException('Respons kamera terlalu besar.');
                        }
                    },
                ]);
            if ($xml !== null) {
                $client->withBody($xml, 'application/xml');
            }
            $response = $client->send($method, $p->scheme.'://'.$ip.':'.$p->port.$path);
            $stream = $response->toPsrResponse()->getBody();
            try {
                $body = '';
                while (! $stream->eof() && strlen($body) <= $limit) {
                    $chunk = $stream->read(min(8192, $limit + 1 - strlen($body)));
                    if ($chunk === '') {
                        break;
                    }
                    $body .= $chunk;
                }
                if (! $stream->eof() || strlen($body) > $limit) {
                    throw new CctvProtocolException('Respons kamera terlalu besar atau tidak lengkap.');
                }
                return [$response->status(), $body];
            } finally {
                $stream->close();
            }
        } catch (CctvProtocolException $e) {
            throw $e;
        } catch (Throwable) {
            // Never propagate URLs, credentials, XML or upstream exception context.
            throw new CctvProtocolException('Koneksi ISAPI gagal. Periksa IP, port, TLS, kredensial dan jaringan.');
        }
    }

    public function parse(string $xml): DOMDocument
    {
        if ($xml === '' || strlen($xml) > 524288 || preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml)) {
            throw new CctvProtocolException('XML kamera tidak aman atau terlalu besar.');
        }
        $doc = new DOMDocument();
        if (! @$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype) {
            throw new CctvProtocolException('Respons XML kamera tidak valid.');
        }
        return $doc;
    }

    private function field(DOMDocument $doc, string $name): ?DOMElement
    {
        $node = (new DOMXPath($doc))->query('//*[local-name()="'.$name.'"]')->item(0);
        return $node instanceof DOMElement ? $node : null;
    }

    private function fields(DOMDocument $doc, array $names): array
    {
        $data = [];
        foreach ($names as $name) {
            if ($node = $this->field($doc, $name)) {
                $data[$name] = mb_substr(trim($node->textContent), 0, 255);
            }
        }
        return $data;
    }

    private function replace(DOMDocument $doc, array $fields): void
    {
        $changed = false;
        foreach ($fields as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $node = $this->field($doc, $name);
            if (! $node) {
                throw new CctvProtocolException('Parameter '.$name.' tidak tersedia pada perangkat.');
            }
            $node->textContent = (string) $value;
            $changed = true;
        }
        if (! $changed) {
            throw new CctvProtocolException('Isi minimal satu parameter untuk diperbarui.');
        }
    }
}
