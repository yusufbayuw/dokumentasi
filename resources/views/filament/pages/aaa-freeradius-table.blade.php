<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">FreeRADIUS</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Inventaris merupakan snapshot terakhir. Pengelolaan user dan grup tersedia jika akun layanan write aktif dan snapshot terbaru.
            Akun dengan atribut khusus tetap read-only. Perubahan tidak memutus sesi aktif secara otomatis.
        </p>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>
