<div>
    <x-image-viewer :url="$snapshotUrl" :alt="'Snapshot — '.$cameraName"
        unavailable="Snapshot tidak tersedia. Periksa koneksi ISAPI dan izin kamera."
        :refresh="true" />
    <p class="mt-3 text-xs text-gray-500">Gambar diambil saat viewer dibuka, tanpa menyimpan rekaman di server.</p>
</div>
