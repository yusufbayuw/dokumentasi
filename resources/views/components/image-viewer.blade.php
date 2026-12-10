@props(['url' => null, 'alt' => 'Pratinjau gambar', 'unavailable' => 'Gambar tidak tersedia.', 'refresh' => false])

<div class="space-y-3" data-preview-url="{{ $url }}" data-refreshable="{{ $refresh ? '1' : '0' }}" x-data="{
    source: null,
    status: 'loading',
    init() {
        this.source = this.$el.dataset.previewUrl || null;
        this.status = this.source ? 'loading' : 'error';
        if (this.source && this.$el.dataset.refreshable === '1') this.retry();
    },
    retry() {
        const url = new URL(this.source, window.location.href);
        url.searchParams.set('preview', Date.now().toString());
        this.status = 'loading';
        this.source = url.href;
    }
}">
    <div x-show="status === 'loading'" role="status" class="rounded-lg bg-gray-50 p-6 text-center text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">
        Memuat gambar…
    </div>
    <div x-show="status === 'error'" x-cloak role="alert" class="rounded-lg bg-gray-50 p-6 text-center text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">
        {{ $unavailable }}
    </div>
    @if ($url)
        <img x-ref="image" x-bind:src="source" x-on:load="status = 'ready'" x-on:error="status = 'error'"
            x-show="status === 'ready'" x-cloak
            x-init="$nextTick(() => { if ($el.complete && $el.currentSrc) status = $el.naturalWidth > 0 ? 'ready' : 'error' })"
            alt="{{ $alt }}" referrerpolicy="same-origin" class="mx-auto w-full rounded-lg object-contain"
            style="max-height: 70vh;">
        @if ($refresh)
            <div class="flex justify-end">
                <x-filament::button type="button" color="gray" icon="heroicon-o-arrow-path" x-on:click="retry()" x-bind:disabled="status === 'loading'">
                    Ambil ulang
                </x-filament::button>
            </div>
        @endif
    @endif
</div>
