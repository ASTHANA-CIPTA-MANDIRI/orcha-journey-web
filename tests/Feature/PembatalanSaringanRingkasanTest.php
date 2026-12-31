<?php

/*
| Saringan jenis & tanggal pada daftar pembatalan, dan angka uang di baliknya.
|
| Keduanya lahir dari pemeriksaan yang sama: tiap baris sudah membawa jenisnya
| sejak lama tetapi tidak ada cara menyaringnya, dan tidak ada satu tempat pun
| yang menjawab "berapa rupiah yang sudah dijanjikan kembali tetapi belum
| berangkat".
*/

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

function srKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-saringan');

    return ['X-Orcha-Key' => 'kunci-uji-saringan', 'Accept' => 'application/json'];
}

function srTrip(string $kategori, int $peserta = 2): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Paket '.$kategori, 'category' => $kategori, 'status' => 'terbit',
        'price' => 1_000_000, 'tanggal_berangkat' => now()->addDays(40)->toDateString(),
        'kuota' => 30,
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama' => 'Budi', 'whatsapp' => '0812',
        'jumlah_peserta' => $peserta, 'nama_paket' => $paket->name,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ]);
}

function srSewa(): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Avanza', 'brand' => 'Toyota', 'type' => 'mobil', 'transmission' => 'Matic',
        'capacity' => 7, 'price_per_day' => 500000, 'is_available' => true,
        'transmisi_tersedia' => ['Matic'],
    ]);

    return PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => 'Avanza', 'nama' => 'Rina',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => now()->addDays(10)->toDateString(), 'jam_mulai' => '08:00',
        'estimasi_biaya' => 1_000_000, 'status' => 'dp_masuk',
    ]);
}

function srBatal(string $kode, array $ubah = []): Pembatalan
{
    return Pembatalan::create(array_merge([
        'kode_pendaftaran' => $kode, 'nama_pemohon' => 'Budi', 'whatsapp' => '0812',
        'alasan' => 'kondisi_kesehatan', 'jumlah_dibatalkan' => 2, 'bank' => 'BCA',
        'nomor_rekening' => '1', 'atas_nama_rekening' => 'Budi', 'status' => 'diajukan',
    ], $ubah));
}

function srBayar(string $kode, int $nominal): void
{
    KonfirmasiPembayaran::create([
        'kode' => $kode, 'jenis' => 'pelunasan', 'nominal' => $nominal,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);
}

test('saringan jenis memisahkan sewa dari trip', function () {
    srBatal(srTrip('open_trip')->kode);
    srBatal(srSewa()->kode);

    $sewa = $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan?jenis=sewa_kendaraan')->json('data');
    $trip = $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan?jenis=open_trip')->json('data');

    expect($sewa)->toHaveCount(1)
        ->and($sewa[0]['jenis'])->toBe('sewa_kendaraan')
        ->and($trip)->toHaveCount(1)
        ->and($trip[0]['jenis'])->toBe('open_trip');
});

test('study tour tidak ikut terjaring saat menyaring open trip', function () {
    /*
     | Inilah sebab saringannya ada: ketiga kategori itu beda kebijakan
     | potongannya, dan dulu pembatalan rombongan sekolah ikut terbaca sebagai
     | Open Trip di layar admin.
     */
    srBatal(srTrip('open_trip')->kode);
    srBatal(srTrip('study_tour')->kode);
    srBatal(srTrip('private_trip')->kode);

    $terjaring = fn (string $jenis) => collect(
        $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan?jenis='.$jenis)->json('data')
    )->pluck('jenis')->all();

    expect($terjaring('open_trip'))->toBe(['open_trip'])
        ->and($terjaring('study_tour'))->toBe(['study_tour'])
        ->and($terjaring('private_trip'))->toBe(['private_trip']);
});

test('paket yang kategorinya tidak dikenal tetap muncul di open trip', function () {
    /*
     | Aturan jatuh-bawaannya harus SAMA dengan yang dipakai saat menamai
     | barisnya. Kalau berbeda, baris itu berlabel "Open Trip" di tabel tetapi
     | tidak pernah muncul di saringan mana pun — hilang tanpa ada yang tahu.
     */
    $trip = srTrip('open_trip');
    $trip->paket->update(['category' => 'entah_apa']);
    srBatal($trip->kode);

    $hasil = $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan?jenis=open_trip')->json('data');

    expect($hasil)->toHaveCount(1)
        ->and($hasil[0]['jenis'])->toBe('open_trip');
});

test('rentang tanggal menyaring menurut tanggal pengajuannya', function () {
    /*
     | forceFill, bukan update(): 'created_at' tidak ada di $fillable, jadi
     | update() MEMBUANGNYA tanpa memberi tahu — fiksturnya tampak mundur
     | sebulan padahal barisnya tetap tercatat hari ini, dan saringannya
     | terbaca rusak padahal yang rusak fikstur ujinya.
     */
    /*
     | subMonthNoOverflow, bukan subMonth(): dari tanggal 31 Desember,
     | subMonth() meluap ke 1 Desember — masih BULAN INI — jadi fikstur yang
     | seharusnya "bulan lalu" ikut terjaring dan saringannya terbaca rusak
     | padahal yang rusak fikstur ujinya. Ketahuan tanggal 31.
     */
    srBatal(srTrip('open_trip')->kode)->forceFill(['created_at' => now()->subMonthNoOverflow()])->save();
    srBatal(srTrip('open_trip')->kode);

    $bulanIni = $this->withHeaders(srKepala())
        ->getJson('/api/v1/pembatalan?dari='.now()->startOfMonth()->toDateString())
        ->json('data');

    expect($bulanIni)->toHaveCount(1);

    $sampaiKemarin = $this->withHeaders(srKepala())
        ->getJson('/api/v1/pembatalan?sampai='.now()->subDay()->toDateString())
        ->json('data');

    expect($sampaiKemarin)->toHaveCount(1);
});

test('ringkasan menghitung uang yang sudah dijanjikan kembali tetapi belum berangkat', function () {
    $trip = srTrip('open_trip', peserta: 2);
    srBayar($trip->kode, 2_000_000);
    srBatal($trip->kode, ['status' => 'disetujui']);   // 40 hari lagi: potongan 0%

    $lain = srTrip('open_trip');
    srBatal($lain->kode);                               // masih diajukan

    $data = $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan/ringkasan')->json('data');

    expect($data['menunggu_diputuskan'])->toBe(1)
        ->and($data['menunggu_dikirim_jumlah'])->toBe(1)
        ->and($data['menunggu_dikirim_nominal'])->toBe(2_000_000);
});

test('yang sudah tercatat dikirim tidak ikut dihitung sebagai menggantung', function () {
    // Statusnya memang belum dinaikkan, tetapi uangnya sudah berangkat.
    // Menghitungnya dua kali membuat angka pagi hari selalu terlalu besar.
    $trip = srTrip('open_trip');
    srBayar($trip->kode, 2_000_000);
    srBatal($trip->kode, [
        'status' => 'disetujui',
        'nominal_dikembalikan' => 2_000_000,
        'dikembalikan_pada' => now()->toDateString(),
        'bukti_transfer' => 'bukti/x.webp',
    ]);

    $data = $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan/ringkasan')->json('data');

    expect($data['menunggu_dikirim_nominal'])->toBe(0)
        ->and($data['dikirim_bulan_ini_jumlah'])->toBe(1)
        ->and($data['dikirim_bulan_ini_nominal'])->toBe(2_000_000);
});

test('ringkasan ikut memakai pembagian pembatalan sebagian', function () {
    // Pagar supaya angka pagi hari tidak memakai hitungan lama diam-diam.
    $trip = srTrip('open_trip', peserta: 5);
    srBayar($trip->kode, 5_000_000);
    srBatal($trip->kode, ['status' => 'disetujui', 'jumlah_dibatalkan' => 2]);

    $data = $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan/ringkasan')->json('data');

    expect($data['menunggu_dikirim_nominal'])->toBe(2_000_000);
});

test('jalur ringkasan tidak terbaca sebagai nomor pembatalan', function () {
    // Sama dengan /perhatian: tanpa urutan rute yang benar, "ringkasan"
    // ditangkap {pembatalan} dan memulangkan 404.
    $this->withHeaders(srKepala())->getJson('/api/v1/pembatalan/ringkasan')->assertOk();
});
