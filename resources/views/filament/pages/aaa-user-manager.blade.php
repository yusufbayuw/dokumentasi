<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">User Manager — provisioning terbatas</x-slot>
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Backend harus khusus autentikasi pengguna jaringan (bukan administrator router).
            Kelola user, buat group/profile/limitation, dan lakukan penugasan terpisah. Refresh setelah setiap perubahan.
            Tidak ada ekspor password atau voucher massal, pengubahan group/profile/limitation existing, atau perubahan konfigurasi NAS.
        </p>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>
