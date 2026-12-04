<div wire:poll.10s class="space-y-4">
    <x-filament::section heading="Hasil per perangkat">
        <p class="mb-3 text-sm text-gray-500">Reboot dengan status dikirim atau uncertain belum membuktikan reboot fisik. Verifikasi sebelum meminta reboot lagi. Sync Time terverifikasi hanya membuktikan perangkat siap dan jamnya sesuai toleransi.</p>
        <div class="overflow-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b dark:border-gray-700">
                    @foreach (['Perangkat', 'Status', 'Drift awal (s)', 'Drift akhir (s)', 'Rekaman', 'Keterangan', 'Update'] as $label)
                        <th scope="col" class="p-2">{{ $label }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @foreach ($run->items()->orderBy('id')->get() as $item)
                        <tr class="border-b dark:border-gray-700">
                            <td class="p-2">{{ $item->device_name }}</td>
                            <td class="p-2">
                                <x-filament::badge :color="match ($item->status) {'success'=>'success','failed','timeout','uncertain'=>'danger','queued','running','waiting','syncing'=>'warning','sent'=>'info',default=>'gray'}">{{ $item->status }}</x-filament::badge>
                            </td>
                            <td class="p-2">{{ $item->drift_before ?? '—' }}</td>
                            <td class="p-2">{{ $item->drift_after ?? '—' }}</td>
                            <td class="p-2">{{ $item->records }}</td>
                            <td class="p-2">{{ $item->message ?? '—' }}</td>
                            <td class="p-2">{{ $item->updated_at }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</div>
