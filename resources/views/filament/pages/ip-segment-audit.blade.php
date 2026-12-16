<x-filament-panels::page>
    <div @if(in_array($this->run()?->status, \App\Models\IpAuditRun::ACTIVE, true)) wire:poll.10s @endif>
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
    @if(($run = $this->run()) && $run->status === 'completed')
        @php($intelligence = app(\App\Services\IpAuditIntelligence::class))
        @php($history = $intelligence->findingHistory($run))
        @php($findings = $intelligence->findingSummary($run))
        <x-filament::section heading="Prioritas tindak lanjut" collapsible>
            <p class="text-sm text-gray-500">Audit ini dan {{ count($history) }} audit sebelumnya dengan cakupan dan host probe yang sama{{ $history ? ' (#'.implode(', #', $history).')' : '' }}.</p>
            <div class="grid grid-cols-2 gap-4">
                @foreach(['repeat', 'review'] as $key)
                    <div class="rounded-lg border p-3">
                        <x-filament::badge :color="$key === 'repeat' ? 'danger' : 'warning'">{{ \App\Services\IpAuditIntelligence::FINDING_PRIORITIES[$key] }}</x-filament::badge>
                        <div class="text-xl font-semibold">{{ number_format($findings[$key]) }}</div>
                    </div>
                @endforeach
            </div>
            <ul class="list-disc pl-5 text-sm">
                <li>IP merespons tanpa device: verifikasi pemilik dan dokumentasi inventaris.</li>
                <li>IP terdaftar tidak merespons: periksa koneksi, kebijakan ICMP, dan assignment.</li>
                <li>Dahulukan kondisi yang juga ditemukan pada minimal satu audit sebelumnya. Error, tanpa izin, dan data hilang bukan bukti kondisi berulang.</li>
            </ul>
            <p class="text-sm text-gray-500">Gunakan filter Prioritas temuan dan Klasifikasi pada tabel. Kemunculan dihitung per IP (bukan identitas fisik device); tidak harus berturut-turut.</p>
        </x-filament::section>
        @if($baseline = $this->baseline())
            @php($changes = $intelligence->changes($run, $baseline))
            <x-filament::section heading="Perubahan jaringan" collapsible>
                <p class="text-sm text-gray-500">Audit #{{ $baseline->id }} → #{{ $run->id }} · Cakupan dan host probe sama. Perubahan dokumentasi berdasarkan nama, jumlah device dan interface pada snapshot, bukan identitas fisik.</p>
                <div class="grid grid-cols-2 gap-4 md:grid-cols-3">
                    @foreach(\App\Services\IpAuditIntelligence::CHANGES + ['assignment' => 'Dokumentasi berubah'] as $key => $label)
                        <div class="rounded-lg border p-3"><div class="text-sm">{{ $label }}</div><div class="text-xl font-semibold">{{ number_format($changes[$key]) }}</div></div>
                    @endforeach
                </div>
                <p class="text-sm text-gray-500">Gunakan filter perubahan pada tabel IP untuk meninjau detail. Error, tanpa izin atau data yang hilang tidak dianggap perubahan respons.</p>
            </x-filament::section>
        @else
            <x-filament::section heading="Perubahan jaringan" collapsible>
                <p class="text-sm">Belum ada pembanding terpilih. Gunakan Bandingkan audit jika tersedia audit sebelumnya dengan cakupan dan host probe yang sama.</p>
            </x-filament::section>
        @endif
        @if($capacity = $intelligence->capacity($run))
            <x-filament::section heading="Kapasitas subnet (snapshot audit)" collapsible>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead><tr class="border-b"><th class="p-2">Segmen</th><th class="p-2">Host</th><th class="p-2">Terdokumentasi</th><th class="p-2">Aktif tanpa device</th><th class="p-2">Kandidat tersedia</th><th class="p-2">Belum diketahui (tanpa device)</th><th class="p-2">Pemeriksaan tidak valid</th><th class="p-2">Terdokumentasi / aktif</th></tr></thead>
                        <tbody>
                        @foreach($capacity as $segment)
                            <tr class="border-b"><td class="p-2">{{ $segment['segment'] }}</td><td class="p-2">{{ number_format($segment['total']) }}</td><td class="p-2">{{ number_format($segment['assigned']) }}</td><td class="p-2">{{ number_format($segment['active_unassigned']) }}</td><td class="p-2">{{ number_format($segment['candidate']) }}</td><td class="p-2">{{ number_format($segment['unverified']) }}</td><td class="p-2">{{ number_format($segment['unchecked']) }}</td><td class="p-2">{{ $segment['usage'] }}%</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-sm text-gray-500">Persentase adalah device terdokumentasi ditambah IP yang merespons tanpa device, dibagi seluruh host. Kandidat tersedia bukan jaminan IP kosong. Pemeriksaan tidak valid dapat mencakup IP terdokumentasi.</p>
            </x-filament::section>
        @endif
    @endif
    {{ $this->table }}
</x-filament-panels::page>
