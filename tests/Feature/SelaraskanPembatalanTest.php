<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

const KUNCI_SELARAS = 'kunci-rahasia-untuk-uji';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_SELARAS);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepala(): array
{
    return [
        'X-Orcha-Key' => KUNCI_SELARAS,
        'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ];
}

/**
 * Pengajuan pembatalan untuk SELURUH rombongan, kecuali diminta lain.
 *
 * Angkanya menentukan, dan dulu tidak: fikstur ini pernah menulis
 * jumlah_dibatalkan = 1 pada pesanan berisi 2 peserta — pembatalan SEBAGIAN —
 * sambil menuntut perilaku pembatalan penuh, dan ketiga ujinya hijau. Itu
 * bentuk kelalaian yang sama dengan cacatnya sendiri: kodenya memang tidak
 * pernah membaca angka itu.
 */
function ajukanBatal(string $kode, int $dibatalkan = 2): Pembatalan
{
    return Pembatalan::create([
        'kode_pendaftaran' => $kode, 'nama_pemohon' => 'Budi', 'whatsapp' => '0812',
        'alasan' => 'kondisi_kesehatan', 'jumlah_dibatalkan' => $dibatalkan, 'bank' => 'BCA',
        'nomor_rekening' => '123456', 'atas_nama_rekening' => 'Budi',
    ]);
}

function tripBaru(string $status = 'dp_masuk'): PendaftaranOpenTrip
{
    // Paketnya ikut dibuat supaya harganya ada: status hanya bisa dihitung
    // ulang kalau totalnya diketahui.
    $paket = TravelPackage::create([
        'name' => 'Open Trip Uji', 'category' => 'open_trip', 'price' => 1000000,
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama' => 'Budi', 'whatsapp' => '0812', 'jumlah_peserta' => 2,
        'nama_paket' => 'Open Trip Uji', 'tanggal_berangkat' => now()->addMonth()->toDateString(),
        'status' => $status,
    ]);
}

function sewaBaru(string $status = 'dp_masuk'): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Avanza Uji', 'brand' => 'Toyota', 'type' => 'mobil', 'transmission' => 'Matic',
        'capacity' => 7, 'price_per_day' => 500000, 'is_available' => true,
        'transmisi_tersedia' => ['Matic'],
    ]);

    return PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => 'Avanza Uji', 'nama' => 'Rina',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => now()->addWeeks(2)->toDateString(), 'jam_mulai' => '08:00',
        'estimasi_biaya' => 1000000, 'status' => $status,
    ]);
}

test('pembatalan yang perlu ditindak bisa dihitung sendiri lewat api', function () {
    $batal = function (string $status) {
        $p = ajukanBatal('OT-'.uniqid());
        $p->update(['status' => $status]);

        return $p;
    };

    // Keputusannya belum diambil
    $batal('diajukan');
    $batal('diajukan');
    $batal('diproses');

    // Sudah disetujui, dananya belum dikirim
    $batal('disetujui');

    // Sudah selesai — tidak menuntut apa pun lagi
    $batal('dana_dikirim');
    $batal('ditolak');

    /*
     | Dihitung per status, bukan digabung: tiap status menuntut perbuatan yang
     | berbeda. Yang "disetujui" paling mahal dibiarkan — uang pelanggan sudah
     | dinyatakan kembali tetapi belum berangkat ke mana-mana.
     */
    $data = $this->getJson('/api/v1/pembatalan/perhatian', kepala())
        ->assertOk()
        ->json('data');

    expect($data['diajukan'])->toBe(2)
        ->and($data['diproses'])->toBe(1)
        ->and($data['disetujui'])->toBe(1);
});

test('jalur perhatian pembatalan tidak terbaca sebagai nomor', function () {
    // Rutenya harus terdaftar SEBELUM /pembatalan/{pembatalan}; kalau tidak,
    // "perhatian" ditangkap sebagai nomor dan jawabannya 404.
    $this->getJson('/api/v1/pembatalan/perhatian', kepala())
        ->assertOk()
        ->assertJsonStructure(['data' => ['diajukan', 'diproses', 'disetujui']]);
});

test('pengajuan yang baru masuk belum membatalkan pesanannya', function () {
    $trip = tripBaru();
    $batal = ajukanBatal($trip->kode);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'diproses'], kepala())
        ->assertOk();

    // Baru permintaan; tim masih boleh menolaknya.
    expect($trip->fresh()->status)->toBe('dp_masuk');
});

test('pembatalan yang disetujui ikut membatalkan pendaftaran open trip', function () {
    $trip = tripBaru();
    $batal = ajukanBatal($trip->kode);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
        ->assertOk();

    // Yang paling sering tertinggal saat dikerjakan tangan: pesanannya tetap
    // terbaca "dp_masuk" padahal dananya sedang dikirim balik.
    expect($trip->fresh()->status)->toBe('batal');
});

test('pembatalan yang disetujui ikut membatalkan sewa kendaraan', function () {
    $sewa = sewaBaru();
    $batal = ajukanBatal($sewa->kode);

    /*
     | Jejak transfernya dipasang lebih dulu karena 'dana_dikirim' sekarang
     | menuntutnya — lihat ApiPengembalianDanaPembatalanTest. Dipasang lewat
     | model, bukan lewat endpoint pengembalian, supaya uji ini tetap menguji
     | SATU hal: penjalaran status ke sewanya, bukan jalur unggah buktinya.
     */
    $batal->update([
        'nominal_dikembalikan' => 0,
        'dikembalikan_pada' => now()->toDateString(),
    ]);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'dana_dikirim'], kepala())
        ->assertOk();

    expect($sewa->fresh()->status)->toBe('batal');
});

test('bukti bayar yang masih menunggu ditandai, bukan diputuskan sendiri', function () {
    $trip = tripBaru();
    $batal = ajukanBatal($trip->kode);

    $menunggu = KonfirmasiPembayaran::create([
        'kode' => $trip->kode, 'jenis' => 'dp', 'nominal' => 600000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'menunggu', 'catatan_admin' => 'Cek mutasi.',
    ]);

    $diterima = KonfirmasiPembayaran::create([
        'kode' => $trip->kode, 'jenis' => 'dp', 'nominal' => 400000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
        ->assertOk();

    // Menolaknya berarti menghapus catatan uang yang mungkin benar-benar
    // masuk — padahal jumlah itulah yang menentukan besar pengembalian.
    expect($menunggu->fresh()->status)->toBe('menunggu')
        ->and($menunggu->fresh()->catatan_admin)->toContain('Cek mutasi.')
        ->and($menunggu->fresh()->catatan_admin)->toContain('Pesanan ini dibatalkan')
        // Yang sudah diterima tidak diusik sama sekali
        ->and($diterima->fresh()->status)->toBe('diterima')
        ->and($diterima->fresh()->catatan_admin)->toBeNull();
});

test('pengajuan yang ditolak mengembalikan pesanan ke jalurnya semula', function () {
    $trip = tripBaru('baru');
    KonfirmasiPembayaran::create([
        'kode' => $trip->kode, 'jenis' => 'dp', 'nominal' => 600000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);

    $batal = ajukanBatal($trip->kode);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())->assertOk();
    expect($trip->fresh()->status)->toBe('batal');

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'ditolak'], kepala())->assertOk();

    // Dihitung ulang dari pembayaran yang sudah diterima, bukan ditebak:
    // pesanan yang DP-nya sudah masuk kembali ke dp_masuk, bukan ke baru.
    expect($trip->fresh()->status)->toBe('dp_masuk');
});

test('kode yang tidak dikenal tidak menggagalkan perubahan status', function () {
    $batal = ajukanBatal('OT-SALAH-KETIK');

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
        ->assertOk();

    expect($batal->fresh()->status)->toBe('disetujui');
});

test('pembatalan SEBAGIAN tidak membatalkan pesanannya', function () {
    /*
     | Cacat yang terbukti: "1 dari 2 orang batal" disetujui, lalu seluruh
     | pesanan berstatus batal — orang yang tetap berangkat ikut terhapus, dan
     | yang menemukannya biasanya mereka sendiri di hari keberangkatan.
     */
    $trip = tripBaru();                       // 2 peserta
    $batal = ajukanBatal($trip->kode, 1);     // satu saja yang batal

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
        ->assertOk();

    expect($trip->fresh()->status)->toBe('dp_masuk');
});

test('pembatalan sebagian tetap menandai bukti bayar yang masih menunggu', function () {
    // Jumlah yang benar-benar masuk tetap menentukan besar pengembaliannya,
    // sebagian atau penuh.
    $trip = tripBaru();

    $bayar = KonfirmasiPembayaran::create([
        'kode' => $trip->kode, 'jenis' => 'dp', 'nominal' => 500000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'menunggu',
    ]);

    $batal = ajukanBatal($trip->kode, 1);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
        ->assertOk();

    // Kalimatnya menyebut keadaan yang benar: SEBAGIAN, bukan seluruhnya.
    expect($bayar->fresh()->catatan_admin)
        ->toContain('Sebagian peserta pesanan ini dibatalkan');
});

test('pembatalan seluruh peserta tetap membatalkan pesanannya', function () {
    // Pagar sebaliknya: angka yang sama besar dengan jumlah pesertanya BUKAN
    // sebagian, dan tidak boleh ikut terselamatkan.
    $trip = tripBaru();
    $batal = ajukanBatal($trip->kode, 2);

    $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
        ->assertOk();

    expect($trip->fresh()->status)->toBe('batal');
});

test('jumlah dibatalkan yang mustahil dibaca sebagai pembatalan penuh', function () {
    // Nol dan angka yang lebih besar daripada jumlah pesertanya tidak boleh
    // diam-diam menyelamatkan pesanan yang memang harus batal.
    foreach ([0, 9] as $angka) {
        $trip = tripBaru();
        $batal = ajukanBatal($trip->kode, $angka);

        $this->patchJson("/api/v1/pembatalan/{$batal->id}/status", ['status' => 'disetujui'], kepala())
            ->assertOk();

        expect($trip->fresh()->status)->toBe('batal');
    }
});
