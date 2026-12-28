<?php

/*
| Kelebihan bayar yang lahir TANPA keputusan admin, dan tombol yang
| menyelesaikannya dengan satu tekan.
|
| Cacatnya nyata, terlihat di layar sungguhan sebelum berkas ini ada:
| pendaftaran bertagihan Rp 675.000 menerima dua transfer Rp 500.000 yang
| KEDUANYA dicatat admin sendiri lewat /pendaftaran/{id}/pembayaran. Layar
| detailnya melaporkan "Sudah dibayar Rp 1.000.000", "Belum dibayar Rp 0",
| "Sudah lunas" — dan Rp 325.000 milik pemesan tidak tercatat di mana pun.
|
| Penjaga kelebihan bayar yang sudah ada (ubahStatus) TIDAK menangkapnya,
| dan itu bukan kelalaian melainkan bentuknya: ia menumpang pada admin yang
| menekan "Terima". catatPembayaranManual membuat barisnya langsung
| berstatus 'diterima', jadi tidak ada tombol yang ditekan dan tidak ada
| yang ditanya. Uji pertama di bawah MEREKAM lubang itu apa adanya.
|
| Yang dijaga di sini aritmetikanya, pagar sekali-pakainya, dan siapa yang
| menentukan nominalnya. Penjaga yang cuma memeriksa "ada baris titipan"
| tetap hijau kalau nominalnya salah atau kalau tekanan kedua melahirkan
| baris kedua.
*/

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

function tksKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-titipkan-kelebihan');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-titipkan-kelebihan', 'Accept' => 'application/json'];
}

/** Pendaftaran bertagihan Rp 675.000 — angka dari layar yang melahirkan cacat ini. */
function tksPendaftaran(): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Open Trip Bromo', 'category' => 'open_trip',
        'price' => 675_000, 'minimal_peserta' => 1,
    ]);

    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Pak Joko', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 1, 'harga_jual' => 675_000,
        'tanggal_berangkat' => now()->addMonths(2)->toDateString(),
    ])->fresh();
}

/** Sewa bertagihan Rp 2.000.000. */
function tksSewa(): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Hiace Lebih', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 1_000_000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 15, 'is_available' => true,
    ]);

    return PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name,
        'nama' => 'Pak Joko', 'whatsapp' => '081234567890',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-01-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-12', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 2_000_000, 'total_tagihan' => 2_000_000,
        'status' => 'dikonfirmasi',
    ])->fresh();
}

/** Transfer yang dicatat admin sendiri — lahir langsung 'diterima'. */
function tksBayarManual(string $kode, int $nominal): KonfirmasiPembayaran
{
    return KonfirmasiPembayaran::create([
        'kode' => $kode, 'jenis' => 'pelunasan', 'nominal' => $nominal,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Pak Joko', 'status' => 'diterima',
    ]);
}

it('kelebihan dari transfer yang dicatat admin sendiri lolos dari penjaga lama, dan layarnya menyebutnya', function () {
    $daftar = tksPendaftaran();
    tksBayarManual($daftar->kode, 500_000);
    tksBayarManual($daftar->kode, 500_000);

    // Inilah lubangnya, direkam apa adanya: tidak ada satu pun baris titipan
    // yang lahir dari kedua pembayaran itu. Pesanannya dilaporkan LUNAS.
    expect(SaldoPelanggan::count())->toBe(0);

    $balasan = $this->withHeaders(tksKepala())
        ->getJson("/api/v1/pendaftaran/{$daftar->id}")
        ->assertOk();

    // Yang dikirim Orcha, bukan dihitung ulang di layar: tiga angka yang
    // harus berasal dari satu sumber supaya selisihnya tidak bisa berbeda
    // dari pengurangan dua angka di sebelahnya.
    $lebih = $balasan->json('data.kelebihan_bayar');

    expect($lebih['nominal'])->toBe(325_000)
        ->and($lebih['belum_dicatat'])->toBe(325_000)
        ->and($lebih['sudah_dicatat'])->toBe(0)
        ->and($lebih['sudah_teks'])->toBe('Rp 1.000.000')
        ->and($lebih['total_teks'])->toBe('Rp 675.000');

    // Dan tagihannya memang terbaca lunas — itu yang membuat kelebihannya
    // tidak terlihat tanpa angka di atas.
    expect($balasan->json('data.tagihan.sisa'))->toBe(0);
});

it('satu tekan menyimpan kelebihannya jadi titipan, lengkap dengan pemilik dan asalnya', function () {
    $daftar = tksPendaftaran();
    tksBayarManual($daftar->kode, 500_000);
    tksBayarManual($daftar->kode, 500_000);

    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/pendaftaran/{$daftar->id}/titipkan-kelebihan")
        ->assertStatus(201)
        ->assertJsonPath('data.nominal', 325_000)
        // Sesudah tersimpan, yang belum dicatat nol — itu yang membuat
        // tombolnya hilang dari layar tanpa perlu ada yang mengingatnya.
        ->assertJsonPath('data.kelebihan_bayar.belum_dicatat', 0)
        ->assertJsonPath('data.kelebihan_bayar.nominal', 325_000);

    $titipan = SaldoPelanggan::sole();

    // Nominalnya KELEBIHANNYA, bukan seluruh transfer. Titipan sebesar
    // transfer penuh berarti tagihannya dianggap tidak terbayar sama sekali.
    expect((int) $titipan->nominal)->toBe(325_000)
        ->and($titipan->whatsapp)->toBe('081234567890')
        ->and($titipan->nama)->toBe('Pak Joko')
        // Asalnya wajib: titipan tanpa asal tidak bisa dibuktikan kepada
        // pelanggan yang menanyakannya setengah tahun kemudian.
        ->and($titipan->asal_kode)->toBe($daftar->kode)
        // Bawaannya titipan biasa, bukan janji pengembalian.
        ->and((bool) $titipan->minta_kembali)->toBeFalse();
});

it('tekanan kedua DITOLAK dan tidak melahirkan baris kedua', function () {
    $daftar = tksPendaftaran();
    tksBayarManual($daftar->kode, 500_000);
    tksBayarManual($daftar->kode, 500_000);

    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/pendaftaran/{$daftar->id}/titipkan-kelebihan")
        ->assertStatus(201);

    /*
     | Tombolnya ditekan dua kali — karena lambat, karena ragu, karena dua
     | admin membuka layar yang sama. Tanpa pagar ini lahir DUA baris
     | bernilai penuh untuk satu kelebihan: uang yang tidak pernah ada,
     | tercatat sebagai janji kepada pelanggan.
     |
     | Ditolak, bukan diam-diam dilewati: admin harus tahu titipannya memang
     | sudah ada, bukan mengira tekanannya gagal lalu mencari cara lain.
     */
    $kedua = $this->withHeaders(tksKepala())
        ->postJson("/api/v1/pendaftaran/{$daftar->id}/titipkan-kelebihan")
        ->assertStatus(422);

    expect($kedua->json('pesan'))->toContain('sudah tercatat sebagai titipan');
    expect(SaldoPelanggan::count())->toBe(1);
    expect((int) SaldoPelanggan::sum('nominal'))->toBe(325_000);
});

it('pesanan yang dibayar pas tidak punya apa pun untuk dititipkan', function () {
    $daftar = tksPendaftaran();
    tksBayarManual($daftar->kode, 675_000);

    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/pendaftaran/{$daftar->id}/titipkan-kelebihan")
        ->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(0);
});

it('nominalnya dihitung server, bukan diterima dari pemanggil', function () {
    $daftar = tksPendaftaran();
    tksBayarManual($daftar->kode, 500_000);
    tksBayarManual($daftar->kode, 500_000);

    /*
     | Angka utang yang boleh dikirim pemanggil adalah utang yang bisa
     | ditulis siapa pun atas nama pelanggan mana pun. Dikirim sepuluh juta;
     | yang tercatat tetap selisih sungguhannya.
     */
    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/pendaftaran/{$daftar->id}/titipkan-kelebihan", [
            'nominal' => 10_000_000,
            'whatsapp' => '089999999999',
        ])->assertStatus(201);

    $titipan = SaldoPelanggan::sole();

    expect((int) $titipan->nominal)->toBe(325_000)
        ->and($titipan->whatsapp)->toBe('081234567890');
});

it('pelanggan yang minta uangnya kembali ditandai, bukan dicatat diam-diam', function () {
    $daftar = tksPendaftaran();
    tksBayarManual($daftar->kode, 500_000);
    tksBayarManual($daftar->kode, 500_000);

    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/pendaftaran/{$daftar->id}/titipkan-kelebihan", ['perlakuan' => 'refund'])
        ->assertStatus(201);

    // Uangnya sama-sama di kas kami dan sama-sama bukan pendapatan kami;
    // yang membedakan cuma janji yang sudah diucapkan kepada pemiliknya.
    expect((bool) SaldoPelanggan::sole()->minta_kembali)->toBeTrue();
});

it('pesanan yang tagihannya belum berdiri BUKAN kelebihan seluruhnya', function () {
    /*
     | Penjaga yang paling mudah hilang saat kode ini dirapikan, dan paling
     | mahal kalau hilang.
     |
     | Pada data lama `total_tagihan` sebagian masih null atau nol — tagihan
     | yang memang belum disusun, bukan tagihan nol rupiah. Membandingkan apa
     | adanya melaporkan SETIAP rupiah yang sudah masuk sebagai kelebihan
     | penuh, dan tombol satu-tekan di layarnya akan dengan patuh menuliskan
     | seluruh uang yang dibayar pelanggan sebagai utang kami kepadanya.
     |
     | Penulisnya sendiri sempat tertipu angka ini saat menelusuri cacat
     | aslinya; komentar di kelebihanBila() menyebutnya.
     */
    $sewa = tksSewa();

    /*
     | Yang dinolkan `estimasi_biaya`, BUKAN `total_tagihan`.
     |
     | total_tagihan pada penyewaan bukan kolom melainkan accessor
     | (estimasi_biaya + total_denda). Dua percobaan sebelumnya gagal karena
     | itu, masing-masing dengan cara yang berbeda: update() menelannya diam
     | -diam karena tidak fillable — dan uji ini sempat LOLOS HAMPA begitu,
     | tagihannya tetap Rp 2.000.000 sehingga pembayaran Rp 1.000.000 memang
     | tidak melebihinya — lalu forceFill() meledak dengan "no such column".
     | Ketahuan karena mutasi atas cabang ini tidak menggigit.
     */
    $sewa->update(['estimasi_biaya' => 0]);

    // Ditegaskan, bukan diasumsikan: inilah keadaan yang hendak diuji.
    expect((int) $sewa->fresh()->total_tagihan)->toBe(0);

    tksBayarManual($sewa->kode, 1_000_000);

    $this->withHeaders(tksKepala())
        ->getJson("/api/v1/penyewaan/{$sewa->id}")
        ->assertOk()
        ->assertJsonPath('data.kelebihan_bayar.nominal', 0)
        ->assertJsonPath('data.kelebihan_bayar.belum_dicatat', 0);

    // Dan pintunya ikut menolak — bukan cuma tombolnya yang tidak tergambar.
    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/titipkan-kelebihan")
        ->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(0);
});

it('pintu yang sama bekerja untuk sewa kendaraan', function () {
    $sewa = tksSewa();
    tksBayarManual($sewa->kode, 1_500_000);
    tksBayarManual($sewa->kode, 1_000_000);

    // Detail sewa sampai sekarang tidak punya pita kelebihan bayar sama
    // sekali — "Sisa yang harus dibayar" dijepit di nol, jadi sewa yang
    // kelebihan setengah juta terbaca persis sama dengan yang dibayar pas.
    $this->withHeaders(tksKepala())
        ->getJson("/api/v1/penyewaan/{$sewa->id}")
        ->assertOk()
        ->assertJsonPath('data.kelebihan_bayar.nominal', 500_000)
        ->assertJsonPath('data.kelebihan_bayar.belum_dicatat', 500_000);

    $this->withHeaders(tksKepala())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/titipkan-kelebihan")
        ->assertStatus(201)
        ->assertJsonPath('data.nominal', 500_000);

    expect((int) SaldoPelanggan::sole()->nominal)->toBe(500_000)
        ->and(SaldoPelanggan::sole()->asal_kode)->toBe($sewa->kode);
});
