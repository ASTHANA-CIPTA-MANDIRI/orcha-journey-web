<?php

/*
 | Tindak lanjut FYJ berhenti jadi SATU kotak yang ditimpa tiap telepon.
 |
 | Tiap uji di sini lahir dari cacat yang dibuktikan lebih dulu pada bentuk
 | lama — bukan dari daftar keinginan:
 |
 |  - panggilan kedua MENGHAPUS catatan panggilan pertama;
 |  - `dihubungi_pada` tertimpa jadi yang terakhir, jadi "kapan pertama kali
 |    dihubungi" hilang;
 |  - tidak ada HASIL, jadi yang sudah menolak terbaca sama dengan yang
 |    tertarik, lalu ditelepon lagi;
 |  - yang minta ditelepon lagi tidak punya tempat menulis tanggalnya, jadi
 |    prospek paling hangat justru yang paling mudah hilang.
 |
 | Berkas sendiri, awalan `rtl` di tiap pembantunya: beforeEach milik Pest
 | berlaku PER BERKAS, jadi menumpang pada FyjProspekTest akan diam-diam
 | kehilangan penyiapan kunci API-nya.
 */

use App\Models\FindYourJourney\Peserta;
use App\Models\FindYourJourney\TindakLanjutFyj;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Support\FindYourJourney\HasilTelepon;

const RTL_KUNCI = 'kunci-fyj-riwayat-uji';

function rtlKepala(string $admin = 'Rina Puspitasari'): array
{
    return [
        'X-Orcha-Key' => RTL_KUNCI,
        'X-Orcha-Admin' => $admin,
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    config()->set('orcha.api.kunci', RTL_KUNCI);
    config()->set('orcha.api_keys', [RTL_KUNCI]);
    config()->set('orcha.voucher_fyj.aktif', true);
    config()->set('orcha.voucher_fyj.potongan', 0);
    config()->set('orcha.voucher_fyj.berlaku_hari', 90);
});

function rtlPeserta(array $ganti = []): Peserta
{
    static $n = 0;
    $n++;

    return Peserta::create(array_merge([
        'voucher' => 'ORCHA-RTL'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
        'nama' => 'Prospek '.$n,
        'wa' => '08121111'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
        'rencana' => '< 3 bulan',
        'gathering' => 'Tidak',
        'tipe' => 'The Explorer',
        'jawaban' => 'EEEEE',
        'diisi_pada' => now()->subDays(3),
    ], $ganti));
}

function rtlCatat(Peserta $p, array $badan, string $admin = 'Rina Puspitasari')
{
    return test()->withHeaders(rtlKepala($admin))
        ->postJson("/api/v1/find-your-journey/peserta/{$p->voucher}/tindak-lanjut", $badan);
}

/*
|--------------------------------------------------------------------------
| Riwayat: panggilan kedua TIDAK menimpa yang pertama
|--------------------------------------------------------------------------
*/

test('dua panggilan jadi dua baris, yang pertama tetap utuh', function () {
    /*
     | Inilah cacat utamanya. Pada bentuk lama, kolom `catatan` satu-satunya
     | tempat menulis: yang mengetik "tidak diangkat, coba sore" lalu sorenya
     | mengetik "diangkat, minta ditelepon minggu depan" sudah menghapus bukti
     | bahwa panggilan pertama pernah ada.
     */
    $p = rtlPeserta();

    rtlCatat($p, ['hasil' => 'tidak_diangkat', 'catatan' => 'Coba lagi sore'])
        ->assertCreated();
    rtlCatat($p, ['hasil' => 'diangkat', 'catatan' => 'Tertarik Labuan Bajo'])
        ->assertCreated();

    $riwayat = $p->tindakLanjut()->get();

    expect($riwayat)->toHaveCount(2);

    // Terbaru lebih dulu — urutannya ditetapkan di relasinya, bukan
    // diserahkan ke pemanggil.
    expect($riwayat[0]->hasil)->toBe('diangkat')
        ->and($riwayat[0]->catatan)->toBe('Tertarik Labuan Bajo')
        ->and($riwayat[1]->hasil)->toBe('tidak_diangkat')
        ->and($riwayat[1]->catatan)->toBe('Coba lagi sore');
});

test('dihubungi_pada tetap panggilan PERTAMA, bukan yang terakhir', function () {
    /*
     | Kolom cermin dipakai daftar peserta dan scopeBelumDihubungi. Kalau ia
     | ditimpa tiap panggilan, "kapan pertama kali orang ini dihubungi" hilang
     | — persis cacat yang fitur ini dibuat untuk menghentikan.
     */
    $p = rtlPeserta();

    $this->travelTo(now()->setTime(9, 0));
    rtlCatat($p, ['hasil' => 'tidak_diangkat'])->assertCreated();
    $pertama = $p->fresh()->dihubungi_pada;

    $this->travelTo(now()->addHours(6));
    rtlCatat($p, ['hasil' => 'diangkat'])->assertCreated();

    expect($p->fresh()->dihubungi_pada->equalTo($pertama))->toBeTrue();

    // Panggilan terakhir tidak hilang: ia ada di riwayatnya.
    expect($p->tindakLanjut()->first()->hasil)->toBe('diangkat');
});

test('nama penelepon diambil dari kepala, bukan dari badan permintaan', function () {
    /*
     | Sama alasannya dengan dihubungi_oleh: kolom "siapa yang menelepon" yang
     | bisa dikarang pemanggilnya tidak menjawab apa pun, lalu berhenti diisi.
     */
    $p = rtlPeserta();

    rtlCatat($p, ['hasil' => 'diangkat', 'oleh' => 'Orang Lain'], 'Budi Santoso')
        ->assertCreated();

    expect($p->tindakLanjut()->first()->oleh)->toBe('Budi Santoso');
});

/*
|--------------------------------------------------------------------------
| Hasil telepon: daftar TERTUTUP
|--------------------------------------------------------------------------
*/

test('hasil di luar daftar ditolak', function () {
    // Teks bebas yang ditulis lima orang menghasilkan lima ejaan untuk satu
    // keadaan, dan saringan "jangan telepon lagi yang menolak" akan
    // melewatkan empat darinya — diam-diam.
    $p = rtlPeserta();

    rtlCatat($p, ['hasil' => 'ga minat'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('hasil');

    expect($p->tindakLanjut()->count())->toBe(0);
});

test('hasil wajib — panggilan tanpa hasil tidak tercatat', function () {
    $p = rtlPeserta();

    rtlCatat($p, ['catatan' => 'ngobrol sebentar'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('hasil');
});

test('catatan BOLEH kosong', function () {
    // "Tidak diangkat" sudah bercerita lengkap tanpa satu kata pun, dan
    // memaksa catatannya terisi membuat orang mengetik titik.
    $p = rtlPeserta();

    rtlCatat($p, ['hasil' => 'tidak_diangkat'])->assertCreated();

    expect($p->tindakLanjut()->first()->catatan)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Janji menelepon lagi
|--------------------------------------------------------------------------
*/

test('minta dihubungi lagi WAJIB menyebut tanggalnya', function () {
    /*
     | Bukan kerewelan borang: hasil itu tanpa tanggalnya adalah janji yang
     | tidak pernah muncul lagi di mana pun, dan prospek yang terang-terangan
     | minta ditelepon justru yang paling mudah hilang.
     */
    $p = rtlPeserta();

    rtlCatat($p, ['hasil' => 'minta_dihubungi_lagi'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('hubungi_lagi_pada');

    rtlCatat($p, [
        'hasil' => 'minta_dihubungi_lagi',
        'hubungi_lagi_pada' => now()->addWeek()->toDateString(),
    ])->assertCreated();

    expect($p->fresh()->hubungi_lagi_pada->toDateString())
        ->toBe(now()->addWeek()->toDateString());
});

test('hasil yang menutup urusan MEMBUANG tanggal hubungi lagi', function () {
    /*
     | Tanggal menelepon ulang pada orang yang sudah bilang tidak berminat
     | akan memanggilnya kembali ke daftar telepon — tepat yang dihindari
     | dengan mencatat hasilnya. Jadi tanggalnya diabaikan, bukan ditolak:
     | admin yang sudah terlanjur mengetiknya tidak perlu menghapusnya dulu.
     */
    $p = rtlPeserta();

    rtlCatat($p, [
        'hasil' => 'tidak_berminat',
        'hubungi_lagi_pada' => now()->addWeek()->toDateString(),
    ])->assertCreated();

    expect($p->fresh()->hubungi_lagi_pada)->toBeNull()
        ->and($p->tindakLanjut()->first()->hubungi_lagi_pada)->toBeNull();
});

test('saringan perlu dihubungi lagi memuat yang TERLEWAT juga', function () {
    /*
     | Janji kemarin yang terlewat tidak menjadi tidak perlu ditelepon — ia
     | menjadi TERLAMBAT. Menyembunyikannya berarti menghapus satu-satunya
     | prospek yang terang-terangan minta dihubungi.
     */
    $kemarin = rtlPeserta();
    rtlCatat($kemarin, [
        'hasil' => 'minta_dihubungi_lagi',
        'hubungi_lagi_pada' => now()->subDays(2)->toDateString(),
    ])->assertCreated();

    $nanti = rtlPeserta();
    rtlCatat($nanti, [
        'hasil' => 'minta_dihubungi_lagi',
        'hubungi_lagi_pada' => now()->addDays(10)->toDateString(),
    ])->assertCreated();

    $balasan = $this->withHeaders(rtlKepala())
        ->getJson('/api/v1/find-your-journey/peserta?perlu_dihubungi_lagi=1');

    $voucher = collect($balasan->json('data'))->pluck('voucher');

    expect($voucher)->toContain($kemarin->voucher)
        ->and($voucher)->not->toContain($nanti->voucher);
});

test('saringan belum selesai mengeluarkan yang sudah menolak', function () {
    $menolak = rtlPeserta();
    rtlCatat($menolak, ['hasil' => 'tidak_berminat'])->assertCreated();

    $mikir = rtlPeserta();
    rtlCatat($mikir, ['hasil' => 'diangkat'])->assertCreated();

    $belum = rtlPeserta();

    $voucher = collect(
        $this->withHeaders(rtlKepala())
            ->getJson('/api/v1/find-your-journey/peserta?belum_selesai=1')
            ->json('data')
    )->pluck('voucher');

    // Yang belum ditelepon sama sekali IKUT: hasil kosong bukan hasil yang
    // menutup urusan.
    expect($voucher)->toContain($belum->voucher)
        ->and($voucher)->toContain($mikir->voucher)
        ->and($voucher)->not->toContain($menolak->voucher);
});

test('saringan hasil yang tidak dikenali memulangkan daftar KOSONG', function () {
    /*
     | Bukan daftar penuh. Saringan yang diam-diam tidak berlaku sudah pernah
     | membuat staf menelepon menurut urutan yang dikiranya diprioritaskan —
     | itu cacat `rencana` yang diperbaiki putaran lalu.
     */
    $p = rtlPeserta();
    rtlCatat($p, ['hasil' => 'diangkat'])->assertCreated();

    $balasan = $this->withHeaders(rtlKepala())
        ->getJson('/api/v1/find-your-journey/peserta?hasil=ngawur');

    expect($balasan->json('data'))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Voucher: nilainya dan tenggatnya ikut ke layar rinci
|--------------------------------------------------------------------------
*/

test('layar rinci menerima nominal potongan dan tanggal tenggat', function () {
    /*
     | Cacat nyata: lencana "Vouchernya masih bisa dipakai" tidak pernah
     | menyebut BERAPA dan SAMPAI KAPAN, padahal keduanya sudah dihitung dan
     | sudah dikirim ke dua tempat lain. Staf menjanjikan potongan yang
     | nominalnya belum ditetapkan, dan tidak bisa menyebut tenggat kepada
     | orang yang vouchernya tinggal tiga hari.
     */
    config()->set('orcha.voucher_fyj.potongan', 150000);

    $p = rtlPeserta(['diisi_pada' => now()->subDays(10)]);

    $data = $this->withHeaders(rtlKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")
        ->json('data');

    expect($data['voucher_potongan'])->toBe(150000)
        ->and($data['voucher_bernilai'])->toBeTrue()
        ->and($data['voucher_berlaku_sampai'])->toBe(now()->subDays(10)->addDays(90)->toDateString())
        ->and($data['voucher_sisa_hari'])->toBe(80);
});

test('nol potongan dibedakan dari nol rupiah', function () {
    // Nol di config berarti PEMILIK BELUM MENETAPKAN nilainya — bukan
    // potongan nol rupiah. Layar yang tidak bisa membedakannya akan
    // menjanjikan "potongan Rp 0".
    config()->set('orcha.voucher_fyj.potongan', 0);

    $p = rtlPeserta();

    $data = $this->withHeaders(rtlKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")
        ->json('data');

    expect($data['voucher_potongan'])->toBe(0)
        ->and($data['voucher_bernilai'])->toBeFalse();
});

test('sisa hari dihitung dari AWAL HARI, bukan dari jam sekarang', function () {
    /*
     | Dihitung dari jam 14:00, voucher yang berlaku sampai hari ini
     | memulangkan 0 hari — dan staf membaca 0 sebagai "sudah hangus" lalu
     | tidak menawarkan potongan yang hari itu masih sah.
     */
    $this->travelTo(now()->setTime(14, 30));

    $p = rtlPeserta(['diisi_pada' => now()->subDays(90)->setTime(8, 0)]);

    expect($p->voucher_sisa_hari)->toBe(0)
        ->and($p->voucher_berlaku_sampai)->toBe(now()->toDateString());
});

test('voucher tanpa batas hari memulangkan null, bukan tanggal karangan', function () {
    config()->set('orcha.voucher_fyj.berlaku_hari', 0);

    $p = rtlPeserta();

    expect($p->voucher_berlaku_sampai)->toBeNull()
        ->and($p->voucher_sisa_hari)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Paket yang cocok: idnya ikut supaya bisa dibawa ke borang
|--------------------------------------------------------------------------
*/

test('paket yang cocok membawa id paket DAN id keberangkatannya', function () {
    /*
     | Cacat nyata, yang paling mahal dari audit ini: kartu "Paket yang cocok"
     | di layar rinci adalah teks murni — tidak ada tautan, tidak ada tombol.
     | Borang pendaftaran SUDAH menerima `paket_id` (numerik, dipakai jalur
     | Daftar Tunggu) dan `keberangkatan_id`, tetapi muatan ini hanya membawa
     | `uuid`, jadi satu-satunya yang bisa dilakukan staf sesudah membacanya
     | adalah mencari paketnya lagi dengan mengetik namanya — dan tiap
     | pengetikan ulang adalah peluang memilih paket yang harganya lain.
     */
    $paket = TravelPackage::create([
        'name' => 'Open Trip Komodo 3H2M',
        'category' => 'open_trip',
        'status' => 'terbit',
        'price' => 2_500_000,
        'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'destination_list' => ['Pulau Padar'],
    ]);

    $berangkat = Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays(21)->toDateString(),
        'kuota' => 12,
        'aktif' => true,
    ]);

    $p = rtlPeserta(['wilayah' => 'Labuan Bajo & Komodo', 'tempat' => 'Pulau Padar']);

    $cocok = $this->withHeaders(rtlKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")
        ->json('data.paket_cocok');

    expect($cocok)->toHaveCount(1)
        ->and($cocok[0]['id'])->toBe($paket->id)
        ->and($cocok[0]['berangkat']['id'])->toBe($berangkat->id);

    // uuid TETAP dikirim: ia yang dipakai menautkan ke halaman publiknya.
    expect($cocok[0]['uuid'])->toBe($paket->uuid);
});

test('label hasil dikirim bersama kuncinya', function () {
    /*
     | Kunci mentahnya ('tidak_berminat') pernah bocor ke layar di fitur lain
     | di repo ini, dan yang membacanya menyangka datanya rusak. Satu daftar,
     | satu terjemahan, di sisi yang memiliki datanya.
     */
    $p = rtlPeserta();
    rtlCatat($p, ['hasil' => 'tidak_berminat'])->assertCreated();

    $data = $this->withHeaders(rtlKepala())
        ->getJson("/api/v1/find-your-journey/peserta/{$p->voucher}")
        ->json('data');

    expect($data['hasil'])->toBe('tidak_berminat')
        ->and($data['hasil_label'])->toBe('Tidak berminat')
        ->and($data['tindak_lanjut_jumlah'])->toBe(1)
        ->and($data['tindak_lanjut'][0]['hasil_label'])->toBe('Tidak berminat');

    // Pilihan hasilnya ikut, supaya lemon tidak mengetik ulang daftarnya.
    expect(collect($data['hasil_pilihan'])->pluck('kunci')->all())
        ->toBe(HasilTelepon::kunci());
});

test('riwayat ikut terhapus bersama pesertanya', function () {
    // Riwayat telepon tanpa orang yang ditelepon tidak bisa dibaca siapa pun,
    // dan peserta memang benar-benar dihapus di sini.
    $p = rtlPeserta();
    rtlCatat($p, ['hasil' => 'diangkat'])->assertCreated();

    $id = $p->id;
    $p->delete();

    expect(TindakLanjutFyj::where('peserta_id', $id)->count())->toBe(0);
});
