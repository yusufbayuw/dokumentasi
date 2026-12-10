@php
    $profile = $device->cctvProfile;
    $data = $profile?->summary['recorder'] ?? [];
    $state = \App\Support\CctvHealth::isapi($device);
@endphp
<div class="space-y-4">
    <x-filament::section>
        <p class="text-sm">ISAPI: {{ \App\Support\CctvHealth::ISAPI_LABELS[$state] }} • Pemeriksaan terakhir: {{ $profile?->checked_at?->format('d/m/Y H:i:s') ?? 'Belum diperiksa' }}</p>
        @if ($state !== 'connected')
            <p class="mt-2 text-sm text-gray-500">Data di bawah, bila ada, merupakan hasil lama dan tidak mewakili kondisi terkini.</p>
        @endif
        <p class="mt-2 text-sm">Model: {{ $profile?->summary['identity']['model'] ?? '—' }}</p>
    </x-filament::section>
    <x-filament::section heading="HDD & penyimpanan">
        @forelse ($data['disks'] ?? [] as $disk)
            <div class="border-b border-gray-200 py-2 text-sm dark:border-gray-700">
                HDD {{ $disk['id'] }} • {{ $disk['status'] }} • Kapasitas {{ $disk['capacity_mb'] ?? '—' }} MB • Sisa {{ $disk['free_mb'] ?? '—' }} MB
            </div>
        @empty
            <p class="text-sm text-gray-500">Data HDD belum tersedia.</p>
        @endforelse
    </x-filament::section>
    <x-filament::section heading="Status kanal IP">
        @forelse ($data['channels'] ?? [] as $channel)
            <div class="border-b border-gray-200 py-2 text-sm dark:border-gray-700">Kanal {{ $channel['id'] }} • {{ match($channel['online']) {true=>'Online',false=>'Offline',default=>'Belum diketahui'} }}</div>
        @empty
            <p class="text-sm text-gray-500">Status kanal IP belum tersedia.</p>
        @endforelse
    </x-filament::section>
    <x-filament::section heading="Status rekaman yang dilaporkan NVR">
        @forelse ($data['recording'] ?? [] as $channel)
            <div class="border-b border-gray-200 py-2 text-sm dark:border-gray-700">
                Kanal {{ $channel['id'] }} • {{ match($channel['recording']) {true=>'Sedang merekam',false=>'Tidak merekam saat dicek',default=>'Belum diketahui'} }}
                • {{ match($channel['exception']) {0=>'Tidak ada exception dilaporkan',1=>'Exception HDD',2=>'Kamera offline',3=>'Exception lain',default=>'Exception belum diketahui'} }}
            </div>
        @empty
            <p class="text-sm text-gray-500">Status rekaman belum tersedia atau tidak didukung firmware.</p>
        @endforelse
        <p class="mt-2 text-xs text-gray-500">Tidak merekam saat dicek belum tentu gangguan (jadwal/motion). Pemeriksaan ini bukan audit kelengkapan footage.</p>
    </x-filament::section>
</div>
