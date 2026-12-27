<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\PerkiraanPotongan;
use Carbon\Carbon;

function bayar(string $kode, int $nominal, string $status = 'diterima'): void
{
    KonfirmasiPembayaran::create([
        'kode' => $kode, 'jenis' => 'dp', 'nominal' => $nominal,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Uji', 'status' => $status,
    ]);
}

function tripBerangkat(int $hariLagi): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Open Trip Uji', 'category' => 'open_trip', 'price' => 1000000,
        'tanggal_berangkat' => now()->addDays($hariLagi)->toDateString(),
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama' => 'Budi', 'whatsapp' => '0812',
        'jumlah_peserta' => 2, 'nama_paket' => 'Open Trip Uji',
        'tanggal_berangkat' => now()->addDays($hariLagi)->toDateString(),
    ]);
}

function sewaMulai(string $waktu): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Avanza Uji', 'brand' => 'Toyota', 'type' => 'mobil', 'transmission' => 'Matic',
        'capacity' => 7, 'price_per_day' => 500000, 'is_available' => true,
        'transmisi_tersedia' => ['Matic'],
    ]);

    $mulai = Carbon::parse($waktu);

    return PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => 'Avanza Uji', 'nama' => 'Rina',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => $mulai->toDateString(), 'jam_mulai' => $mulai->format('H:i'),
        'estimasi_biaya' => 1000000, 'status' => 'dp_masuk',
    ]);
}

test('yang sudah lunas tetap terkena potongan saat batal mendadak', function () {
    // Inilah kasus yang menjadi sebab seluruh aturan ini diubah. Dengan aturan
    // lama, orang ini hanya kehilangan uang mukanya.
    $trip = tripBerangkat(3);
    bayar($trip->kode, 2000000);

    $p = PerkiraanPotongan::untuk($trip->fresh());

    expect($p['persen'])->toBe(100)
        ->and($p['potongan'])->toBe(2000000)
        ->and($p['kembali'])->toBe(0)
        ->and($p['batas'])->toContain('Kurang dari 7 hari');
});

test('yang baru bayar dp tidak berutang saat batal mendadak', function () {
    // Arah sebaliknya, dan sama pentingnya: potongan 100% dari total Rp 2 juta
    // tidak boleh menagih orang yang baru menyetor Rp 600 ribu.
    $trip = tripBerangkat(3);
    bayar($trip->kode, 600000);

    $p = PerkiraanPotongan::untuk($trip->fresh());

    expect($p['persen'])->toBe(100)
        ->and($p['potongan'])->toBe(600000)
        ->and($p['kembali'])->toBe(0);
});

test('pembatalan jauh hari mengembalikan seluruh pembayaran', function () {
    $trip = tripBerangkat(40);
    bayar($trip->kode, 2000000);

    $p = PerkiraanPotongan::untuk($trip->fresh());

    expect($p['persen'])->toBe(0)
        ->and($p['potongan'])->toBe(0)
        ->and($p['kembali'])->toBe(2000000);
});

test('tangga tengah memotong sebagian dari total, bukan dari uang muka', function () {
    $trip = tripBerangkat(20);
    bayar($trip->kode, 2000000);

    // 25% dari total Rp 2 juta = Rp 500 ribu, bukan 25% dari uang muka
    $p = PerkiraanPotongan::untuk($trip->fresh());

    expect($p['persen'])->toBe(25)
        ->and($p['potongan'])->toBe(500000)
        ->and($p['kembali'])->toBe(1500000);
});

test('bukti yang masih menunggu belum dihitung sebagai pembayaran', function () {
    $trip = tripBerangkat(40);
    bayar($trip->kode, 2000000, 'menunggu');

    // Uang yang belum diperiksa belum tentu uang; mengembalikannya berarti
    // mengirim dana yang belum tentu pernah masuk.
    expect(PerkiraanPotongan::untuk($trip->fresh())['dibayar'])->toBe(0);
});

test('sewa kendaraan memakai jam, bukan hari', function () {
    // Selisih terpenting tangga sewa justru ada di bawah 24 jam; pembulatan
    // ke hari akan meratakannya.
    $besok = sewaMulai(now()->addHours(20)->format('Y-m-d H:i'));
    bayar($besok->kode, 1000000);
    expect(PerkiraanPotongan::untuk($besok->fresh())['persen'])->toBe(100);

    $lusa = sewaMulai(now()->addHours(40)->format('Y-m-d H:i'));
    bayar($lusa->kode, 1000000);
    expect(PerkiraanPotongan::untuk($lusa->fresh())['persen'])->toBe(50);

    $pekanDepan = sewaMulai(now()->addDays(10)->format('Y-m-d H:i'));
    bayar($pekanDepan->kode, 1000000);
    expect(PerkiraanPotongan::untuk($pekanDepan->fresh())['persen'])->toBe(0);
});

test('waktu mulai yang sudah lewat dihitung sebagai tidak datang', function () {
    $lewat = sewaMulai(now()->subHours(5)->format('Y-m-d H:i'));
    bayar($lewat->kode, 1000000);

    $p = PerkiraanPotongan::untuk($lewat->fresh());

    expect($p['lewat'])->toBeTrue()
        ->and($p['batas'])->toBe('Tidak datang tanpa kabar')
        ->and($p['persen'])->toBe(100);
});

test('potongan yang ditetapkan admin menang atas usulan sistem', function () {
    // Ada yang tidak diketahui sistem: tiket masuk yang sudah dibayarkan ke
    // pihak ketiga, atau kelonggaran yang memang layak diberikan.
    $trip = tripBerangkat(20);
    bayar($trip->kode, 2000000);

    $p = PerkiraanPotongan::untuk($trip->fresh(), potonganDitetapkan: 300000);

    expect($p['ditetapkan'])->toBeTrue()
        ->and($p['potongan'])->toBe(300000)
        ->and($p['kembali'])->toBe(1700000)
        // Usulannya tetap dibawa, supaya layar bisa menunjukkan keduanya
        ->and($p['usulan'])->toBe(500000);
});

test('potongan yang ditetapkan tetap dibatasi jumlah yang sudah dibayar', function () {
    // Salah ketik satu nol tidak boleh berubah menjadi tagihan kepada orang
    // yang sedang membatalkan.
    $trip = tripBerangkat(20);
    bayar($trip->kode, 2000000);

    $p = PerkiraanPotongan::untuk($trip->fresh(), potonganDitetapkan: 20000000);

    expect($p['potongan'])->toBe(2000000)
        ->and($p['kembali'])->toBe(0);
});

test('potongan nol yang disengaja tidak dianggap belum ditetapkan', function () {
    // Membebaskan seluruh potongan adalah keputusan yang sah, dan berbeda
    // artinya dengan "admin belum memutuskan apa pun".
    $trip = tripBerangkat(3);
    bayar($trip->kode, 2000000);

    $p = PerkiraanPotongan::untuk($trip->fresh(), potonganDitetapkan: 0);

    expect($p['ditetapkan'])->toBeTrue()
        ->and($p['potongan'])->toBe(0)
        ->and($p['kembali'])->toBe(2000000)
        ->and($p['usulan'])->toBe(2000000);
});

test('tanpa tanggal mulai tidak ada perkiraan yang ditampilkan', function () {
    // Menebak angka pengembalian lebih buruk daripada tidak menampilkannya.
    $trip = PendaftaranOpenTrip::create([
        'nama' => 'Budi', 'whatsapp' => '0812', 'jumlah_peserta' => 1,
        'nama_paket' => 'Menyusul',
    ]);

    expect(PerkiraanPotongan::untuk($trip))->toBeNull()
        ->and(PerkiraanPotongan::untuk(null))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Pembatalan SEBAGIAN
|--------------------------------------------------------------------------
|
| Borang publik sudah lama menanyakan berapa ORANG yang dibatalkan, dan
| jawabannya tersimpan — tetapi tidak satu pun hitungan memakainya. Terbukti
| dengan uji yang benar-benar dijalankan: pesanan 5 peserta Rp 5.000.000 yang
| lunas, dengan 2 orang dibatalkan, mengusulkan kembali Rp 5.000.000 —
| termasuk bagian tiga orang yang tetap berangkat.
*/

/** Pesanan ber-$peserta orang, berangkat $hariLagi hari lagi. */
function tripRombongan(int $hariLagi, int $peserta): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Open Trip Rombongan', 'category' => 'open_trip', 'price' => 1000000,
        'tanggal_berangkat' => now()->addDays($hariLagi)->toDateString(),
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama' => 'Budi', 'whatsapp' => '0812',
        'jumlah_peserta' => $peserta, 'nama_paket' => 'Open Trip Rombongan',
        'tanggal_berangkat' => now()->addDays($hariLagi)->toDateString(),
    ]);
}

test('batal 2 dari 5 orang hanya mengembalikan bagian dua orang itu', function () {
    $trip = tripRombongan(40, 5);          // 40 hari lagi: potongan 0%
    bayar($trip->kode, 5000000);           // lunas

    $p = PerkiraanPotongan::untuk($trip->fresh(), jumlahDibatalkan: 2);

    expect($p['sebagian'])->toBeTrue()
        ->and($p['peserta'])->toBe(5)
        ->and($p['dibatalkan'])->toBe(2)
        ->and($p['bagian'])->toBe(2000000)
        ->and($p['sisa_tagihan'])->toBe(3000000)
        // Yang dulu: Rp 5.000.000. Selisih Rp 3.000.000 untuk satu pesanan.
        ->and($p['kembali'])->toBe(2000000);
});

test('potongan pada pembatalan sebagian dihitung dari bagiannya, bukan dari seluruh pesanan', function () {
    $trip = tripRombongan(20, 5);          // 20 hari lagi: potongan 25%
    bayar($trip->kode, 5000000);

    $p = PerkiraanPotongan::untuk($trip->fresh(), jumlahDibatalkan: 2);

    expect($p['persen'])->toBe(25)
        // 25% dari Rp 2.000.000, bukan dari Rp 5.000.000.
        ->and($p['potongan'])->toBe(500000)
        ->and($p['kembali'])->toBe(1500000);
});

test('uang muka yang belum menutup bagian yang tetap berangkat tidak mengembalikan apa pun', function () {
    /*
     | Pemesan membayar DP Rp 2.000.000 dari Rp 5.000.000, lalu membatalkan 2
     | dari 5 orang. Tiga yang tetap berangkat masih berutang Rp 3.000.000 —
     | jadi tidak ada uang yang boleh berangkat ke mana pun. Tanpa pagar ini
     | layar akan menawarkan mengembalikan seluruh uang mukanya, dan tiga orang
     | berangkat tanpa membayar sepeser pun.
     */
    $trip = tripRombongan(40, 5);
    bayar($trip->kode, 2000000);

    $p = PerkiraanPotongan::untuk($trip->fresh(), jumlahDibatalkan: 2);

    expect($p['dibayar'])->toBe(2000000)
        ->and($p['dapat_dikembalikan'])->toBe(0)
        ->and($p['kembali'])->toBe(0);
});

test('pembatalan penuh menghasilkan angka yang sama persis seperti sebelumnya', function () {
    // Pagar kemunduran: yang membatalkan seluruh rombongan tidak boleh ikut
    // terkena pembagian apa pun.
    $trip = tripRombongan(40, 5);
    bayar($trip->kode, 5000000);

    $penuh = PerkiraanPotongan::untuk($trip->fresh(), jumlahDibatalkan: 5);
    $tanpaAngka = PerkiraanPotongan::untuk($trip->fresh());

    expect($penuh['sebagian'])->toBeFalse()
        ->and($penuh['sisa_tagihan'])->toBe(0)
        ->and($penuh['kembali'])->toBe(5000000)
        ->and($tanpaAngka['kembali'])->toBe(5000000);
});

test('angka dibatalkan yang mustahil tidak pernah membesarkan pengembalian', function () {
    $trip = tripRombongan(40, 5);
    bayar($trip->kode, 5000000);

    // Lebih besar daripada jumlah pesertanya, dan nol: keduanya dibaca sebagai
    // batas yang masuk akal, bukan sebagai pengali bebas.
    expect(PerkiraanPotongan::untuk($trip->fresh(), jumlahDibatalkan: 99)['kembali'])->toBe(5000000)
        ->and(PerkiraanPotongan::untuk($trip->fresh(), jumlahDibatalkan: 0)['dibatalkan'])->toBe(1);
});

test('sewa kendaraan tidak punya peserta, jadi tidak pernah sebagian', function () {
    $sewa = sewaMulai(now()->addDays(10)->setTime(8, 0)->toDateTimeString());
    bayar($sewa->kode, 1000000);

    $p = PerkiraanPotongan::untuk($sewa->fresh(), jumlahDibatalkan: 3);

    expect($p['sebagian'])->toBeFalse()
        ->and($p['peserta'])->toBe(1)
        ->and($p['sisa_tagihan'])->toBe(0);
});
