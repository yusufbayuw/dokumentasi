<?php

namespace App\Support;

use App\Models\User;
use App\Models\Network;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Explicitly approved application settings only. Environment/config remain
 * the installation defaults and the server-owned security boundary.
 */
final class OperationalSettings
{
    private const PREFIX = 'runtime.';
    private const NETWORK_CIDRS = 'network_quality.allowed_cidrs';
    // Separate authorization record: not importable or editable as a generic setting.
    private const SYNCED_SUBNETS = 'runtime.network_quality.synced_subnets';
    private const MAX_CIDR_BYTES = 30000;
    private int $depth = 0;
    private array $baseline = [];

    public static function catalog(): array
    {
        $number = fn (string $tab, string $label, int $min, int $max) => compact('tab','label','min','max') + ['type'=>'int'];
        $decimal = fn (string $tab, string $label, float $min, float $max) => compact('tab','label','min','max') + ['type'=>'decimal'];
        $toggle = fn (string $tab, string $label, bool $ceiling = false) => compact('tab','label','ceiling') + ['type'=>'bool'];
        $text = fn (string $tab, string $label, string $type = 'text', ?string $help = null) => compact('tab','label','type','help');
        return [
            'app.name' => $text('Umum','Nama aplikasi'),
            'app.organization_name' => $text('Umum','Nama institusi'),
            'app.diagram_label' => $text('Umum','Judul diagram jaringan'),
            'app.brand_logo' => $text('Umum','Path logo','asset','Pilih aset lokal atau gunakan Unggah logo / favicon.'),
            'app.favicon' => $text('Umum','Path favicon','asset','Pilih aset lokal atau gunakan Unggah logo / favicon.'),
            'app.timezone' => $text('Umum','Zona waktu lokal','timezone','Jadwal dan konversi waktu fingerprint/laporan; zona waktu penyimpanan database tidak diubah.'),
            'cmdb.xlsx.max_rows' => $number('Umum','Maksimum baris impor XLSX',1,50),
            'cmdb.xlsx.max_kib' => $number('Umum','Maksimum ukuran XLSX (KiB)',64,4096),
            'cmdb.cctv.additional_cidrs' => $text('CCTV','Allowed CCTV CIDR tambahan','approved','Subnet non-RFC1918 hanya dari daftar yang disetujui server; pisahkan koma. RFC1918 tetap diizinkan.')
                + ['approval_key'=>'cmdb.cctv.approved_cidrs'],
            'cmdb.cctv.health_enabled' => $toggle('CCTV','Aktifkan pemeriksaan ISAPI otomatis (baca-saja)'),
            'cmdb.cctv.health_interval_minutes' => $number('CCTV','Interval cek ISAPI (menit)',30,1440),
            'cmdb.cctv.health_max_per_cycle' => $number('CCTV','Maksimum kamera per menit',1,10),
            'cmdb.cctv.clock_tolerance_seconds' => $number('CCTV','Toleransi selisih waktu kamera (detik)',5,300),
            'cmdb.cctv.alerts_enabled' => $toggle('CCTV','Notifikasi ringkasan masalah CCTV'),
            'ip_audit.scheduled' => $toggle('Monitoring','Aktifkan audit semua segmen otomatis'),
            'ip_audit.schedule_at' => $text('Monitoring','Jam audit semua segmen','time','Audit ICMP hanya untuk CIDR yang diizinkan. Membutuhkan worker ip-audit.'),
            'ip_audit.retention_days' => $number('Monitoring','Retensi histori audit IP (hari)',7,3650),
            'cmdb.monitoring.schedule_minutes' => $number('Monitoring','Interval monitoring perangkat (menit)',1,60),
            'cmdb.monitoring.stale_minutes' => $number('Monitoring','Data dianggap kedaluwarsa (menit)',1,1440),
            'cmdb.monitoring.offline_after_failures' => $number('Monitoring','Gagal berturut-turut sebelum offline',1,20),
            'cmdb.monitoring.history_retention_days' => $number('Monitoring','Retensi histori perangkat (hari)',7,3650),
            'cmdb.monitoring.ping_count' => $number('Monitoring','Jumlah ping',1,3),
            'cmdb.monitoring.ping_timeout_seconds' => $number('Monitoring','Timeout ping (detik)',1,2),
            'cmdb.maintenance.prune_monitoring_at' => $text('Monitoring','Jam pembersihan histori perangkat','time'),
            'network_quality.enabled' => $toggle('Monitoring','Aktifkan monitoring kualitas jaringan'),
            'network_quality.interval_minutes' => $number('Monitoring','Interval default target (menit)',1,60),
            'network_quality.samples' => $number('Monitoring','Jumlah sampel ping default',2,10),
            'network_quality.timeout_seconds' => $number('Monitoring','Timeout default target (detik)',1,5),
            'network_quality.retention_days' => $number('Monitoring','Retensi kualitas jaringan (hari)',7,3650),
            'network_quality.max_jobs_per_cycle' => $number('Monitoring','Maksimum job per siklus',1,2000),
            'cmdb.maintenance.prune_network_at' => $text('Monitoring','Jam pembersihan kualitas jaringan','time'),
            'network_quality.quality.latency_degraded_ms' => $decimal('Kualitas & Insiden','Latency degradasi (ms)',1,10000),
            'network_quality.quality.latency_bad_ms' => $decimal('Kualitas & Insiden','Latency buruk (ms)',1,10000),
            'network_quality.quality.loss_degraded_pct' => $decimal('Kualitas & Insiden','Packet loss degradasi (%)',0.1,100),
            'network_quality.quality.loss_bad_pct' => $decimal('Kualitas & Insiden','Packet loss buruk (%)',0.1,100),
            'network_quality.quality.variation_degraded_ms' => $decimal('Kualitas & Insiden','Variasi RTT degradasi (ms)',1,10000),
            'network_quality.quality.variation_bad_ms' => $decimal('Kualitas & Insiden','Variasi RTT buruk (ms)',1,10000),
            'network_quality.allowed_cidrs' => $text('Kualitas & Insiden','CIDR tujuan yang diizinkan','approved','Pisahkan koma. Gunakan Sync Subnet untuk menyetujui jaringan terdaftar yang dikelola organisasi.'),
            'network_quality.allowed_domains' => $text('Kualitas & Insiden','Domain tujuan yang diizinkan','approved','Pilih dari domain yang telah disetujui server; pisahkan koma.'),
            'network_quality.allowed_tcp_ports' => $text('Kualitas & Insiden','Port TCP yang diizinkan','ports','Pisahkan dengan koma. Hanya port yang sudah disetujui server.'),
            'network_quality.allowed_https_ports' => $text('Kualitas & Insiden','Port HTTPS yang diizinkan','ports','Pisahkan dengan koma. Hanya port yang sudah disetujui server.'),
            'network_quality.remote.enabled' => $toggle('Kualitas & Insiden','Aktifkan remote probe'),
            'network_quality.remote.max_skew_seconds' => $number('Kualitas & Insiden','Toleransi waktu remote probe (detik)',30,600),
            'network_quality.incidents.enabled' => $toggle('Kualitas & Insiden','Aktifkan deteksi insiden'),
            'network_quality.incidents.bad_samples_to_open' => $number('Kualitas & Insiden','Sampel buruk untuk membuka insiden',2,10),
            'network_quality.incidents.good_samples_to_resolve' => $number('Kualitas & Insiden','Sampel baik untuk menyelesaikan insiden',2,10),
            'network_quality.incidents.analysis_window_minutes' => $number('Kualitas & Insiden','Jendela analisis insiden (menit)',15,240),
            'network_quality.incidents.max_monitors_per_cycle' => $number('Kualitas & Insiden','Maksimum monitor dianalisis per siklus',1,2000),
            'network_quality.incidents.alerts_enabled' => $toggle('Kualitas & Insiden','Aktifkan notifikasi email insiden'),
            'network_quality.incidents.alert_emails' => $text('Kualitas & Insiden','Email penerima notifikasi','emails','Pisahkan dengan koma.'),
            'network_quality.snmp.enabled' => $toggle('SNMP','Aktifkan SNMP'),
            'network_quality.snmp.v2c_enabled' => $toggle('SNMP','Izinkan SNMP v2c (tidak terenkripsi)',true),
            'network_quality.snmp.v2c_bulk_enabled' => $toggle('SNMP','Aktifkan SNMP v2c bulk'),
            'network_quality.snmp.snapshot_roots' => $text('SNMP','Root OID snapshot','approved','Pilih root OID yang disetujui server; pisahkan koma.'),
            'network_quality.snmp.legacy_interface_metrics_enabled' => $toggle('SNMP','Aktifkan metrik interface legacy',true),
            'network_quality.snmp.snapshot_interval_minutes' => $number('SNMP','Interval snapshot (menit)',5,1440),
            'network_quality.snmp.snapshot_max_oids' => $number('SNMP','Maksimum OID per snapshot',100,100000),
            'network_quality.snmp.snapshot_chunk_oids' => $number('SNMP','OID per chunk',5,100),
            'network_quality.snmp.snapshot_chunk_seconds' => $number('SNMP','Batas waktu chunk (detik)',5,30),
            'network_quality.snmp.snapshot_max_minutes' => $number('SNMP','Batas waktu snapshot (menit)',5,240),
            'network_quality.snmp.snapshot_max_value_bytes' => $number('SNMP','Maksimum ukuran nilai OID (byte)',512,65536),
            'network_quality.snmp.snapshot_retention_days' => $number('SNMP','Retensi snapshot (hari)',1,30),
            'network_quality.snmp.interval_minutes' => $number('SNMP','Interval polling interface (menit)',1,60),
            'network_quality.snmp.max_devices_per_cycle' => $number('SNMP','Maksimum perangkat per siklus',1,100),
            'network_quality.snmp.max_interfaces_per_device' => $number('SNMP','Maksimum interface per perangkat',1,48),
            'network_quality.snmp.timeout_us' => $number('SNMP','Timeout SNMP (mikrodetik)',200000,2000000),
            'cmdb.fingerprint.type_codes' => $text('Fingerprint','Kode tipe perangkat fingerprint','csv','Pisahkan kode dari master Tipe Perangkat dengan koma. Jika terisi, pencocokan nama dinonaktifkan.'),
            'cmdb.fingerprint.legacy_type_tokens' => $text('Fingerprint','Token nama tipe lama','csv','Hanya digunakan jika kode tipe belum dipilih. Kosongkan untuk menonaktifkannya.'),
            'cmdb.fingerprint.legacy_reboot_time' => $text('Fingerprint','Jam reboot opt-in legacy','time','Jadwal kustom tetap dikelola pada Penjadwalan Fingerprint.'),
            'aaa.enabled' => $toggle('AAA & RADIUS','Aktifkan AAA & RADIUS'),
            'aaa.local_write_enabled' => $toggle('AAA & RADIUS','Aktifkan write MikroTik Local',true),
            'aaa.user_manager_write_enabled' => $toggle('AAA & RADIUS','Aktifkan write User Manager',true),
            'aaa.freeradius_write_enabled' => $toggle('AAA & RADIUS','Aktifkan write FreeRADIUS',true),
            'aaa.inventory_max_rows' => $number('AAA & RADIUS','Maksimum record per dataset',100,10000),
            'aaa.inventory_max_bytes' => ['tab'=>'AAA & RADIUS','label'=>'Maksimum payload (MiB)','type'=>'mib','min'=>1,'max'=>8],
            'aaa.snapshot_max_age_minutes' => $number('AAA & RADIUS','Masa berlaku snapshot (menit)',5,120),
            'aaa.auto_refresh_minutes' => $number('AAA & RADIUS','Interval refresh otomatis (menit)',5,1440),
            'aaa.refresh_max_per_cycle' => $number('AAA & RADIUS','Maksimum refresh per siklus',1,20),
            'aaa.provisioning_expiry_minutes' => $number('AAA & RADIUS','Kedaluwarsa provisioning (menit)',2,15),
            'nac.auth_history_retention_days' => $number('AAA & RADIUS','Retensi histori NAC (hari)',7,3650),
            'cmdb.maintenance.prune_nac_at' => $text('AAA & RADIUS','Jam pembersihan histori NAC','time'),
            'mikrotik_hotspot.enabled' => $toggle('AAA & RADIUS','Aktifkan integrasi Hotspot lama',true),
        ];
    }

    public static function canView(?User $user): bool
    {
        return $user !== null && $user->is_active !== false && $user->hasRole('super_admin')
            && $user->can('view_any_pengaturan');
    }

    public static function canEdit(?User $user): bool
    {
        return self::canView($user) && $user->can('update_pengaturan');
    }

    public static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    public function defaults(): array
    {
        $result = [];
        foreach (self::catalog() as $key => $spec) {
            $result[$key] = array_key_exists($key, $this->baseline) ? $this->baseline[$key] : config($key);
        }
        return $result;
    }

    private function stored(): array
    {
        if (! Schema::hasTable('pengaturans')) {
            return [];
        }
        $rows = DB::table('pengaturans')->whereIn('nama', array_map(fn ($key)=>self::PREFIX.$key, array_keys(self::catalog())))
            ->orderBy('id')->get(['nama','nilai']);
        $result = [];
        foreach ($rows as $row) {
            $key = substr($row->nama, strlen(self::PREFIX));
            $result[$key] = json_decode($row->nilai, true, 512, JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    /** Called at the start of requests, scheduler commands and every queue job. */
    public function enter(): void
    {
        if ($this->depth++ > 0) {
            return;
        }
        $this->baseline = $this->defaults();
        try {
            $values = $this->stored();
            foreach ($values as $key => $value) {
                // A server administrator may revoke a capability after UI save.
                $spec = self::catalog()[$key];
                if (($spec['ceiling'] ?? false) && ! $this->baseline[$key]) {
                    $value = false;
                } elseif (in_array($spec['type'], ['ports','approved'], true) && is_array($value)) {
                    $value = array_values(array_intersect($value, $this->approvedValues($key)));
                }
                $values[$key] = $this->normalize($key, $value, true);
                if ($spec['type'] === 'asset' && ! BrandingAssets::exists($values[$key])) {
                    // A removed deployment asset must not make every request fail.
                    $values[$key] = $this->baseline[$key];
                }
            }
            if ($values !== []) {
                $effective = array_replace($this->baseline, $values);
                $this->validateEffective($effective);
                config($effective);
            }
        } catch (Throwable) {
            // A failed load must not silently re-enable an overridden module or
            // execute a scheduled operation using an obsolete fallback.
            $this->leave();
            throw new \RuntimeException('Konfigurasi operasional tidak dapat dibaca.');
        }
    }

    public function leave(): void
    {
        if ($this->depth === 0 || --$this->depth > 0) {
            return;
        }
        config($this->baseline);
        $this->baseline = [];
    }

    public function approvedValues(string $key): array
    {
        if ($key === 'cmdb.cctv.additional_cidrs') {
            return CctvDevice::approvedCidrs();
        }

        $defaults = (array) $this->defaults()[$key];
        if ($key === self::NETWORK_CIDRS) {
            $tokens = $this->syncedSubnetTokens();
            if ($tokens !== []) {
                // Only the exact network ID and canonical CIDR explicitly approved
                // by an administrator remain eligible. A changed/deleted network
                // does not silently authorize a new target.
                $registered = $this->registeredSubnetOptions();
                $defaults = array_values(array_unique(array_merge(
                    $defaults, array_values(array_intersect_key($registered, array_fill_keys($tokens, true)))
                )));
            }
        }
        return $defaults;
    }

    public function registeredSubnetOptions(): array
    {
        if (! config('network_quality.allow_subnet_sync', true) || ! Schema::hasTable('networks')) {
            return [];
        }
        $options = [];
        foreach (Network::query()->orderBy('id')->get(['id', 'address', 'netmask_original']) as $network) {
            $prefix = (int) $network->netmask_original;
            if ($prefix < 16 || $prefix > 30 || ! filter_var($network->address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            $cidr = Ipv4Cidr::from($network->address, $prefix);
            // Never extend the allowlist via sync into loopback, metadata/link-local,
            // unspecified, multicast or reserved ranges.
            foreach (['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/3'] as $blocked) {
                [$address, $bits] = explode('/', $blocked);
                if ($cidr->overlaps(Ipv4Cidr::from($address, (int) $bits))) {
                    continue 2;
                }
            }
            $canonical = $cidr->network.'/'.$prefix;
            $options[$network->id.':'.$canonical] = $canonical;
        }
        return $options;
    }

    private function syncedSubnetTokens(): array
    {
        if (! config('network_quality.allow_subnet_sync', true) || ! Schema::hasTable('pengaturans')) {
            return [];
        }
        $json = DB::table('pengaturans')->where('nama', self::SYNCED_SUBNETS)->orderByDesc('id')->value('nilai');
        if ($json === null) {
            return [];
        }
        $tokens = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($tokens) || ! array_is_list($tokens)) {
            throw new \RuntimeException('Persetujuan subnet tidak valid.');
        }
        return array_values(array_filter($tokens, 'is_string'));
    }

    public function syncNetworkCidrs(User $actor, array $selected): array
    {
        abort_unless(self::canEdit($actor) && config('network_quality.allow_subnet_sync', true), 403);
        $invalid = fn () => ValidationException::withMessages([
            'subnets' => 'Pilih subnet jaringan terdaftar yang masih valid, lalu ulangi sinkronisasi.',
        ]);
        if ($selected === [] || ! array_is_list($selected)) {
            throw $invalid();
        }
        $lock = Cache::lock('dokumentasi:operational-settings', 30);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['subnets'=>'Pengaturan sedang disimpan. Ulangi sinkronisasi.']);
        }
        try {
            return DB::transaction(function () use ($actor, $selected, $invalid): array {
                $registered = $this->registeredSubnetOptions();
                foreach ($selected as $token) {
                    if (! is_string($token) || ! isset($registered[$token])) {
                        throw $invalid();
                    }
                }
                $defaults = $this->defaults();
                $stored = $this->stored();
                // Preserve only the existing effective allowlist, not unsaved form input
                // or old entries whose authorization was revoked.
                $current = array_values(array_intersect(
                    (array) ($stored[self::NETWORK_CIDRS] ?? $defaults[self::NETWORK_CIDRS]),
                    $this->approvedValues(self::NETWORK_CIDRS)
                ));
                $tokens = array_values(array_intersect(array_unique(array_merge(
                    $this->syncedSubnetTokens(), $selected
                )), array_keys($registered)));
                $cidrs = array_values(array_unique(array_merge($current, array_map(fn ($token) => $registered[$token], $selected))));
                $json = json_encode($cidrs, JSON_THROW_ON_ERROR);
                $approvalJson = json_encode($tokens, JSON_THROW_ON_ERROR);
                if (strlen($json) > self::MAX_CIDR_BYTES || strlen($approvalJson) > 60000) {
                    throw ValidationException::withMessages(['subnets'=>'Daftar CIDR terlalu panjang. Kurangi subnet yang dipilih.']);
                }
                foreach ([
                    self::SYNCED_SUBNETS => [$approvalJson, 'Persetujuan subnet jaringan melalui Sync Subnet'],
                    self::PREFIX.self::NETWORK_CIDRS => [$json, 'CIDR tujuan yang diizinkan'],
                ] as $name => [$value, $description]) {
                    $query = DB::table('pengaturans')->where('nama', $name);
                    if ($query->pluck('nilai')->all() !== [$value]) {
                        $query->delete();
                        DB::table('pengaturans')->insert(['nama'=>$name, 'nilai'=>$value, 'keterangan'=>$description,
                            'created_at'=>now(), 'updated_at'=>now()]);
                    }
                }
                app(ActivityLogger::class)->log('settings.network_subnets_synced', null,
                    ['cidrs'=>$current], ['cidrs'=>$cidrs, 'approved_subnets'=>array_values(array_unique($selected))],
                    'Subnet terdaftar disetujui melalui Sync Subnet.', $actor->id);

                return $cidrs;
            });
        } finally {
            $lock->release();
        }
    }

    private function normalize(string $key, mixed $value, bool $stored = false): mixed
    {
        $spec = self::catalog()[$key] ?? throw ValidationException::withMessages(['data'=>'Kunci pengaturan tidak didukung.']);
        $type = $spec['type'];
        $invalid = fn () => ValidationException::withMessages(['data.'.self::field($key)=>$spec['label'].' tidak valid.']);
        if ($type === 'bool') {
            if (! in_array($value, [true,false,0,1,'0','1'], true)) {
                throw $invalid();
            }
            $value = in_array($value, [true,1,'1'], true);
            if ($value && ($spec['ceiling'] ?? false) && ! $this->defaults()[$key]) {
                throw $invalid();
            }
        } elseif (in_array($type,['int','decimal','mib'],true)) {
            $value = filter_var($value, $type === 'decimal' ? FILTER_VALIDATE_FLOAT : FILTER_VALIDATE_INT);
            if ($value === false) {
                throw $invalid();
            }
            if ($type === 'mib' && $stored) {
                $value /= 1048576;
            }
            if ($value < $spec['min'] || $value > $spec['max'] || ($type === 'mib' && floor($value) != $value)) {
                throw $invalid();
            }
            if ($type === 'mib') {
                $value = (int) $value * 1048576;
            }
        } elseif (in_array($type,['csv','ports','emails','approved'],true)) {
            if ($stored ? ! is_array($value) : (! is_string($value) && $value !== null)) {
                throw $invalid();
            }
            $items = $stored ? $value : explode(',', (string)$value);
            $value = [];
            $approved = in_array($type, ['ports','approved'], true) ? $this->approvedValues($key) : [];
            foreach ($items as $item) {
                if (! is_string($item) && ! is_int($item)) {
                    throw $invalid();
                }
                $item = trim((string)$item);
                if ($item === '') {
                    continue;
                }
                if ($type === 'ports') {
                    $item = filter_var($item,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
                    if ($item === false || ! in_array($item,$approved,true)) {
                        throw $invalid();
                    }
                } elseif ($type === 'approved') {
                    if (! in_array($item,$approved,true)) {
                        throw $invalid();
                    }
                } elseif ($type === 'emails' ? ! filter_var($item,FILTER_VALIDATE_EMAIL) : ! preg_match('/\A[A-Za-z0-9_. -]{1,80}\z/D',$item)) {
                    throw $invalid();
                }
                $value[] = $item;
            }
            $value = array_values(array_unique($value));
        } else {
            if (! is_string($value) || trim($value) === '' || strlen($value) > 200) {
                throw $invalid();
            }
            $value = trim($value);
            if ($type === 'time' && ! preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/D',$value)) {
                throw $invalid();
            }
            if ($type === 'timezone' && ! in_array($value,timezone_identifiers_list(),true)) {
                throw $invalid();
            }
            if ($type === 'asset' && ((! BrandingAssets::managed($value)
                && ! preg_match('~\A(?:images|storage/branding)/[a-zA-Z0-9_./-]+\.(?:png|jpe?g|webp|ico|svg)\z~iD',$value))
                || str_contains($value,'..') || (! $stored && ! BrandingAssets::exists($value)))) {
                throw $invalid();
            }
        }
        if (strlen(json_encode($value, JSON_THROW_ON_ERROR)) > ($key === self::NETWORK_CIDRS ? self::MAX_CIDR_BYTES : 255)) {
            throw $invalid();
        }
        return $value;
    }

    private function validateEffective(array $values): void
    {
        // Defaults may predate UI limits: validate only actual overrides.
        foreach ($values as $key => $value) {
            if ($value !== $this->defaults()[$key]) {
                $this->normalize($key,$value,true);
            }
        }
        foreach (['latency'=>'ms','loss'=>'pct','variation'=>'ms'] as $metric=>$unit) {
            $bad = 'network_quality.quality.'.$metric.'_bad_'.$unit;
            $degraded = 'network_quality.quality.'.$metric.'_degraded_'.$unit;
            if ($values[$bad] < $values[$degraded]) {
                throw ValidationException::withMessages(['data.'.self::field($bad)=>'Ambang buruk tidak boleh lebih rendah dari ambang degradasi.']);
            }
        }
    }

    public function formData(?array $values = null): array
    {
        $data = [];
        foreach (self::catalog() as $key=>$spec) {
            $value = $values === null ? config($key) : $values[$key];
            $data[self::field($key)] = match($spec['type']) {
                'csv','emails','ports','approved'=>implode(',',(array)$value),
                'mib'=>(int)($value / 1048576),
                default=>$value,
            };
        }
        return $data;
    }

    public function save(User $actor, array $data): void
    {
        abort_unless(self::canEdit($actor),403);
        $defaults = $this->defaults();
        $values = [];
        $defaultForm = $this->formData($defaults);
        foreach (self::catalog() as $key=>$spec) {
            $field = self::field($key);
            if (! array_key_exists($field,$data)) {
                throw ValidationException::withMessages(['data'=>'Formulir konfigurasi tidak lengkap.']);
            }
            $values[$key] = $data[$field] === $defaultForm[$field] ? $defaults[$key] : $this->normalize($key,$data[$field]);
        }
        $this->validateEffective($values);
        $this->persist($actor, $values, $defaults);
    }

    public function saveBranding(User $actor, string $key, string $path): void
    {
        abort_unless(self::canEdit($actor),403);
        if (! in_array($key, ['app.brand_logo','app.favicon'],true) || ! BrandingAssets::managed($path)) {
            throw ValidationException::withMessages(['data'=>'Jenis aset tidak valid.']);
        }
        $this->persist($actor, [$key=>$this->normalize($key,$path)], $this->defaults());
    }

    private function persist(User $actor, array $values, array $defaults): void
    {
        $lock = Cache::lock('dokumentasi:operational-settings',30);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['data'=>'Pengaturan sedang disimpan oleh pengguna lain.']);
        }
        try {
            DB::transaction(function () use ($values,$defaults,$actor): void {
                $changed = [];
                $records = DB::table('pengaturans')
                    ->whereIn('nama', array_map(fn ($key) => self::PREFIX.$key, array_keys($values)))
                    ->get(['nama','nilai'])->groupBy('nama');
                foreach ($values as $key=>$value) {
                    $name = self::PREFIX.$key;
                    $query = DB::table('pengaturans')->where('nama',$name);
                    $json = json_encode($value,JSON_THROW_ON_ERROR);
                    $existing = $records->get($name, collect())->pluck('nilai')->all();
                    if ($value === $defaults[$key]) {
                        if ($existing !== []) {
                            $query->delete();
                            $changed[] = $key;
                        }
                    } elseif ($existing !== [$json]) {
                        $query->delete();
                        DB::table('pengaturans')->insert(['nama'=>$name,'keterangan'=>self::catalog()[$key]['label'],
                            'nilai'=>$json,'created_at'=>now(),'updated_at'=>now()]);
                        $changed[] = $key;
                    }
                }
                if ($changed !== []) {
                    app(ActivityLogger::class)->log('settings.operational_saved',null,[],['keys'=>$changed],
                        'Konfigurasi operasional diperbarui.',$actor->id);
                }
            });
        } finally {
            $lock->release();
        }
    }

    public function exportRows(): array
    {
        $rows = [];
        $data = $this->formData();
        foreach (self::catalog() as $key=>$spec) {
            $value = $data[self::field($key)];
            $rows[] = [$key,is_bool($value) ? (int)$value : $value];
        }
        return $rows;
    }

    /** Import is a preview; only Save commits it. */
    public function preview(array $rows): array
    {
        $data = $this->formData();
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['key'] ?? '';
            if (! is_string($key) || ! isset(self::catalog()[$key]) || isset($seen[$key])) {
                throw new AaaInventoryException('Kunci tidak dikenal atau duplikat dalam file.');
            }
            $seen[$key] = true;
            $value = $this->normalize($key,$row['value'] ?? null);
            $spec = self::catalog()[$key];
            $data[self::field($key)] = match($spec['type']) {
                'csv','emails','ports','approved'=>implode(',',(array)$value),
                'mib'=>(int)($value / 1048576),
                default=>$value,
            };
        }
        $values = [];
        foreach (self::catalog() as $key=>$spec) {
            $values[$key] = $this->normalize($key, $data[self::field($key)]);
        }
        $this->validateEffective($values);
        return $data;
    }
}
