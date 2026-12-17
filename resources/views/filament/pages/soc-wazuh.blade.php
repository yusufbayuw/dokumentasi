<x-filament-panels::page>
    <x-filament::section heading="Koneksi Wazuh Manager">
        <p class="text-sm text-gray-600 dark:text-gray-300">
            Baca inventaris agent sesuai cakupan izin akun API. Pemeriksaan manual, tanpa mengubah Wazuh atau menyimpan data agent ke basis data Dokumentasi.
        </p>
        @php
            $status = $snapshot['status'] ?? (app(\App\Services\WazuhManagerClient::class)->configured() ? 'unchecked' : 'unconfigured');
            $labels = [
                'unchecked' => 'Belum diperiksa',
                'unconfigured' => 'Konfigurasi server belum lengkap atau tidak valid',
                'connected' => 'Terhubung — inventaris berhasil dibaca',
                'authentication_failed' => 'Autentikasi ditolak',
                'inventory_forbidden' => 'Inventaris ditolak atau token tidak berlaku',
                'unavailable' => 'Pemeriksaan gagal — periksa jaringan, TLS atau respons API',
            ];
        @endphp
        <p class="mt-3 font-medium">{{ $labels[$status] }}</p>
        @if ($snapshot)
            <p class="text-sm text-gray-500">Pemeriksaan: {{ $snapshot['checked_at'] }}</p>
        @endif
    </x-filament::section>
    @if ($status === 'connected')
        <x-filament::section heading="Inventaris agent">
            <p class="mb-3 text-sm text-gray-600 dark:text-gray-300">
                @if ($snapshot['agents'])
                    Menampilkan {{ $snapshot['offset'] + 1 }}–{{ $snapshot['offset'] + count($snapshot['agents']) }} dari {{ $snapshot['total'] }} entri yang dapat dibaca.
                @else
                    Tidak ada entri pada halaman ini ({{ $snapshot['total'] }} entri dapat dibaca). Periksa ulang jika inventaris berubah.
                @endif
                Status berasal dari Wazuh pada saat pemeriksaan, bukan hasil ping Dokumentasi. Pemetaan CMDB hanya kandidat berdasarkan IP atau nama pada halaman ini, bukan identitas terkonfirmasi.
            </p>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="border-b dark:border-gray-700">
                        @foreach (['ID', 'Nama', 'IP', 'Status', 'Versi agent', 'OS', 'Keep-alive terakhir', 'Rekonsiliasi CMDB'] as $heading)
                            <th scope="col" class="p-2 font-semibold">{{ $heading }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($snapshot['agents'] as $agent)
                            <tr class="border-b dark:border-gray-700">
                                <td class="p-2">{{ $agent['id'] }}{{ $agent['id'] === '000' ? ' (Manager)' : '' }}</td>
                                <td class="p-2">{{ $agent['name'] ?? '—' }}</td>
                                <td class="p-2">{{ $agent['ip'] ?? '—' }}</td>
                                <td class="p-2">{{ $agent['status'] }}</td>
                                <td class="p-2">{{ $agent['version'] ?? '—' }}</td>
                                <td class="p-2">{{ $agent['os'] ?? '—' }} {{ $agent['os_version'] }}</td>
                                <td class="p-2">{{ $agent['last_keep_alive'] ?? '—' }}</td>
                                <td class="p-2">
                                    @php($mapping = $agent['cmdb'] ?? null)
                                    @if ($mapping === null)
                                        Periksa ulang inventaris
                                    @else
                                        <x-filament::badge :color="match ($mapping['status']) {
                                            'candidate' => 'success',
                                            'name_candidate', 'ambiguous', 'unmapped' => 'warning',
                                            'conflict' => 'danger',
                                            default => 'gray',
                                        }">
                                            {{ \App\Support\WazuhAgentInventory::LABELS[$mapping['status']] }}
                                        </x-filament::badge>
                                        @if ($mapping['device_id'] !== null)
                                            <div>{{ $mapping['device_name'] }} (#{{ $mapping['device_id'] }})</div>
                                        @endif
                                        @if ($mapping['ip_matches'] !== null)
                                            <div class="text-xs text-gray-500">IP: {{ $mapping['ip_matches'] }} · Nama: {{ $mapping['name_matches'] }}</div>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
