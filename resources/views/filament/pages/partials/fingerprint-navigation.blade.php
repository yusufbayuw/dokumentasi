@php
    $pages = [
        \App\Filament\Pages\FingerprintCenter::class => ['Overview & Perangkat', 'heroicon-o-finger-print'],
        \App\Filament\Pages\FingerprintSchedule::class => ['Penjadwalan', 'heroicon-o-calendar-days'],
        \App\Filament\Pages\FingerprintUsers::class => ['Pengguna', 'heroicon-o-users'],
        \App\Filament\Pages\FingerprintAttendance::class => ['Absensi', 'heroicon-o-clipboard-document-list'],
        \App\Filament\Pages\FingerprintHistory::class => ['Riwayat', 'heroicon-o-clock'],
    ];
@endphp
<x-filament::tabs label="Fingerprint Management">
    @foreach ($pages as $page => [$label, $icon])
        <x-filament::tabs.item tag="a" :href="$page::getUrl()" :active="$this instanceof $page" :icon="$icon">
            {{ $label }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
