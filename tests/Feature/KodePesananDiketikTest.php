<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Support\PemilikPesanan;
use Symfony\Component\Finder\Finder;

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

/*
 | SETIAP isian kode pesanan memakai perapi yang sama.
 |
 | Halamannya ada lima dan berumur berbeda-beda; tiga di antaranya terlewat
 | saat perapi ini dipasang, dan tidak ada yang menandainya — isiannya tetap
 | tergambar, hanya tanda hubungnya tidak pernah muncul. Uji ini mencarinya
 | sendiri lewat markah, jadi isian kode yang ditambahkan nanti ikut terjaring
 | tanpa perlu diingat.
 */
test('setiap isian kode pesanan memakai perapi dan memuat skripnya', function () {
    $akar = resource_path('views/livewire/public');
    $kurang = [];
    $ditemukan = 0;

    foreach (Finder::create()->files()->in($akar)->name('*.blade.php') as $berkas) {
        $isi = $berkas->getContents();

        // Isian kode dikenali dari wire:model-nya, bukan dari nama berkasnya.
        if (! preg_match('/<input[^>]*wire:model[^"]*="kode"[^>]*>/s', $isi, $cocok)) {
            continue;
        }

        $ditemukan++;
        $jalur = str_replace($akar.'/', '', $berkas->getPathname());

        if (! str_contains($cocok[0], 'orcha-kode')) {
            $kurang[] = $jalur.' → isiannya belum memakai kelas orcha-kode';
        }

        /*
         | Partial dipakai oleh halaman lain, jadi skripnya dimuat di sana.
         | Kelas tanpa skrip adalah kegagalan paling sunyi di sini: markahnya
         | benar, perapinya tidak pernah jalan.
         */
        $pemuat = str_contains($jalur, 'partials/')
            ? implode('', array_map('file_get_contents', glob($akar.'/open-trip/*.blade.php')))
            : $isi;

        if (! str_contains($pemuat, '<x-skrip-isian />')) {
            $kurang[] = $jalur.' → halamannya tidak memuat <x-skrip-isian />';
        }
    }

    /*
     | Penjaga bagi penjaganya.
     |
     | Kalau markahnya berubah bentuk sampai regex di atas berhenti cocok, uji
     | ini akan LULUS tanpa memeriksa apa pun — bentuk kegagalan yang paling
     | berbahaya pada uji penyapu seperti ini.
     */
    expect($ditemukan)->toBeGreaterThanOrEqual(4,
        'Isian kode pesanan tidak ditemukan sama sekali — pemindainya yang rusak, bukan halamannya.');

    expect($kurang)->toBe([], "Isian kode yang belum ikut perapi:\n  ".implode("\n  ", $kurang));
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
