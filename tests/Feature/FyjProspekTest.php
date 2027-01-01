<?php

/*
 | Find Your Journey berhenti jadi daftar nama dan mulai jadi pekerjaan.
 |
 | Semua yang diuji di sini lahir dari audit 1 Jan 2027, dan masing-masing
 | dari cacat yang DIBUKTIKAN lebih dulu — bukan dari daftar keinginan.
 |
 | Berkas sendiri, dengan awalan `fyp` di tiap pembantunya: beforeEach milik
 | Pest berlaku PER BERKAS, jadi menumpang pada PesertaFindYourJourneyTest
 | akan diam-diam kehilangan penyiapannya.
 */

use App\Models\Etalase\DestinationPopuler;
use App\Models\FindYourJourney\Peserta;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Support\FindYourJourney\VoucherFyj;

const FYP_KUNCI = 'kunci-fyj-uji';

function fypKepala(): array
{
    return [
        'X-Orcha-Key' => FYP_KUNCI,
        'X-Orcha-Admin' => 'Rina Puspitasari',
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    config()->set('orcha.api.kunci', FYP_KUNCI);
    config()->set('orcha.api_keys', [FYP_KUNCI]);
    config()->set('orcha.voucher_fyj.aktif', true);
    config()->set('orcha.voucher_fyj.potongan', 0);
    config()->set('orcha.voucher_fyj.berlaku_hari', 90);
});

function fypPeserta(array $ganti = []): Peserta
{
    static $n = 0;
    $n++;

    return Peserta::create(array_merge([
        'voucher' => 'ORCHA-UJI'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
        'nama' => 'Peserta '.$n,
        'wa' => '08120000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
        'email' => null,
        'rencana' => '< 3 bulan',
        'gathering' => 'Ya, sedang direncanakan',
        'tipe' => 'The Explorer',
        'jawaban' => 'EEEEE',
        'diisi_pada' => now()->subDays(3),
    ], $ganti));
}

/*
|--------------------------------------------------------------------------
| Saringan yang selama ini DIABAIKAN diam-diam
|--------------------------------------------------------------------------
*/

test('saringan rencana benar-benar menyaring', function () {
    /*
     | Cacat nyata, dibuktikan dengan memanggil API lokal: `?gathering=Tidak`
     | memotong 78 baris jadi 0, sedangkan `?rencana=< 3 bulan` mengembalikan
     | 78 baris yang sama persis. Parameternya dikirim lemon sejak lama dan
     | tidak pernah dibaca di sini.
     |
     | Ruginya bukan kerapian: orang memilih "< 3 bulan", melihat SELURUH
     | daftar, dan tidak ada apa pun di layar yang memberi tahu saringannya
     | tidak berlaku.
     */
    fypPeserta(['rencana' => '< 3 bulan']);
    fypPeserta(['rencana' => '> 6 bulan']);
    fypPeserta(['rencana' => '> 6 bulan']);

    $balasan = $this->withHeaders(fypKepala())
        ->getJson('/api/v1/find-your-journey/peserta?rencana='.urlencode('< 3 bulan'))
        ->assertOk();

    expect($balasan->json('meta.total'))->toBe(1);
    expect($balasan->json('data.0.rencana'))->toBe('< 3 bulan');
});

test('saringan tanggal memisahkan satu pameran dari pameran berikutnya', function () {
    // Satu booth = satu rentang tanggal. Tanpa ini "peserta pameran 12–14
    // Des" tidak bisa dijawab, padahal itulah satuan kerjanya.
    fypPeserta(['diisi_pada' => '2026-12-13 10:00:00']);
    fypPeserta(['diisi_pada' => '2026-12-14 16:30:00']);
    fypPeserta(['diisi_pada' => '2026-11-02 09:00:00']);

    $balasan = $this->withHeaders(fypKepala())
        ->getJson('/api/v1/find-your-journey/peserta?dari=2026-12-12&sampai=2026-12-14')
        ->assertOk();

    expect($balasan->json('meta.total'))->toBe(2);
});

test('peserta hari terakhir pameran tidak terlempar keluar rentangnya', function () {
    /*
     | diisi_pada, BUKAN created_at. Kiriman yang tertahan di antrean peramban
     | baru sampai berjam-jam kemudian; memakai created_at akan melempar
     | peserta hari terakhir pameran ke hari berikutnya — tepat keluar dari
     | rentang yang dicari orang yang mengerjakan pameran itu.
     */
    $p = fypPeserta(['diisi_pada' => '2026-12-14 21:50:00']);
    $p->forceFill(['created_at' => '2026-12-15 07:10:00'])->save();

    $balasan = $this->withHeaders(fypKepala())
        ->getJson('/api/v1/find-your-journey/peserta?dari=2026-12-12&sampai=2026-12-14')
        ->assertOk();

    expect($balasan->json('meta.total'))->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Tindak lanjut
|--------------------------------------------------------------------------
*/

test('menandai sudah dihubungi mencatat waktunya dan siapa yang menelepon', function () {
    $p = fypPeserta();

    $balasan = $this->withHeaders(fypKepala())
        ->postJson("/api/v1/find-your-journey/peserta/{$p->voucher}/dihubungi")
        ->assertOk();

    expect($balasan->json('data.dihubungi_pada'))->not->toBeNull();

    /*
     | Namanya dari kepala X-Orcha-Admin, BUKAN dari badan permintaan. Nama
     | yang dikirim pemanggil adalah nama yang bisa dikarang pemanggil, dan
     | kolom "siapa yang menelepon" yang bisa dikarang tidak menjawab apa pun.
     */
    expect($balasan->json('data.dihubungi_oleh'))->toBe('Rina Puspitasari');
});

test('tanda dihubungi bisa dibatalkan', function () {
    // Yang paling sering terjadi sesudah salah tekan adalah ingin
    // membatalkannya; tanpa jalan pulang orang meninggalkan tanda yang salah.
    $p = fypPeserta(['dihubungi_pada' => now(), 'dihubungi_oleh' => 'Siapa Saja']);

    $balasan = $this->withHeaders(fypKepala())
        ->postJson("/api/v1/find-your-journey/peserta/{$p->voucher}/dihubungi", ['nyala' => false])
        ->assertOk();

    expect($balasan->json('data.dihubungi_pada'))->toBeNull();
    expect($balasan->json('data.dihubungi_oleh'))->toBeNull();
});

test('catatan tersimpan dan boleh dikosongkan lagi', function () {
    $p = fypPeserta();

    $this->withHeaders(fypKepala())
        ->patchJson("/api/v1/find-your-journey/peserta/{$p->voucher}/catatan",
            ['catatan' => 'Minta ditelepon sesudah Lebaran.'])
        ->assertOk()
        ->assertJsonPath('data.catatan', 'Minta ditelepon sesudah Lebaran.');

    // Menghapus catatan yang sudah tidak berlaku adalah pekerjaan yang sah.
    $this->withHeaders(fypKepala())
        ->patchJson("/api/v1/find-your-journey/peserta/{$p->voucher}/catatan", ['catatan' => ''])
        ->assertOk()
        ->assertJsonPath('data.catatan', null);
});

test('angka belum dihubungi dan jadi pesanan ikut dikirim', function () {
    fypPeserta();
    fypPeserta(['dihubungi_pada' => now()]);

    $balasan = $this->withHeaders(fypKepala())
        ->getJson('/api/v1/find-your-journey/peserta')->assertOk();

    expect($balasan->json('meta.belum_dihubungi'))->toBe(1);
    expect($balasan->json('meta.jadi_pesanan'))->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Voucher: diperiksa, dipakai SEKALI, kedaluwarsa
|--------------------------------------------------------------------------
|
| Sampai 1 Jan 2027 kode voucher yang dijanjikan halaman kuis tidak muncul di
| satu baris pun di luar tabel pesertanya: tidak ada penukaran, tidak ada
| batas pakai, tidak ada kedaluwarsa. Orang datang membawa kode, staf
| memutuskan sendiri potongannya, dan kode yang sama bisa dipakai sepuluh
| kali tanpa ada yang tahu.
*/

function fypPaket(string $nama = 'Open Trip Labuan Bajo', array $tempat = []): TravelPackage
{
    return TravelPackage::create([
        'name' => $nama, 'category' => 'open_trip', 'status' => 'terbit',
        'price' => 2_500_000, 'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'destination_list' => $tempat,
    ]);
}

function fypDaftarkan(TravelPackage $paket, string $wa, ?string $voucher = null): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create(array_filter([
        'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name,
        'nama' => 'Pemesan', 'whatsapp' => $wa,
        'jumlah_peserta' => 2, 'status' => 'baru',
        'voucher_fyj' => $voucher,
    ], fn ($n) => $n !== null));
}

test('voucher yang sah terpakai sekali, dan pemakaian kedua ditolak', function () {
    config()->set('orcha.voucher_fyj.potongan', 100_000);

    $p = fypPeserta();
    $paket = fypPaket();

    $satu = fypDaftarkan($paket, '081299990001', $p->voucher);

    expect($satu->voucher_fyj)->toBe($p->voucher);
    expect($satu->potongan_voucher)->toBe(100_000);

    $p->refresh();
    expect($p->voucher_dipakai_pada)->not->toBeNull();
    expect($p->voucher_kode_pendaftaran)->toBe($satu->kode);

    /*
     | Pendaftaran KEDUA dengan kode yang sama: kodenya dibuang dan
     | potongannya nol. Dibuang, bukan disimpan dengan potongan nol —
     | menyimpannya membuat laporan pemakaian voucher memuat kode yang tidak
     | pernah sah.
     */
    $dua = fypDaftarkan($paket, '081299990002', $p->voucher);

    expect($dua->voucher_fyj)->toBeNull();
    expect($dua->potongan_voucher)->toBe(0);

    // Dan pemakaian yang pertama TIDAK berpindah ke pendaftaran kedua.
    $p->refresh();
    expect($p->voucher_kode_pendaftaran)->toBe($satu->kode);
});

test('potongan voucher benar-benar mengurangi tagihan', function () {
    /*
     | Uang. Tanpa baris ini di getOmzetAttribute, potongannya tercatat di
     | kolomnya sendiri lalu tidak pernah mengurangi apa pun — pelanggan
     | tetap ditagih penuh, dan yang menjanjikan potongan itu kami sendiri.
     */
    config()->set('orcha.voucher_fyj.potongan', 150_000);

    $p = fypPeserta();
    $paket = fypPaket();

    $tanpa = fypDaftarkan($paket, '081299990003');
    $dengan = fypDaftarkan($paket, '081299990004', $p->voucher);

    expect($dengan->fresh()->total_tagihan)
        ->toBe($tanpa->fresh()->total_tagihan - 150_000);
});

test('potongan nol berarti belum ditetapkan, dan tidak mengubah tagihan siapa pun', function () {
    /*
     | Bawaan confignya NOL dan itu disengaja: besarnya potongan keputusan
     | pemilik, bukan keputusan kode. Yang diuji di sini bahwa mesinnya tetap
     | berjalan penuh — kodenya terpakai, tercatat, dan tidak bisa dipakai
     | lagi — tanpa satu rupiah pun berpindah.
     */
    $p = fypPeserta();
    $paket = fypPaket();

    $tanpa = fypDaftarkan($paket, '081299990005');
    $dengan = fypDaftarkan($paket, '081299990006', $p->voucher);

    expect(VoucherFyj::bernilai())->toBeFalse();
    expect($dengan->fresh()->total_tagihan)->toBe($tanpa->fresh()->total_tagihan);
    expect($p->fresh()->voucher_dipakai_pada)->not->toBeNull();
});

test('voucher yang sudah lewat masa berlakunya ditolak', function () {
    config()->set('orcha.voucher_fyj.berlaku_hari', 30);

    $p = fypPeserta(['diisi_pada' => now()->subDays(45)]);

    $periksa = VoucherFyj::periksa($p->voucher);

    expect($periksa['sah'])->toBeFalse();
    // Penolakannya menyebut TANGGALNYA: "sudah kedaluwarsa" tanpa tanggal
    // membuat pelanggan merasa dituduh dan staf tidak punya apa pun untuk
    // memeriksanya.
    expect($periksa['sebab'])->toContain('berlaku sampai');
});

test('voucher yang sudah dipakai ditolak dengan menyebut pendaftarannya', function () {
    $p = fypPeserta();
    $paket = fypPaket();
    $daftar = fypDaftarkan($paket, '081299990007', $p->voucher);

    $periksa = VoucherFyj::periksa($p->voucher);

    expect($periksa['sah'])->toBeFalse();
    expect($periksa['sebab'])->toContain($daftar->kode);
});

test('program voucher yang dimatikan menolak semua kode', function () {
    config()->set('orcha.voucher_fyj.aktif', false);

    $p = fypPeserta();

    expect(VoucherFyj::periksa($p->voucher)['sah'])->toBeFalse();
});

test('endpoint pemeriksa voucher menjawab tanpa memakainya', function () {
    $p = fypPeserta();

    $this->withHeaders(fypKepala())
        ->getJson("/api/v1/find-your-journey/voucher/{$p->voucher}")
        ->assertOk()
        ->assertJsonPath('data.sah', true)
        ->assertJsonPath('data.peserta.nama', $p->nama);

    // Memeriksa BUKAN memakai — kalau ia ikut menandai, satu kali membuka
    // layar pendaftaran sudah menghanguskan vouchernya.
    expect($p->fresh()->voucher_dipakai_pada)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Prospek yang jadi pesanan
|--------------------------------------------------------------------------
*/

test('peserta ditandai jadi pesanan begitu nomornya mendaftar', function () {
    /*
     | Satu-satunya angka yang menjawab apakah boothnya layak diulang. Sampai
     | sekarang tidak ada cara menghitungnya: kedua tabel tidak pernah saling
     | menyebut.
     */
    $p = fypPeserta(['wa' => '081277770001']);
    $paket = fypPaket();

    $daftar = fypDaftarkan($paket, '081277770001');

    $p->refresh();
    expect($p->pesanan_pada)->not->toBeNull();
    expect($p->pesanan_kode)->toBe($daftar->kode);
});

test('nomor berbentuk +62 tetap dikenali sebagai orang yang sama', function () {
    /*
     | "+62812…" dan "0812…" adalah orang yang sama. Sebelum 1 Jan 2027 tabel
     | ini menyimpan nomor apa adanya seperti yang diketik di booth, jadi
     | perbandingan mentah menganggapnya berbeda — dan konversinya terhitung
     | nol untuk justru peserta yang paling rapi mengetik nomornya.
     */
    $p = fypPeserta(['wa' => '+62 812-7777-0002']);

    // Modelnya sudah merapikannya saat menyimpan.
    expect($p->fresh()->wa)->toBe('081277770002');

    fypDaftarkan(fypPaket(), '081277770002');

    expect($p->fresh()->pesanan_pada)->not->toBeNull();
});

test('pesanan kedua tidak menimpa catatan pesanan pertama', function () {
    // Pesanan PERTAMA yang menjawab "boothnya menghasilkan". Menimpanya
    // membuat jarak antara mengisi kuis dan memesan bergeser berbulan-bulan.
    $p = fypPeserta(['wa' => '081277770003']);
    $paket = fypPaket();

    $pertama = fypDaftarkan($paket, '081277770003');
    fypDaftarkan($paket, '081277770003');

    expect($p->fresh()->pesanan_kode)->toBe($pertama->kode);
});

/*
|--------------------------------------------------------------------------
| Penimpaan data peserta lewat endpoint publik
|--------------------------------------------------------------------------
*/

test('voucher yang sudah ada tidak bisa ditimpa orang lain', function () {
    /*
     | Cacat nyata, dibuktikan dengan transaksi yang di-rollback di basis data
     | pengembangan: updateOrCreate berkunci voucher saja berarti siapa pun
     | yang menebak satu kode bisa menulis ulang nama, nomor, dan surel
     | pemiliknya — lewat endpoint yang memang TERBUKA untuk umum.
     */
    $p = fypPeserta(['nama' => 'Pemilik Asli', 'wa' => '081266660001']);

    $this->postJson('/api/find-your-journey/peserta', [
        'voucher' => $p->voucher,
        'nama' => 'Penyerang',
        'wa' => '080000000000',
    ])->assertStatus(409);

    $p->refresh();
    expect($p->nama)->toBe('Pemilik Asli');
    expect($p->wa)->toBe('081266660001');
});

test('kiriman ulang oleh orang yang sama tetap diterima', function () {
    /*
     | Idempotensinya WAJIB utuh: halaman menyimpan kiriman yang gagal ke
     | antrean di peramban dan mencobanya lagi apa adanya. Penjagaan di atas
     | tidak boleh ikut menutup jalan itu — kalau tertutup, peserta yang
     | sinyalnya putus kehilangan datanya sama sekali.
     */
    $p = fypPeserta(['nama' => 'Peserta Sinyal Putus', 'wa' => '081266660002']);

    $this->postJson('/api/find-your-journey/peserta', [
        'voucher' => $p->voucher,
        'nama' => 'Peserta Sinyal Putus',
        'wa' => '0812-6666-0002',
        'instansi' => 'Yang tadi belum terkirim',
    ])->assertOk();

    expect($p->fresh()->instansi)->toBe('Yang tadi belum terkirim');
});

/*
|--------------------------------------------------------------------------
| Paket yang cocok dengan destinasi pilihannya
|--------------------------------------------------------------------------
*/

test('layar rinci membawa paket yang cocok beserta keberangkatan terdekatnya', function () {
    /*
     | Halaman kuis sudah menyaring destinasinya ke katalog Orcha — itulah
     | gunanya KatalogController. Lalu layar admin menggambar destinasinya
     | sebagai TEKS BIASA, dan staf yang menelepon memegang destinasi impian
     | prospeknya tanpa satu pun tawaran di tangan.
     */
    DestinationPopuler::create([
        'destination_name' => 'Pulau Padar', 'slug' => 'pulau-padar',
        'wilayah' => 'Labuan Bajo & Komodo',
    ]);

    $cocok = fypPaket('Open Trip Komodo 3H2M', ['Pulau Padar', 'Pink Beach']);
    fypPaket('Open Trip Bromo', ['Gunung Bromo']);

    Keberangkatan::create([
        'travel_package_id' => $cocok->id,
        'tanggal_berangkat' => now()->addDays(21)->toDateString(),
        'kuota' => 12, 'aktif' => true,
    ]);

    $p = fypPeserta(['wilayah' => 'Labuan Bajo & Komodo', 'tempat' => 'Pulau Padar']);

    $balasan = $this->withHeaders(fypKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")
        ->assertOk();

    $paket = $balasan->json('data.paket_cocok');

    expect($paket)->toHaveCount(1);
    expect($paket[0]['nama'])->toBe('Open Trip Komodo 3H2M');
    expect($paket[0]['cocok'])->toContain('Pulau Padar');

    // Keberangkatan terdekat ikut: "ada paketnya" selalu dijawab pelanggan
    // dengan "kapan berangkat?".
    expect($paket[0]['berangkat']['tanggal'])->toBe(now()->addDays(21)->toDateString());
});

test('paket tanpa tanggal terbuka menyebutkan itu apa adanya', function () {
    // Menawarkan tanggal yang tidak ada lebih buruk daripada mengatakan
    // tanggalnya belum dibuka.
    DestinationPopuler::create([
        'destination_name' => 'Pulau Padar', 'slug' => 'pulau-padar-2',
        'wilayah' => 'Labuan Bajo & Komodo',
    ]);

    fypPaket('Open Trip Komodo Tanpa Tanggal', ['Pulau Padar']);

    $p = fypPeserta(['wilayah' => 'Labuan Bajo & Komodo', 'tempat' => 'Pulau Padar']);

    $balasan = $this->withHeaders(fypKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")->assertOk();

    expect($balasan->json('data.paket_cocok.0.berangkat'))->toBeNull();
});

test('pengisian lain oleh nomor yang sama ikut disebut', function () {
    /*
     | Tiap pengisian menghasilkan voucher baru, jadi satu orang yang mengisi
     | di dua pameran terbaca sebagai dua prospek — dan ditelepon dua kali
     | oleh orang yang berbeda.
     */
    $lama = fypPeserta(['wa' => '081255550001', 'diisi_pada' => now()->subMonths(6)]);
    $baru = fypPeserta(['wa' => '081255550001']);

    $balasan = $this->withHeaders(fypKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$baru->voucher}")->assertOk();

    expect($balasan->json('data.pengisian_lain'))->toHaveCount(1);
    expect($balasan->json('data.pengisian_lain.0.voucher'))->toBe($lama->voucher);
});

test('pesanan yang pernah dibuat nomornya ikut disebut di layar rinci', function () {
    // Jawaban atas "orang ini sudah pernah berangkat dengan kami atau
    // belum", yang mengubah seluruh nada teleponnya.
    $p = fypPeserta(['wa' => '081244440001']);
    $daftar = fypDaftarkan(fypPaket(), '081244440001');

    $balasan = $this->withHeaders(fypKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")->assertOk();

    expect($balasan->json('data.pesanan.0.kode'))->toBe($daftar->kode);
});

/*
|--------------------------------------------------------------------------
| VOUCHERNYA LEWAT API PENDAFTARAN — bukan cuma lewat model
|--------------------------------------------------------------------------
|
| Mesin vouchernya sudah benar di model sejak 1 Jan 2027, dan tetap tidak
| bisa dipakai siapa pun: satu-satunya jalan masuk pendaftaran rombongan,
| private trip, dan study tour adalah API ini — dan ia TIDAK menerima
| `voucher_fyj`. Validasi Laravel membuang kunci yang tidak disebut tanpa
| satu pun galat, jadi lemon boleh mengirimkannya setiap kali dan kodenya
| hilang di perjalanan. Gejalanya nol; yang terjadi cuma potongan yang
| tidak pernah masuk.
*/

test('API pendaftaran menerima voucher_fyj dan membekukan potongannya', function () {
    config()->set('orcha.voucher_fyj.potongan', 125_000);

    $p = fypPeserta();
    $paket = fypPaket();

    $balasan = $this->withHeaders(fypKepala())->postJson('/api/v1/pendaftaran', [
        'travel_package_id' => $paket->id,
        'nama' => 'Panitia Kantor',
        'whatsapp' => '081299990021',
        'jumlah_peserta' => 2,
        'voucher_fyj' => $p->voucher,
    ])->assertCreated();

    $daftar = PendaftaranOpenTrip::find($balasan->json('data.id'));

    expect($daftar->voucher_fyj)->toBe($p->voucher);
    expect($daftar->potongan_voucher)->toBe(125_000);

    // Dan pesertanya ikut ditandai — tanpa itu vouchernya bisa dipakai lagi.
    expect($p->fresh()->voucher_dipakai_pada)->not->toBeNull();
});

test('voucher hangus yang dikirim API dibuang, bukan disimpan berpotongan nol', function () {
    /*
     | Baris yang menyimpan kode mati beserta potongan nol terbaca seolah
     | vouchernya sudah dihitung: laporan "berapa voucher ditukar" ikut
     | menghitungnya, dan pelanggan yang menanyakan potongannya diberi tahu
     | "sudah dipakai" untuk sesuatu yang tidak pernah memotong apa pun.
     */
    config()->set('orcha.voucher_fyj.potongan', 125_000);

    $p = fypPeserta();
    $p->forceFill(['voucher_dipakai_pada' => now()->subDay()])->save();

    $paket = fypPaket();

    $balasan = $this->withHeaders(fypKepala())->postJson('/api/v1/pendaftaran', [
        'travel_package_id' => $paket->id,
        'nama' => 'Panitia Kantor',
        'whatsapp' => '081299990022',
        'jumlah_peserta' => 2,
        'voucher_fyj' => $p->voucher,
    ])->assertCreated();

    $daftar = PendaftaranOpenTrip::find($balasan->json('data.id'));

    expect($daftar->voucher_fyj)->toBeNull();
    expect($daftar->potongan_voucher)->toBe(0);
});

test('perkiraan tagihan sudah memotong vouchernya, bukan hanya saat disimpan', function () {
    /*
     | Angka yang dibaca admin SEBELUM menekan tombol adalah angka yang
     | disebutkannya ke pelanggan lewat telepon. Kalau potongannya baru
     | muncul sesudah tersimpan, selisihnya lahir setelah janji diucapkan —
     | dan harus ditanggung salah satu pihak.
     */
    config()->set('orcha.voucher_fyj.potongan', 150_000);

    $p = fypPeserta();
    $paket = fypPaket();

    $balasan = $this->withHeaders(fypKepala())->getJson('/api/v1/pendaftaran/perkiraan?'.http_build_query([
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 2,
        'voucher_fyj' => $p->voucher,
    ]))->assertOk();

    expect($balasan->json('data.voucher_sah'))->toBeTrue();
    expect($balasan->json('data.voucher_potongan'))->toBe(150_000);
    expect($balasan->json('data.voucher_nama'))->toBe($p->nama);

    // 2 x 2.500.000 - 150.000
    expect($balasan->json('data.total'))->toBe(4_850_000);
});

test('perkiraan menyebut SEBAB vouchernya ditolak, bukan sekadar tidak sah', function () {
    config()->set('orcha.voucher_fyj.potongan', 150_000);

    $p = fypPeserta();
    $p->forceFill([
        'voucher_dipakai_pada' => now()->subDay(),
        'voucher_kode_pendaftaran' => 'OT-2601-AAA111',
    ])->save();

    $paket = fypPaket();

    $balasan = $this->withHeaders(fypKepala())->getJson('/api/v1/pendaftaran/perkiraan?'.http_build_query([
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 2,
        'voucher_fyj' => $p->voucher,
    ]))->assertOk();

    expect($balasan->json('data.voucher_sah'))->toBeFalse();
    expect($balasan->json('data.voucher_sebab'))->toContain('OT-2601-AAA111');
    expect($balasan->json('data.voucher_potongan'))->toBe(0);
    expect($balasan->json('data.total'))->toBe(5_000_000);
});

test('voucher sah dengan nominal NOL tetap sah, dan tidak memotong apa pun', function () {
    /*
     | Keadaan bawaan sampai pemilik menetapkan nominalnya, dan keduanya harus
     | bisa dibedakan layar: `voucher_sah` true dengan `voucher_potongan` nol
     | berarti "kodenya benar, tapi potongannya belum disetel". Digabung jadi
     | satu penanda, layar cuma bisa mengatakan "tidak berlaku" — dan admin
     | mengetik ulang kode yang sebenarnya benar sampai menyerah.
     */
    config()->set('orcha.voucher_fyj.potongan', 0);

    $p = fypPeserta();
    $paket = fypPaket();

    $balasan = $this->withHeaders(fypKepala())->getJson('/api/v1/pendaftaran/perkiraan?'.http_build_query([
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 2,
        'voucher_fyj' => $p->voucher,
    ]))->assertOk();

    expect($balasan->json('data.voucher_sah'))->toBeTrue();
    expect($balasan->json('data.voucher_potongan'))->toBe(0);
    expect($balasan->json('data.total'))->toBe(5_000_000);
});
