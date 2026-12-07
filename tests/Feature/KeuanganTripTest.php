<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabPemasukan;
use App\Models\Rab\RabRealisasi;
use App\Models\Rab\RabRealisasiBayar;
use App\Support\Rab\HitungRab;

/**
 * Laporan keuangan trip: RENCANA lawan KENYATAAN.
 *
 * Yang dijaga di sini adalah satu kasus yang selama ini tidak terjawab di
 * layar mana pun — dan kasus itu nyata, bukan karangan:
 *
 *   Open trip Banyuwangi 3H2N, target 5 peserta, minimum 5. Yang mendaftar
 *   3. Tripnya tetap jalan.
 *
 * Carter bus, pemandu, dan kamar hotel tidak ikut menyusut jadi tiga per
 * lima. Layar rekap vendor akan mengatakan trip ini untung — tagihannya di
 * bawah RAB — dan laporan itu benar menurut pertanyaan yang ditanyakannya.
 * Ia cuma menjawab pertanyaan yang salah: ia memakai harga di PENAWARAN
 * sebagai uang masuk, bukan uang dari orang yang benar-benar mendaftar.
 *
 * Yang kedua: sebab pergeserannya harus BERJUMLAH PAS. Rincian yang tidak
 * tutup akan dicurigai seluruhnya, termasuk bagian yang benar.
 */
function kepalaKeuangan(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-keuangan');

    return ['X-Orcha-Key' => 'kunci-uji-keuangan', 'Accept' => 'application/json'];
}

/**
 * Banyuwangi 3H2N: carter bus Rp 3.000.000 (rombongan) + hotel Rp 400.000
 * per orang per malam × 2 malam. Target 5 peserta.
 */
function tripBanyuwangi(array $ubah = []): Rab
{
    $rab = Rab::create(array_merge([
        'judul' => 'Open Trip Banyuwangi 3H2N',
        'nama_pelanggan' => 'Umum',
        'provinsi' => 'Jawa Timur',
        'daerah' => 'Banyuwangi',
        'jenis' => 'open',
        'tanggal_mulai' => '2026-11-20',
        'jumlah_hari' => 3,
        'jumlah_malam' => 2,
        'jumlah_peserta' => 5,
        'peserta_minimum' => 5,
        'margin_jenis' => 'persen',
        'margin_nilai' => 20,
        'status' => 'selesai',
    ], $ubah))->fresh();

    RabBiaya::create([
        'rab_id' => $rab->id, 'kategori' => 'transportasi', 'nama' => 'Carter bus',
        'satuan' => 'rombongan', 'harga_satuan' => 3_000_000, 'jumlah' => 1, 'urutan' => 1,
    ]);
    RabBiaya::create([
        'rab_id' => $rab->id, 'kategori' => 'akomodasi', 'nama' => 'Hotel Ketapang',
        'satuan' => 'orang_malam', 'harga_satuan' => 400_000, 'jumlah' => 1, 'urutan' => 2,
    ]);

    return $rab->fresh();
}

/** Tagihan vendor persis sebesar RAB-nya, lunas. */
function tagihSesuaiRab(Rab $rab): void
{
    foreach ($rab->fresh()->biaya as $biaya) {
        $nilai = HitungRab::subtotal($biaya, $rab);
        $r = RabRealisasi::create(['rab_biaya_id' => $biaya->id, 'tagihan' => $nilai]);
        RabRealisasiBayar::create([
            'realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => $nilai,
        ]);
    }
}

/** Paket yang dijual dari RAB ini, berikut pendaftarnya. */
function daftarkanPeserta(Rab $rab, int $jumlahOrang, int $hargaPerOrang, string $status = 'lunas'): TravelPackage
{
    $paket = $rab->travel_package_id
        ? TravelPackage::find($rab->travel_package_id)
        : TravelPackage::create([
            'name' => $rab->judul, 'category' => 'open_trip',
            'price' => $hargaPerOrang, 'status' => 'terbit',
        ]);

    $rab->forceFill(['travel_package_id' => $paket->id])->save();

    PendaftaranOpenTrip::create([
        'nama' => 'Pendaftar '.$jumlahOrang, 'whatsapp' => '08123456789',
        'jumlah_peserta' => $jumlahOrang, 'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name, 'status' => $status,
        'harga_jual' => $hargaPerOrang,
        'tanggal_berangkat' => $rab->tanggal_mulai?->toDateString(),
    ]);

    return $paket;
}

/** Satu baris laporan, dicari menurut kodenya. */
function barisKeuangan(Rab $rab, array $saringan = []): array
{
    $data = test()->getJson('/api/v1/rab/keuangan-trip?'.http_build_query($saringan), kepalaKeuangan())
        ->assertOk()
        ->json('data');

    return collect($data)->firstWhere('kode', $rab->fresh()->kode) ?? [];
}

/* ============== KASUS BANYUWANGI: JALAN DENGAN PESERTA KURANG ============== */

it('menyebut trip yang jalan di bawah minimum, dan untungnya menurut pendaftar nyata', function () {
    $rab = tripBanyuwangi();
    tagihSesuaiRab($rab);

    $harga = HitungRab::ringkas($rab->fresh())['harga_per_orang'];
    daftarkanPeserta($rab, 3, $harga);

    $baris = barisKeuangan($rab);

    expect($baris['peserta']['target'])->toBe(5);
    expect($baris['peserta']['minimum'])->toBe(5);
    expect($baris['peserta']['terdaftar'])->toBe(3);
    expect($baris['peserta']['di_bawah_minimum'])->toBeTrue();

    /*
     | Inti seluruh fitur ini.
     |
     | Uang masuknya 3 × harga, BUKAN 5 × harga seperti di penawaran — dan
     | biayanya tidak ikut menyusut, sebab carter busnya satu rombongan.
     */
    expect($baris['masuk']['sumber'])->toBe('pendaftaran');
    expect($baris['masuk']['nyata'])->toBe(3 * $harga);
    expect($baris['masuk']['rencana'])->toBe(5 * $harga);

    // Tagihannya persis RAB, jadi seluruh pergeserannya murni dari peserta.
    expect($baris['untung']['sebab']['tagihan'])->toBe(0);
    expect($baris['untung']['sebab']['peserta'])->toBe(-2 * $harga);
    expect($baris['untung']['nyata'])->toBeLessThan($baris['untung']['rencana']);
    expect($baris['untung']['rugi'])->toBeTrue('dua kursi kosong menelan seluruh marginnya');
});

it('sebab pergeserannya selalu berjumlah pas', function () {
    /*
     | Peserta kurang, tagihan meleset, DAN ada fee sekaligus — supaya
     | ketiganya diuji bersamaan, bukan satu per satu pada kasus bersih.
     */
    $rab = tripBanyuwangi();

    foreach ($rab->biaya as $i => $biaya) {
        $nilai = HitungRab::subtotal($biaya, $rab);
        // Satu vendor menagih lebih murah, satunya lebih mahal.
        $tagihan = $i === 0 ? $nilai - 250_000 : $nilai + 100_000;
        RabRealisasi::create(['rab_biaya_id' => $biaya->id, 'tagihan' => $tagihan]);
    }

    RabPemasukan::create([
        'rab_id' => $rab->id, 'nama' => 'Fee booking hotel',
        'nominal' => 150_000, 'tanggal' => '2026-11-21',
    ]);

    $harga = HitungRab::ringkas($rab->fresh())['harga_per_orang'];
    daftarkanPeserta($rab, 4, $harga);

    $u = barisKeuangan($rab)['untung'];
    $sebab = $u['sebab'];

    expect($sebab['peserta'] + $sebab['tagihan'] + $sebab['lain'] + $sebab['sisa'])
        ->toBe($u['geser'], 'keempat sebabnya harus menjumlah persis sama dengan pergeserannya');
    expect($sebab['lain'])->toBe(150_000);
});

it('memakai harga penawaran saat tripnya tidak dijual lewat pendaftaran', function () {
    /*
     | Private trip ditagih lewat invoice sendiri dan tidak punya baris
     | pendaftaran. Menyebut uang masuknya nol akan membuat SETIAP private
     | trip tampil rugi sebesar seluruh biayanya.
     */
    $rab = tripBanyuwangi(['jenis' => 'private', 'judul' => 'Private Trip Ijen', 'nama_pelanggan' => 'Pak Hendra']);
    tagihSesuaiRab($rab);

    $baris = barisKeuangan($rab);

    expect($baris['masuk']['sumber'])->toBe('penawaran');
    expect($baris['masuk']['nyata'])->toBe($baris['masuk']['rencana']);
    expect($baris['peserta']['ada_pendaftaran'])->toBeFalse();
    expect($baris['untung']['sebab']['peserta'])->toBe(0, 'tanpa pendaftaran, peserta tidak bisa jadi sebab');
});

it('memisahkan yang sudah lunas dari yang baru DP', function () {
    $rab = tripBanyuwangi();
    tagihSesuaiRab($rab);

    $harga = HitungRab::ringkas($rab->fresh())['harga_per_orang'];
    $paket = daftarkanPeserta($rab, 2, $harga, 'lunas');

    PendaftaranOpenTrip::create([
        'nama' => 'Baru DP', 'whatsapp' => '08123456780',
        'jumlah_peserta' => 2, 'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name, 'status' => 'dp_masuk',
        'harga_jual' => $harga,
        'tanggal_berangkat' => $rab->tanggal_mulai?->toDateString(),
    ]);

    $masuk = barisKeuangan($rab)['masuk'];

    expect($masuk['nyata'])->toBe(4 * $harga, 'yang ditagihkan ke orang: empat kursi');
    expect($masuk['lunas'])->toBe(2 * $harga, 'yang uangnya benar-benar utuh: dua kursi');
    expect($masuk['belum_lunas'])->toBe(2 * $harga);
});

it('tidak menghitung pendaftar tanggal lain dari paket yang sama', function () {
    /*
     | Paket Banyuwangi yang sama berangkat tiap bulan. Menghitung seluruh
     | pendaftar paketnya berarti menjumlahkan uang dari tanggal yang
     | tripnya belum jalan ke dalam laporan satu trip.
     */
    $rab = tripBanyuwangi();
    tagihSesuaiRab($rab);

    $harga = HitungRab::ringkas($rab->fresh())['harga_per_orang'];
    $paket = daftarkanPeserta($rab, 3, $harga);

    PendaftaranOpenTrip::create([
        'nama' => 'Rombongan Desember', 'whatsapp' => '08123456781',
        'jumlah_peserta' => 8, 'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name, 'status' => 'lunas',
        'harga_jual' => $harga,
        'tanggal_berangkat' => '2026-12-20',
    ]);

    expect(barisKeuangan($rab)['peserta']['terdaftar'])->toBe(3);
});

it('tidak menghitung pendaftaran yang batal', function () {
    $rab = tripBanyuwangi();
    tagihSesuaiRab($rab);

    $harga = HitungRab::ringkas($rab->fresh())['harga_per_orang'];
    $paket = daftarkanPeserta($rab, 3, $harga);

    PendaftaranOpenTrip::create([
        'nama' => 'Mundur', 'whatsapp' => '08123456782',
        'jumlah_peserta' => 2, 'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name, 'status' => 'batal',
        'harga_jual' => $harga,
        'tanggal_berangkat' => $rab->tanggal_mulai?->toDateString(),
    ]);

    expect(barisKeuangan($rab)['peserta']['terdaftar'])->toBe(3);
});

/* ====================== RINGKASAN SELURUH TRIP ====================== */

it('menjumlahkan seluruh trip, dan tidak ikut mengecil saat disaring', function () {
    $a = tripBanyuwangi();
    tagihSesuaiRab($a);
    $hargaA = HitungRab::ringkas($a->fresh())['harga_per_orang'];
    daftarkanPeserta($a, 5, $hargaA);

    $b = tripBanyuwangi(['judul' => 'Open Trip Ijen Blue Fire', 'daerah' => 'Bondowoso']);
    tagihSesuaiRab($b);
    $hargaB = HitungRab::ringkas($b->fresh())['harga_per_orang'];
    daftarkanPeserta($b, 2, $hargaB);

    $hasil = test()->getJson('/api/v1/rab/keuangan-trip?cari=Bondowoso', kepalaKeuangan())->assertOk();

    expect($hasil->json('data'))->toHaveCount(1, 'saringannya memang bekerja');

    $ringkas = $hasil->json('meta.ringkas');

    expect($ringkas['jumlah_trip'])->toBe(2, 'ringkasannya tetap seluruh perusahaan');
    expect($ringkas['trip_di_bawah_minimum'])->toBe(1);
    expect($ringkas['masuk_nyata'])->toBe(5 * $hargaA + 2 * $hargaB);
});

it('tidak menghitung draf dan penawaran yang baru dikirim', function () {
    foreach (['draf', 'dikirim', 'batal'] as $status) {
        $rab = tripBanyuwangi(['status' => $status]);
        tagihSesuaiRab($rab);
    }

    $ringkas = test()->getJson('/api/v1/rab/keuangan-trip', kepalaKeuangan())
        ->assertOk()->json('meta.ringkas');

    expect($ringkas['jumlah_trip'])->toBe(0);
});

it('menyaring trip yang rugi', function () {
    $untung = tripBanyuwangi();
    tagihSesuaiRab($untung);
    daftarkanPeserta($untung, 5, HitungRab::ringkas($untung->fresh())['harga_per_orang']);

    $rugi = tripBanyuwangi(['judul' => 'Open Trip Ijen Sepi']);
    tagihSesuaiRab($rugi);
    daftarkanPeserta($rugi, 1, HitungRab::ringkas($rugi->fresh())['harga_per_orang']);

    $data = test()->getJson('/api/v1/rab/keuangan-trip?keadaan=rugi', kepalaKeuangan())
        ->assertOk()->json('data');

    expect($data)->toHaveCount(1);
    expect($data[0]['judul'])->toBe('Open Trip Ijen Sepi');
});

/* ====================== RINCIAN SATU TRIP ====================== */

it('rincian satu trip membawa pendaftar, kategori biaya, dan titik impasnya', function () {
    $rab = tripBanyuwangi();
    tagihSesuaiRab($rab);
    $harga = HitungRab::ringkas($rab->fresh())['harga_per_orang'];
    daftarkanPeserta($rab, 3, $harga);

    $data = test()->getJson('/api/v1/rab/keuangan-trip/'.$rab->id, kepalaKeuangan())
        ->assertOk()->json('data');

    expect($data['pendaftar'])->toHaveCount(1);
    expect($data['pendaftar'][0]['jumlah_peserta'])->toBe(3);
    expect($data['per_kategori'])->not->toBeEmpty();
    // Biaya tetap (carter bus) berdiri sendiri — itulah yang tidak menyusut
    // saat pesertanya berkurang, dan karena itu harus bisa disebut.
    expect($data['biaya_tetap'])->toBe(3_000_000);
    expect($data['simulasi'])->not->toBeEmpty();
    expect($data['peserta']['bep'])->not->toBeNull();
});
