<?php

/**
 * Tidak boleh ada salinan ganda berkas migrasi di folder migrasi.
 *
 * Terjadi 30 Des 2026 dan memakan waktu sebelum sebabnya ketemu: Finder/iCloud
 * meninggalkan "…_alasan_pengembalian_di_luar_kebijakan 2.php" di sebelah
 * aslinya. Berkasnya BYTE-DEMI-BYTE sama, dan .gitignore sudah menampisnya
 * (`* [0-9].php`) sehingga ia tidak pernah muncul di `git status`.
 *
 * Tapi migrator Laravel TIDAK membaca git — ia memindai direktori. Jadi
 * migrasinya berjalan dua kali, kolomnya ditambahkan dua kali, dan SELURUH
 * suite merah dengan galat "duplicate column" yang menunjuk ke baris migrasi,
 * bukan ke sebabnya. Pohon kerjanya bersih, dan itulah yang membuatnya sulit
 * dipercaya: tidak ada satu pun perubahan yang terlihat.
 *
 * Penjaganya di sini, bukan di .gitignore, karena yang perlu bersuara adalah
 * APA YANG ADA DI DISK saat uji dijalankan.
 */
test('folder migrasi tidak memuat salinan ganda dari Finder atau iCloud', function () {
    $folder = database_path('migrations');

    $semua = glob($folder.'/*.php') ?: [];

    // Pemindai yang tidak menemukan apa pun lolos hampa. Jumlah minimalnya
    // ditulis jauh di bawah kenyataan supaya tidak jadi beban perawatan,
    // tetapi cukup untuk membuktikan ia benar-benar melihat folder itu.
    expect($semua)->not->toBeEmpty()
        ->and(count($semua))->toBeGreaterThan(50);

    $ganda = array_values(array_filter(
        $semua,
        fn ($jalur) => (bool) preg_match('/ \d+\.php$/', basename($jalur)),
    ));

    expect($ganda)->toBe([], 'Salinan ganda migrasi akan dijalankan DUA KALI oleh '
        .'migrator (ia memindai direktori, bukan git) dan merahkan seluruh suite '
        .'dengan galat duplicate column. Hapus berkasnya: '
        .implode(', ', array_map('basename', $ganda)));
});
