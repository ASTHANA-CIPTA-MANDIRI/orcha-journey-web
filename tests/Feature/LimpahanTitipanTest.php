<?php

/*
| Titipan DILIMPAHKAN ke orang lain — akhir KEEMPAT sebuah titipan.
|
| Keadaannya datang dari pemilik proyek, 30 Desember 2026: Joko punya
| titipan, saudaranya Biwi punya pesanan SENDIRI, dan Joko memperbolehkan
| titipannya dipakai Biwi. Titipan terikat ke nomor WhatsApp (PakaiSaldo
| mencarinya lewat `milik($pendaftaran->whatsapp)`), jadi tanpa jalur ini
| pesanan Biwi dijawab "tidak ada titipan saldo atas nomor WhatsApp pemesan
| ini".
|
| Yang terjadi tanpa jalur ini bukan "admin tidak bisa" — ia tetap bisa,
| lewat dua jalan pintas yang keduanya merusak:
|
|   1. nomor JOKO ditulis sebagai kontak pesanan Biwi → semua pengingat dan
|      kabar keberangkatan Biwi dikirim ke Joko, data kontaknya rusak;
|   2. titipan baru dicatat tangan atas nama Biwi TANPA menutup punya Joko →
|      uang yang cuma ada sekali tercatat dua kali.
|
| Yang dijaga di berkas ini, hampir semuanya soal uang:
|   - baris pemberi BERHENTI tersedia (ini penjaga terpenting di sini),
|   - jumlah uang di sistem TIDAK BERUBAH oleh pelimpahan,
|   - pelimpahan sebagian memecah barisnya, bukan mengubah nominalnya,
|   - penerimanya benar-benar bisa MEMBAYAR pesanannya sendiri dengan itu,
|   - bukti izinnya wajib, dan berkasnya tidak mendarat di disk publik,
|   - pembatalan memulangkan uangnya tanpa membuka kembali baris mana pun.
*/

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\BerkasRahasia;
use App\Support\PakaiSaldo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function ltKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-limpahan');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-limpahan', 'Accept' => 'application/json'];
}

/** Titipan milik JOKO — pihak yang memberi. */
function ltTitipan(int $nominal = 2_000_000, string $wa = '081234567890'): SaldoPelanggan
{
    return SaldoPelanggan::create([
        'whatsapp' => $wa, 'nama' => 'Joko', 'nominal' => $nominal,
        'asal_kode' => 'OT-2412-JOKO01', 'alasan' => 'Rombongan berkurang 2 orang',
        'dicatat_oleh' => 'admin uji',
    ]);
}

/** Muatan pelimpahan yang sah, supaya tiap uji cuma menyebut yang berbeda. */
function ltMuatan(array $ubah = []): array
{
    return array_merge([
        'ke_whatsapp' => '081299990000',
        'ke_nama' => 'Biwi',
        'bukti' => UploadedFile::fake()->image('izin-joko.jpg'),
    ], $ubah);
}

/** Berapa uang pelanggan yang MASIH kami pegang, seluruh tabel. */
function ltTotalTersedia(): int
{
    return (int) SaldoPelanggan::query()->tersedia()->sum('nominal');
}

beforeEach(function () {
    // Buktinya benar-benar ditulis, tapi ke disk palsu: uji yang menulis ke
    // disk sungguhan meninggalkan berkas yang tidak pernah dibersihkan, dan
    // yang ditulis di sini tangkapan percakapan orang.
    Storage::fake('rahasia');
    Storage::fake('public');
});

test('pelimpahan penuh menutup baris pemberi dan menerbitkan baris penerima', function () {
    $joko = ltTitipan();

    $balas = $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala());

    $balas->assertOk()
        ->assertJsonPath('data.dilimpahkan', true)
        ->assertJsonPath('data.dilimpahkan_nominal', 2000000)
        ->assertJsonPath('data.keadaan', 'dilimpahkan')
        // Nominal baris lama TIDAK diubah. Doktrin tabel ini sejak awal:
        // angka yang semula dititipkan adalah angka yang dipersoalkan
        // pelanggan setengah tahun kemudian.
        ->assertJsonPath('data.nominal', 2000000)
        // Tidak ada sisa: yang dilimpahkan seluruhnya.
        ->assertJsonPath('sisa', null)
        ->assertJsonPath('penerima.nominal', 2000000)
        ->assertJsonPath('penerima.nama', 'Biwi')
        ->assertJsonPath('penerima.keadaan', 'tersedia');

    // Nomornya tersimpan dalam bentuk yang SUDAH dinormalkan, sama seperti
    // kolom whatsapp — kalau tidak, baris penerima tidak akan pernah ketemu
    // lewat pencarian mana pun.
    expect($balas->json('penerima.whatsapp'))->toBe('081299990000');

    // Jejaknya DUA ARAH, dan dua-duanya dipakai di meja kerja: Joko
    // bertanya "titipan saya ke mana", Biwi bertanya "uang ini dari siapa".
    expect($balas->json('data.dilimpahkan_ke'))->toBe('081299990000');
    expect($balas->json('data.dilimpahkan_ke_nama'))->toBe('Biwi');
    expect($balas->json('penerima.limpahan_dari'))->toBe('081234567890');
    expect($balas->json('penerima.limpahan_dari_nama'))->toBe('Joko');
    expect($balas->json('penerima.limpahan_dari_id'))->toBe($joko->id);

    // asal_kode-nya IKUT, bukan dikosongkan: yang menelusurinya nanti tetap
    // harus sampai ke pesanan yang melahirkan uangnya.
    expect($balas->json('penerima.asal_kode'))->toBe('OT-2412-JOKO01');
});

test('baris pemberi BERHENTI tersedia begitu dilimpahkan', function () {
    /*
     | Penjaga terpenting di berkas ini.
     |
     | scopeTersedia() sampai 30 Des 2026 cuma memeriksa dua kolom —
     | terpakai_pada dan dikembalikan_pada. Pelimpahan adalah akhir KEEMPAT,
     | dan kolomnya sendiri; lupa menambahkannya ke scope itu berarti baris
     | Joko tetap terhitung tersedia SETELAH uangnya berdiri sebagai titipan
     | Biwi. Uang yang cuma ada sekali bisa dibelanjakan dua kali, dan tidak
     | ada satu pun galat yang melempar saat itu terjadi — yang dirugikan
     | pelanggan berikutnya, yang tagihannya "dibayar" dengan uang yang
     | tidak ada.
     */
    $joko = ltTitipan();

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    expect(SaldoPelanggan::query()->milik('081234567890')->tersedia()->sum('nominal'))
        ->toBe(0);
});

test('pelimpahan tidak menambah maupun mengurangi uang pelanggan di sistem', function () {
    // Ditanya sebagai SATU angka, bukan per orang: yang tidak boleh berubah
    // adalah "berapa uang pelanggan yang masih kami pegang". Dua angka per
    // orang yang masing-masing benar tetap bisa berjumlah salah.
    ltTitipan();

    $sebelum = ltTotalTersedia();

    $joko = SaldoPelanggan::first();
    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    expect(ltTotalTersedia())->toBe($sebelum);
});

test('pelimpahan sebagian memecah barisnya, bukan mengubah nominalnya', function () {
    $joko = ltTitipan(2_000_000);

    $balas = $this->post(
        "/api/v1/saldo/{$joko->id}/limpahkan",
        ltMuatan(['nominal' => 750_000]),
        ltKepala(),
    );

    $balas->assertOk()
        ->assertJsonPath('data.nominal', 2000000)          // tidak diubah
        ->assertJsonPath('data.dilimpahkan_nominal', 750000)
        ->assertJsonPath('penerima.nominal', 750000)
        ->assertJsonPath('sisa.nominal', 1250000)
        ->assertJsonPath('sisa.whatsapp', '081234567890');

    // Tiga baris, bukan dua: pemberi (tertutup), penerima, sisa pemberi.
    expect(SaldoPelanggan::count())->toBe(3);

    // Dan yang masih bisa dipakai Joko tinggal sisanya.
    expect((int) SaldoPelanggan::query()->milik('081234567890')->tersedia()->sum('nominal'))
        ->toBe(1_250_000);
});

test('penerimanya benar-benar bisa membayar pesanannya SENDIRI dengan titipan itu', function () {
    /*
     | Inti seluruh fitur, diuji dari ujung ke ujung.
     |
     | Yang diminta pemilik proyek bukan "catatannya pindah", melainkan
     | "Biwi tinggal membayar kekurangannya". Uji yang berhenti di baris
     | basis data membuktikan pencatatannya rapi dan tidak membuktikan satu
     | pun hal yang diminta.
     */
    $joko = ltTitipan(2_000_000);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    $paket = TravelPackage::create([
        'name' => 'Open Trip Bromo',
        'category' => 'open_trip',
        'price' => 5_000_000,
        'tanggal_berangkat' => now()->addDays(60)->toDateString(),
    ]);

    $pesanan = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name,
        'nama' => 'Biwi',
        'whatsapp' => '081299990000',
        'jumlah_peserta' => 1,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ]);

    $hasil = PakaiSaldo::untuk($pesanan, oleh: 'admin uji');

    expect($hasil['terpakai'])->toBe(2_000_000);

    // Dan sesudah dipakai, tidak ada yang tersisa di mana pun.
    expect(ltTotalTersedia())->toBe(0);
});

test('bukti izinnya WAJIB', function () {
    /*
     | Inilah pengamannya — bukan dialog konfirmasi, dan bukan kode klaim
     | yang sempat diusulkan.
     |
     | Kode adalah surat bawa: siapa pun yang membacanya membelanjakan uang
     | Joko, ia hidup di screenshot dan grup keluarga, dan tidak bisa
     | dicabut setelah terlihat. Pertanyaan yang benar-benar datang setengah
     | tahun kemudian juga bukan "kodenya benar" melainkan "SIAPA yang
     | mengizinkan" — dan yang menjawabnya cuma berkas ini.
     */
    $joko = ltTitipan();

    $muatan = ltMuatan();
    unset($muatan['bukti']);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", $muatan, ltKepala())
        ->assertStatus(422)
        ->assertJsonValidationErrors('bukti');

    // Dan tidak ada apa pun yang berpindah.
    expect(SaldoPelanggan::count())->toBe(1);
    expect(SaldoPelanggan::first()->dilimpahkan)->toBeFalse();
});

test('bukti izinnya tidak pernah mendarat di disk publik', function () {
    /*
     | Isinya tangkapan percakapan WhatsApp: ada nama, ada nomor, ada
     | kalimat pribadi dua orang. /storage tidak pernah meminta siapa pun
     | masuk, dan sekali alamatnya bocor ia terbuka selamanya.
     |
     | Yang hampir terlewat saat fitur ini ditulis: jalur PDF menyebut disk
     | 'rahasia' apa adanya, sedangkan jalur GAMBAR memilih disknya lewat
     | BerkasRahasia::FOLDER — jadi 'limpahan' yang lupa didaftarkan di sana
     | akan membuat justru bentuk yang paling sering dikirim admin
     | (tangkapan layar) yang terbuka bebas.
     */
    $joko = ltTitipan();

    $balas = $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    $jalur = $balas->json('data.dilimpahkan_bukti');

    expect($jalur)->not->toBeEmpty();
    expect(BerkasRahasia::rahasia($jalur))->toBeTrue();

    $relatif = ltrim(str_replace('/storage/', '', (string) $jalur), '/');

    Storage::disk('rahasia')->assertExists($relatif);
    Storage::disk('public')->assertMissing($relatif);
});

test('bukti PDF disimpan apa adanya, tidak dinamai webp', function () {
    // GambarWebp menamai berkas yang tidak terbaca sebagai gambar dengan
    // ".webp" lebih dulu, dan izin tertulis berbentuk PDF bernama .webp
    // tidak mau dibuka aplikasi mana pun.
    $joko = ltTitipan();

    $balas = $this->post(
        "/api/v1/saldo/{$joko->id}/limpahkan",
        ltMuatan(['bukti' => UploadedFile::fake()->create('izin.pdf', 40, 'application/pdf')]),
        ltKepala(),
    )->assertOk();

    expect($balas->json('data.dilimpahkan_bukti'))->toEndWith('.pdf');
});

test('nomor penerima yang sama dengan pemiliknya ditolak', function () {
    /*
     | Bukan kecerewetan. Pelimpahan ke diri sendiri menutup satu baris dan
     | membuka satu baris yang isinya sama persis — tidak ada yang berubah
     | selain riwayat jadi lebih panjang, dan admin yang salah ketik SATU
     | DIGIT tidak akan pernah tahu bahwa ia salah.
     |
     | Dikirim dalam ejaan yang BERBEDA ("0812-3456-7890" vs
     | "081234567890") supaya yang diuji perbandingan nomornya yang sudah
     | dinormalkan, bukan perbandingan teks apa adanya.
     */
    $joko = ltTitipan(2_000_000, '081234567890');

    $this->post(
        "/api/v1/saldo/{$joko->id}/limpahkan",
        ltMuatan(['ke_whatsapp' => '0812-3456-7890']),
        ltKepala(),
    )
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains((string) $p, 'sama dengan nomor pemilik'));

    expect(SaldoPelanggan::count())->toBe(1);
});

test('yang dilimpahkan tidak boleh lebih besar daripada barisnya', function () {
    /*
     | PESANNYA ikut dituntut, bukan cuma kode 422-nya — dan itu bukan
     | kerewelan: uji ini sempat HIJAU dengan pagarnya dicabut.
     |
     | Sebabnya ada pagar KEDUA di dalam kunci ("titipannya berubah barusan,
     | buka ulang halamannya") yang ikut menolak muatan ini. Kodenya sama,
     | jadi uji yang cuma melihat 422 tidak bisa membedakan pagar yang benar
     | dari pagar yang kebetulan kena. Yang diterima admin dalam keadaan itu
     | kalimat yang SALAH: tidak ada yang berubah barusan, ia cuma mengetik
     | angka yang lebih besar daripada titipannya — dan disuruh memuat ulang
     | halaman tidak akan pernah memperbaikinya.
     */
    $joko = ltTitipan(2_000_000);

    $this->post(
        "/api/v1/saldo/{$joko->id}/limpahkan",
        ltMuatan(['nominal' => 2_000_001]),
        ltKepala(),
    )
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains((string) $p, 'Rp 2.000.000')
            && str_contains((string) $p, 'jangan lebih dari itu'));

    expect(SaldoPelanggan::count())->toBe(1);
});

test('titipan yang sudah berakhir tidak bisa dilimpahkan', function (string $akhir) {
    /*
     | Ketiga akhir yang sudah ada diuji sekaligus, karena ketiganya gagal
     | dengan cara yang sama kalau pagarnya kurang: baris yang sudah habis
     | melahirkan baris penerima dari uang yang sudah tidak ada.
     */
    $joko = ltTitipan();

    match ($akhir) {
        'terpakai' => $joko->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2412-LAIN01']),
        'dikembalikan' => $joko->update([
            'dikembalikan_pada' => now(), 'dikembalikan_nominal' => 2_000_000,
            'dikembalikan_cara' => 'transfer', 'dikembalikan_ke' => 'BCA 123 a.n. Joko',
        ]),
        'dilimpahkan' => $joko->update([
            'dilimpahkan_pada' => now(), 'dilimpahkan_nominal' => 2_000_000,
            'dilimpahkan_ke' => '081299990000', 'dilimpahkan_ke_nama' => 'Biwi',
        ]),
    };

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())
        ->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(1);
})->with(['terpakai', 'dikembalikan', 'dilimpahkan']);

test('permintaan yang tiba dua kali tidak melipatgandakan uangnya', function () {
    /*
     | Dua tab yang sama-sama terbuka, atau satu klik ganda. Tanpa pagar
     | "sudah dilimpahkan", permintaan kedua menerbitkan baris penerima
     | KEDUA dari baris yang sama — dua juta di antaranya uang yang tidak
     | pernah ada.
     */
    $joko = ltTitipan(2_000_000);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();
    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertStatus(422);

    expect(ltTotalTersedia())->toBe(2_000_000);
    expect(SaldoPelanggan::count())->toBe(2);
});

test('pembatalan memulangkan uangnya tanpa membuka kembali baris mana pun', function () {
    /*
     | Pembatalan BUKAN membuka kembali baris yang sudah ditutup, melainkan
     | pelimpahan BALIK lewat jalur yang sama. Sekali ada keadaan di mana
     | sebuah kolom penutup kembali jadi null, tidak satu pun kolom di tabel
     | ini bisa dipercaya sebagai final.
     */
    $joko = ltTitipan(2_000_000);

    $balas = $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();
    $biwiId = $balas->json('penerima.id');

    $batal = $this->post("/api/v1/saldo/{$biwiId}/batal-limpahan", [], ltKepala())->assertOk();

    // Uangnya kembali atas nama Joko, utuh.
    expect((int) SaldoPelanggan::query()->milik('081234567890')->tersedia()->sum('nominal'))
        ->toBe(2_000_000);
    expect((int) SaldoPelanggan::query()->milik('081299990000')->tersedia()->sum('nominal'))
        ->toBe(0);

    // Dan tetap satu kali jumlahnya di seluruh sistem.
    expect(ltTotalTersedia())->toBe(2_000_000);

    // Baris Joko yang semula TETAP tertutup — tidak dibuka kembali.
    expect(SaldoPelanggan::find($joko->id)->dilimpahkan)->toBeTrue();

    // Barisnya dipulangkan atas nama yang benar, bukan sekadar ke nomornya.
    expect($batal->json('penerima.nama'))->toBe('Joko');
});

test('pelimpahan yang uangnya SUDAH DIPAKAI tidak bisa dibatalkan', function () {
    /*
     | Dan pesannya menyebut apa yang harus dilakukan sebagai gantinya.
     | "Tidak bisa" tanpa jalan keluar membuat admin mencari jalan sendiri —
     | yang di layar ini berarti menghapus baris, dan hilanglah satu-satunya
     | penjelasan dari mana pembayaran pesanan Biwi berasal.
     */
    $joko = ltTitipan(2_000_000);

    $balas = $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();
    $biwiId = $balas->json('penerima.id');

    SaldoPelanggan::find($biwiId)->update([
        'terpakai_pada' => now(), 'terpakai_kode' => 'OT-2412-BIWI01',
    ]);

    /*
     | Yang dituntut kalimat khusus PEMBATALAN, bukan kalimat umum "tidak
     | bisa dilimpahkan" — dan ini juga sempat hijau dengan pagarnya
     | dicabut, karena pagar umum di pastikanMasihTerbuka() ikut menolak
     | dengan kode dan kata kunci yang sama.
     |
     | Bedanya nyata di meja kerja: admin barusan menekan "Batalkan
     | limpahan", dan dijawab "tidak ada yang bisa DILIMPAHKAN" membuatnya
     | mengira ia salah tombol lalu mencari tombol lain — padahal yang perlu
     | ia tahu uangnya sudah jadi pembayaran pesanan Biwi.
     */
    $this->post("/api/v1/saldo/{$biwiId}/batal-limpahan", [], ltKepala())
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains((string) $p, 'OT-2412-BIWI01')
            && str_contains((string) $p, 'pelimpahannya tidak bisa dibatalkan')
            && str_contains((string) $p, 'pembayaran di pesanan itu'));
});

test('titipan biasa tidak punya pelimpahan untuk dibatalkan', function () {
    $joko = ltTitipan();

    $this->post("/api/v1/saldo/{$joko->id}/batal-limpahan", [], ltKepala())
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains((string) $p, 'bukan hasil pelimpahan'));
});

test('daftar titipan bisa disaring ke yang DILIMPAHKAN', function () {
    /*
     | Keadaan keempat tidak bisa diturunkan dari yang lain: barisnya bukan
     | terpakai (tidak ada pesanan yang memakainya), bukan dikembalikan
     | (tidak ada uang keluar rekening), dan jelas bukan tersedia. Tanpa
     | saringannya baris ini tidak bisa ditemukan sama sekali — padahal
     | justru inilah yang dicari admin ketika Joko bertanya "titipan saya
     | ke mana".
     */
    $joko = ltTitipan();
    ltTitipan(500_000, '081277770000');

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    $balas = $this->getJson('/api/v1/saldo?keadaan=dilimpahkan', ltKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(1);
    expect($balas->json('data.0.id'))->toBe($joko->id);
    expect($balas->json('data.0.dilimpahkan_ke_nama'))->toBe('Biwi');
});

/*
| ————— SALINAN KEDUA ATURAN "MASIH BISA DIPAKAI" —————
|
| Empat uji di bawah ini lahir dari satu temuan, dan temuannya bukan soal
| pelimpahan melainkan soal bentuk: aturan "titipan yang masih bisa dipakai"
| ternyata dieja di EMPAT tempat, dan menambah akhir keempat ke scope-nya
| saja meninggalkan tiga tempat lain yang masih mengeja aturan yang lama.
|
| Dua di antaranya cuma salah angka di layar. Dua sisanya UANG SUNGGUHAN
| KELUAR DARI REKENING untuk uang yang sudah bukan milik orang itu — dan
| tidak satu pun melempar galat saat terjadi.
*/

test('titipan yang sudah dilimpahkan tidak lagi dihitung sebagai milik pemberinya', function () {
    /*
     | Ringkasan per orang dihitung dengan SQL mentah demi satu kueri (lihat
     | PakaiSaldo::perNomor), dan itulah salinan kedua aturannya. Kalau
     | ia tertinggal, lencana di daftar pesanan menjanjikan uang yang sudah
     | berpindah — dan admin membacakannya ke pelanggan di telepon.
     */
    $joko = ltTitipan(2_000_000);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    $ringkas = PakaiSaldo::perNomor(['081234567890', '081299990000']);

    expect((int) ($ringkas['081234567890']['nominal'] ?? -1))->toBe(0);
    expect((int) ($ringkas['081299990000']['nominal'] ?? -1))->toBe(2_000_000);
});

test('uang yang dilimpahkan tetap bisa ditelusuri di riwayat per orang', function () {
    /*
     | "Pernah dititipkan" harus KETEMU dengan jumlah akhir-akhirnya. Itu
     | yang diminta pemilik proyek 29 Des 2026 sesudah satu nomor berjumlah
     | Rp 6.800.000 ditampilkan sebagai Rp 3.575.000 tanpa penjelasan.
     |
     | Uang yang pindah ke orang lain hilang dari "masih ada"; kalau ia juga
     | tidak muncul di satu pun kolom riwayat, selisih yang sama lahir lagi.
     */
    $joko = ltTitipan(2_000_000);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(['nominal' => 750_000]), ltKepala())
        ->assertOk();

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang&cari=081234567890', ltKepala())->assertOk();

    $orang = collect($balas->json('data'))->firstWhere('whatsapp', '081234567890');

    expect((int) $orang['nominal'])->toBe(1_250_000);          // yang masih ada
    expect((int) $orang['dilimpahkan'])->toBe(2_000_000);      // baris yang ditutup
    expect((int) $orang['pernah'])
        ->toBe((int) $orang['nominal'] + (int) $orang['terpakai']
            + (int) $orang['dikembalikan'] + (int) $orang['dilimpahkan']);
});

test('titipan yang sudah dilimpahkan tidak bisa dikembalikan jadi uang', function () {
    /*
     | Pagar yang paling mahal kalau hilang: uangnya sudah berdiri sebagai
     | titipan orang lain, jadi mentransfernya kembali ke pemilik lama
     | berarti uang sungguhan keluar dari rekening untuk uang yang sudah
     | bukan miliknya — sementara penerimanya tetap bisa memakainya. Kas
     | berkurang dua kali.
     */
    $joko = ltTitipan(2_000_000);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    $this->postJson("/api/v1/saldo/{$joko->id}/kembalikan", [
        'cara' => 'transfer', 'bank' => 'BCA',
        'nomor_rekening' => '1234567890', 'atas_nama' => 'Joko',
    ], ltKepala())
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains((string) $p, 'sudah dilimpahkan')
            && str_contains((string) $p, 'Batalkan dulu pelimpahannya'));

    // Dan tidak ada apa pun yang tercatat keluar.
    expect(SaldoPelanggan::find($joko->id)->dikembalikan)->toBeFalse();
});

test('titipan yang sudah dilimpahkan tidak bisa dihapus', function () {
    /*
     | Baris penerimanya menunjuk balik ke baris ini lewat limpahan_dari_id.
     | Menghapusnya meninggalkan titipan atas nama orang yang tidak pernah
     | memesan apa pun, tanpa satu pun jalan menjawab "uang ini dari siapa"
     | — dan pembatalan pelimpahannya ikut mati karena baris asalnya hilang.
     */
    $joko = ltTitipan(2_000_000);

    $this->post("/api/v1/saldo/{$joko->id}/limpahkan", ltMuatan(), ltKepala())->assertOk();

    $this->deleteJson("/api/v1/saldo/{$joko->id}", [], ltKepala())
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains((string) $p, 'sudah dilimpahkan'));

    expect(SaldoPelanggan::find($joko->id))->not->toBeNull();
});
