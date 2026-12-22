<?php

use App\Models\OpenTrip\PembayaranDoku;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\TagihanDokuHidup;
use Illuminate\Support\Facades\Http;

/**
 * Tagihan DOKU yang masih hidup ikut terbawa saat pendaftarannya dibuka.
 *
 * Lahir dari kehilangan yang nyata: tautan Bantu Bayar di lemon hanya ada di
 * layar yang membuatnya. Menyegarkan halaman membuangnya, dan admin yang tidak
 * menemukannya lagi menekan "Buatkan Tagihan" sekali lagi — padahal tautannya
 * hidup dan sudah terkirim ke pelanggan. Kalau jenis atau channel-nya tidak
 * sama persis dengan yang tadi, yang lahir tagihan KEDUA yang juga bisa
 * dibayar.
 *
 * Yang dijaga di sini bukan cuma "ada kuncinya", melainkan SIAPA pemiliknya:
 * tagihan yang bocor ke pendaftaran lain pernah benar-benar tampil di layar,
 * dan yang melihatnya menagih orang yang salah dengan nominal orang lain.
 */
/*
 | Nama pembantunya berakhiran DokuHidup, bukan sekadar "Tagihan".
 |
 | Fungsi yang ditulis di berkas uji Pest masuk ke ruang nama GLOBAL, jadi dua
 | berkas yang memakai nama yang sama membuat SELURUH suite mati dengan
 | "Cannot redeclare function" — bukan satu uji yang merah, melainkan tidak
 | ada uji yang jalan sama sekali. kepalaTagihan() sudah dipakai
 | DaftarTagihanTest, dan tabrakannya hanya ketahuan saat seluruh suite
 | dijalankan sekaligus.
 */
function kepalaDokuHidup(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-tagihan');

    return ['X-Orcha-Key' => 'kunci-uji-tagihan', 'Accept' => 'application/json'];
}

function pesananTagihan(string $nama = 'Bu Sri'): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'nama' => $nama, 'whatsapp' => '081234567890', 'email' => 'sri@contoh.test',
        'jumlah_peserta' => 4, 'harga_jual' => 2000000, 'nama_paket' => 'Open Trip Bromo',
        'tanggal_berangkat' => now()->addMonth()->toDateString(), 'status' => 'baru',
    ])->fresh();
}

/** Satu baris tagihan, yang bagian pentingnya bisa ditimpa per uji. */
function tagihanDoku(PendaftaranOpenTrip $pesanan, array $timpa = []): PembayaranDoku
{
    return PembayaranDoku::create(array_merge([
        'invoice' => PembayaranDoku::nomorInvoice($pesanan->kode, 'dp'),
        'kode' => $pesanan->kode,
        'jenis' => 'dp',
        'nominal_pokok' => 2000000,
        'kode_unik' => 913,
        'nominal' => 2000913,
        'status' => 'menunggu',
        'metode' => 'QRIS',
        'url' => 'https://sandbox.doku.com/checkout/link/hidup',
        'kedaluwarsa_pada' => now()->addMinutes(25),
    ], $timpa));
}

beforeEach(function () {
    config()->set('doku.aktif', true);
});

test('tagihan yang masih hidup ikut terbawa, lengkap dengan angka dan tenggatnya', function () {
    $pesanan = pesananTagihan();
    tagihanDoku($pesanan);

    $jawab = $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk();

    // Seluruh angka yang dibacakan admin lewat telepon ada di sini. Nominal
    // tanpa pokok dan kode uniknya membuat "kenapa 2.000.913" tidak bisa
    // dijawab, dan yang dilakukan orang yang tidak bisa menjawabnya adalah
    // membulatkan — transfer yang dibulatkan tidak dikenali sistem.
    $jawab->assertJsonPath('data.tagihan_doku.url', 'https://sandbox.doku.com/checkout/link/hidup')
        ->assertJsonPath('data.tagihan_doku.nominal', 2000913)
        ->assertJsonPath('data.tagihan_doku.nominal_teks', 'Rp 2.000.913')
        ->assertJsonPath('data.tagihan_doku.nominal_pokok', 2000000)
        ->assertJsonPath('data.tagihan_doku.kode_unik', 913)
        ->assertJsonPath('data.tagihan_doku.jenis', 'dp')
        ->assertJsonPath('data.tagihan_doku.metode', 'QRIS')
        ->assertJsonPath('data.tagihan_doku.metode_label', 'QRIS (semua e-wallet & m-banking)');

    expect($jawab->json('data.tagihan_doku.kedaluwarsa_pada'))->not->toBeNull();
});

test('tagihan pendaftaran LAIN tidak pernah ikut — yang pernah tampil di layar orang lain', function () {
    $punyaSri = pesananTagihan('Bu Sri');
    $punyaBudi = pesananTagihan('Pak Budi');

    tagihanDoku($punyaSri, ['url' => 'https://sandbox.doku.com/checkout/link/milik-sri']);

    /*
     | Dua arah diperiksa, bukan satu.
     |
     | Memeriksa hanya bahwa Budi tidak menerima tautan Sri membiarkan satu
     | kemungkinan lolos: kunci yang selalu null untuk semua orang. Ia lulus
     | uji kebocoran dengan sempurna sambil membuat seluruh fitur ini tidak
     | ada. Jadi yang ditegaskan keduanya — Sri menerima miliknya, Budi tidak
     | menerima apa pun.
     */
    $this->getJson("/api/v1/pendaftaran/{$punyaSri->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku.url', 'https://sandbox.doku.com/checkout/link/milik-sri');

    $this->getJson("/api/v1/pendaftaran/{$punyaBudi->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku', null);
});

test('yang jamnya sudah lewat tidak disodorkan sebagai tautan siap kirim', function () {
    $pesanan = pesananTagihan();

    // Statusnya MASIH "menunggu" — dan itu memang yang terjadi di produksi:
    // status baru berubah kalau DOKU mengirim notifikasi kedaluwarsa, dan
    // notifikasi itu punya sakelarnya sendiri di dashboard DOKU yang bisa mati
    // tanpa ada yang menyadarinya. Jamnya sendiri selalu benar.
    tagihanDoku($pesanan, ['kedaluwarsa_pada' => now()->subMinute()]);

    $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku', null);
});

test('baris tanpa URL tidak ikut — sisa panggilan DOKU yang gagal di tengah', function () {
    $pesanan = pesananTagihan();

    // MulaiPembayaranDoku menulis barisnya SEBELUM memanggil DOKU, supaya
    // halaman bayar tidak pernah hidup tanpa catatan di sini. Sisanya berupa
    // baris "menunggu" tanpa URL, dan tidak ada apa pun yang bisa dikirim
    // darinya — menampilkannya berarti menyodorkan tombol "Kirim ke
    // Pelanggan" yang mengirim tautan kosong.
    tagihanDoku($pesanan, ['url' => null]);

    $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku', null);
});

test('yang sudah dibayar atau batal tidak ikut', function () {
    $pesanan = pesananTagihan();
    tagihanDoku($pesanan, ['status' => 'berhasil']);

    $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku', null);
});

test('dari dua yang hidup, yang dipulangkan yang terbaru', function () {
    $pesanan = pesananTagihan();

    tagihanDoku($pesanan, [
        'invoice' => 'LAMA-DP-AAAA',
        'url' => 'https://sandbox.doku.com/checkout/link/lama',
    ]);
    tagihanDoku($pesanan, [
        'invoice' => 'BARU-PL-BBBB',
        'jenis' => 'pelunasan',
        'url' => 'https://sandbox.doku.com/checkout/link/baru',
    ]);

    // Yang terakhir dibuat itulah yang baru saja disebutkan admin ke
    // pelanggan lewat WhatsApp. Memulangkan yang lebih tua berarti layar
    // menyodorkan tautan yang percakapannya sudah berlalu.
    $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku.url', 'https://sandbox.doku.com/checkout/link/baru')
        ->assertJsonPath('data.tagihan_doku.jenis', 'pelunasan');
});

test('channel kosong tetap sah: labelnya null, bukan tebakan', function () {
    $pesanan = pesananTagihan();
    tagihanDoku($pesanan, ['metode' => null]);

    // Pelanggan yang menjawab "terserah" dibuatkan halaman DOKU biasa dengan
    // seluruh channel aktif. Mengarang label untuknya ("Semua channel") berarti
    // layar menyebut sesuatu yang bukan pilihan siapa pun.
    $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku.metode', null)
        ->assertJsonPath('data.tagihan_doku.metode_label', null);
});

test('bentuk tagihan yang dibuka lagi SAMA PERSIS dengan yang baru dibuat', function () {
    /*
     | Penjaga anti-simpang, dan ini yang paling mudah hilang diam-diam.
     |
     | Panel hasil di lemon digambar dari dua sumber: jawaban POST /bayar-doku
     | dan kunci tagihan_doku di sini. Keduanya menggambar panel yang SAMA.
     | Satu kunci yang ada di sini tapi tidak di sana membuat satu petak di
     | layar berubah jadi tanda pisah — hanya pada tagihan yang dibuka lagi,
     | hanya setengah jam, dan tanpa galat di mana pun.
     */
    Http::fake([
        'api-sandbox.doku.com/*' => Http::response([
            'response' => ['payment' => [
                'url' => 'https://sandbox.doku.com/checkout/link/baru',
                'token_id' => 'token-uji',
                'expired_date' => '20261231120000',
            ]],
        ], 200),
    ]);
    config()->set('doku.lingkungan', 'sandbox');
    config()->set('doku.client_id', 'BRN-0227-UJI');
    config()->set('doku.secret_key', 'SK-UJI-RAHASIA');

    $pesanan = pesananTagihan();

    $dibuat = $this->postJson("/api/v1/pendaftaran/{$pesanan->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'QRIS'], kepalaDokuHidup())
        ->assertCreated()
        ->json('data');

    $dibukaLagi = $this->getJson("/api/v1/pendaftaran/{$pesanan->id}", kepalaDokuHidup())
        ->assertOk()
        ->json('data.tagihan_doku');

    expect(array_keys($dibukaLagi))->toBe(array_keys($dibuat));
    expect($dibukaLagi)->toBe($dibuat);
});

test('ringkas() membaca channel dari BARISNYA, bukan dari permintaan', function () {
    $pesanan = pesananTagihan();
    $bayar = tagihanDoku($pesanan, ['metode' => 'VIRTUAL_ACCOUNT_BCA']);

    /*
     | Bedanya kelihatan tepat saat tagihan DIPAKAI ULANG.
     |
     | Admin membuatkan tautan BCA, lalu menekan tombolnya lagi tanpa memilih
     | channel. MulaiPembayaranDoku memulangkan baris BCA yang tadi — dan
     | label yang dibaca dari permintaan (yang kosong) akan menyebut "biar
     | pelanggan yang memilih" untuk halaman yang sebenarnya langsung menuju
     | VA BCA. Yang tersimpan di baris itulah yang dilihat pelanggan.
     */
    expect(TagihanDokuHidup::ringkas($bayar)['metode_label'])->toBe('Virtual Account BCA');
});

/*
 |--------------------------------------------------------------------------
 | Sewa kendaraan: kunci yang sama, kehilangan yang sama
 |--------------------------------------------------------------------------
 |
 | Sampai 22 Des 2026 tagihan_doku HANYA ada di pendaftaran trip, dan sewa
 | membayarnya mahal. Terekam di basis data pada hari itu: satu penyewaan,
 | dua baris PembayaranDoku dalam 48 detik. Yang pertama mati di tengah
 | panggilan DOKU (url kosong), yang kedua BERHASIL lengkap dengan url — tapi
 | prosesnya tetap melewati batas waktu, jadi lemon menampilkan "Gagal. Server
 | Orcha tidak bisa dihubungi. Data belum tersimpan."
 |
 | Pesan itu salah dua kali: datanya tersimpan, dan halaman bayarnya hidup.
 | Admin tidak punya satu pun cara melihatnya, karena layar sewa tidak pernah
 | menerima kunci ini.
 */

/** Satu penyewaan, cukup untuk dibuka lewat GET /penyewaan/{id}. */
function sewaDokuHidup(string $nama = 'Bu Sari'): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create([
        'nama' => $nama,
        'whatsapp' => '081234567890',
        'nama_kendaraan' => 'Avanza',
        'transmisi' => 'Manual',
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2026-06-10',
        'tanggal_selesai' => '2026-06-12',
        'jam_mulai' => '08:00',
        'dengan_sopir' => false,
        'luar_kota' => false,
        'estimasi_biaya' => 500_000,
        'status' => 'baru',
    ])->fresh();
}

test('tagihan sewa yang masih hidup ikut terbawa saat penyewaannya dibuka', function () {
    $sewa = sewaDokuHidup();

    PembayaranDoku::create([
        'invoice' => PembayaranDoku::nomorInvoice($sewa->kode, 'dp'),
        'kode' => $sewa->kode,
        'jenis' => 'dp',
        'nominal_pokok' => 150_000,
        'kode_unik' => 417,
        'nominal' => 150_417,
        'status' => 'menunggu',
        'metode' => 'QRIS',
        'url' => 'https://sandbox.doku.com/checkout/link/sewa-hidup',
        'kedaluwarsa_pada' => now()->addMinutes(25),
    ]);

    $jawab = $this->getJson("/api/v1/penyewaan/{$sewa->id}", kepalaDokuHidup())->assertOk();

    // Seluruh angka yang dibacakan admin lewat telepon. Nominal tanpa pokok
    // dan kode uniknya membuat "kenapa 150.417" tidak bisa dijawab, dan yang
    // dilakukan orang yang tidak bisa menjawabnya adalah membulatkan.
    $jawab->assertJsonPath('data.tagihan_doku.url', 'https://sandbox.doku.com/checkout/link/sewa-hidup')
        ->assertJsonPath('data.tagihan_doku.nominal', 150_417)
        ->assertJsonPath('data.tagihan_doku.nominal_teks', 'Rp 150.417')
        ->assertJsonPath('data.tagihan_doku.nominal_pokok', 150_000)
        ->assertJsonPath('data.tagihan_doku.kode_unik', 417)
        ->assertJsonPath('data.tagihan_doku.jenis', 'dp')
        ->assertJsonPath('data.tagihan_doku.metode', 'QRIS');

    expect($jawab->json('data.tagihan_doku.kedaluwarsa_pada'))->not->toBeNull();
});

test('baris tanpa url TIDAK disodorkan sebagai tautan siap kirim', function () {
    /*
     | Persis baris yang tertinggal pada 22 Des 2026 pukul 20:41:22.
     |
     | MulaiPembayaranDoku menulis barisnya SEBELUM memanggil DOKU — disengaja,
     | supaya panggilan yang berhasil tapi tidak sempat tersimpan tidak
     | menghasilkan halaman bayar hidup tanpa catatan. Sisanya baris "menunggu"
     | tanpa url: tidak ada uang yang bisa masuk lewatnya, dan tidak ada yang
     | bisa dikirim darinya. Menampilkannya berarti menyodorkan tombol "Kirim
     | ke Pelanggan" yang mengirim tautan kosong.
     */
    $sewa = sewaDokuHidup();

    PembayaranDoku::create([
        'invoice' => PembayaranDoku::nomorInvoice($sewa->kode, 'dp'),
        'kode' => $sewa->kode,
        'jenis' => 'dp',
        'nominal_pokok' => 150_000,
        'kode_unik' => 417,
        'nominal' => 150_417,
        'status' => 'menunggu',
        'metode' => 'QRIS',
        'url' => null,
        'kedaluwarsa_pada' => now()->addMinutes(25),
    ]);

    $this->getJson("/api/v1/penyewaan/{$sewa->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku', null);
});

test('tagihan penyewaan LAIN tidak pernah ikut', function () {
    /*
     | Tagihan yang bocor ke pesanan lain pernah benar-benar tampil di layar
     | pada sisi pendaftaran, dan yang melihatnya menagih orang yang salah
     | dengan nominal orang lain. Diperiksa DUA arah: yang punya melihat
     | punyanya, yang bukan punya tidak melihat apa pun.
     */
    $punyaSari = sewaDokuHidup('Bu Sari');
    $punyaBudi = sewaDokuHidup('Pak Budi');

    PembayaranDoku::create([
        'invoice' => PembayaranDoku::nomorInvoice($punyaSari->kode, 'dp'),
        'kode' => $punyaSari->kode,
        'jenis' => 'dp',
        'nominal_pokok' => 150_000,
        'kode_unik' => 417,
        'nominal' => 150_417,
        'status' => 'menunggu',
        'metode' => 'QRIS',
        'url' => 'https://sandbox.doku.com/checkout/link/milik-sari',
        'kedaluwarsa_pada' => now()->addMinutes(25),
    ]);

    $this->getJson("/api/v1/penyewaan/{$punyaSari->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku.url', 'https://sandbox.doku.com/checkout/link/milik-sari');

    $this->getJson("/api/v1/penyewaan/{$punyaBudi->id}", kepalaDokuHidup())
        ->assertOk()
        ->assertJsonPath('data.tagihan_doku', null);
});
