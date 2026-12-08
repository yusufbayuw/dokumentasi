<div class="space-y-4">
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Periode berakhir kemarin, sesuai zona waktu aplikasi. Ringkasan dihitung otomatis dari catatan yang tersedia saat dibuka.
        Hari tanpa data tidak dianggap sehat. Angka sampel bukan SLA kontraktual atau persentase waktu aktif.
    </p>
    <x-filament::grid :default="1" :lg="3" class="gap-4" data-operational-period-grid>
        @foreach ($periods as $index => $period)
            <x-filament::section :heading="$period['label']" :description="$period['from'].' s.d. '.$period['until']" compact>
                <div class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($rows as $row)
                        <div class="space-y-1 py-3">
                            <x-filament::link :href="$row['url']">
                                {{ $row['label'] }}
                            </x-filament::link>
                            <p class="text-base font-semibold text-gray-950 dark:text-white">{{ $row['cells'][$index]['value'] }}</p>
                            <p class="text-sm text-gray-600 dark:text-gray-400">{{ $row['cells'][$index]['detail'] }}</p>
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endforeach
    </x-filament::grid>
    <div class="space-y-1 text-xs text-gray-500 dark:text-gray-400">
        @foreach ($rows as $row)
            <p><strong>{{ $row['label'] }}:</strong> {{ $row['note'] }}</p>
        @endforeach
    </div>
</div>
