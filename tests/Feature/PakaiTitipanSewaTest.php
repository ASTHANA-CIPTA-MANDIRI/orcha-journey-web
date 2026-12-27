<?php

/*
| Titipan saldo dipakai untuk membayar SEWA KENDARAAN.
|
| Sampai 28 Desember 2026 titipan hanya bisa dipakai untuk trip:
| PakaiSaldo::untuk() cuma menerima PendaftaranOpenTrip, padahal pembayaran
| sewa sudah punya jalurnya sendiri sejak lama (catatManualSewa,
| bayarDokuSewa) dan TagihanPesanan sudah melayani kedua jenis pesanan.
|
| Akibatnya di meja kerja: pelanggan yang titipannya Rp 2 juta lalu menyewa
| mobil tetap harus membayar penuh, sementara uangnya sendiri menganggur di
| kas kami. Satu-satunya jalan keluar yang tersedia adalah mentransfernya
| balik dulu lalu menerima transfer yang sama kembali — dua biaya admin dan
| dua kali peluang salah ketik, untuk uang yang tidak perlu bergerak.
|
| Titipan tidak mengenal jenis pesanan. Ia uang pelanggan yang sudah di kas
| kami, dikenali lewat nomor WhatsApp-nya saja.
*/

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\PakaiSaldo;

function ptsKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-titipan-sewa');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-titipan-sewa', 'Accept' => 'application/json'];
}

/** Satu penyewaan bertagihan Rp 2.000.000. */
function ptsSewa(int $dibayar = 0, string $status = 'dikonfirmasi'): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Hiace Titipan', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 1_000_000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 15, 'is_available' => true,
    ]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-01-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-12', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 2_000_000,
        'total_tagihan' => 2_000_000,
        'status' => $status,
    ]);

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $sewa->kode, 'jenis' => 'dp', 'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Bu Eva', 'status' => 'diterima',
        ]);
    }

    return $sewa->fresh();
}

function ptsTitipan(int $nominal, string $wa = '081234567890'): SaldoPelanggan
{
    return SaldoPelanggan::create([
        'whatsapp' => $wa, 'nama' => 'Bu Eva', 'nominal' => $nominal,
        'asal_kode' => 'OT-1011-PX82KQ', 'alasan' => 'Kelebihan bayar trip sebelumnya',
    ]);
}

it('membayar sewa dari titipan penyewanya', function () {
    $sewa = ptsSewa();
    ptsTitipan(800_000);

    $balasan = $this->withHeaders(ptsKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/pakai-saldo", []);

    $balasan->assertStatus(201);

    // Barisnya lahir sebagai pembayaran berkanal 'saldo', supaya seluruh
    // hitungan uang yang sudah ada langsung memperhitungkannya.
    $bayar = KonfirmasiPembayaran::where('kode', $sewa->kode)->where('kanal', 'saldo')->sole();
    expect((int) $bayar->nominal)->toBe(800_000);
    expect($bayar->status)->toBe('diterima');

    // Dan titipannya DITUTUP. Titipan yang bisa dipakai dua kali adalah uang
    // yang tidak pernah ada.
    expect(SaldoPelanggan::sole()->terpakai_pada)->not->toBeNull();
    expect(SaldoPelanggan::sole()->terpakai_kode)->toBe($sewa->kode);
});

it('tidak memakai lebih dari sisa tagihan sewanya', function () {
    /*
     | Titipan yang masuk melampaui tagihan melahirkan kelebihan bayar baru,
     | yaitu persis keadaan yang membuat tabel titipan ada. Lingkaran itu
     | harus tertutup di jalur sewa juga, bukan cuma di trip.
     */
    $sewa = ptsSewa(dibayar: 1_500_000);   // sisa 500.000
    ptsTitipan(2_000_000);

    $this->withHeaders(ptsKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/pakai-saldo", [])
        ->assertStatus(201);

    $bayar = KonfirmasiPembayaran::where('kode', $sewa->kode)->where('kanal', 'saldo')->sole();
    expect((int) $bayar->nominal)->toBe(500_000);

    // Sisanya berdiri sebagai titipan baru — satu baris tidak pernah dipakai
    // separuh, karena nominal yang diubah-ubah menghapus jejak berapa yang
    // semula dititipkan.
    expect((int) SaldoPelanggan::whereNull('terpakai_pada')->sum('nominal'))->toBe(1_500_000);
});

it('menolak memakai titipan untuk sewa yang sudah batal', function () {
    $sewa = ptsSewa(status: 'batal');
    ptsTitipan(800_000);

    $this->withHeaders(ptsKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/pakai-saldo", [])
        ->assertStatus(422);

    expect(SaldoPelanggan::sole()->terpakai_pada)->toBeNull();
});

it('menolak memakai titipan untuk sewa yang sudah lunas', function () {
    $sewa = ptsSewa(dibayar: 2_000_000);
    ptsTitipan(800_000);

    $this->withHeaders(ptsKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/pakai-saldo", [])
        ->assertStatus(422);

    expect(SaldoPelanggan::sole()->terpakai_pada)->toBeNull();
});

it('tidak menyentuh titipan milik nomor lain', function () {
    // Kuncinya nomor WhatsApp. Titipan yang bocor ke pesanan orang lain
    // adalah uang yang berpindah pemilik tanpa seorang pun memutuskannya.
    $sewa = ptsSewa();
    ptsTitipan(800_000, wa: '089999999999');

    $this->withHeaders(ptsKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/pakai-saldo", [])
        ->assertStatus(422);

    expect(SaldoPelanggan::sole()->terpakai_pada)->toBeNull();
});

it('layar detail sewa tahu berapa titipan yang bisa dipakai hari ini', function () {
    /*
     | Dikirim walau nol: yang membaca perlu bisa membedakan "tidak punya
     | titipan" dari "layarnya belum tahu". Dan yang menentukan bukan berapa
     | yang dimiliki melainkan berapa yang MUAT hari ini — tombol yang
     | menawarkan angka yang akan ditolak server membuat admin berhenti
     | memercayai tombolnya.
     */
    $sewa = ptsSewa(dibayar: 1_500_000);   // sisa 500.000
    ptsTitipan(2_000_000);

    $balasan = $this->withHeaders(ptsKepala())
        ->getJson("/api/v1/penyewaan/{$sewa->id}");

    $balasan->assertOk()
        ->assertJsonPath('data.saldo_pemesan.nominal', 2_000_000)
        ->assertJsonPath('data.saldo_pemesan.bisa_dipakai', 500_000)
        ->assertJsonPath('data.saldo_pemesan.jumlah', 1);
});

it('mengirim nol, bukan null, saat penyewanya tidak punya titipan', function () {
    $sewa = ptsSewa();

    $this->withHeaders(ptsKepala())
        ->getJson("/api/v1/penyewaan/{$sewa->id}")
        ->assertOk()
        ->assertJsonPath('data.saldo_pemesan.nominal', 0)
        ->assertJsonPath('data.saldo_pemesan.bisa_dipakai', 0);
});

it('PakaiSaldo melayani kedua jenis pesanan dengan satu aturan', function () {
    /*
     | Penjaga bentuk, bukan perilaku: aturannya TIDAK boleh disalin ke
     | controller sewa. Dua salinan aturan uang akan berselisih pada hari
     | salah satunya diperbaiki, dan yang kedua tidak akan pernah ikut
     | diperbaiki karena tidak ada yang ingat ia ada.
     */
    $untuk = new ReflectionMethod(PakaiSaldo::class, 'untuk');
    $jenis = (string) $untuk->getParameters()[0]->getType();

    expect($jenis)->toContain('PendaftaranOpenTrip');
    expect($jenis)->toContain('PenyewaanKendaraan');

    $ringkas = new ReflectionMethod(PakaiSaldo::class, 'ringkas');
    expect((string) $ringkas->getParameters()[0]->getType())->toContain('PenyewaanKendaraan');
});
