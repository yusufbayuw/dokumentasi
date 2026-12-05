<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Riwayat perubahan backend AAA</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Hasil ACK tidak membuktikan login. Jika hasil pengiriman tidak pasti, periksa router secara langsung.
            Tidak ada pengulangan otomatis perubahan atau penyimpanan password pada riwayat.
        </p>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>
