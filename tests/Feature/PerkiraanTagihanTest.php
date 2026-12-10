<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Rujukan\KodeRujukan;

/**
 * Angka yang akan ditagih, dihitung sebelum apa pun disimpan.
 *
 * Borang "daftarkan rombongan" di lemon menghitung totalnya sendiri: harga
 * per orang dikali yang ditagih. Rumus itu benar sampai paketnya ikut promo
 * rombongan atau pemesannya membawa kode rujukan — dua hal yang dikurangkan
 * Orcha saat menyimpan dan tidak diketahui lemon sama sekali. Yang terjadi:
 * admin membacakan satu angka ke pelanggan di WhatsApp, lalu tagihan yang
 * datang berbeda, dan yang harus menjelaskannya admin yang sama.
 *
 * Uji terpenting di berkas ini yang bernama "sama persis dengan yang
 * tersimpan": ia membandingkan keluaran /perkiraan dengan total_tagihan yang
 * BENAR-BENAR tersimpan sesudah pendaftaran dibuat dengan masukan yang sama.
 * Itulah yang menjaga dua hitungan ini tidak menyimpang diam-diam.
 */
function kepalaPerkiraan(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-perkiraan');

    return ['X-Orcha-Key' => 'kunci-uji-perkiraan', 'Accept' => 'application/json'];
}

function paketPerkiraan(array $ubah = []): TravelPackage
{
    return TravelPackage::create(array_merge([
        'name' => 'Open Trip Banyuwangi',
        'category' => 'open_trip',
        'price' => 1_000_000,
        'kuota' => 100,
        'status' => 'terbit',
    ], $ubah));
}

function perkiraan($uji, array $isian)
{
    return $uji->getJson('/api/v1/pendaftaran/perkiraan?'.http_build_query($isian), kepalaPerkiraan());
}

beforeEach(function () {
    config()->set('orcha.rujukan', ['aktif' => true, 'potongan' => 50_000, 'imbalan' => 75_000]);
    config()->set('orcha.promo_rombongan', [
        ['min' => 6, 'potongan_persen' => 10, 'label' => 'Ajak 5 rekan — potongan 10%'],
        ['min' => 11, 'gratis_orang' => 1, 'label' => 'Ajak 10 rekan — gratis 1 orang'],
    ]);
});

/*
|--------------------------------------------------------------------------
| Harga mana yang dipakai
|--------------------------------------------------------------------------
*/

test('tanpa harga diketik, yang dipakai harga paket', function () {
    $paket = paketPerkiraan();

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 4,
    ])->assertOk()->json('data');

    expect($data['harga_satuan'])->toBe(1_000_000)
        ->and($data['harga_dari'])->toBe('paket')
        ->and($data['total'])->toBe(4_000_000);
});

test('harga tanggal menang atas harga paket', function () {
    $paket = paketPerkiraan();
    $akhirPekan = Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays(21)->toDateString(),
        'price' => 1_250_000,
        'aktif' => true,
    ]);

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $akhirPekan->id,
        'jumlah_peserta' => 4,
    ])->assertOk()->json('data');

    expect($data['harga_satuan'])->toBe(1_250_000)
        ->and($data['harga_dari'])->toBe('tanggal');
});

test('harga yang diketik menang atas keduanya', function () {
    $paket = paketPerkiraan();

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 4,
        'harga_jual' => 900_000,
    ])->assertOk()->json('data');

    expect($data['harga_satuan'])->toBe(900_000)
        ->and($data['harga_dari'])->toBe('ketikan');
});

test('pendamping gratis tidak ikut ditagih', function () {
    // Guru pendamping menempati kursi dan makan siang, tetapi tidak membayar.
    $paket = paketPerkiraan();

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 5,
        'pendamping_gratis' => 1,
    ])->assertOk()->json('data');

    expect($data['peserta_dibayar'])->toBe(4)
        ->and($data['total'])->toBe(4_000_000);
});

test('keberangkatan milik paket lain diabaikan, bukan ditolak', function () {
    /*
     | Ini jalur tampilan. Menolaknya membuat layar kehilangan SELURUH
     | angkanya hanya karena pemilih paketnya baru saja diganti dan pilihan
     | tanggal lamanya belum sempat dibuang.
     */
    $paket = paketPerkiraan();
    $lain = paketPerkiraan(['name' => 'Paket Lain']);

    $kb = Keberangkatan::create([
        'travel_package_id' => $lain->id,
        'tanggal_berangkat' => now()->addDays(14)->toDateString(),
        'price' => 9_999_000,
        'aktif' => true,
    ]);

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $kb->id,
        'jumlah_peserta' => 2,
    ])->assertOk()->json('data');

    expect($data['harga_satuan'])->toBe(1_000_000);
});

/*
|--------------------------------------------------------------------------
| Promo rombongan
|--------------------------------------------------------------------------
*/

test('promo rombongan ikut dikurangkan', function () {
    // 11 orang: gratis 1. Potongannya senilai satu kursi.
    $paket = paketPerkiraan(['promo_rombongan' => true]);

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 11,
    ])->assertOk()->json('data');

    expect($data['promo_potongan'])->toBe(1_000_000)
        ->and($data['promo_label'])->toBe('Ajak 10 rekan — gratis 1 orang')
        ->and($data['total'])->toBe(10_000_000);
});

test('paket yang tidak ikut promo tidak mendapat potongan', function () {
    // Yang memutuskan penanda di paketnya, bukan tingkatnya: sebagian trip
    // sudah tipis marginnya.
    $paket = paketPerkiraan(['promo_rombongan' => false]);

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 11,
    ])->assertOk()->json('data');

    expect($data['promo_potongan'])->toBe(0)
        ->and($data['total'])->toBe(11_000_000);
});

/*
|--------------------------------------------------------------------------
| Kode rujukan
|--------------------------------------------------------------------------
*/

test('kode rujukan yang sah menambah potongan dan menyebut pemiliknya', function () {
    $paket = paketPerkiraan();
    $kode = KodeRujukan::create(['nama' => 'Budi', 'whatsapp' => '081200000001']);

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 2,
        'kode_rujukan' => $kode->kode,
        'whatsapp' => '081234567890',
    ])->assertOk()->json('data');

    expect($data['rujukan_sah'])->toBeTrue()
        ->and($data['rujukan_nama'])->toBe('Budi')
        ->and($data['rujukan_potongan'])->toBe(50_000)
        ->and($data['rujukan_imbalan'])->toBe(75_000)
        ->and($data['total'])->toBe(1_950_000);
});

test('kode yang tidak dikenal menyebutkan sebabnya', function () {
    // Kode yang ditolak tanpa keterangan membuat orang mengetik ulang tiga
    // kali lalu menyerah.
    $paket = paketPerkiraan();

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 2,
        'kode_rujukan' => 'NGAWUR-123',
    ])->assertOk()->json('data');

    expect($data['rujukan_sah'])->toBeFalse()
        ->and($data['rujukan_sebab'])->toContain('tidak dikenali')
        ->and($data['rujukan_potongan'])->toBe(0);
});

test('kode milik pemesannya sendiri ketahuan di layar, bukan saat disimpan', function () {
    /*
     | Tanpa nomor pemesan ikut diperiksa di sini, kodenya terlihat sah di
     | layar lalu dibuang diam-diam oleh model saat menyimpan — dan admin
     | mengira potongannya sudah masuk.
     */
    $paket = paketPerkiraan();
    $kode = KodeRujukan::create(['nama' => 'Budi', 'whatsapp' => '081200000001']);

    $data = perkiraan($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 2,
        'kode_rujukan' => $kode->kode,
        'whatsapp' => '+6281200000001',
    ])->assertOk()->json('data');

    expect($data['rujukan_sah'])->toBeFalse()
        ->and($data['rujukan_sebab'])->toContain('milik Anda sendiri');
});

/*
|--------------------------------------------------------------------------
| Penjaga penyimpangan
|--------------------------------------------------------------------------
*/

test('perkiraannya sama persis dengan yang tersimpan', function () {
    /*
     | Inti berkas ini. Dua hitungan untuk angka yang sama akan menyimpang
     | suatu hari — tingkat promonya berubah, potongan rujukannya disetel
     | ulang — dan yang menyimpang diam-diam adalah angka yang sudah
     | dibacakan ke pelanggan.
     */
    $paket = paketPerkiraan(['promo_rombongan' => true]);
    $kode = KodeRujukan::create(['nama' => 'Budi', 'whatsapp' => '081200000001']);

    $isian = [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 12,
        'pendamping_gratis' => 1,
        'kode_rujukan' => $kode->kode,
        'whatsapp' => '081234567890',
    ];

    $diperkirakan = perkiraan($this, $isian)->assertOk()->json('data.total');

    $kodePesanan = $this->postJson('/api/v1/pendaftaran', array_merge($isian, [
        'nama' => 'Bu Siti',
    ]), kepalaPerkiraan())->assertCreated()->json('data.kode');

    $tersimpan = PendaftaranOpenTrip::where('kode', $kodePesanan)->firstOrFail();

    expect($diperkirakan)->toBe((int) $tersimpan->total_tagihan);
});

test('perkiraan tanpa promo & rujukan pun sama dengan yang tersimpan', function () {
    $paket = paketPerkiraan();

    $isian = [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 7,
        'harga_jual' => 850_000,
    ];

    $diperkirakan = perkiraan($this, $isian)->assertOk()->json('data.total');

    $kodePesanan = $this->postJson('/api/v1/pendaftaran', array_merge($isian, [
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890',
    ]), kepalaPerkiraan())->assertCreated()->json('data.kode');

    expect($diperkirakan)->toBe((int) PendaftaranOpenTrip::where('kode', $kodePesanan)->value('total_tagihan'));
});

/*
|--------------------------------------------------------------------------
| Yang ikut tersimpan dari borang admin
|--------------------------------------------------------------------------
*/

test('kode rujukan dari borang admin ikut tersimpan beserta komisinya', function () {
    /*
     | Sebelum ini kode rujukan HANYA bisa lewat formulir publik. Rombongan
     | yang dibawa mitra lewat WhatsApp lalu dicatat admin kehilangan
     | potongan pelanggannya DAN komisi mitranya — tanpa satu pun galat, dan
     | yang menagih belakangan pemilik kode dengan perhitungannya sendiri.
     */
    $paket = paketPerkiraan();
    $kode = KodeRujukan::create(['nama' => 'Budi', 'whatsapp' => '081200000001']);

    $kodePesanan = $this->postJson('/api/v1/pendaftaran', [
        'travel_package_id' => $paket->id,
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 2,
        'kode_rujukan' => strtolower($kode->kode),
    ], kepalaPerkiraan())->assertCreated()->json('data.kode');

    $pendaftaran = PendaftaranOpenTrip::where('kode', $kodePesanan)->firstOrFail();

    // Bentuknya diseragamkan ke yang tersimpan — kalau tidak, laporan komisi
    // mengelompokkan "budi-k7qm" terpisah dari "BUDI-K7QM".
    expect($pendaftaran->kode_rujukan)->toBe($kode->kode)
        ->and((int) $pendaftaran->potongan_rujukan)->toBe(50_000)
        ->and((int) $pendaftaran->imbalan_rujukan)->toBe(75_000)
        ->and((int) $pendaftaran->total_tagihan)->toBe(1_950_000);
});

test('kode milik pemesannya sendiri dibuang saat disimpan', function () {
    $paket = paketPerkiraan();
    $kode = KodeRujukan::create(['nama' => 'Budi', 'whatsapp' => '081200000001']);

    $kodePesanan = $this->postJson('/api/v1/pendaftaran', [
        'travel_package_id' => $paket->id,
        'nama' => 'Budi', 'whatsapp' => '081200000001', 'jumlah_peserta' => 2,
        'kode_rujukan' => $kode->kode,
    ], kepalaPerkiraan())->assertCreated()->json('data.kode');

    $pendaftaran = PendaftaranOpenTrip::where('kode', $kodePesanan)->firstOrFail();

    expect($pendaftaran->kode_rujukan)->toBeNull()
        ->and((int) $pendaftaran->potongan_rujukan)->toBe(0);
});

test('catatan internal dari borang admin ikut tersimpan', function () {
    // Alasan nego harga dan siapa yang menyetujuinya: diketahui saat
    // menelepon, hilang dalam seminggu.
    $paket = paketPerkiraan();

    $kodePesanan = $this->postJson('/api/v1/pendaftaran', [
        'travel_package_id' => $paket->id,
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 2,
        'catatan' => 'Minta kursi depan.',
        'catatan_internal' => 'Harga disetujui Pak Dedi, langganan sejak 2024.',
    ], kepalaPerkiraan())->assertCreated()->json('data.kode');

    $pendaftaran = PendaftaranOpenTrip::where('kode', $kodePesanan)->firstOrFail();

    expect($pendaftaran->catatan)->toBe('Minta kursi depan.')
        ->and($pendaftaran->catatan_internal)->toBe('Harga disetujui Pak Dedi, langganan sejak 2024.');
});
