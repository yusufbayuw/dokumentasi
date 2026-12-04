<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Inventaris AAA — read-only</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Data adalah snapshot pembacaan terakhir, bukan bukti login pengguna atau sesi aktif.
            Tidak ada penulisan akun, perubahan autentikasi router, atau impor password pengguna jaringan.
        </p>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>
