<x-filament-panels::page>
    @php($cameras = $this->getCameras())
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-500">{{ count($cameras) }} kamera • SD default • Tidak merekam ke server</p>
        <x-filament::button tag="a" :href="\App\Filament\Pages\CctvCenter::getUrl()" color="gray" icon="heroicon-o-arrow-left">Kembali ke CCTV Center</x-filament::button>
    </div>
    <div data-cctv-grid data-csrf="{{ csrf_token() }}">
        @if (count($cameras) > 1)
            <div class="flex gap-2 mb-3">
                <x-filament::button data-cctv-all>Putar semua (SD)</x-filament::button>
                <x-filament::button data-cctv-stop-all color="gray">Hentikan semua</x-filament::button>
            </div>
        @endif
        <div class="grid gap-4 {{ count($cameras) > 9 ? 'grid-cols-1 sm:grid-cols-2 xl:grid-cols-4' : (count($cameras) > 4 ? 'grid-cols-1 sm:grid-cols-2 xl:grid-cols-3' : (count($cameras) > 1 ? 'grid-cols-1 lg:grid-cols-2' : 'grid-cols-1')) }}" wire:ignore>
            @forelse ($cameras as $camera)
                <x-filament::section :heading="$camera['name']" compact>
                    <div data-cctv-player data-sd="{{ $camera['sd'] }}" data-hd="{{ $camera['hd'] }}" class="space-y-3">
                        <video class="w-full aspect-video bg-black rounded-lg" muted playsinline controls preload="none" disablepictureinpicture></video>
                        <div class="flex flex-wrap items-center gap-2">
                            <label class="text-sm">Kualitas <select data-quality class="rounded-lg text-sm border-gray-300 dark:bg-gray-800 dark:border-gray-700"><option value="sd">SD</option><option value="hd">HD</option></select></label>
                            <x-filament::button size="sm" data-start>Putar</x-filament::button>
                            <x-filament::button size="sm" data-stop color="gray">Stop</x-filament::button>
                            <x-filament::modal :id="'cctv-snapshot-'.$camera['id']" :heading="'Snapshot — '.$camera['name']" width="7xl">
                                <x-slot name="trigger">
                                    <x-filament::button size="sm" type="button" color="gray" icon="heroicon-o-camera">Snapshot</x-filament::button>
                                </x-slot>
                                <template x-if="isOpen">
                                    @include('filament.resources.device-resource.modals.cctv-snapshot', [
                                        'snapshotUrl' => $camera['snapshot'],
                                        'cameraName' => $camera['name'],
                                    ])
                                </template>
                                <x-slot name="footer">
                                    <x-filament::button type="button" color="gray" x-on:click="close()">Tutup</x-filament::button>
                                </x-slot>
                            </x-filament::modal>
                        </div>
                        <p data-status role="status" class="text-sm text-gray-500">Belum diputar</p>
                    </div>
                </x-filament::section>
            @empty
                <x-filament::section><p>Belum ada kamera dengan Live View aktif yang dipilih.</p></x-filament::section>
            @endforelse
        </div>
    </div>
    @vite('resources/js/cctv-live.js')
</x-filament-panels::page>
