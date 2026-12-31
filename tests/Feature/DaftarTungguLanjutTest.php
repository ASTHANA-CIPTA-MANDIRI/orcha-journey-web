<?php

/**
 * Daftar tunggu sesudah lima lubangnya ditutup (31 Des 2026).
 *
 * Sampai hari itu antreannya menyimpan orang, dan tidak banyak lagi:
 * emailnya tidak pernah diminta sehingga tidak satu pun kabar otomatis
 * pernah terkirim, tanggal yang ditunggunya tidak pernah ditanyakan, orang
 * yang sudah mendaftar tetap duduk di antrean, antreannya tidak pernah
 * basi, dan jalur manual admin tidak memeriksa satu pun hal yang diperiksa
 * jalur otomatis.
 *
 * Tiap uji di sini menjaga satu cacat yang BENAR-BENAR ada, dan menyebutnya.
 */

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\DaftarTunggu;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Support\LepaskanKursiTertahan;
use Illuminate\Support\Facades\Mail;

const KUNCI_ANTRE = 'kunci-uji-antrean-lanjut';

function dtlKepala(): array
{
    config()->set('orcha.api.kunci', KUNCI_ANTRE);

    return ['X-Orcha-Key' => KUNCI_ANTRE, 'Accept' => 'application/json'];
}

function dtlPaket(string $nama = 'Open Trip Antrean'): TravelPackage
{
    return TravelPackage::create([
        'name' => $nama, 'category' => 'open_trip', 'status' => 'terbit',
        'price' => 1_000_000, 'tanggal_berangkat' => now()->addDays(30)->toDateString(),
    ]);
}

function dtlRombongan(TravelPackage $paket, int $hari = 30, ?int $kuota = 10, bool $aktif = true): Keberangkatan
{
    return Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays($hari)->toDateString(),
        'kuota' => $kuota, 'aktif' => $aktif,
    ]);
}

function dtlAntre(TravelPackage $paket, array $ganti = []): DaftarTunggu
{
    // Kunci uniknya (paket, whatsapp): dua pengantre bernomor sama bukan
    // keadaan yang bisa diuji, jadi nomornya dibedakan sendiri.
    static $urut = 0;
    $urut++;

    return DaftarTunggu::create(array_replace([
        'travel_package_id' => $paket->id,
        'nama' => 'Peminat '.$urut,
        'whatsapp' => '0813000000'.str_pad((string) $urut, 2, '0', STR_PAD_LEFT),
        'jumlah_peserta' => 2,
    ], $ganti));
}

function dtlDaftarkan(TravelPackage $paket, Keberangkatan $kb, string $wa, int $peserta = 2): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $kb->id,
        'nama_paket' => $paket->name,
        'nama' => 'Pemesan', 'whatsapp' => $wa,
        'jumlah_peserta' => $peserta, 'status' => 'baru',
    ]);
}

/* ===================== 1. Borang publik meminta email ===================== */

test('borang publik menyimpan email dan tanggal yang diminati', function () {
    /*
     | Sampai 31 Des 2026 borangnya hanya meminta nama, WhatsApp, dan jumlah
     | peserta — sementara kolom email SUDAH ada, pelepas kursi SUDAH
     | menyiapkan suratnya, dan layar admin SUDAH berkata "mereka dikabari
     | otomatis". Tidak ada satu pun yang salah di ketiganya; yang tidak ada
     | cuma alamatnya, dan akibatnya nol surat terkirim sejak fitur ini hidup.
     */
    $paket = dtlPaket();
    $kb = dtlRombongan($paket, 40);

    Livewire::test('public.paket-wisata.detail', ['paket' => $paket])
        ->set('tungguNama', 'Bu Yanti')
        ->set('tungguWa', '0812-3456-7890')
        ->set('tungguEmail', 'yanti@contoh.test')
        ->set('tungguTanggal', (string) $kb->id)
        ->set('tungguJumlah', 3)
        ->call('antre')
        ->assertHasNoErrors();

    $antre = DaftarTunggu::firstOrFail();

    expect($antre->email)->toBe('yanti@contoh.test');
    expect($antre->keberangkatan_diminati_id)->toBe($kb->id);
    expect($antre->jumlah_peserta)->toBe(3);
});

test('email dan tanggal boleh dikosongkan', function () {
    /*
     | Tetap OPSIONAL, dan itu keputusan — bukan kelalaian. Yang antre sedang
     | kecewa karena kursinya habis, dan medan wajib tambahan pada saat itu
     | mengurangi orang yang mengisinya. "Tanggal mana saja" juga jawaban yang
     | sah.
     */
    $paket = dtlPaket();

    Livewire::test('public.paket-wisata.detail', ['paket' => $paket])
        ->set('tungguNama', 'Pak Dedi')
        ->set('tungguWa', '0812-3456-7891')
        ->set('tungguJumlah', 2)
        ->call('antre')
        ->assertHasNoErrors();

    $antre = DaftarTunggu::firstOrFail();

    expect($antre->email)->toBeNull();
    expect($antre->keberangkatan_diminati_id)->toBeNull();
});

test('tanggal milik paket lain ditolak', function () {
    // Nilainya datang dari kotak pilih di halaman yang sama, jadi satu-satunya
    // cara ia berisi tanggal paket lain adalah muatan yang dikarang sendiri —
    // dan hasilnya antrean yang tidak pernah berhubungan dengan paketnya.
    $paket = dtlPaket();
    $lain = dtlRombongan(dtlPaket('Paket Lain'), 20);

    Livewire::test('public.paket-wisata.detail', ['paket' => $paket])
        ->set('tungguNama', 'Penyusup')
        ->set('tungguWa', '0812-3456-7892')
        ->set('tungguTanggal', (string) $lain->id)
        ->set('tungguJumlah', 1)
        ->call('antre')
        ->assertHasErrors('tungguTanggal');

    expect(DaftarTunggu::count())->toBe(0);
});

/* ============ 2. Kabar otomatis mengikuti tanggal yang diminta ============ */

test('kabar kursi terbuka hanya ke yang menunggu tanggal itu', function () {
    /*
     | Paket dengan dua tanggal menampung satu antrean campur. Sebelum ini,
     | orang yang cuma bisa Februari ikut dikabari untuk kursi Januari — lalu
     | menolak, dan kursinya menganggur satu putaran penuh, sementara orang
     | Januari di belakangnya tidak pernah kebagian karena jatah "sebanyak
     | kursi yang terbuka" sudah habis dipakai orang yang salah.
     */
    Mail::fake();

    $paket = dtlPaket();
    $januari = dtlRombongan($paket, 30);
    $februari = dtlRombongan($paket, 60);

    $salah = dtlAntre($paket, ['nama' => 'Maunya Februari', 'jumlah_peserta' => 2,
        'keberangkatan_diminati_id' => $februari->id]);
    $benar = dtlAntre($paket, ['nama' => 'Maunya Januari', 'jumlah_peserta' => 2,
        'keberangkatan_diminati_id' => $januari->id]);

    // Kursi yang terbuka ada di rombongan JANUARI.
    $mangkir = dtlDaftarkan($paket, $januari, '081299990000', 2);
    // created_at BUKAN fillable — update() membuangnya diam-diam dan
    // pendaftarannya tetap terhitung baru, jadi tidak ada kursi yang lepas.
    $mangkir->forceFill(['created_at' => now()->subDays(5)])->save();

    LepaskanKursiTertahan::jalankan();

    expect($benar->fresh()->dikabari_pada)->not->toBeNull();
    expect($salah->fresh()->dikabari_pada)->toBeNull();
});

test('yang tidak menyebut tanggal tetap ikut dikabari', function () {
    /*
     | "Tanggal mana saja" memang berarti tanggal ini juga — dan itulah
     | SELURUH antrean lama, yang dibuat sebelum borangnya pernah menanyakan
     | tanggal. Tanpa cabang ini, perbaikan di atas justru menghilangkan
     | mereka dari setiap kabar.
     */
    Mail::fake();

    $paket = dtlPaket();
    $kb = dtlRombongan($paket, 30);

    $lama = dtlAntre($paket, ['nama' => 'Antrean Lama', 'jumlah_peserta' => 2]);

    $mangkir = dtlDaftarkan($paket, $kb, '081299990001', 2);
    // created_at BUKAN fillable — update() membuangnya diam-diam dan
    // pendaftarannya tetap terhitung baru, jadi tidak ada kursi yang lepas.
    $mangkir->forceFill(['created_at' => now()->subDays(5)])->save();

    LepaskanKursiTertahan::jalankan();

    expect($lama->fresh()->dikabari_pada)->not->toBeNull();
});

/* ============ 3. Keluar dari antrean begitu benar-benar mendaftar ========= */

test('orang yang mendaftar keluar dari antrean paket itu', function () {
    /*
     | Sebelum ini tidak ada satu baris pun di seluruh alur pendaftaran yang
     | menyentuh daftar tunggu. Orang yang SUDAH membeli kursinya tetap
     | terhitung menunggu, memakan jatah kabar berikutnya, dan ditelepon admin
     | untuk kursi yang sudah dibelinya sendiri.
     */
    $paket = dtlPaket();
    $kb = dtlRombongan($paket, 30);

    $antre = dtlAntre($paket, ['nama' => 'Jadi Daftar', 'whatsapp' => '0812-3333-4444']);

    // Nomor yang sama, ditulis dengan ejaan berbeda: pencocokannya lewat
    // NomorTelepon::angka(), bukan teks apa adanya.
    dtlDaftarkan($paket, $kb, '+62 812 3333 4444');

    expect(DaftarTunggu::find($antre->id))->toBeNull();
});

test('antrean paket LAIN tidak ikut terhapus', function () {
    // Orang yang mendaftar Bromo tidak berhenti menunggu Dieng, dan
    // menghapus keduanya berarti menghilangkan antrean yang masih hidup
    // tanpa ada yang memintanya.
    $bromo = dtlPaket('Bromo');
    $dieng = dtlPaket('Dieng');
    $kb = dtlRombongan($bromo, 30);

    $tetap = dtlAntre($dieng, ['nama' => 'Masih Nunggu Dieng', 'whatsapp' => '0812-5555-6666']);
    dtlAntre($bromo, ['nama' => 'Jadi Daftar Bromo', 'whatsapp' => '0812-5555-6666']);

    dtlDaftarkan($bromo, $kb, '0812-5555-6666');

    expect(DaftarTunggu::find($tetap->id))->not->toBeNull();
    expect(DaftarTunggu::where('travel_package_id', $bromo->id)->count())->toBe(0);
});

/* ===================== 4. Dua lubang pada jalur manual ==================== */

test('kursi tidak bisa ditahan pada rombongan yang sudah berangkat', function () {
    /*
     | Penyaringnya selama ini cuma ada di sisi lemon, dan penyaring yang
     | hanya hidup di layar bukan penjaga: halaman yang dibiarkan terbuka
     | semalam memuat daftar tanggal kemarin, dan muatan Livewire bisa dikirim
     | tanpa pernah melewati layar mana pun.
     */
    $paket = dtlPaket();
    $lewat = dtlRombongan($paket, -5);
    $antre = dtlAntre($paket);

    $this->withHeaders(dtlKepala())
        ->postJson("/api/v1/daftar-tunggu/{$antre->id}/tawarkan", ['keberangkatan_id' => $lewat->id])
        ->assertStatus(422)
        ->assertJsonFragment(['pesan' => 'Rombongan '.$lewat->rentang_tanggal.' sudah berangkat.']);

    expect($antre->fresh()->ditawarkan_pada)->toBeNull();
});

test('kursi tidak bisa ditahan pada rombongan yang sudah ditutup', function () {
    $paket = dtlPaket();
    $tutup = dtlRombongan($paket, 30, 10, aktif: false);
    $antre = dtlAntre($paket);

    $this->withHeaders(dtlKepala())
        ->postJson("/api/v1/daftar-tunggu/{$antre->id}/tawarkan", ['keberangkatan_id' => $tutup->id])
        ->assertStatus(422);

    expect($antre->fresh()->ditawarkan_pada)->toBeNull();
});

test('rombongan enam orang tidak bisa ditahankan kursi yang sisanya dua', function () {
    /*
     | Pelepas kursi otomatis sudah membandingkannya sejak awal — jalur manual
     | tidak pernah. Jadi admin bisa menjanjikan enam kursi pada rombongan
     | yang sisanya dua, dan lembar pemilih di lemon bahkan MENULIS "sisa 2"
     | di sebelahnya tanpa seorang pun membandingkannya.
     |
     | Yang ditahan di sini persis cacat yang membuat seluruh pencatatan
     | tawaran ini dibuat: orang datang ke titik jemput tanpa kursi.
     */
    $paket = dtlPaket();
    $kb = dtlRombongan($paket, 30, kuota: 10);

    // Delapan kursi sudah terpakai, sisa dua.
    dtlDaftarkan($paket, $kb, '081288880000', 8)->update(['status' => 'lunas']);

    $antre = dtlAntre($paket, ['nama' => 'Rombongan Enam', 'jumlah_peserta' => 6]);

    $balasan = $this->withHeaders(dtlKepala())
        ->postJson("/api/v1/daftar-tunggu/{$antre->id}/tawarkan", ['keberangkatan_id' => $kb->id])
        ->assertStatus(422);

    // Pesannya menyebut DUA angkanya, bukan cuma "kursinya kurang": yang
    // membacanya harus bisa memutuskan tanpa membuka layar lain.
    expect($balasan->json('pesan'))->toContain('sisanya 2 kursi')->toContain('butuh 6');
    expect($antre->fresh()->ditawarkan_pada)->toBeNull();
});

test('menahan kursi TIDAK menandai sudah dihubungi', function () {
    /*
     | Sampai 31 Des 2026 keduanya dipasang sekaligus, dengan alasan admin toh
     | akan langsung membuka WhatsApp. Tetapi yang menahan lalu belum sempat
     | menelepon melihat barisnya sudah hijau "Sudah dihubungi" — sementara
     | penanda di menu ikut turun. Orang yang benar-benar menunggu telepon
     | hilang dari hitungan, persis kebalikan dari gunanya penanda itu.
     */
    $paket = dtlPaket();
    $kb = dtlRombongan($paket, 30);
    $antre = dtlAntre($paket);

    $this->withHeaders(dtlKepala())
        ->postJson("/api/v1/daftar-tunggu/{$antre->id}/tawarkan", ['keberangkatan_id' => $kb->id])
        ->assertOk();

    $segar = $antre->fresh();

    expect($segar->ditawarkan_pada)->not->toBeNull();
    expect($segar->dihubungi_pada)->toBeNull();

    // Dan tombol WhatsApp-lah yang memasangnya — satu perbuatan, satu penanda.
    $this->withHeaders(dtlKepala())
        ->postJson("/api/v1/daftar-tunggu/{$antre->id}/dihubungi")->assertOk();

    expect($antre->fresh()->dihubungi_pada)->not->toBeNull();
});

/* ========================= 5. Catatan & tambah manual ==================== */

test('catatan tersimpan dan ikut tercari', function () {
    $paket = dtlPaket();
    $antre = dtlAntre($paket, ['nama' => 'Bu Ratna']);

    $this->withHeaders(dtlKepala())
        ->patchJson("/api/v1/daftar-tunggu/{$antre->id}/catatan",
            ['catatan' => 'Minta dikabari Februari saja.'])
        ->assertOk();

    expect($antre->fresh()->catatan)->toBe('Minta dikabari Februari saja.');

    // Dicari lewat ISI catatannya: yang diingat admin justru kata itu, bukan
    // ejaan nama yang sudah ia lupa.
    $hasil = $this->withHeaders(dtlKepala())
        ->getJson('/api/v1/daftar-tunggu?cari=Februari')->assertOk();

    expect($hasil->json('data'))->toHaveCount(1);
    expect($hasil->json('data.0.catatan'))->toBe('Minta dikabari Februari saja.');
});

test('catatan kosong berarti dihapus, bukan ditolak', function () {
    // Satu-satunya cara membatalkan catatan yang salah ketik.
    $paket = dtlPaket();
    $antre = dtlAntre($paket, ['catatan' => 'Salah ketik']);

    $this->withHeaders(dtlKepala())
        ->patchJson("/api/v1/daftar-tunggu/{$antre->id}/catatan", ['catatan' => '   '])
        ->assertOk();

    expect($antre->fresh()->catatan)->toBeNull();
});

test('admin bisa menambahkan orang ke antrean', function () {
    /*
     | Borang publik hanya terbuka pada paket yang kuotanya habis, dan hanya
     | bisa dipakai orang yang membuka halamannya sendiri. Yang menelepon
     | kantor — sebagian besar peminat — tidak punya jalan masuk sama sekali.
     */
    $paket = dtlPaket();
    $kb = dtlRombongan($paket, 30);

    $this->withHeaders(dtlKepala())
        ->postJson('/api/v1/daftar-tunggu', [
            'travel_package_id' => $paket->id,
            'nama' => 'Pak Bambang',
            'whatsapp' => '0812-7777-8888',
            'email' => 'bambang@contoh.test',
            'jumlah_peserta' => 4,
            'catatan' => 'Menelepon kantor, minta dikabari kalau ada kursi.',
            'keberangkatan_diminati_id' => $kb->id,
        ])
        ->assertStatus(201);

    $antre = DaftarTunggu::firstOrFail();

    expect($antre->nama)->toBe('Pak Bambang');
    // Nomornya diseragamkan oleh kait modelnya, sama seperti jalur publik.
    expect($antre->whatsapp)->toBe('081277778888');
    expect($antre->keberangkatan_diminati_id)->toBe($kb->id);
});

test('menambah nomor yang sudah antre memperbarui barisnya, tidak menggandakannya', function () {
    $paket = dtlPaket();
    dtlAntre($paket, ['nama' => 'Lama', 'whatsapp' => '0812-9999-0000', 'jumlah_peserta' => 2]);

    $this->withHeaders(dtlKepala())
        ->postJson('/api/v1/daftar-tunggu', [
            'travel_package_id' => $paket->id,
            'nama' => 'Lama', 'whatsapp' => '08129999 0000', 'jumlah_peserta' => 5,
        ])->assertStatus(201);

    expect(DaftarTunggu::count())->toBe(1);
    expect(DaftarTunggu::first()->jumlah_peserta)->toBe(5);
});

test('tanggal milik trip lain ditolak saat admin menambahkan', function () {
    $paket = dtlPaket();
    $lain = dtlRombongan(dtlPaket('Trip Lain'), 20);

    $this->withHeaders(dtlKepala())
        ->postJson('/api/v1/daftar-tunggu', [
            'travel_package_id' => $paket->id,
            'nama' => 'Salah Tanggal', 'whatsapp' => '0812-1111-2222',
            'jumlah_peserta' => 1, 'keberangkatan_diminati_id' => $lain->id,
        ])
        ->assertStatus(422)
        ->assertJsonFragment(['pesan' => 'Tanggal itu bukan milik trip yang dipilih.']);

    expect(DaftarTunggu::count())->toBe(0);
});

/* ===================== 6. Penyaring "perlu dihubungi" ==================== */

test('saringan perlu_dihubungi menyaring di server, bukan sehalaman', function () {
    /*
     | Angkanya sudah lama tampil di layar admin tetapi tidak bisa ditekan —
     | angka yang menyebut pekerjaan tanpa mengantar ke pekerjaannya.
     | Menyaringnya di sisi lemon tidak bisa: daftarnya berhalaman, dan
     | menyaring satu halaman membuat jumlahnya berbohong.
     */
    $paket = dtlPaket();

    dtlAntre($paket, ['nama' => 'Perlu Telepon', 'dikabari_pada' => now()]);
    dtlAntre($paket, ['nama' => 'Punya Email', 'email' => 'a@b.test', 'dikabari_pada' => now()]);
    dtlAntre($paket, ['nama' => 'Belum Terbuka']);
    dtlAntre($paket, ['nama' => 'Sudah Ditelepon', 'dikabari_pada' => now(), 'dihubungi_pada' => now()]);

    $hasil = $this->withHeaders(dtlKepala())
        ->getJson('/api/v1/daftar-tunggu?perlu_dihubungi=1')->assertOk();

    expect($hasil->json('data'))->toHaveCount(1);
    expect($hasil->json('data.0.nama'))->toBe('Perlu Telepon');

    // Angkanya TIDAK ikut tersaring: ia dibandingkan dengan penanda di menu,
    // yang menghitung seluruh antrean.
    expect($hasil->json('meta.perlu_dihubungi'))->toBe(1);
});

/* ====================== 7. Antrean basi dibersihkan ====================== */

test('antrean yang tanggalnya sudah lewat dikeluarkan', function () {
    /*
     | Angka "menunggu kursi" dipakai memutuskan apakah permintaan yang
     | tertahan cukup besar untuk membuka keberangkatan tambahan. Antrean yang
     | memuat orang-orang dari musim lalu membuat angka itu naik terus tanpa
     | pernah turun — dan keputusan yang diambil dari angka yang tidak pernah
     | turun adalah keputusan yang salah.
     */
    $paket = dtlPaket();
    $lewat = dtlRombongan($paket, -60);
    $nanti = dtlRombongan($paket, 30);

    $basi = dtlAntre($paket, ['nama' => 'Musim Lalu', 'keberangkatan_diminati_id' => $lewat->id]);
    $hidup = dtlAntre($paket, ['nama' => 'Masih Nunggu', 'keberangkatan_diminati_id' => $nanti->id]);
    $bebas = dtlAntre($paket, ['nama' => 'Tanggal Mana Saja']);

    $this->artisan('orcha:bersihkan-antrean')->assertSuccessful();

    expect(DaftarTunggu::find($basi->id))->toBeNull();
    expect(DaftarTunggu::find($hidup->id))->not->toBeNull();
    // Yang tidak menyebut tanggal masih punya satu tanggal hidup di paketnya.
    expect(DaftarTunggu::find($bebas->id))->not->toBeNull();
});

test('tenggang 30 hari dihormati', function () {
    // Orang yang menunggu tanggal 20 sering masih mau tanggal berikutnya, dan
    // admin biasanya baru sempat menyapu antrean beberapa minggu kemudian.
    $paket = dtlPaket();
    $baruLewat = dtlRombongan($paket, -5);

    $antre = dtlAntre($paket, ['keberangkatan_diminati_id' => $baruLewat->id]);

    $this->artisan('orcha:bersihkan-antrean')->assertSuccessful();
    expect(DaftarTunggu::find($antre->id))->not->toBeNull();

    $this->artisan('orcha:bersihkan-antrean --hari=0')->assertSuccessful();
    expect(DaftarTunggu::find($antre->id))->toBeNull();
});

test('paket yang jadwalnya belum disusun TIDAK ikut dibersihkan', function () {
    /*
     | Itu paket yang tanggalnya memang belum terbit, dan orang yang
     | menunggunya justru yang paling layak dikabari begitu tanggalnya ada.
     | Dibuang di sini, ia hilang tepat sebelum berguna.
     */
    $paket = dtlPaket('Belum Ada Jadwal');
    $antre = dtlAntre($paket);

    $this->artisan('orcha:bersihkan-antrean')->assertSuccessful();

    expect(DaftarTunggu::find($antre->id))->not->toBeNull();
});

test('percobaan tidak menghapus apa pun', function () {
    $paket = dtlPaket();
    $lewat = dtlRombongan($paket, -60);
    $antre = dtlAntre($paket, ['keberangkatan_diminati_id' => $lewat->id]);

    $this->artisan('orcha:bersihkan-antrean --percobaan')->assertSuccessful();

    expect(DaftarTunggu::find($antre->id))->not->toBeNull();
});

/* ================= 8. Nomor antrean per trip, bukan per halaman ========== */

test('nomor antrean dihitung per trip dan tidak berubah oleh halaman', function () {
    /*
     | Yang ditanyakan orang yang menelepon adalah "saya nomor berapa", dan
     | jawabannya harus sama berapa pun halaman yang sedang dibuka admin.
     | Nomor urut baris di layar menjawab pertanyaan lain — "yang keberapa di
     | halaman ini" — yang tidak pernah ditanyakan siapa pun.
     |
     | Dibuktikan dengan urutan daftar yang SENGAJA berbeda dari urutan
     | antrean: yang sudah dikabari turun ke bawah, tetapi nomor antreannya
     | tidak ikut turun.
     */
    $paket = dtlPaket();

    $pertama = dtlAntre($paket, ['nama' => 'Antre Pertama']);
    $pertama->forceFill(['created_at' => now()->subDays(10)])->save();

    $kedua = dtlAntre($paket, ['nama' => 'Antre Kedua']);
    $kedua->forceFill(['created_at' => now()->subDays(5)])->save();

    // Yang pertama sudah dikabari, jadi ia justru tampil PALING BAWAH.
    $pertama->update(['dikabari_pada' => now()]);

    $data = collect($this->withHeaders(dtlKepala())
        ->getJson('/api/v1/daftar-tunggu')->assertOk()->json('data'));

    expect($data->firstWhere('nama', 'Antre Pertama')['antrean_ke'])->toBe(1);
    expect($data->firstWhere('nama', 'Antre Kedua')['antrean_ke'])->toBe(2);
    expect($data->firstWhere('nama', 'Antre Kedua')['antrean_dari'])->toBe(2);

    // Dan antrean trip LAIN tidak ikut dihitung: nomornya mulai dari satu lagi.
    $lain = dtlPaket('Trip Lain');
    dtlAntre($lain, ['nama' => 'Sendirian']);

    $data2 = collect($this->withHeaders(dtlKepala())
        ->getJson('/api/v1/daftar-tunggu?cari=Sendirian')->assertOk()->json('data'));

    expect($data2->first()['antrean_ke'])->toBe(1);
    expect($data2->first()['antrean_dari'])->toBe(1);
});

test('uuid paketnya ikut dikirim', function () {
    // Tanpa itu tombol "daftarkan orang ini" di lemon cuma bisa mengantar ke
    // daftar paket, dan admin mencari tripnya lagi dengan tangan.
    $paket = dtlPaket();
    dtlAntre($paket);

    $data = $this->withHeaders(dtlKepala())
        ->getJson('/api/v1/daftar-tunggu')->assertOk()->json('data.0');

    expect($data['paket_uuid'])->toBe($paket->uuid);
});
