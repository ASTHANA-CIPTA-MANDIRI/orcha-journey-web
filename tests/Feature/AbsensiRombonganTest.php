<?php

use App\Models\JejakAudit;
use App\Models\OpenTrip\AbsensiPeserta;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Support\KunciPeserta;

/**
 * Rombongan dari sudut KEBERANGKATANNYA, berikut absensi hari H.
 *
 * Seluruh layar yang sudah ada menyusun data menurut pendaftaran: satu baris
 * satu pemesanan. Yang tidak terjawab di mana pun adalah pertanyaan tour
 * leader di parkiran — "rombongan 4–6 Desember itu siapa saja, dari belasan
 * pemesanan, dan siapa yang sudah naik". Sampai sekarang dikerjakan di kertas,
 * dan peserta yang tertinggal baru diketahui setelah bus jalan.
 *
 * Yang dijaga paling keras: hitungan "sudah naik" tidak boleh bisa melampaui
 * jumlah pesertanya, dan satu centang tidak boleh menghadirkan dua orang
 * bernama sama.
 */
const KUNCI_ABSEN = 'kunci-rahasia-absensi';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_ABSEN);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaAbsen(): array
{
    return ['X-Orcha-Key' => KUNCI_ABSEN, 'Accept' => 'application/json'];
}

function paketAbsen(): TravelPackage
{
    return TravelPackage::create([
        'name' => 'Trip Uji Absensi', 'category' => 'open_trip', 'status' => 'terbit',
        'price' => 1000000, 'tanggal_berangkat' => now()->addDays(3)->toDateString(),
    ]);
}

function rombonganAbsen(TravelPackage $paket, int $kuota = 40): Keberangkatan
{
    return Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays(3)->toDateString(),
        'tanggal_pulang' => now()->addDays(5)->toDateString(),
        'kuota' => $kuota, 'aktif' => true,
    ]);
}

function daftarAbsen(TravelPackage $paket, Keberangkatan $rombongan, array $peserta, string $nama = 'Pemesan', ?int $jumlah = null): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'nama' => $nama, 'whatsapp' => '081200000000',
        'jumlah_peserta' => $jumlah ?? count($peserta),
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'keberangkatan_id' => $rombongan->id,
        'tanggal_berangkat' => $rombongan->tanggal_berangkat,
        'harga_jual' => 1000000,
        'daftar_peserta' => $peserta,
    ])->fresh();
}

// ======================= DAFTAR ROMBONGANNYA =======================

it('menyatukan peserta dari beberapa pemesanan jadi satu daftar', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    daftarAbsen($paket, $rombongan, [['nama' => 'Budi'], ['nama' => 'Ani']], 'Keluarga Budi');
    daftarAbsen($paket, $rombongan, [['nama' => 'Citra']], 'Citra');

    $balas = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    $balas->assertOk();
    // Pertanyaan tour leader: rombongan ini siapa saja — dari belasan
    // pemesanan, bukan satu per satu pesanan.
    expect($balas->json('data.peserta'))->toHaveCount(3);
    expect($balas->json('data.pesanan'))->toHaveCount(2);
    expect($balas->json('data.ringkasan.peserta'))->toBe(3);
    expect($balas->json('data.ringkasan.hadir'))->toBe(0);
    expect($balas->json('data.ringkasan.belum_hadir'))->toBe(3);
});

it('tidak memuat pendaftaran yang dibatalkan', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    daftarAbsen($paket, $rombongan, [['nama' => 'Budi']]);
    $batal = daftarAbsen($paket, $rombongan, [['nama' => 'Hantu']], 'Batal');
    $batal->update(['status' => 'batal']);

    $balas = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    expect(collect($balas->json('data.peserta'))->pluck('nama')->all())->toBe(['Budi']);
});

it('menyebut kursi yang belum bernama, bukan menganggap rombongannya lengkap', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    // 4 orang dibayar, baru 1 nama yang didata.
    daftarAbsen($paket, $rombongan, [['nama' => 'Budi']], 'Panitia', jumlah: 4);

    $balas = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    /*
     | Rombongan 44 orang dengan 12 nama terbaca sebagai rombongan 12 orang
     | yang lengkap. Yang menanggungnya tour leader: absennya kurang 32 baris,
     | dan tidak ada yang bisa melengkapinya di parkiran.
     */
    expect($balas->json('data.ringkasan.kursi_tanpa_nama'))->toBe(3);
});

it('menyebut sisa tagihan tiap pesanan — yang dipegang di parkiran juga ditanya "boleh naik?"', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $lunas = daftarAbsen($paket, $rombongan, [['nama' => 'Budi']], 'Budi');
    daftarAbsen($paket, $rombongan, [['nama' => 'Ani']], 'Ani');

    KonfirmasiPembayaran::create([
        'kode' => $lunas->kode, 'jenis' => 'pelunasan', 'nominal' => 1000000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);

    $balas = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    $perKode = collect($balas->json('data.pesanan'))->keyBy('kode');
    expect($perKode[$lunas->kode]['lunas'])->toBeTrue();
    expect($balas->json('data.ringkasan.pesanan_belum_lunas'))->toBe(1);
    expect($balas->json('data.ringkasan.sisa_tagihan'))->toBe(1000000);
});

// ======================= ABSENSINYA =======================

it('menandai satu peserta hadir, lalu mencabutnya', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi'], ['nama' => 'Ani']]);
    $kunci = KunciPeserta::buat($daftar->id, 0);

    $naik = $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => $kunci, 'hadir' => true,
    ], kepalaAbsen());

    $naik->assertOk();
    expect($naik->json('data.hadir_jumlah'))->toBe(1);
    expect($naik->json('pesan'))->toContain('Budi');

    $cabut = $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => $kunci, 'hadir' => false,
    ], kepalaAbsen());

    $cabut->assertOk();
    expect($cabut->json('data.hadir_jumlah'))->toBe(0);
    // Tidak ada baris "tidak hadir": ketiadaan baris sudah berarti belum naik.
    expect(AbsensiPeserta::count())->toBe(0);
});

it('dua kali centang pada orang yang sama tidak menghasilkan dua baris', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi']]);
    $kunci = KunciPeserta::buat($daftar->id, 0);

    /*
     | Dua tour leader yang mencentang orang yang sama. Tanpa updateOrCreate
     | yang kedua mendapat galat kunci ganda — galat untuk pekerjaan yang SUDAH
     | selesai, yang membuatnya mengira centangnya gagal lalu mencoba lagi.
     |
     | Dan hitungan yang melampaui jumlah peserta ("5 dari 4 naik") membuat
     | seluruh absensinya berhenti dipercaya.
     */
    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi',
        ['kunci' => $kunci, 'hadir' => true], kepalaAbsen())->assertOk();

    $kedua = $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi',
        ['kunci' => $kunci, 'hadir' => true], kepalaAbsen());

    $kedua->assertOk();
    expect($kedua->json('data.hadir_jumlah'))->toBe(1);
    expect(AbsensiPeserta::count())->toBe(1);
});

it('dua peserta bernama sama dicentang terpisah', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    // Ayah dan anak, nama sama. Bukan hal aneh.
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi'], ['nama' => 'Budi']]);

    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => KunciPeserta::buat($daftar->id, 1), 'hadir' => true,
    ], kepalaAbsen())->assertOk();

    $balas = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    // Kunci bernama akan membuat satu centang menghadirkan keduanya, dan di
    // parkiran kesalahan itu tidak ketahuan sampai busnya kurang satu orang.
    expect(collect($balas->json('data.peserta'))->pluck('hadir')->all())->toBe([false, true]);
    expect($balas->json('data.ringkasan.hadir'))->toBe(1);
});

it('menolak kunci karangan', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    daftarAbsen($paket, $rombongan, [['nama' => 'Budi']]);

    // Kunci karangan menghasilkan baris kehadiran untuk orang yang tidak
    // terdaftar — dan hitungan "sudah naik" melampaui jumlah pesertanya tanpa
    // ada yang bisa menjelaskan dari mana orangnya datang.
    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => '999999:0', 'hadir' => true,
    ], kepalaAbsen())->assertStatus(404);

    expect(AbsensiPeserta::count())->toBe(0);
});

it('menolak urutan peserta yang di luar daftar', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi']]);

    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => KunciPeserta::buat($daftar->id, 7), 'hadir' => true,
    ], kepalaAbsen())->assertStatus(404);
});

it('menolak peserta dari pendaftaran yang dibatalkan', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $batal = daftarAbsen($paket, $rombongan, [['nama' => 'Hantu']], 'Batal');
    $batal->update(['status' => 'batal']);

    // Yang batal tidak ada di daftar, jadi ia juga tidak boleh bisa
    // dihadirkan — kalau bisa, hitungan hadir melampaui jumlah peserta.
    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => KunciPeserta::buat($batal->id, 0), 'hadir' => true,
    ], kepalaAbsen())->assertStatus(404);
});

it('menolak peserta rombongan lain lewat alamat rombongan ini', function () {
    $paket = paketAbsen();
    $ini = rombonganAbsen($paket);
    $lain = Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'kuota' => 20, 'aktif' => true,
    ]);
    $daftarLain = daftarAbsen($paket, $lain, [['nama' => 'Orang Lain']]);

    $this->postJson('/api/v1/keberangkatan/'.$ini->id.'/absensi', [
        'kunci' => KunciPeserta::buat($daftarLain->id, 0), 'hadir' => true,
    ], kepalaAbsen())->assertStatus(404);

    expect(AbsensiPeserta::count())->toBe(0);
});

it('kehadiran dicatat di jejak audit beserta nama pesertanya', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi']]);

    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => KunciPeserta::buat($daftar->id, 0), 'hadir' => true,
    ], kepalaAbsen())->assertOk();

    // Yang ditanyakan kalau ada yang tertinggal: siapa yang mencentangnya, dan
    // kapan. Berkas log tidak terbaca oleh orang yang bertanya.
    $jejak = JejakAudit::where('aksi', 'tandai peserta hadir')->first();
    expect($jejak)->not->toBeNull();
    expect($jejak->ringkasan)->toContain('Budi');
});

it('waktu naiknya ikut terkirim di daftar rombongan', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi']]);

    $this->postJson('/api/v1/keberangkatan/'.$rombongan->id.'/absensi', [
        'kunci' => KunciPeserta::buat($daftar->id, 0), 'hadir' => true,
        'catatan' => 'Naik di titik kedua',
    ], kepalaAbsen())->assertOk();

    $balas = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    expect($balas->json('data.peserta.0.hadir'))->toBeTrue();
    expect($balas->json('data.peserta.0.hadir_pada'))->not->toBeNull();
    // Titik jemput yang berbeda dari rencana adalah keterangan yang dicari
    // belakangan, bukan sekarang — jadi disimpan, bukan cuma dihitung.
    expect($balas->json('data.peserta.0.catatan_absen'))->toBe('Naik di titik kedua');
});

it('menolak permintaan tanpa kunci API', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);

    $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan')->assertStatus(401);
});

// ======================= KUNCI PESERTA =======================

it('kunci peserta sama dengan yang dipakai layar pembagian', function () {
    $paket = paketAbsen();
    $rombongan = rombonganAbsen($paket);
    $daftar = daftarAbsen($paket, $rombongan, [['nama' => 'Budi'], ['nama' => 'Ani']]);

    $pembagian = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/pembagian', kepalaAbsen());
    $absensi = $this->getJson('/api/v1/keberangkatan/'.$rombongan->id.'/rombongan', kepalaAbsen());

    /*
     | DUA layar memakai kunci yang sama untuk hal yang berbeda — penempatan
     | kursi dan kehadiran. Kalau aturannya bercabang, centang kehadiran
     | menempel pada orang yang salah tanpa satu pun galat. Itu sebabnya
     | aturannya hidup di App\Support\KunciPeserta dan diperiksa di sini, bukan
     | diserahkan pada kehati-hatian dua controller.
     */
    expect(collect($absensi->json('data.peserta'))->pluck('kunci')->all())
        ->toBe(collect($pembagian->json('data.peserta'))->pluck('kunci')->all());
});

it('urutan yang tidak terbaca TIDAK jatuh ke peserta pertama', function () {
    // 0 adalah peserta PERTAMA yang sah. Memakainya sebagai tanda "tidak
    // terbaca" berarti kunci rusak diam-diam menghadirkan orang pertama.
    expect(KunciPeserta::urai('12')['urutan'])->toBe(-1);
    expect(KunciPeserta::urai('12:0')['urutan'])->toBe(0);
    expect(KunciPeserta::buat(12, 3))->toBe('12:3');
});
