<?php

/*
| Pelanggan DIKABARI tentang titipannya: dicatat, dipakai, dikembalikan.
|
| Sampai 28 Desember 2026 ia tidak pernah diberi tahu sama sekali. Uangnya
| tercatat rapi di tabel, terlihat oleh admin, dan sama sekali tidak ada
| dalam ingatan orang yang uangnya.
|
| Akibatnya selalu satu arah merugikannya: ia menyetor ULANG penuh untuk
| perjalanan berikutnya sementara titipannya menggantung, dan satu-satunya
| yang bisa mengingatkannya adalah admin yang kebetulan menanganinya waktu
| itu. Begitu admin itu libur, uang itu hilang dari ingatan organisasi —
| yang tersisa cuma baris di basis data yang tidak pernah ditagih siapa pun.
|
| Yang dijaga di sini:
|   - suratnya benar-benar terkirim pada ketiga saat itu,
|   - alamatnya diturunkan dari pesanan ASALNYA (tabel titipan tidak punya
|     kolom email, dan tidak boleh punya),
|   - tidak adanya email bukan galat — suratnya cuma tidak dikirim,
|   - server surat yang mati TIDAK PERNAH menggagalkan pencatatan uang.
*/

use App\Mail\PemberitahuanFormulir;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\KabarTitipan;
use App\Support\PakaiSaldo;
use Illuminate\Support\Facades\Mail;

function ktpKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-kabar-titipan');
    config()->set('orcha.api.ip_diizinkan', []);
    // Kotak kantor dihidupkan: tanpa alamat ini surat kantor memang
    // dimatikan, dan uji yang menghitung surat akan selalu kurang satu.
    config()->set('orcha.email_pemberitahuan', 'halo@orcha.test');

    return ['X-Orcha-Key' => 'kunci-uji-kabar-titipan', 'Accept' => 'application/json'];
}

/** Pesanan asal yang MELAHIRKAN uangnya — di situlah alamat emailnya. */
function ktpPesanan(?string $email = 'eva@contoh.test', string $kode = 'OT-2412-ABCDEF'): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'kode' => $kode, 'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'email' => $email, 'jumlah_peserta' => 2, 'total_harga' => 2_000_000,
        'status_pendaftaran' => 'dikonfirmasi',
    ]);
}

/**
 * Semua subjek surat yang terkirim, digabung jadi satu teks.
 *
 * Digabung, bukan dikembalikan sebagai larik: `toContain` pada LARIK mencari
 * elemen yang persis sama, sedangkan subjek sungguhan berawalan
 * "Orcha Journey — " dan berakhiran kode pesanannya. Larik membuat penjaga
 * ini merah atas surat yang sebenarnya terkirim dengan benar.
 */
function ktpSubjek(): string
{
    /*
     | Mail::sent(), BUKAN Mail::assertSent().
     |
     | assertSent GAGAL SENDIRI ketika tidak ada surat sama sekali — jadi
     | penjaga yang justru hendak membuktikan "tidak ada surat pelanggan"
     | merah karena alat ukurnya, bukan karena yang diukur. Sudah menggigit
     | di repo ini sebelumnya.
     */
    return Mail::sent(PemberitahuanFormulir::class)
        ->map(fn ($surat) => $surat->envelope()->subject)
        ->implode("\n");
}

/** Isi semua surat yang terkirim, digabung. Kosong kalau tidak ada. */
function ktpIsi(): string
{
    return Mail::sent(PemberitahuanFormulir::class)
        ->map(fn ($surat) => $surat->render())
        ->implode("\n");
}

beforeEach(fn () => Mail::fake());

test('titipan yang dicatat mengabari pemiliknya, lewat alamat di pesanan asalnya', function () {
    ktpPesanan();

    $this->postJson('/api/v1/saldo', [
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva', 'nominal' => 750_000,
        'asal_kode' => 'OT-2412-ABCDEF', 'alasan' => 'Peserta berkurang 1 setelah DP masuk',
    ], ktpKepala())->assertStatus(201);

    // Dua surat: satu ke kotak kantor, satu ke pelanggannya.
    Mail::assertSentCount(2);

    expect(ktpSubjek())->toContain('Uang Anda Kami Simpan Sebagai Titipan');
});

test('alamatnya DARI PESANAN, bukan dari baris titipan — yang memang tidak punya kolom email', function () {
    /*
     | Penjaga rancangan, bukan penjaga perilaku semata. Tabel titipan sengaja
     | cuma memegang nomor WhatsApp sebagai kunci; menambah kolom email
     | berarti ada DUA tempat yang bisa berbeda untuk alamat orang yang sama,
     | dan yang dipakai mengirim akan jadi yang mana saja yang kebetulan
     | diingat penulis kode berikutnya.
     */
    expect(SaldoPelanggan::make()->getFillable())->not->toContain('email');

    ktpPesanan('bendahara@kantor.test');

    $saldo = SaldoPelanggan::create([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'nominal' => 500_000, 'asal_kode' => 'OT-2412-ABCDEF',
    ]);

    expect(KabarTitipan::emailDari($saldo->asal_kode))->toBe('bendahara@kantor.test');
});

test('pemesan tanpa email tidak menggagalkan apa pun — suratnya cuma tidak dikirim', function () {
    /*
     | Borangnya tidak mewajibkan email, dan banyak pemesan memang tidak
     | meninggalkannya. Surat ini TAMBAHAN, bukan pengganti WhatsApp.
     */
    ktpPesanan(null);

    $this->postJson('/api/v1/saldo', [
        'whatsapp' => '081234567890', 'nominal' => 750_000,
        'asal_kode' => 'OT-2412-ABCDEF',
    ], ktpKepala())->assertStatus(201);

    // Barisnya tetap tercatat.
    expect(SaldoPelanggan::query()->count())->toBe(1);

    // Dan yang terkirim cuma surat kantor, bukan surat pelanggan.
    expect(ktpSubjek())->not->toContain('Uang Anda Kami Simpan Sebagai Titipan');
});

test('titipan yang DIPAKAI mengabari pemiliknya, lengkap dengan sisanya', function () {
    /*
     | Tanpa surat ini, yang dilihat pelanggan cuma tagihan yang angkanya
     | lebih kecil daripada yang ia ingat — dan pertanyaan "kenapa segini?"
     | yang masuk ke WhatsApp admin adalah pertanyaan yang seharusnya tidak
     | perlu ditanyakan.
     */
    ktpKepala();

    /*
     | Pesanannya SEWA, bukan pendaftaran trip, dan itu bukan kesewenangan:
     | TagihanPesanan tidak bisa menghitung pendaftaran yang dibuat telanjang
     | di uji (ia berangkat dari paketnya), sedangkan penyewaan memegang
     | total_tagihan-nya sendiri. Yang diuji di sini kabarnya, bukan cara
     | tagihan dihitung — jadi dipakai pesanan yang bisa berdiri sendiri.
     */
    $mobil = Car::create([
        'name' => 'Hiace Kabar', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 1_000_000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 15, 'is_available' => true,
    ]);

    $pesanan = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890', 'email' => 'eva@contoh.test',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-01-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-12', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 2_000_000, 'total_tagihan' => 2_000_000,
        'status' => 'dikonfirmasi',
    ]);

    SaldoPelanggan::create([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'nominal' => 1_500_000, 'asal_kode' => 'OT-1011-LAMA00',
    ]);

    PakaiSaldo::untuk($pesanan->fresh(), 500_000, 'admin uji');

    expect(ktpSubjek())->toContain('Titipan Anda Sudah Dipakai');
});

test('titipan yang DIKEMBALIKAN mengabari pemiliknya, dan langkahnya beda untuk tunai', function () {
    /*
     | Dua langkah yang BERBEDA, bukan satu kalimat yang diperlunak. Pada
     | transfer penerimanya harus MEMERIKSA mutasi dan mengadu kalau tidak
     | masuk; pada tunai tidak ada mutasi yang akan pernah muncul, dan
     | menyuruhnya memeriksa rekening membuatnya menunggu selamanya.
     */
    ktpPesanan();

    $saldo = SaldoPelanggan::create([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'nominal' => 800_000, 'asal_kode' => 'OT-2412-ABCDEF',
    ]);

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", [
        'cara' => 'transfer', 'bank' => 'BCA',
        'nomor_rekening' => '1234567890', 'atas_nama' => 'Eva Rahmawati',
    ], ktpKepala())->assertOk();

    expect(ktpSubjek())->toContain('Titipan Anda Sudah Kami Kembalikan');

    expect(ktpIsi())->toContain('periksa mutasi rekening')
        ->not->toContain('tidak akan ada mutasi masuk');
});

test('pengembalian TUNAI tidak menyuruh pelanggan memeriksa rekening', function () {
    ktpPesanan();

    $saldo = SaldoPelanggan::create([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'nominal' => 800_000, 'asal_kode' => 'OT-2412-ABCDEF',
    ]);

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan",
        ['cara' => 'tunai'], ktpKepala())->assertOk();

    expect(ktpIsi())->toContain('tidak akan ada mutasi masuk')
        ->not->toContain('periksa mutasi rekening');
});

test('server surat yang mati TIDAK menggagalkan pencatatan uangnya', function () {
    /*
     | Aturan paling keras di seluruh berkas ini, dan ia sudah jadi aturan
     | KirimPemberitahuan sejak awal: uang yang sudah berpindah tidak boleh
     | batal tercatat hanya karena server surat sedang mati. Yang terjadi
     | kalau dilanggar: admin menekan tombolnya lagi, dan pengembaliannya
     | tercatat dua kali.
     */
    ktpPesanan();

    Mail::shouldReceive('to')->andThrow(new RuntimeException('server surat mati'));

    $saldo = SaldoPelanggan::create([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'nominal' => 800_000, 'asal_kode' => 'OT-2412-ABCDEF',
    ]);

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", [
        'cara' => 'transfer', 'bank' => 'BCA',
        'nomor_rekening' => '1234567890', 'atas_nama' => 'Eva Rahmawati',
    ], ktpKepala())->assertOk();

    expect($saldo->fresh()->dikembalikan_pada)->not->toBeNull();
});

test('titipan nol tidak melahirkan surat apa pun', function () {
    // Surat yang mengabarkan titipan Rp 0 cuma membingungkan penerimanya,
    // dan yang membaca dua surat membingungkan berhenti membaca yang ketiga.
    ktpKepala();
    ktpPesanan();

    $saldo = SaldoPelanggan::make([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'asal_kode' => 'OT-2412-ABCDEF',
    ]);
    $saldo->nominal = 0;
    $saldo->save();

    KabarTitipan::dicatat($saldo);

    Mail::assertNothingSent();
});
