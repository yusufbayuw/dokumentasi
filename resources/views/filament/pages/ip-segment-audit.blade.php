<x-filament-panels::page>
    <div wire:poll.10s>
        @if($run = $this->run())
            @php($counts = $run->counts())
            <x-filament::section>
                <x-slot name="heading">Audit #{{ $run->id }} — {{ \App\Models\IpAuditRun::LABELS[$run->status] }}</x-slot>
                <p class="text-sm">Diperiksa {{ $run->total - $counts['pending'] }} / {{ $run->total }} IP · {{ $run->created_at }} · Probe: {{ $run->probe_host ?? '-' }}</p>
                <progress class="w-full" max="{{ max(1,$run->total) }}" value="{{ $run->total - $counts['pending'] }}"></progress>
                <div class="grid grid-cols-2 gap-4 md:grid-cols-3">
                    @foreach(\App\Models\IpAuditResult::CLASSES as $key => $label)
                        <div class="rounded-lg border p-3"><div class="text-sm">{{ $label }}</div><div class="text-xl font-semibold">{{ number_format($counts[$key]) }}</div></div>
                    @endforeach
                </div>
                @if($run->message)<p class="text-sm">{{ $run->message }}</p>@endif
            </x-filament::section>
        @else
            <x-filament::section>Belum ada audit. Jalankan Ping Semua Segmen atau pilih satu segmen.</x-filament::section>
        @endif
        <p class="text-sm text-gray-500">Tidak merespons ICMP bukan bukti perangkat mati atau IP kosong. Network dan broadcast tidak dipindai. CIDR yang tidak diizinkan dilaporkan terpisah.</p>
    </div>
    {{ $this->table }}
</x-filament-panels::page>
