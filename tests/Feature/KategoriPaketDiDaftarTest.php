<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;

/**
 * Jenis paket ikut terkirim ke daftar pendaftaran di lemon.
 *
 * Di layar daftar, satu-satunya cara membedakan open trip, private trip dan
 * study tour selama ini adalah MEMBACA nama paketnya. Nama itu ditulis
 * orang, jadi tidak bisa diandalkan: "Dieng Sunrise Open Trip" dan "Open
 * Trip Dieng Sunrise" menaruh jenisnya di tempat berbeda, dan paket study
 * tour yang dipesan sekolah sering tidak menyebut jenisnya sama sekali.
 * Admin yang memindai dua puluh baris tidak membaca — ia melihat.
 *
 * Yang dijaga di sini: kolomnya ada, isinya kunci mesin BERIKUT labelnya,
 * dan keduanya ikut untuk SETIAP jenis. Label dikirim dari sini, bukan
 * disalin lemon: tabel terjemahan yang digandakan akan ketinggalan begitu
 * kategori keempat ditambahkan, dan yang ketinggalan tidak bersuara — ia
 * cuma menampilkan jenis yang salah.
 */
function kepalaKategori(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-kategori');

    return ['X-Orcha-Key' => 'kunci-uji-kategori', 'Accept' => 'application/json'];
}

function pendaftaranBerkategori(string $kategori, string $namaPaket): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => $namaPaket,
        'category' => $kategori,
        'price' => 1_430_000,
        'status' => 'terbit',
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name,
        'nama' => 'Siti Aminah',
        'whatsapp' => '081298765432',
        'jumlah_peserta' => 2,
    ])->fresh();
}

test('SETIAP jenis paket yang disetel terkirim berikut labelnya', function () {
    /*
     | Daftarnya dibaca dari config, TIDAK diketik ulang di sini. Versi
     | pertama uji ini mengetik ketiganya, dan komentar di atas sudah
     | meramalkan akibatnya: saat "Event Kantor" ditambahkan sebagai
     | kategori keempat, uji ini tetap hijau tanpa pernah menyentuhnya.
     | Sekarang kategori baru ikut diuji sejak baris pertama ia ada.
     */
    $jenis = config('orcha.kategori_paket');

    expect($jenis)->toBeArray()
        ->and(count($jenis))->toBeGreaterThanOrEqual(4);

    foreach ($jenis as $kunci => $label) {
        // Nama paketnya SENGAJA tidak menyebut jenisnya: itu justru keadaan
        // yang membuat kolom ini perlu ada.
        $pendaftaran = pendaftaranBerkategori($kunci, 'Dieng Sunrise');

        $paket = $this->getJson('/api/v1/pendaftaran/'.$pendaftaran->id, kepalaKategori())
            ->assertOk()
            ->json('data.paket');

        expect($paket['kategori'])->toBe($kunci)
            ->and($paket['kategori_label'])->toBe($label);
    }
});

test('jenisnya ikut di daftar, bukan cuma di halaman detail', function () {
    // Daftar itu tempat perbedaannya dipakai: satu layar, dua puluh baris,
    // dipindai sekali lewat. Di halaman detail orang sudah tahu ia sedang
    // melihat apa.
    pendaftaranBerkategori('study_tour', 'Bromo Tengger');

    $baris = $this->getJson('/api/v1/pendaftaran', kepalaKategori())
        ->assertOk()
        ->json('data');

    expect($baris)->not->toBeEmpty();
    expect($baris[0]['paket']['kategori'])->toBe('study_tour')
        ->and($baris[0]['paket']['kategori_label'])->toBe('Study Tour');
});

test('pendaftaran yang paketnya sudah tidak ada tidak menjatuhkan daftarnya', function () {
    /*
     | Paket bisa terhapus sementara pendaftarannya tinggal — nama_paket
     | memang disimpan sebagai jejak justru untuk keadaan ini. Kalau kolom
     | baru ini dibaca langsung dari relasinya tanpa ?-> , SELURUH daftar
     | jatuh ke 500, bukan sekadar satu baris yang kehilangan lencana.
     */
    $pendaftaran = pendaftaranBerkategori('open_trip', 'Dieng Sunrise');
    TravelPackage::find($pendaftaran->travel_package_id)->delete();

    $paket = $this->getJson('/api/v1/pendaftaran/'.$pendaftaran->id, kepalaKategori())
        ->assertOk()
        ->json('data.paket');

    expect($paket['kategori'])->toBeNull()
        ->and($paket['kategori_label'])->toBeNull()
        // Namanya tetap ada: itu gunanya disimpan sebagai jejak.
        ->and($paket['nama'])->toBe('Dieng Sunrise');
});
