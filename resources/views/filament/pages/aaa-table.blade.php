<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Inventaris AAA — read-only</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Data adalah snapshot pembacaan terakhir, bukan bukti login pengguna atau sesi aktif.
            Refresh inventaris tidak menulis akun, mengubah autentikasi router, atau mengimpor password pengguna jaringan.
        </p>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>
