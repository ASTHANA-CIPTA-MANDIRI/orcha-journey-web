<?php

use App\Models\JejakAudit;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\SuratTagihan;

/**
 * Surat tagihan SEWA KENDARAAN — jalur yang sampai 25 Des 2026 tidak ada.
 *
 * Dilaporkan pemilik proyek: "untuk sewa kendaraan untuk pdf tagihan belum
 * ada". Yang dipakai admin sebelumnya kwitansi sewa — berkas yang kepalanya
 * berbunyi "Estimasi biaya sewa" dan capnya "Belum Dibayar", tetapi yang
 * menerimanya membaca judulnya dan mengarsipkannya sebagai bukti pembayaran
 * untuk uang yang belum pernah masuk.
 *
 * Yang dijaga di sini terutama DUA hal yang membedakan sewa dari trip, dan
 * keduanya soal tanggal: sewa dilunasi saat unit diserahkan (bukan H-5), dan
 * tenggat uang mukanya tidak boleh melewati jam unit itu diambil.
 */
const KUNCI_TAGIHAN_SEWA = 'kunci-rahasia-tagihan-sewa';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_TAGIHAN_SEWA);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaTagihanSewa(): array
{
    return ['X-Orcha-Key' => KUNCI_TAGIHAN_SEWA, 'Accept' => 'application/json'];
}

function sewaTagihan(array $ubah = [], int $dibayar = 0): PenyewaanKendaraan
{
    $sewa = PenyewaanKendaraan::create(array_merge([
        'nama' => 'Budi Santoso', 'whatsapp' => '081234567890',
        'email' => 'budi@contoh.id', 'car_id' => 1,
        'nama_kendaraan' => 'Hiace Premio', 'transmisi' => 'Manual',
        'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => now()->addDays(20)->toDateString(),
        'jam_mulai' => '08:00', 'dengan_sopir' => true,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Pool Maguwo',
        'estimasi_biaya' => 3_000_000, 'status' => 'baru',
    ], $ubah));

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $sewa->kode, 'jenis' => 'dp', 'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Budi Santoso', 'status' => 'diterima',
        ]);
    }

    return $sewa->fresh();
}

// ======================= BERKASNYA =======================

test('suratnya terbit sebagai PDF, dengan nama berkas yang menyebut kodenya', function () {
    $sewa = sewaTagihan();

    $balasan = $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan", kepalaTagihanSewa());

    $balasan->assertOk();
    expect(substr($balasan->getContent(), 0, 5))->toBe('%PDF-');

    // Namanya dibedakan dari surat tagihan pendaftaran. Dua berkas bernama
    // sama di folder Unduhan yang sama membuat yang kedua bernama "(1)", dan
    // yang dilampirkan ke WhatsApp berikutnya bukan yang dimaksud.
    expect($balasan->headers->get('Content-Disposition'))
        ->toContain('SURAT-TAGIHAN-SEWA-'.strtoupper($sewa->kode));
});

test('jalurnya terkunci seperti jalur sewa lainnya', function () {
    // Surat ini memuat nama, WhatsApp, dan email penyewa. Tanpa kunci, siapa
    // pun yang menebak id bisa menarik data pribadi satu per satu.
    $sewa = sewaTagihan();

    $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan", ['Accept' => 'application/json'])
        ->assertStatus(401);
});

test('pengunduhannya tercatat di jejak audit berikut jenis dan nominalnya', function () {
    $sewa = sewaTagihan();

    $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan?jenis=sebagian&nominal=1500000", kepalaTagihanSewa())
        ->assertOk();

    $jejak = JejakAudit::query()->latest('id')->first();

    // Disebut SEWA di aksinya: jejak yang cuma berbunyi "unduh surat tagihan"
    // tidak bisa dipakai menjawab surat mana yang beredar saat ada dua angka
    // berbeda untuk satu pelanggan yang menyewa sekaligus ikut trip.
    expect($jejak?->aksi)->toContain('surat tagihan sewa')
        ->and($jejak?->kode)->toBe($sewa->kode);
});

// ======================= PENOLAKANNYA =======================

test('sewa yang dibatalkan tidak bisa ditagih', function () {
    /*
     | Berkas yang menagih uang yang tidak perlu dibayar bukan salah tulis:
     | ia membuat orang mentransfer. Dan uang yang masuk untuk pesanan batal
     | harus dikembalikan — pekerjaan yang tidak pernah selesai dalam sehari.
     */
    $sewa = sewaTagihan(['status' => 'batal']);

    $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan", kepalaTagihanSewa())
        ->assertStatus(422)
        ->assertSee('dibatalkan', false);
});

test('sewa yang sudah lunas tidak bisa ditagih', function () {
    $sewa = sewaTagihan([], dibayar: 3_000_000);

    $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan", kepalaTagihanSewa())
        ->assertStatus(422)
        ->assertSee('sudah lunas', false);
});

test('kalimat penolakannya menyebut SEWA, bukan pendaftaran', function () {
    /*
     | Kalimatnya sampai utuh ke admin lewat lemon. Admin yang menagih sewa
     | lalu membaca "Pendaftaran ini sudah lunas" akan memeriksa pendaftaran
     | yang tidak ada — perakitnya memang dipakai bersama, tapi yang membaca
     | pesannya tidak tahu itu dan tidak perlu tahu.
     */
    $sewa = sewaTagihan([], dibayar: 3_000_000);

    try {
        SuratTagihan::rakit($sewa->fresh());
        $this->fail('Seharusnya ditolak.');
    } catch (RuntimeException $galat) {
        expect($galat->getMessage())->toContain('Sewa ini')
            ->and($galat->getMessage())->not->toContain('Pendaftaran');
    }
});

test('nominal yang melebihi sisa ditolak, bukan dibulatkan diam-diam', function () {
    // Membulatkan ke sisa akan membuat surat yang nominalnya berbeda dari
    // yang diketik admin — dan yang menandatanganinya tidak membandingkan.
    $sewa = sewaTagihan([], dibayar: 1_000_000);   // sisa Rp 2.000.000

    $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan?jenis=sebagian&nominal=2500000", kepalaTagihanSewa())
        ->assertStatus(422)
        ->assertSee('lebih besar daripada sisa', false);
});

test('jenis sebagian tanpa nominal ditolak oleh validator', function () {
    $sewa = sewaTagihan();

    $this->get("/api/v1/penyewaan/{$sewa->id}/tagihan?jenis=sebagian", kepalaTagihanSewa())
        ->assertStatus(422);
});

// ======================= ANGKANYA =======================

test('tanpa jenis, yang ditagih adalah uang muka — dan persennya dari config', function () {
    $sewa = sewaTagihan();                       // Rp 3.000.000
    $persen = (int) config('orcha.pembayaran.dp_persen');

    $surat = SuratTagihan::rakit($sewa);

    expect($surat['jenis'])->toBe('dp')
        ->and($surat['nominal'])->toBe(3_000_000 * $persen / 100);
});

test('sesudah ada uang masuk, yang ditagih sisanya', function () {
    $sewa = sewaTagihan([], dibayar: 900_000);

    $surat = SuratTagihan::rakit($sewa->fresh());

    expect($surat['jenis'])->toBe('pelunasan')
        ->and($surat['nominal'])->toBe(2_100_000);
});

test('dendanya ikut tertagih, bukan cuma biaya sewanya', function () {
    /*
     | Penjaga uang, dan arah salahnya cuma satu: surat yang menagih biaya
     | sewa saja membuat denda keterlambatan tidak pernah ditagihkan ke
     | siapa pun. TagihanPesanan sudah memakai total_tagihan untuk sewa —
     | yang dijaga di sini adalah bahwa surat ini memang memakainya.
     */
    $sewa = sewaTagihan([
        'dikembalikan_pada' => now(),
        'denda_keterlambatan' => 200_000,
        'denda_lain' => 50_000,
    ]);

    $surat = SuratTagihan::rakit($sewa->fresh());

    expect($surat['rincian']['Total biaya'])->toBe('Rp 3.250.000');
});

// ======================= TANGGALNYA =======================

test('pelunasan sewa jatuh tempo saat unit diserahkan, BUKAN H-5', function () {
    /*
     | Aturannya sudah tertulis di config sejak lama dan dipakai halaman
     | ketentuan pembayaran, FAQ, dan kabar WhatsApp. Surat yang menyebut
     | "paling lambat H-5" untuk sewa menagih tanggal yang tidak ada di
     | kesepakatan mana pun — dan penyewa yang memercayainya menunda
     | transfer sampai lewat jam unit diambil.
     */
    $sewa = sewaTagihan([], dibayar: 900_000);

    $surat = SuratTagihan::rakit($sewa->fresh());

    expect($surat['tenggat'])->toBe(config('orcha.pembayaran.pelunasan_sewa_kendaraan'))
        ->and($surat['jumlah_label'])->toContain('saat unit diserahkan')
        ->and($surat['jumlah_label'])->not->toContain('H-');
});

test('tenggat uang muka tidak pernah melewati jam unit diambil', function () {
    /*
     | Sewa untuk besok pagi. Batas uang muka 24 jam jatuh SESUDAH unitnya
     | seharusnya diserahkan, dan surat yang menagih "paling lambat lusa"
     | membuat penyewa menjadwalkan transfernya sesudah ia mengambil kunci.
     | Yang menanggungnya petugas di loket, yang harus memilih antara
     | menahan unit atau melepas unit tanpa uang.
     */
    /*
     | Jamnya DIPATOK, dan itu bukan kerapian: tanpa patokan ini ujinya merah
     | setiap kali dijalankan antara tengah malam dan jam 07:00 — pada jam 00:21
     | batas 24 jam jatuh pukul 00:21 BESOK, yaitu SEBELUM unit diambil jam
     | 07:00, jadi kodenya benar mencetak tanggal batas dan ujinyalah yang
     | salah. Uji yang merah menurut jam berapa ia dijalankan mengajari orang
     | untuk mengabaikan merah.
     */
    $this->travelTo(now()->startOfDay()->addHours(10));

    $sewa = sewaTagihan([
        'tanggal_mulai' => now()->addDay()->toDateString(),
        'jam_mulai' => '07:00',
    ]);

    $surat = SuratTagihan::rakit($sewa);
    $batas = now()->addHours((int) config('orcha.pembayaran.dp_batas_jam'));

    expect($surat['tenggat'])
        ->toBe($sewa->jadwal_mulai->locale('id')->translatedFormat('j F Y, H:i'))
        ->and($surat['tenggat'])->not->toBe($batas->locale('id')->translatedFormat('j F Y'));
});

test('sewa yang jadwal mulainya sudah lewat menagih "segera", bukan tanggal kemarin', function () {
    // Tanggal kemarin di surat tagihan membuat orang menelepon untuk
    // menanyakan apakah suratnya salah cetak — dan jawabannya memang ya.
    $sewa = sewaTagihan([
        'tanggal_mulai' => now()->subDays(2)->toDateString(),
        'jam_mulai' => '08:00',
    ]);

    expect(SuratTagihan::rakit($sewa)['tenggat'])->toBe('segera');
});

// ======================= YANG TERCETAK =======================

test('rinciannya menyebut unit, layanan, dan jadwalnya — bukan paket dan peserta', function () {
    /*
     | Surat sewa yang memakai baris milik trip akan berbunyi "Paket: —" dan
     | "Jumlah peserta: 0 orang". Baris kosong di berkas yang menagih uang
     | terbaca sebagai data yang tidak sempat dicetak, dan yang menerimanya
     | menunda pembayaran sampai mendapat berkas yang lengkap.
     */
    $sewa = sewaTagihan();

    $rincian = SuratTagihan::rakit($sewa)['rincian'];

    expect($rincian)->toHaveKeys([
        'Ditagihkan kepada', 'WhatsApp', 'Email', 'Kendaraan', 'Layanan',
        'Mulai', 'Ditunggu kembali', 'Durasi',
        'Yang ditagih', 'Total biaya', 'Sudah kami terima', 'Sisa seluruhnya',
    ])
        ->and($rincian)->not->toHaveKey('Paket')
        ->and($rincian)->not->toHaveKey('Jumlah peserta');

    expect($rincian['Kendaraan'])->toBe('Hiace Premio (Manual)')
        ->and($rincian['Layanan'])->toBe('Dengan sopir');
});

test('lepas kunci disebut apa adanya, karena itu yang membedakan angkanya', function () {
    // Ongkos sopir membuat tagihan berbeda jauh untuk unit dan durasi yang
    // sama persis. Tanpa barisnya, yang membandingkan surat dengan penawaran
    // tidak punya cara menjelaskan selisihnya.
    $sewa = sewaTagihan(['dengan_sopir' => false]);

    expect(SuratTagihan::rakit($sewa)['rincian']['Layanan'])->toBe('Lepas kunci');
});

test('uang yang sudah masuk ikut tercetak walau nol', function () {
    $sewa = sewaTagihan();

    expect(SuratTagihan::rakit($sewa)['rincian']['Sudah kami terima'])->toBe('Rp 0');
});

test('suratnya menegaskan dirinya tagihan, BUKAN bukti pembayaran', function () {
    /*
     | Inti keluhan yang melahirkan jalur ini. Dua berkas kami berbentuk
     | mirip dan sama-sama bercap di sudutnya; surat tagihan yang diarsipkan
     | sebagai bukti setor membuat pembayaran yang tidak pernah terjadi
     | tampak sudah terjadi — dan yang menemukannya kami, saat menagih
     | pelunasan.
     */
    $sewa = sewaTagihan();
    $kalimat = SuratTagihan::rakit($sewa)['keadaan']['kalimat'];

    expect($kalimat)->toContain('bukan bukti pembayaran')
        ->and($kalimat)->toContain('untuk sewa')
        ->and($kalimat)->not->toContain('untuk pendaftaran');
});

// ======================= JUDUL BERKAS KWITANSI =======================

test('kwitansi sewa berjudul "Kwitansi Sewa Kendaraan", bukan "Rincian Pemesanan"', function () {
    /*
     | Diminta pemilik proyek 25 Des 2026: "untuk pdf kwitansi nama nya
     | jangan Rincian Pemesanan Sewa Kendaraan di pdf nya".
     |
     | Judul lamanya menjelaskan ISI berkasnya, bukan gunanya, sementara
     | tombol yang mengunduhnya di lemon sudah berbunyi "Kwitansi" sejak
     | lama. Dua nama untuk satu berkas membuat admin mengira ada berkas
     | lain yang belum ia temukan.
     */
    $sewa = sewaTagihan();

    $isi = $this->get("/api/v1/penyewaan/{$sewa->id}/kwitansi", kepalaTagihanSewa())
        ->assertOk()
        ->getContent();

    // PDF-nya terkompresi, jadi judulnya dibaca dari perakitnya — yang
    // dicek di sini sumbernya, bukan isi berkas yang tidak bisa dibaca
    // tanpa pustaka tambahan.
    expect(substr($isi, 0, 5))->toBe('%PDF-');

    $sumber = file_get_contents(
        app_path('Http/Controllers/Api/SewaKendaraan/PenyewaanController.php')
    );
    $tanpaKomentar = preg_replace('#/\*.*?\*/#s', '', $sumber);

    expect($tanpaKomentar)->toContain("'Kwitansi Sewa Kendaraan'")
        ->and($tanpaKomentar)->not->toContain('Rincian Pemesanan Sewa Kendaraan');
});

test('judulnya SAMA di berkas yang dikirim otomatis ke penyewa', function () {
    /*
     | Isinya berkas yang sama persis — perakit yang sama, nota yang sama,
     | cap yang sama. Dua nama untuk satu berkas membuat penyewa yang sudah
     | menerima "Rincian Pemesanan" lalu dikirimi "Kwitansi" mengira ada dua
     | tagihan, dan yang ia tanyakan berikutnya mana yang harus dibayar.
     */
    $borang = file_get_contents(
        resource_path('views/livewire/public/sewa-kendaraan/pemesanan.blade.php')
    );

    expect($borang)->toContain("'Kwitansi Sewa Kendaraan'")
        ->and($borang)->not->toContain('Rincian Pemesanan Sewa Kendaraan');
});

test('capnya tetap "Belum Dibayar" — judul kwitansi tidak boleh jadi pengakuan', function () {
    /*
     | Inilah yang menahan judul barunya dari berbohong, dan ia harus
     | DIJAGA: berkas ini terbit juga saat belum ada satu rupiah pun masuk.
     | Tanpa capnya, "Kwitansi Sewa Kendaraan" di kepala halaman adalah
     | pengakuan bahwa uangnya sudah diterima — dan yang mengarsipkannya
     | sebagai bukti setor punya alasan untuk itu.
     */
    $sumber = file_get_contents(
        app_path('Http/Controllers/Api/SewaKendaraan/PenyewaanController.php')
    );

    // Potong tepat pada badan kwitansi(), bukan seluruh berkas: 'Belum
    // Dibayar' muncul juga di tempat lain, dan penjaga yang mencocokkan
    // seluruh berkas lolos hampa.
    $awal = strpos($sumber, 'public function kwitansi(');
    $badan = substr($sumber, $awal, strpos($sumber, 'public function tagihan(') - $awal);

    expect($badan)->toContain("'Belum Dibayar'")
        ->and($badan)->toContain("'Nota Akhir'");
});
