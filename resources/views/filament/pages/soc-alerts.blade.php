<x-filament-panels::page>
    @php
        $status = $snapshot['status'] ?? (app(\App\Services\WazuhAlertsClient::class)->configured() ? 'unchecked' : 'unconfigured');
        $labels = [
            'unchecked' => 'Belum diperiksa', 'unconfigured' => 'Konfigurasi Indexer belum lengkap atau tidak valid',
            'connected' => 'Pencarian selesai', 'forbidden' => 'Autentikasi atau akses Indexer ditolak',
            'index_missing' => 'Indeks atau endpoint alert Wazuh 4.x tidak ditemukan',
            'unavailable' => 'Pencarian gagal atau tidak lengkap — periksa Indexer, jaringan dan TLS',
        ];
    @endphp
    <x-filament::section heading="Security Alerts — Wazuh Indexer">
        <p class="font-medium">{{ $labels[$status] }}</p>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
            Gunakan Cari alert untuk mengambil maksimal 50 alert terbaru. Data tidak disimpan ulang di Dokumentasi.
        </p>
        @if ($snapshot)
            <p class="mt-2 text-sm text-gray-500">
                UTC: {{ $snapshot['from'] }} – {{ $snapshot['checked_at'] }} ·
                Severity: {{ $snapshot['filters']['severity'] }} ·
                Agent: {{ $snapshot['filters']['agent_id'] ?? 'Semua' }} · Rule: {{ $snapshot['filters']['rule_id'] ?? 'Semua' }}
            </p>
        @endif
    </x-filament::section>
    @if ($status === 'connected')
        <x-filament::section heading="Hasil pencarian">
            <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">
                Menampilkan {{ count($snapshot['alerts']) }} dari {{ $snapshot['total_relation'] === 'gte' ? 'minimal ' : '' }}{{ number_format($snapshot['total']) }} alert sesuai filter.
                @if ($snapshot['total'] > count($snapshot['alerts']))
                    Persempit filter untuk meninjau alert lain.
                @endif
                Kandidat CMDB menggunakan IP/nama agent saat alert tercatat dan inventaris CMDB saat ini; bukan identitas terkonfirmasi.
            </p>
            @if (!$snapshot['alerts'])
                <p class="text-sm text-gray-500">Tidak ada alert yang cocok pada rentang ini. Ini bukan bukti bahwa sistem bebas ancaman.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr class="border-b dark:border-gray-700">
                            @foreach (['Waktu alert', 'Severity', 'Rule', 'Agent', 'Kandidat CMDB'] as $heading)
                                <th scope="col" class="p-2 font-semibold">{{ $heading }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($snapshot['alerts'] as $alert)
                                <tr class="border-b align-top dark:border-gray-700">
                                    <td class="p-2">{{ $alert['timestamp'] ?? '—' }}</td>
                                    <td class="p-2">
                                        <x-filament::badge :color="match ($alert['severity']) {
                                            'critical', 'high' => 'danger', 'medium' => 'warning',
                                            'low' => 'info', default => 'gray',
                                        }">
                                            {{ ucfirst($alert['severity']) }} ({{ $alert['level'] ?? '—' }})
                                        </x-filament::badge>
                                    </td>
                                    <td class="p-2 max-w-md break-words">
                                        <div class="font-medium">{{ $alert['rule_id'] ?? '—' }}</div>
                                        <div>{{ $alert['description'] ?? '—' }}</div>
                                    </td>
                                    <td class="p-2 break-words">
                                        {{ $alert['agent']['id'] ?? '—' }} · {{ $alert['agent']['name'] ?? '—' }}
                                        <div class="text-xs text-gray-500">{{ $alert['agent']['ip'] ?? '—' }}</div>
                                    </td>
                                    <td class="p-2 break-words">
                                        @php($mapping = $alert['cmdb'] ?? null)
                                        @if ($mapping)
                                            <x-filament::badge :color="match ($mapping['status']) {
                                                'candidate', 'name_candidate', 'ambiguous', 'unmapped' => 'warning',
                                                'conflict' => 'danger', default => 'gray',
                                            }">{{ \App\Support\WazuhAgentInventory::LABELS[$mapping['status']] }}</x-filament::badge>
                                            @if ($mapping['device_id'] !== null)
                                                <div>{{ $mapping['device_name'] }} (#{{ $mapping['device_id'] }})</div>
                                            @endif
                                        @else
                                            Periksa ulang alert
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
