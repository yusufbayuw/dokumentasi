<x-filament::section heading="Hasil audit indeks rekaman">
    <div class="flex flex-wrap items-center gap-2">
        <p class="font-medium">{{ $audit['device_name'] }} — {{ $audit['channel'] }}</p>
        <x-filament::badge :color="match($audit['status']) {'complete'=>'info','empty'=>'warning',default=>'gray'}">
            {{ match($audit['status']) {'complete'=>'Pencarian selesai','empty'=>'Tidak ada hasil indeks',default=>'Hasil parsial — tidak dinilai'} }}
        </x-filament::badge>
    </div>
    <p class="mt-2 text-sm text-gray-500">Jendela (UTC): {{ $audit['window_start'] }} — {{ $audit['window_end'] }}</p>
    <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div><dt class="text-sm text-gray-500">Rekaman tertua teramati (UTC)</dt><dd>{{ $audit['first'] ?? '—' }}</dd></div>
        <div><dt class="text-sm text-gray-500">Akhir rekaman terbaru teramati (UTC)</dt><dd>{{ $audit['last'] ?? '—' }}</dd></div>
        <div><dt class="text-sm text-gray-500">Umur bukti rekaman tertua dalam jendela</dt><dd>{{ $audit['age_days'] === null ? '—' : $audit['age_days'].' hari' }}</dd></div>
        <div><dt class="text-sm text-gray-500">Cakupan waktu yang dilaporkan indeks</dt><dd>{{ $audit['status'] === 'partial' ? 'Minimal ' : '' }}{{ $audit['coverage'] }}%</dd></div>
    </dl>
    @if ($audit['status'] === 'partial')
        <p class="mt-3 text-sm text-gray-500">Batas pencarian tercapai atau indeks berubah. Coba jendela yang lebih pendek. Jumlah celah dan retensi aktual tidak dapat disimpulkan.</p>
    @else
        <p class="mt-3 text-sm font-medium">Periode tanpa segmen terindeks (≥ 60 detik): {{ $audit['gap_count'] }}</p>
        @if ($audit['gaps'])
            <div class="mt-2 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b"><th class="p-2">Mulai UTC</th><th class="p-2">Sampai UTC</th><th class="p-2">Durasi</th></tr></thead>
                    <tbody>
                        @foreach ($audit['gaps'] as $gap)
                            <tr class="border-b"><td class="p-2">{{ $gap['start'] }}</td><td class="p-2">{{ $gap['end'] }}</td><td class="p-2">{{ $gap['seconds'] }} detik</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
    <p class="mt-3 text-xs text-gray-500">Indeks bukan bukti video dapat diputar. Jadwal/motion, zona waktu atau jam NVR dapat memengaruhi hasil. Umur bukti tertua hanya berlaku dalam jendela yang dipilih, bukan retensi pasti. Tidak ada video yang diambil.</p>
    <div class="mt-3 flex flex-wrap gap-2">
        <x-filament::button color="gray" wire:click="exportRecordingAudit" icon="heroicon-o-arrow-down-tray">Ekspor audit XLSX</x-filament::button>
        <x-filament::button color="gray" wire:click="clearRecordingAudit">Tutup hasil</x-filament::button>
    </div>
</x-filament::section>
