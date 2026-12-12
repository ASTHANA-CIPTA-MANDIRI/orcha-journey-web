<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\PakaiSaldo;

/**
 * Titipan saldo: uang pelanggan yang sudah di kas tetapi belum terpakai.
 *
 * Cacat yang melahirkan berkas ini NYATA dan diam: tabel tbl_saldo_pelanggan
 * berdiri sejak 25 November 2026, ditulis oleh perpindahan paket yang
 * kelebihan bayar, dan TIDAK PERNAH DIBACA oleh satu baris kode pun. Uang
 * pelanggan tercatat rapi lalu tidak bisa dipakai siapa pun — yang terjadi di
 * meja kerja adalah pelanggan menyetor ulang penuh untuk trip berikutnya
 * sementara titipannya menggantung.
 *
 * Yang dijaga terutama ARITMETIKANYA dan penolakannya. Titipan yang bisa
 * dipakai dua kali adalah uang yang tidak pernah ada.
 */
const KUNCI_SALDO = 'kunci-rahasia-saldo-pelanggan';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_SALDO);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaSaldo(): array
{
    return ['X-Orcha-Key' => KUNCI_SALDO, 'Accept' => 'application/json'];
}

function pendaftaranSaldo(array $ubah = [], int $dibayar = 0): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Open Trip Bromo', 'category' => 'open_trip',
        'price' => 1000000, 'minimal_peserta' => 2,
    ]);

    $daftar = PendaftaranOpenTrip::create(array_merge([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 5, 'harga_jual' => 1000000,
        'tanggal_berangkat' => now()->addMonths(2)->toDateString(),
    ], $ubah));

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $daftar->kode, 'jenis' => 'dp', 'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Bu Eva', 'status' => 'diterima',
        ]);
    }

    return $daftar->fresh();
}

function titipan(int $nominal, array $ubah = []): SaldoPelanggan
{
    return SaldoPelanggan::create(array_merge([
        'whatsapp' => '081234567890',
        'nama' => 'Bu Eva',
        'nominal' => $nominal,
        'asal_kode' => 'OT-LAMA-1',
        'alasan' => 'Kelebihan bayar',
    ], $ubah));
}

// ======================= DAFTARNYA =======================

it('menampilkan titipan yang masih tersedia beserta jumlah seluruhnya', function () {
    titipan(500000);
    titipan(1500000, ['asal_kode' => 'OT-LAMA-2']);
    titipan(9000000, ['terpakai_pada' => now(), 'terpakai_kode' => 'OT-SUDAH']);

    $balas = $this->getJson('/api/v1/saldo', kepalaSaldo());

    $balas->assertOk();
    expect($balas->json('data'))->toHaveCount(2);

    // Ringkasan dihitung di luar paginasi DAN di luar penyaring keadaan:
    // yang ditanyakan saat layar dibuka adalah "berapa uang pelanggan yang
    // masih kami pegang", satu angka untuk seluruh tabel.
    expect($balas->json('meta.ringkasan.tersedia_nominal'))->toBe(2000000);
    expect($balas->json('meta.ringkasan.tersedia_teks'))->toBe('Rp 2.000.000');
    expect($balas->json('meta.ringkasan.orang'))->toBe(1);
});

it('bisa menampilkan yang sudah terpakai, dan yang terpakai tidak ikut saat tidak diminta', function () {
    titipan(500000);
    titipan(9000000, ['terpakai_pada' => now(), 'terpakai_kode' => 'OT-SUDAH']);

    $tersedia = $this->getJson('/api/v1/saldo', kepalaSaldo());
    expect(collect($tersedia->json('data'))->pluck('nominal')->all())->toBe([500000]);

    $terpakai = $this->getJson('/api/v1/saldo?keadaan=terpakai', kepalaSaldo());
    expect(collect($terpakai->json('data'))->pluck('nominal')->all())->toBe([9000000]);
    expect($terpakai->json('data.0.terpakai_kode'))->toBe('OT-SUDAH');
});

it('mencari nomor yang diketik dengan tanda hubung — bentuk yang tersalin dari WhatsApp', function () {
    titipan(500000);
    titipan(700000, ['whatsapp' => '089999999999', 'nama' => 'Pak Budi']);

    // Nomornya tersimpan sebagai angka saja. Tanpa penyeragaman di pencarian,
    // ejaan yang tersalin dari WhatsApp tidak menemukan apa pun — padahal
    // itulah bentuk yang dipakai admin.
    $balas = $this->getJson('/api/v1/saldo?cari=0812-3456-7890', kepalaSaldo());

    expect($balas->json('data'))->toHaveCount(1);
    expect($balas->json('data.0.nama'))->toBe('Bu Eva');
});

it('menolak permintaan tanpa kunci', function () {
    $this->getJson('/api/v1/saldo')->assertStatus(401);
});

// ======================= MENCATAT TANGAN =======================

it('mencatat titipan baru dan menormalkan nomornya', function () {
    $balas = $this->postJson('/api/v1/saldo', [
        'whatsapp' => '+62 812-3456-7890',
        'nama' => 'Bu Eva',
        'nominal' => 750000,
        'asal_kode' => 'OT-ABC-1',
        'alasan' => 'Peserta berkurang 1 setelah DP masuk',
    ], kepalaSaldo());

    $balas->assertStatus(201);
    // Dinormalkan ke bentuk lokal (NomorTelepon::angka): "+62 812-…" dan
    // "0812…" adalah satu orang, dan yang dipakai sebagai kunci hanya satu
    // bentuk — kalau tidak, titipan yang dititipkan lewat satu ejaan tidak
    // akan pernah ditemukan lewat ejaan yang lain.
    expect($balas->json('data.whatsapp'))->toBe('081234567890');
    expect($balas->json('data.nominal_teks'))->toBe('Rp 750.000');
    expect($balas->json('data.terpakai'))->toBeFalse();
});

it('menolak titipan tanpa asal pesanan dan yang nominalnya nol', function () {
    // Titipan tanpa asal tidak bisa dibuktikan kepada pelanggan yang
    // menanyakannya; titipan nol tidak menitipkan apa pun tetapi tetap
    // terbaca sebagai janji di daftar.
    $this->postJson('/api/v1/saldo', [
        'whatsapp' => '081234567890', 'nominal' => 500000,
    ], kepalaSaldo())->assertStatus(422)->assertJsonValidationErrors(['asal_kode']);

    $this->postJson('/api/v1/saldo', [
        'whatsapp' => '081234567890', 'nominal' => 0, 'asal_kode' => 'OT-A',
    ], kepalaSaldo())->assertStatus(422)->assertJsonValidationErrors(['nominal']);
});

it('menghapus titipan yang salah catat, tetapi menolak yang sudah terpakai', function () {
    $salah = titipan(500000);
    $sudah = titipan(600000, ['terpakai_pada' => now(), 'terpakai_kode' => 'OT-SUDAH']);

    $this->deleteJson('/api/v1/saldo/'.$salah->id, [], kepalaSaldo())->assertOk();
    expect(SaldoPelanggan::find($salah->id))->toBeNull();

    // Yang sudah jadi pembayaran punya baris pembayaran yang mengacu
    // kepadanya. Menghapusnya meninggalkan pembayaran tanpa asal.
    $tolak = $this->deleteJson('/api/v1/saldo/'.$sudah->id, [], kepalaSaldo());
    $tolak->assertStatus(422);
    expect($tolak->json('pesan'))->toContain('OT-SUDAH');
    expect(SaldoPelanggan::find($sudah->id))->not->toBeNull();
});

// ======================= MEMAKAINYA =======================

it('memakai titipan sebanyak yang muat ketika nominalnya tidak disebut', function () {
    // Tagihan 5 × 1.000.000 = 5.000.000; DP 1.500.000 sudah masuk → sisa
    // 3.500.000. Titipannya 2.000.000, jadi seluruhnya muat.
    $daftar = pendaftaranSaldo(dibayar: 1500000);
    titipan(2000000);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [], kepalaSaldo());

    $balas->assertStatus(201);
    expect($balas->json('data.terpakai'))->toBe(2000000);
    expect($balas->json('data.sisa_saldo'))->toBe(0);
    expect($balas->json('data.tagihan.sisa'))->toBe(1500000);

    // Barisnya ditulis sebagai pembayaran supaya seluruh hitungan uang yang
    // sudah ada memperhitungkannya tanpa rumus kedua.
    $bayar = KonfirmasiPembayaran::where('kode', $daftar->kode)->where('jenis', 'saldo')->first();
    expect($bayar)->not->toBeNull();
    expect($bayar->kanal)->toBe('saldo');
    expect($bayar->status)->toBe('diterima');
    // Kanalnya BUKAN transfer: tidak ada uang yang berpindah rekening hari
    // itu, dan labelnya tidak boleh menyuruh admin mencari mutasi.
    expect($bayar->kanal_label)->toBe('Titipan Saldo');
});

it('tidak pernah memakai lebih besar daripada sisa tagihan walau titipannya banyak', function () {
    // Lingkaran yang ditutup di sini: titipan yang masuk melampaui tagihan
    // melahirkan kelebihan bayar baru — persis keadaan yang membuat tabel
    // saldo ada.
    $daftar = pendaftaranSaldo(dibayar: 4500000);
    titipan(3000000);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [], kepalaSaldo());

    $balas->assertStatus(201);
    expect($balas->json('data.terpakai'))->toBe(500000);
    expect($balas->json('data.tagihan.sisa'))->toBe(0);
    expect($balas->json('data.tagihan.lunas'))->toBeTrue();
    expect($balas->json('data.sisa_saldo'))->toBe(2500000);
});

it('memakai titipan tertua lebih dulu dan membuat sisanya jadi baris baru', function () {
    $daftar = pendaftaranSaldo();
    $tua = titipan(400000, ['asal_kode' => 'OT-TUA']);
    $muda = titipan(1000000, ['asal_kode' => 'OT-MUDA']);

    $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [
        'nominal' => 900000,
    ], kepalaSaldo())->assertStatus(201);

    // Satu baris titipan tidak pernah dipakai separuh: itu doktrin tabelnya.
    // Keduanya DITUTUP UTUH, lalu sisa 500.000 berdiri sebagai baris baru —
    // mengubah nominal baris lama menghapus jejak berapa yang semula
    // dititipkan, dan justru angka itu yang dipersoalkan pelanggan.
    expect($tua->fresh()->terpakai_kode)->toBe($daftar->kode);
    expect($tua->fresh()->nominal)->toBe(400000);
    expect($muda->fresh()->terpakai_kode)->toBe($daftar->kode);
    expect($muda->fresh()->nominal)->toBe(1000000);

    $sisa = SaldoPelanggan::whereNull('terpakai_pada')->get();
    expect($sisa)->toHaveCount(1);
    expect($sisa->first()->nominal)->toBe(500000);
    // Asalnya tetap pesanan yang melahirkan uangnya, bukan yang memakainya.
    expect($sisa->first()->asal_kode)->toBe('OT-MUDA');
    expect($sisa->first()->alasan)->toContain($daftar->kode);
});

it('menolak nominal yang melebihi titipan yang tersedia', function () {
    $daftar = pendaftaranSaldo();
    titipan(300000);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [
        'nominal' => 1000000,
    ], kepalaSaldo());

    $balas->assertStatus(422);
    expect($balas->json('message'))->toContain('Rp 300.000');
    // Tidak ada satu pun baris yang tersentuh: penolakan tidak boleh
    // menyisakan separuh pekerjaan.
    expect(SaldoPelanggan::whereNull('terpakai_pada')->sum('nominal'))->toBe(300000);
    expect(KonfirmasiPembayaran::where('kode', $daftar->kode)->count())->toBe(0);
});

it('menolak nominal yang melebihi sisa tagihan dan menyebut angkanya', function () {
    $daftar = pendaftaranSaldo(dibayar: 4800000);
    titipan(2000000);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [
        'nominal' => 500000,
    ], kepalaSaldo());

    $balas->assertStatus(422);
    expect($balas->json('message'))->toContain('Rp 200.000');
});

it('menolak memakai titipan pada pesanan yang sudah lunas atau dibatalkan', function () {
    titipan(2000000);

    $lunas = pendaftaranSaldo(dibayar: 5000000);
    $this->postJson('/api/v1/pendaftaran/'.$lunas->id.'/pakai-saldo', [], kepalaSaldo())
        ->assertStatus(422);

    $batal = pendaftaranSaldo(['status' => 'batal']);
    $balas = $this->postJson('/api/v1/pendaftaran/'.$batal->id.'/pakai-saldo', [], kepalaSaldo());
    $balas->assertStatus(422);
    expect($balas->json('message'))->toContain('dibatalkan');
});

it('menolak kalau pemesannya tidak punya titipan sama sekali', function () {
    $daftar = pendaftaranSaldo();

    // Titipan milik nomor lain tidak pernah terbaca sebagai milik pemesan ini.
    titipan(2000000, ['whatsapp' => '089999999999', 'nama' => 'Pak Budi']);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [], kepalaSaldo());

    $balas->assertStatus(422);
    expect($balas->json('message'))->toContain('Tidak ada titipan');
});

it('menemukan titipan walau nomor pemesan ditulis dengan ejaan berbeda', function () {
    // Orang yang sama menulis nomornya "0812...", "+62812...". Tanpa
    // penyeragaman, titipan yang dititipkan lewat satu ejaan tidak akan
    // pernah ditemukan lewat ejaan yang lain.
    $daftar = pendaftaranSaldo(['whatsapp' => '+62 812-3456-7890']);
    titipan(1000000, ['whatsapp' => '081234567890']);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [], kepalaSaldo());

    $balas->assertStatus(201);
    expect($balas->json('data.terpakai'))->toBe(1000000);
});

it('memajukan status pesanan seperti pembayaran lain yang diterima', function () {
    $daftar = pendaftaranSaldo();
    titipan(5000000);

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/pakai-saldo', [], kepalaSaldo());

    $balas->assertStatus(201);
    // Uang dari titipan bukan uang setengah: ia sudah ada di kas kantor sejak
    // pesanan sebelumnya.
    expect($balas->json('data.status_pendaftaran'))->toBe('lunas');
    expect($balas->json('pesan'))->toContain('Status pesanan');
});

// ======================= DI LAYAR DETAIL =======================

it('mengirim titipan pemesan di detail pendaftaran, walau nol', function () {
    $kosong = pendaftaranSaldo(['whatsapp' => '089999999999']);
    $balas = $this->getJson('/api/v1/pendaftaran/'.$kosong->id, kepalaSaldo());

    $balas->assertOk();
    // Dikirim walau nol: null memaksa layar menerka antara "tidak punya
    // titipan" dan "belum tahu".
    expect($balas->json('data.saldo_pemesan.nominal'))->toBe(0);
    expect($balas->json('data.saldo_pemesan.bisa_dipakai'))->toBe(0);
});

it('menyebut berapa titipan yang BISA dipakai, bukan berapa yang dimiliki', function () {
    // Titipan 5 juta pada pesanan yang sisanya 200 ribu cuma bisa dipakai
    // 200 ribu. Tombol yang menawarkan angka pertama akan ditolak server, dan
    // admin yang ditolak tanpa sebab yang terlihat berhenti memercayainya.
    $daftar = pendaftaranSaldo(dibayar: 4800000);
    titipan(5000000);

    $balas = $this->getJson('/api/v1/pendaftaran/'.$daftar->id, kepalaSaldo());

    expect($balas->json('data.saldo_pemesan.nominal'))->toBe(5000000);
    expect($balas->json('data.saldo_pemesan.bisa_dipakai'))->toBe(200000);
    expect($balas->json('data.saldo_pemesan.bisa_dipakai_teks'))->toBe('Rp 200.000');
    expect($balas->json('data.saldo_pemesan.jumlah'))->toBe(1);
});

it('tidak menawarkan titipan untuk dipakai pada pesanan yang sudah lunas', function () {
    $daftar = pendaftaranSaldo(dibayar: 5000000);
    titipan(5000000);

    $balas = $this->getJson('/api/v1/pendaftaran/'.$daftar->id, kepalaSaldo());

    expect($balas->json('data.saldo_pemesan.nominal'))->toBe(5000000);
    expect($balas->json('data.saldo_pemesan.bisa_dipakai'))->toBe(0);
});

// ======================= ARITMETIKA LANGSUNG =======================

it('tidak membuat baris sisa ketika titipannya terpakai pas', function () {
    $daftar = pendaftaranSaldo();
    titipan(1000000);

    PakaiSaldo::untuk($daftar, 1000000, 'admin uji');

    // Pas berarti pas: baris sisa senilai nol akan muncul di daftar sebagai
    // janji kepada pelanggan untuk uang yang tidak ada.
    expect(SaldoPelanggan::count())->toBe(1);
    expect(SaldoPelanggan::whereNull('terpakai_pada')->count())->toBe(0);
});
