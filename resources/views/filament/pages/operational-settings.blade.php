<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Pengaturan disimpan di database. Nilai yang belum diatur menggunakan default server.
        Koneksi database, kunci aplikasi, sertifikat, dan batas keamanan server tetap dikelola operator server. Super admin dapat menyetujui subnet terdaftar melalui Sync Subnet.
    </p>
    <x-filament-panels::form wire:submit="save">
        {{ $this->form }}
        @if (\App\Support\OperationalSettings::canEdit(auth()->user()))
            <x-filament::button type="submit" icon="heroicon-o-check">Simpan konfigurasi</x-filament::button>
        @endif
    </x-filament-panels::form>
</x-filament-panels::page>
