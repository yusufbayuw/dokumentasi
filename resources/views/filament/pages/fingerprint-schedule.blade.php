<x-filament-panels::page>
    @include('filament.pages.partials.fingerprint-navigation')
    <x-filament-panels::form wire:submit="save">
        {{ $this->form }}
        <x-filament::button type="submit" icon="heroicon-o-check">Simpan konfigurasi</x-filament::button>
    </x-filament-panels::form>
</x-filament-panels::page>
