<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Pengelolaan akun lokal MikroTik</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Inventaris tetap read-only jika provisioning belum diizinkan. Atur akun layanan write yang terpisah pada Backend Connections.
            Perubahan dibatasi oleh daftar nama, prefix, profile dan group yang ditentukan operator server.
            Jalankan Test &amp; Refresh sebelum dan setelah perubahan; System Groups serta akun administrator dilindungi.
        </p>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>
