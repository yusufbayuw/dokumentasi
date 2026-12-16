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
    <x-filament::section heading="Kanal kamera dan rekaman">
        @php($channels = \App\Support\CctvRecorderHealth::channelDetails($device))
        @if ($channels)
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead><tr class="border-b"><th class="p-2">Kanal</th><th class="p-2">Nama kamera</th><th class="p-2">IP dilaporkan NVR</th><th class="p-2">Koneksi</th><th class="p-2">Rekaman</th><th class="p-2">Exception</th><th class="p-2">Snapshot</th></tr></thead>
                    <tbody>
                    @foreach ($channels as $channel)
                        <tr class="border-b">
                            <td class="p-2">{{ $channel['id'] }}</td>
                            <td class="p-2">{{ $channel['name'] ?? '—' }}</td>
                            <td class="p-2">{{ $channel['ip'] ?? '—' }}</td>
                            <td class="p-2">
                                <x-filament::badge :color="match($channel['online']) {true=>'success',false=>'danger',default=>'gray'}">{{ match($channel['online']) {true=>'Online',false=>'Offline',default=>'Belum diketahui'} }}</x-filament::badge>
                            </td>
                            <td class="p-2">{{ match($channel['recording']) {true=>'Sedang merekam',false=>'Tidak merekam saat dicek',default=>'Belum diketahui'} }}</td>
                            <td class="p-2">{{ match($channel['exception']) {0=>'Tidak ada exception dilaporkan',1=>'Exception HDD',2=>'Kamera offline',3=>'Exception lain',default=>'Belum diketahui'} }}</td>
                            <td class="p-2">{{ $channel['stream'] && $state === 'connected' ? 'Tersedia untuk dicoba' : 'Belum tersedia' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm text-gray-500">Data kanal belum tersedia atau tidak didukung firmware.</p>
        @endif
        <p class="mt-2 text-xs text-gray-500">IP merupakan observasi NVR, bukan assignment inventaris. Nomor kanal dicocokkan sesuai ID yang dilaporkan. Tidak merekam saat dicek belum tentu gangguan (jadwal/motion). Pemeriksaan ini bukan audit kelengkapan footage.</p>
    </x-filament::section>
</div>
