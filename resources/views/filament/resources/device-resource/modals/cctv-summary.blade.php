<div class="space-y-4">
    <x-filament::section>
        <div class="grid gap-3 sm:grid-cols-2">
            <div><div class="text-sm text-gray-500">Perangkat</div><div class="font-medium">{{ $device->nama }}</div></div>
            <div><div class="text-sm text-gray-500">Status ISAPI</div><div class="font-medium">{{ $profile?->state ?? 'Belum diperiksa' }}</div></div>
            <div><div class="text-sm text-gray-500">Cek terakhir</div><div>{{ $profile?->checked_at?->timezone(config('app.timezone'))->format('d/m/Y H:i:s') ?? '—' }}</div></div>
            <div><div class="text-sm text-gray-500">Live View</div><div>{{ $profile?->live_enabled ? 'Aktif' : 'Nonaktif' }}</div></div>
        </div>
    </x-filament::section>
    @php
        $labels = ['identity' => 'Identitas','health' => 'Kesehatan','time' => 'Waktu','ntp' => 'NTP','video_sd' => 'Video SD','video_hd' => 'Video HD','image' => 'Gambar','capabilities' => 'Kemampuan'];
        $summary = $profile?->summary ?? [];
    @endphp
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ($labels as $key => $label)
            <x-filament::section :heading="$label" compact>
                <dl class="space-y-2 text-sm">
                    @forelse (($summary[$key] ?? []) as $field => $value)
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">{{ $field }}</dt><dd class="text-end break-all">{{ $value }}</dd></div>
                    @empty
                        <div class="text-gray-500">Belum tersedia. Jalankan refresh detail.</div>
                    @endforelse
                </dl>
            </x-filament::section>
        @endforeach
    </div>
    <p class="text-xs text-gray-500">Data terakhir dibaca, bukan status real-time. Fitur bergantung pada model dan firmware.</p>
</div>
