<?php

/*
| Membetulkan titipan yang salah catat.
|
| Yang paling sering salah dan paling mahal: NOMOR WHATSAPP-nya. Nomor itu
| kunci pemiliknya — satu digit meleset berarti titipannya menempel pada
| orang yang tidak pernah menitipkan apa-apa, dan pemilik yang benar
| dianggap tidak punya titipan SELAMANYA. Tidak ada jalur mana pun yang bisa
| menemukannya kembali, karena pencariannya juga lewat nomor.
|
| Sampai 28 Desember 2026 satu-satunya cara membetulkannya adalah MENGHAPUS
| barisnya lalu mencatat ulang — yang berarti titipan yang sudah berumur
| enam bulan kehilangan tanggalnya dan terbaca sebagai titipan baru.
|
| NOMINALNYA sengaja TIDAK bisa diubah di sini. Itu keputusan, bukan
| kelalaian; alasannya diuji di bawah.
*/

use App\Models\JejakAudit;
use App\Models\Pelanggan\SaldoPelanggan;

function utKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-ubah-titipan');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-ubah-titipan', 'Accept' => 'application/json'];
}

function utTitipan(array $ubah = []): SaldoPelanggan
{
    return SaldoPelanggan::create(array_merge([
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva', 'nominal' => 2_000_000,
        'asal_kode' => 'OT-2412-ABCDEF', 'alasan' => 'Rombongan berkurang 2 orang',
    ], $ubah));
}

test('nomor yang salah ketik bisa dibetulkan, dan titipannya pindah ke pemilik yang benar', function () {
    $saldo = utTitipan(['whatsapp' => '081234567899']); // digit terakhir meleset

    // Pemilik yang benar dianggap tidak punya apa-apa.
    expect(SaldoPelanggan::query()->milik('081234567890')->tersedia()->sum('nominal'))->toBe(0);

    $this->patchJson("/api/v1/saldo/{$saldo->id}", [
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'asal_kode' => 'OT-2412-ABCDEF',
    ], utKepala())
        ->assertOk()
        ->assertJsonPath('data.whatsapp', '081234567890')
        ->assertJsonPath('berubah', ['whatsapp']);

    expect(SaldoPelanggan::query()->milik('081234567890')->tersedia()->sum('nominal'))->toBe(2000000);
    expect(SaldoPelanggan::query()->milik('081234567899')->tersedia()->sum('nominal'))->toBe(0);
});

test('tanggalnya TIDAK berubah — itu seluruh gunanya dibanding hapus-lalu-catat-ulang', function () {
    /*
     | Satu-satunya cara membetulkan nomor sebelum rute ini ada adalah
     | menghapus lalu mencatat ulang. Titipan yang sudah berumur enam bulan
     | lalu terbaca sebagai titipan baru — dan hilang dari daftar "sudah lama
     | diam", yaitu satu-satunya tempat yang akan mengingatkan siapa pun
     | bahwa uang itu masih kami pegang.
     */
    $saldo = utTitipan(['whatsapp' => '081234567899']);
    $lama = now()->subDays(140);
    $saldo->forceFill(['created_at' => $lama, 'updated_at' => $lama])->save();

    $this->patchJson("/api/v1/saldo/{$saldo->id}", [
        'whatsapp' => '081234567890', 'asal_kode' => 'OT-2412-ABCDEF',
    ], utKepala())->assertOk();

    expect($saldo->fresh()->created_at->toDateString())->toBe($lama->toDateString());
    expect($saldo->fresh()->umur_hari)->toBe(140);
});

test('NOMINALNYA tidak bisa diubah, walau dikirim', function () {
    /*
     | Keputusan, bukan kelalaian. Dua alasannya:
     |
     |   1. Doktrin tabel ini sejak awal — angka yang SEMULA dititipkan tidak
     |      pernah berubah, karena justru angka itu yang dipersoalkan
     |      pelanggan setengah tahun kemudian.
     |   2. Nominal yang bisa disunting membuat "Rp 7.500.000 jadi Rp 750.000"
     |      tidak bisa dibedakan dari pengurangan diam-diam. Yang salah ketik
     |      DIHAPUS lalu dicatat ulang; penghapusannya tercatat di jejak audit
     |      berikut nominal lamanya, dan itu yang membuatnya bisa diperiksa.
     */
    $saldo = utTitipan();

    $this->patchJson("/api/v1/saldo/{$saldo->id}", [
        'whatsapp' => '081234567890', 'asal_kode' => 'OT-2412-ABCDEF',
        'nominal' => 50_000_000,
    ], utKepala())->assertOk();

    expect((int) $saldo->fresh()->nominal)->toBe(2000000);
});

test('jejak auditnya menyebut nomor LAMA, bukan cuma yang baru', function () {
    /*
     | "Nomor diubah" tanpa menyebut dari apa tidak menjawab satu pun
     | pertanyaan yang akan muncul. Pelanggan yang titipannya hilang
     | menanyakan nomor LAMANYA — dan itulah yang harus bisa dicari.
     */
    $saldo = utTitipan(['whatsapp' => '081234567899']);

    $this->patchJson("/api/v1/saldo/{$saldo->id}", [
        'whatsapp' => '081234567890', 'asal_kode' => 'OT-2412-ABCDEF',
    ], utKepala())->assertOk();

    $jejak = JejakAudit::query()->latest('id')->first();

    expect($jejak)->not->toBeNull();
    expect(json_encode($jejak->toArray()))->toContain('081234567899');
});

test('yang sudah DIPAKAI atau sudah DIKEMBALIKAN tidak bisa diubah', function () {
    // Mengubah pemilik titipan yang uangnya sudah berpindah berarti menulis
    // ulang riwayat — pembayaran di pesanan itu jadi mengacu ke orang lain.
    $dipakai = utTitipan(['whatsapp' => '081111111111']);
    $dipakai->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-ZZZZZZ']);

    $this->patchJson("/api/v1/saldo/{$dipakai->id}",
        ['whatsapp' => '089999999999', 'asal_kode' => 'OT-2412-ABCDEF'], utKepala())
        ->assertStatus(422);

    expect($dipakai->fresh()->whatsapp)->toBe('081111111111');

    $kembali = utTitipan(['whatsapp' => '082222222222']);
    $kembali->update([
        'dikembalikan_pada' => now(), 'dikembalikan_nominal' => 2_000_000,
        'dikembalikan_cara' => 'transfer', 'dikembalikan_ke' => 'BCA 123 a.n. Eva',
    ]);

    $this->patchJson("/api/v1/saldo/{$kembali->id}",
        ['whatsapp' => '089999999999', 'asal_kode' => 'OT-2412-ABCDEF'], utKepala())
        ->assertStatus(422);

    expect($kembali->fresh()->whatsapp)->toBe('082222222222');
});

test('nomor dan kode asal tetap WAJIB — tidak bisa dikosongkan lewat jalur ubah', function () {
    /*
     | Pagar yang sama dengan pencatatan, dan ia harus diulang di sini:
     | titipan tanpa nomor tidak bisa ditemukan siapa pun, dan titipan tanpa
     | asal tidak bisa dibuktikan kepada pelanggan yang menanyakannya.
     | Jalur ubah yang lebih longgar daripada jalur catat adalah pintu
     | belakang ke keadaan yang jalur depannya tolak.
     */
    $saldo = utTitipan();

    $this->patchJson("/api/v1/saldo/{$saldo->id}", ['whatsapp' => '', 'asal_kode' => ''], utKepala())
        ->assertStatus(422)
        ->assertJsonValidationErrors(['whatsapp', 'asal_kode']);
});

test('nomor disimpan dalam bentuk yang sudah dinormalkan, sama seperti saat dicatat', function () {
    // "0812-3456-7890" adalah bentuk yang tersalin dari WhatsApp, dan itu
    // yang akan diketik admin. Kalau jalur ubah menyimpannya apa adanya,
    // titipannya tidak akan pernah ditemukan lewat pencarian mana pun.
    $saldo = utTitipan(['whatsapp' => '081234567899']);

    $this->patchJson("/api/v1/saldo/{$saldo->id}",
        ['whatsapp' => '0812-3456-7890', 'asal_kode' => 'OT-2412-ABCDEF'], utKepala())
        ->assertOk();

    expect($saldo->fresh()->whatsapp)->toBe('081234567890');
});

test('menyimpan tanpa mengubah apa pun mengatakannya apa adanya', function () {
    // "Tersimpan!" untuk simpanan yang tidak mengubah apa-apa membuat admin
    // mengira betulannya masuk padahal ia lupa mengetiknya.
    $saldo = utTitipan();

    $this->patchJson("/api/v1/saldo/{$saldo->id}", [
        'whatsapp' => '081234567890', 'nama' => 'Bu Eva',
        'asal_kode' => 'OT-2412-ABCDEF', 'alasan' => 'Rombongan berkurang 2 orang',
    ], utKepala())
        ->assertOk()
        ->assertJsonPath('pesan', 'Tidak ada yang berubah.')
        ->assertJsonPath('berubah', []);
});
