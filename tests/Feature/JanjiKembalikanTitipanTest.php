<?php

/*
| Kelebihan bayar yang dipilih DIKEMBALIKAN akhirnya punya tempat.
|
| Dua pintu kelebihan bayar — verifikasi bukti transfer dan perpindahan
| paket — sama-sama menanyakan "dikembalikan atau disimpan jadi titipan".
| Pilihan "titipan" melahirkan satu baris. Pilihan "dikembalikan" sampai
| 28 Desember 2026 melahirkan NOL baris: cuma satu catatan di jejak audit,
| yang tidak pernah dibuka sampai ada yang mencarinya.
|
| Akibatnya persis cacat yang ditambal sehari sebelumnya lewat jalan yang
| berbeda — kami berutang sejumlah uang kepada seseorang, pesanannya lunas,
| tripnya jalan, dan satu-satunya yang mengingat utang itu adalah pelanggan.
|
| Yang dijaga di sini BUKAN "ada barisnya" (itu dijaga di berkas masing-masing
| pintu), melainkan apa yang dilakukan janji itu SESUDAH barisnya ada:
| ia bisa dicari, ia dihitung terpisah, pelanggannya dikabari dengan kalimat
| yang benar, dan ia bisa dicabut kalau pelanggannya berubah pikiran.
*/

use App\Mail\PemberitahuanFormulir;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use Illuminate\Support\Facades\Mail;

function jktKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-janji-kembali');
    config()->set('orcha.api.ip_diizinkan', []);
    config()->set('orcha.email_pemberitahuan', 'halo@orcha.test');

    return ['X-Orcha-Key' => 'kunci-uji-janji-kembali', 'Accept' => 'application/json'];
}

/** Pesanan asal yang melahirkan uangnya — di situlah alamat emailnya. */
function jktPesanan(string $kode = 'OT-2412-ABCDEF', ?string $email = 'eva@contoh.test'): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'kode' => $kode, 'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'email' => $email, 'jumlah_peserta' => 2, 'total_harga' => 2_000_000,
        'status_pendaftaran' => 'dikonfirmasi',
    ]);
}

function jktTitipan(array $ubah = []): SaldoPelanggan
{
    return SaldoPelanggan::create(array_merge([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'nominal' => 300_000, 'asal_kode' => 'OT-2412-ABCDEF',
        'alasan' => 'Kelebihan bayar', 'dicatat_oleh' => 'admin uji',
    ], $ubah));
}

/** Isi semua surat yang terkirim, digabung. Kosong kalau tidak ada. */
function jktIsi(): string
{
    // Mail::sent(), BUKAN assertSent(): assertSent gagal sendiri ketika tidak
    // ada surat sama sekali, jadi penjaga yang hendak membuktikan "tidak ada
    // surat" merah karena alat ukurnya.
    return Mail::sent(PemberitahuanFormulir::class)
        ->map(fn ($surat) => $surat->envelope()->subject."\n".$surat->render())
        ->implode("\n");
}

test('janjinya bisa DICARI — daftarnya punya saringannya sendiri', function () {
    /*
     | Ini seluruh gunanya penanda itu. Baris yang ada di tabel tapi tidak
     | bisa disaring sama berharganya dengan baris yang tidak ada: admin
     | yang hendak membereskan pengembalian hari itu harus membuka 12
     | halaman dan membaca kolom alasan satu per satu.
     */
    jktTitipan(['nominal' => 300_000, 'minta_kembali' => true]);
    jktTitipan(['nominal' => 500_000, 'minta_kembali' => false]);

    $balasan = $this->getJson('/api/v1/saldo?keadaan=minta_kembali', jktKepala())->assertOk();

    expect($balasan->json('meta.total'))->toBe(1);
    expect((int) $balasan->json('data.0.nominal'))->toBe(300_000);
    expect($balasan->json('data.0.minta_kembali'))->toBeTrue();
});

test('angkanya dihitung TERPISAH dari yang mengendap — dua tenggat yang berbeda', function () {
    /*
     | Titipan yang mengendap tidak mendesak: tidak ada yang rusak kalau ia
     | didiamkan seminggu lagi. Yang sudah dijanjikan kembali mendesak —
     | pelanggannya sudah diberi tahu, dan tiap hari yang lewat adalah hari
     | ia menunggu sesuatu yang sudah dijanjikan. Satu angka untuk dua hal
     | yang berbeda tenggatnya membuat yang mendesak ikut terbaca santai.
     */
    jktTitipan(['nominal' => 300_000, 'minta_kembali' => true]);
    jktTitipan(['nominal' => 700_000, 'minta_kembali' => true]);
    jktTitipan(['nominal' => 500_000]);

    $ringkasan = $this->getJson('/api/v1/saldo', jktKepala())->assertOk()->json('meta.ringkasan');

    expect($ringkasan['minta_kembali_jumlah'])->toBe(2);
    expect($ringkasan['minta_kembali_nominal'])->toBe(1_000_000);
    expect($ringkasan['minta_kembali_teks'])->toBe('Rp 1.000.000');
    // Angka "masih kami pegang" TIDAK berkurang: uangnya memang masih ada
    // di kas kami sampai benar-benar ditransfer.
    expect($ringkasan['tersedia_nominal'])->toBe(1_500_000);
});

test('yang sudah DIKEMBALIKAN tidak lagi terhitung menunggu', function () {
    /*
     | Penandanya tidak dihapus saat uangnya ditransfer — ia tetap
     | menjelaskan kenapa baris itu lahir. Yang menentukan keadaannya
     | `dikembalikan_pada`, dan daftarnya wajib ikut itu. Tanpa ini,
     | pengembalian yang sudah selesai tetap muncul di daftar tagihan dan
     | ditransfer dua kali.
     */
    $satu = jktTitipan(['minta_kembali' => true]);

    $this->postJson("/api/v1/saldo/{$satu->id}/kembalikan", [
        'nominal' => 300_000, 'cara' => 'tunai', 'atas_nama' => 'Bu Eva',
    ], jktKepala())->assertOk();

    $ringkasan = $this->getJson('/api/v1/saldo', jktKepala())->assertOk()->json('meta.ringkasan');

    expect($ringkasan['minta_kembali_jumlah'])->toBe(0);
    expect($satu->fresh()->minta_kembali)->toBeTrue();
});

test('pelanggannya dikabari dengan kalimat yang BERBEDA, bukan kalimat titipan biasa', function () {
    /*
     | Yang menentukan di sini bukan sopan santun.
     |
     | Pelanggan yang sudah memilih uangnya kembali lalu menerima surat
     | "pesan lagi dengan nomor yang sama untuk memakainya" akan mengira
     | permintaannya tidak sampai. Lalu ia menagih lewat WhatsApp, dan admin
     | yang menerimanya tidak tahu apa-apa — persis keadaan yang hendak
     | dihindari seluruh rangkaian surat ini.
     */
    Mail::fake();
    jktPesanan();

    $this->postJson('/api/v1/saldo', [
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva', 'nominal' => 300_000,
        'asal_kode' => 'OT-2412-ABCDEF', 'minta_kembali' => true,
    ], jktKepala())->assertStatus(201);

    $isi = jktIsi();

    expect($isi)->toContain('Kelebihan Bayar Anda Akan Kami Kembalikan')
        // Nomor rekeningnya DIMINTA, tidak ditebak: rekening pengirim
        // transfer sering bukan rekening pemesan (dibayarkan kantor, orang
        // tua, ketua rombongan), dan uang yang dikirim ke rekening yang
        // salah tidak bisa ditarik.
        ->toContain('nomor rekening')
        ->not->toContain('Uang Anda Kami Simpan Sebagai Titipan');
});

test('titipan BIASA tetap mendapat kalimat lamanya, tidak ikut berubah', function () {
    Mail::fake();
    jktPesanan();

    $this->postJson('/api/v1/saldo', [
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva', 'nominal' => 300_000,
        'asal_kode' => 'OT-2412-ABCDEF',
    ], jktKepala())->assertStatus(201);

    expect(jktIsi())->toContain('Uang Anda Kami Simpan Sebagai Titipan')
        ->not->toContain('Kelebihan Bayar Anda Akan Kami Kembalikan');
});

test('janjinya bisa DICABUT kalau pelanggannya berubah pikiran', function () {
    /*
     | Terjadi sungguhan dan dua arah: yang minta uangnya kembali lalu
     | memutuskan ikut trip berikutnya, dan yang titipannya dicatat biasa
     | lalu seminggu kemudian menelepon minta dikembalikan.
     |
     | Tanpa jalur ini satu-satunya cara adalah MENGHAPUS lalu mencatat
     | ulang — yang membuat titipan berumur enam bulan terbaca sebagai
     | titipan baru dan hilang dari daftar "sudah lama diam".
     */
    $satu = jktTitipan(['minta_kembali' => true]);

    $balasan = $this->patchJson("/api/v1/saldo/{$satu->id}", [
        'whatsapp' => '081234567890', 'asal_kode' => 'OT-2412-ABCDEF',
        'minta_kembali' => false,
    ], jktKepala())->assertOk();

    expect($satu->fresh()->minta_kembali)->toBeFalse();
    // Perubahannya DISEBUT di balasannya: "Tidak ada yang berubah" atas
    // perubahan yang benar-benar terjadi membuat admin menekannya lagi.
    expect($balasan->json('berubah'))->toContain('minta_kembali');
    expect($balasan->json('pesan'))->toBe('Titipan dibetulkan.');
});

test('janjinya bisa DIBUAT belakangan, pada titipan yang sudah lama berdiri', function () {
    $satu = jktTitipan();

    $this->patchJson("/api/v1/saldo/{$satu->id}", [
        'whatsapp' => '081234567890', 'asal_kode' => 'OT-2412-ABCDEF',
        'minta_kembali' => true,
    ], jktKepala())->assertOk();

    expect($satu->fresh()->minta_kembali)->toBeTrue();
    // Umurnya TIDAK ikut tereset: itulah seluruh gunanya mengubah alih-alih
    // menghapus lalu mencatat ulang.
    expect($satu->fresh()->created_at->toDateString())->toBe($satu->created_at->toDateString());
});

test('mengubah hal lain tidak diam-diam mencabut janjinya', function () {
    /*
     | `sometimes` di validatornya yang menjaga ini. Tanpa itu, membetulkan
     | nomor WhatsApp lewat jendela yang tidak memuat kotak janjinya akan
     | mengirim larik tanpa kunci `minta_kembali` — dan janji yang hilang
     | diam-diam tidak akan ketahuan sampai pelanggannya menagih.
     */
    $satu = jktTitipan(['minta_kembali' => true]);

    $this->patchJson("/api/v1/saldo/{$satu->id}", [
        'whatsapp' => '081298765432', 'asal_kode' => 'OT-2412-ABCDEF',
    ], jktKepala())->assertOk();

    expect($satu->fresh()->minta_kembali)->toBeTrue();
    expect($satu->fresh()->whatsapp)->toBe('081298765432');
});
