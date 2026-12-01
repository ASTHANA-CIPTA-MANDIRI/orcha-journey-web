<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Support\PemilikPesanan;

/*
 | Kode pesanan yang diketik apa adanya tetap ketemu.
 |
 | Seluruh kode berbentuk AA-9999-<sisa>, dan pencocokannya di basis data
 | PERSIS. Pengetik hampir selalu menyalin dari surel lalu mengetik ulang
 | tanpa tanda hubungnya — dan yang dibacanya cuma "kode itu belum cocok",
 | seolah kodenya yang salah. Tidak ada galat, tidak ada petunjuk; orangnya
 | memeriksa huruf satu per satu, lalu menyerah ke WhatsApp.
 |
 | Dijaga dari DUA sisi, karena keduanya bisa gagal sendiri-sendiri:
 | masker di peramban (kosmetik, mati bila JS mati) dan penormal di server
 | (penentu sebenarnya).
 */

function kpdPesanan(): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Kode',
        'category' => 'open_trip',
        'price' => 500000,
        'status' => 'terbit',
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama' => 'Pemesan Uji',
        'whatsapp' => '0812-3456-7890',
        'jumlah_peserta' => 1,
        'status' => 'baru',
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
    ])->fresh();
}

test('rapikanKode mengembalikan kode ke bentuk bakunya', function (?string $diketik, string $harap) {
    expect(PemilikPesanan::rapikanKode($diketik))->toBe($harap);
})->with([
    'sudah baku' => ['OT-0112-NK636V', 'OT-0112-NK636V'],
    'tanpa tanda hubung' => ['ot0112nk636v', 'OT-0112-NK636V'],
    'pakai spasi' => ['OT 0112 NK636V', 'OT-0112-NK636V'],
    'huruf kecil & spasi tepi' => ['  sk-1608-zgan ', 'SK-1608-ZGAN'],
    // Tanda hubung panjang: yang tersalin dari surel atau dokumen Word.
    'tanda hubung panjang' => ['OT–0112–NK636V', 'OT-0112-NK636V'],
    'terlalu pendek' => ['OT', 'OT'],
    'kosong' => ['', ''],
    'null' => [null, ''],
]);

test('pesanan ketemu walau kodenya diketik tanpa tanda hubung', function () {
    $pesanan = kpdPesanan();

    // Kode asli PUNYA tanda hubung — kalau tidak, ujinya tidak membuktikan apa pun.
    expect($pesanan->kode)->toMatch('/^[A-Z]{2}-\d{4}-/');

    $tanpaHubung = str_replace('-', '', strtolower($pesanan->kode));

    expect(PemilikPesanan::cari($tanpaHubung, '7890')?->id)->toBe($pesanan->id);
    expect(PemilikPesanan::cari($pesanan->kode, '7890')?->id)->toBe($pesanan->id);

    // Empat digit yang salah tetap ditolak: penormal kode tidak boleh
    // melonggarkan kunci keduanya.
    expect(PemilikPesanan::cari($tanpaHubung, '1111'))->toBeNull();
});

test('isian kode memakai perapi, dan halamannya memuat skripnya', function (string $berkas, string $isian) {
    $isi = file_get_contents(resource_path('views/livewire/public/open-trip/'.$berkas));

    expect($isi)->toContain($isian);

    // Kelasnya saja tidak cukup — tanpa <x-skrip-isian /> di halaman itu,
    // perapinya tidak pernah dimuat dan tidak ada yang menandainya.
    $halaman = str_contains($berkas, 'partials/')
        ? file_get_contents(resource_path('views/livewire/public/open-trip/konfirmasi-pembayaran.blade.php'))
        : $isi;

    expect($halaman)->toContain('<x-skrip-isian />');
})->with([
    ['pembatalan.blade.php', 'orcha-kode'],
    ['partials/pencari-pesanan.blade.php', 'orcha-kode'],
]);

test('perapi di peramban memakai aturan yang sama dengan server', function () {
    /*
     | Dua tempat, satu aturan: 2 huruf – 4 angka – sisanya. Kalau yang satu
     | diubah tanpa yang lain, isian menampilkan bentuk yang tidak pernah
     | dicari server — persis keadaan yang diperbaiki di sini, hanya terbalik.
     */
    $skrip = file_get_contents(resource_path('views/components/skrip-isian.blade.php'));

    expect($skrip)->toContain('orcha-kode')
        ->and($skrip)->toContain('teks.slice(0, 2)')
        ->and($skrip)->toContain('teks.slice(2, 6)');
});
