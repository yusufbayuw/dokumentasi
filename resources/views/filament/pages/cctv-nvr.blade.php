<x-filament-panels::page>
    <x-filament::section>
        <p class="text-sm text-gray-600 dark:text-gray-300">Kelola kesehatan NVR Hikvision, inventaris kanal dan snapshot IP melalui ISAPI baca-saja. Tanda — berarti belum tersedia atau tidak didukung firmware. Status sedang merekam tidak membuktikan histori rekaman utuh. Audit rekaman tersedia setelah pemeriksaan ISAPI berhasil dan main stream terdeteksi. Tidak ada perubahan disk, kanal atau jadwal rekaman.</p>
    </x-filament::section>
    @if ($recordingAudit)
        @include('filament.pages.modals.nvr-recording-audit',['audit'=>$recordingAudit])
    @endif
    {{ $this->table }}
</x-filament-panels::page>
