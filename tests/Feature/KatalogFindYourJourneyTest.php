<?php

use App\Models\Etalase\DestinationPopuler;
use App\Models\PaketWisata\TravelPackage;

/**
 * Katalog untuk halaman Find Your Journey.
 *
 * Halaman itu dulu memuat katalognya sendiri — 25 wilayah diketik di dalam
 * berkas HTML-nya. Akibatnya ia bisa menjanjikan destinasi yang Orcha belum
 * tentu melayani, dan destinasi baru yang ditambahkan admin tidak pernah
 * sampai ke sana. Endpoint ini yang menyambungkannya ke data sungguhan.
 */
function destinasiKatalog(array $ubah = []): DestinationPopuler
{
    return DestinationPopuler::create(array_merge([
        'destination_name' => 'Kawah Ijen Banyuwangi',
        'wilayah' => 'jawa',
        'provinsi' => 'Jawa Timur',
        'deskripsi' => 'Api biru sebelum subuh.',
        'main_photo' => '/images/destinasi/kawah-ijen.svg',
    ], $ubah));
}

function paketKatalog(array $ubah = []): TravelPackage
{
    return TravelPackage::create(array_merge([
        'name' => 'Open Trip Banyuwangi',
        'category' => 'open_trip',
        'status' => 'terbit',
        'duration' => '3 hari 2 malam',
        'price' => 1430000,
        'destination_list' => ['De Djawatan', 'Pulau Tabuhan', 'Baluran'],
    ], $ubah));
}

test('katalog menyajikan destinasi beserta foto dan wilayahnya', function () {
    destinasiKatalog();

    $balasan = $this->getJson('/api/find-your-journey/katalog');

    $balasan->assertOk()
        ->assertJsonPath('destinasi.0.nama', 'Kawah Ijen Banyuwangi')
        ->assertJsonPath('destinasi.0.wilayah', 'jawa')
        ->assertJsonPath('destinasi.0.provinsi', 'Jawa Timur')
        ->assertJsonPath('destinasi.0.foto', '/images/destinasi/kawah-ijen.svg');
});

test('katalog TIDAK butuh kunci — halamannya statis dan tidak bisa menyimpan rahasia', function () {
    /*
     | Berkas di public/ terbuka untuk siapa saja yang membuka halaman, jadi
     | kunci yang ditanam di sana sama dengan kunci yang disebar. Endpoint ini
     | boleh terbuka karena isinya memang sudah terbuka di situs. Uji ini
     | menahan "pengamanan" yang justru akan mematikan halaman booth.
     */
    destinasiKatalog();

    $this->getJson('/api/find-your-journey/katalog')->assertOk();
});

test('katalog hanya memuat paket yang benar-benar bisa dibeli', function () {
    /*
     | Cacat yang dicegah: paket draf atau yang jendela tayangnya sudah lewat
     | ikut terkirim, lalu halaman menawarkannya sebagai jawaban. Pengunjung
     | menagihnya ke staf booth — dan stafnya tidak punya apa-apa.
     */
    paketKatalog();
    paketKatalog(['name' => 'Open Trip Draf', 'status' => 'draf']);
    paketKatalog(['name' => 'Open Trip Arsip', 'status' => 'arsip']);
    paketKatalog([
        'name' => 'Open Trip Kedaluwarsa',
        'tayang_sampai' => now()->subDay(),
    ]);

    $balasan = $this->getJson('/api/find-your-journey/katalog');

    $nama = collect($balasan->json('paket'))->pluck('nama');

    expect($nama)->toContain('Open Trip Banyuwangi')
        ->and($nama)->not->toContain('Open Trip Draf')
        ->and($nama)->not->toContain('Open Trip Arsip')
        ->and($nama)->not->toContain('Open Trip Kedaluwarsa');
});

test('lama trip dibaca sebagai ANGKA dari teks durasi', function () {
    /*
     | Halaman menyaring paket menurut berapa lama pengunjung punya waktu, dan
     | kolom duration berisi kalimat bebas. Tanpa angka ini, keluarga dengan
     | libur dua hari bisa diantar ke paket empat hari.
     */
    paketKatalog();
    paketKatalog(['name' => 'Jogja Hemat', 'duration' => '1 hari · berangkat tiap Sabtu', 'price' => 350000]);
    paketKatalog(['name' => 'Private Keluarga', 'duration' => '2 hari 1 malam · maks. 7 orang', 'price' => 1500000]);

    $paket = collect($this->getJson('/api/find-your-journey/katalog')->json('paket'))
        ->keyBy('nama');

    expect($paket['Open Trip Banyuwangi']['hari'])->toBe(3)
        ->and($paket['Jogja Hemat']['hari'])->toBe(1)
        ->and($paket['Private Keluarga']['hari'])->toBe(2);
});

test('durasi yang tidak terbaca jadi null, BUKAN nol', function () {
    /*
     | Nol akan lolos setiap saringan "muat dalam N hari" dan justru
     | menampilkan paket terpanjang kepada orang yang paling sedikit waktunya.
     | Kebalikan dari yang dimaksud, dan diam-diam.
     */
    paketKatalog(['name' => 'Sesuai Permintaan', 'duration' => 'Sesuai permintaan']);
    paketKatalog(['name' => 'Tanpa Durasi', 'duration' => null, 'price' => 999000]);

    $paket = collect($this->getJson('/api/find-your-journey/katalog')->json('paket'))
        ->keyBy('nama');

    expect($paket['Sesuai Permintaan']['hari'])->toBeNull()
        ->and($paket['Tanpa Durasi']['hari'])->toBeNull();
});

test('daftar tempat terbaca dari DUA bentuk destination_list', function () {
    /*
     | Tabel ini menyimpan dua bentuk sepanjang umurnya: deretan teks biasa
     | dan deretan objek {nama: …} dari penyunting yang lebih baru. Keduanya
     | masih ada di basis data. Membaca satu bentuk saja membuat sebagian
     | paket tampil tanpa satu pun tempat — dan paket tanpa tempat tidak akan
     | pernah cocok dengan destinasi mana pun, jadi ia hilang diam-diam.
     */
    paketKatalog();
    paketKatalog([
        'name' => 'Open Trip Bentuk Objek',
        'price' => 1600000,
        'destination_list' => [['nama' => 'Kawah Ijen'], ['nama' => 'Teluk Hijau']],
    ]);

    $paket = collect($this->getJson('/api/find-your-journey/katalog')->json('paket'))
        ->keyBy('nama');

    expect($paket['Open Trip Banyuwangi']['tempat'])->toBe(['De Djawatan', 'Pulau Tabuhan', 'Baluran'])
        ->and($paket['Open Trip Bentuk Objek']['tempat'])->toBe(['Kawah Ijen', 'Teluk Hijau']);
});

test('paket membawa tautan ke halamannya sendiri', function () {
    /*
     | Tanpa tautan, halaman cuma bisa menyebut nama paket. Pengunjung yang
     | tertarik harus mencarinya sendiri di situs — dan sebagian besar tidak.
     */
    $paket = paketKatalog();

    $this->getJson('/api/find-your-journey/katalog')
        ->assertJsonPath('paket.0.tautan', '/paket/'.$paket->uuid);
});

test('katalog tidak membocorkan data peserta', function () {
    /*
     | Endpoint ini terbuka. Yang terbuka harus TETAP hanya berisi apa yang
     | sudah terbuka: nama destinasi dan paket. Nama, nomor WhatsApp, dan
     | email peserta booth tidak boleh ikut, sekarang maupun nanti.
     */
    destinasiKatalog();
    paketKatalog();

    $isi = $this->getJson('/api/find-your-journey/katalog')->getContent();

    foreach (['nama_peserta', 'whatsapp', '"wa"', 'email', 'voucher', 'harga_modal'] as $terlarang) {
        expect(str_contains($isi, $terlarang))->toBeFalse("kunci '$terlarang' bocor di katalog");
    }
});
