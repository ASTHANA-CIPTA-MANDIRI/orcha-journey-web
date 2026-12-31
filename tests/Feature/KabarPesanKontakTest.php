<?php

/**
 * Pesan kontak yang masuk memberi kabar — ke kantor dan ke pengirimnya.
 *
 * Sampai 31 Desember 2026 formulir kontak adalah SATU-SATUNYA formulir di
 * Orcha yang tidak memberi tahu siapa pun. Pendaftaran, penyewaan,
 * pembatalan, dan pembayaran semuanya memanggil KirimPemberitahuan; pesan
 * kontak tidak. Pesan baru hanya ketahuan kalau ada yang kebetulan membuka
 * lemon, dan "masih ada kursi untuk tanggal 20?" yang dibaca tiga hari
 * kemudian sudah bukan pertanyaan lagi.
 *
 * Yang dijaga di sini BUKAN terkirimnya surat — itu urusan server surat —
 * melainkan bahwa pengirimannya dicoba, isinya cukup untuk dinilai tanpa
 * membuka lemon, dan kegagalannya tidak pernah menggagalkan penyimpanan.
 */

use App\Mail\PemberitahuanFormulir;
use App\Models\Kontak\PesanKontak;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;

beforeEach(function () {
    Mail::fake();
    config()->set('orcha.email_pemberitahuan', 'halo@orchajourney.com');
    config()->set('orcha.email_salinan_pelanggan', true);
});

function kirimFormulirKontak(array $ubah = []): void
{
    $isian = array_merge([
        'nama' => 'Pak Dedi Supriyadi',
        'whatsapp' => '081298765432',
        'email' => 'dedi@contoh.test',
        'keperluan' => 'open_trip',
        'pesan' => 'Halo, untuk Open Trip Bromo tanggal 20 Januari masih ada kursi untuk 4 orang?',
    ], $ubah);

    $komponen = Volt::test('public.kontak.index');

    foreach ($isian as $kunci => $nilai) {
        $komponen->set($kunci, $nilai);
    }

    $komponen->call('kirim')->assertHasNoErrors();
}

test('pesan yang masuk mengabari kotak kantor, lengkap dengan isinya', function () {
    kirimFormulirKontak();

    expect(PesanKontak::count())->toBe(1);

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        if ($surat->untukPelanggan) {
            return false;
        }

        $isi = $surat->render();

        /*
         | ISI PESANNYA ikut. Tanpa itu suratnya cuma berbunyi "ada pesan
         | baru dari Pak Dedi" dan tetap menuntut seseorang membuka lemon
         | untuk tahu mendesak atau tidak — yaitu persis pekerjaan yang
         | ingin dihemat.
         */
        return $surat->hasTo('halo@orchajourney.com')
            && $surat->judul === 'Pesan Kontak Baru'
            && str_contains($isi, 'Pak Dedi Supriyadi')
            // Nomornya dalam bentuk yang SUDAH dirapikan formulir
            // (updatedWhatsapp), bukan apa adanya seperti diketik. Yang
            // membaca surat menyalin nomor itu ke WhatsApp.
            && str_contains($isi, '0812-9876-5432')
            && str_contains($isi, 'masih ada kursi untuk 4 orang')
            // Keperluannya disebut dengan namanya, bukan kodenya: "open_trip"
            // tidak berarti apa-apa bagi yang membaca surat di ponsel.
            && str_contains($isi, 'Tanya Open Trip');
    });
});

test('pengirim mendapat tanda terima, bukan cuma tulisan di layar', function () {
    kirimFormulirKontak();

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        if (! $surat->untukPelanggan) {
            return false;
        }

        $isi = $surat->render();

        return $surat->hasTo('dedi@contoh.test')
            && $surat->judul === 'Pesan Anda Sudah Kami Terima'
            // Janji yang bisa ditepati, dan sama dengan yang tertulis di
            // halaman Kontak — dua janji berbeda membuat keduanya diragukan.
            && str_contains($isi, '08.00–21.00 WIB')
            // Dan jalan yang lebih cepat disebutkan, supaya yang mendesak
            // tidak menunggu surat.
            && str_contains($isi, 'WhatsApp');
    });
});

test('pesan tanpa email tidak membuat surat ke alamat kosong', function () {
    // Email memang boleh kosong di formulir ini — nomor WhatsApp yang wajib.
    kirimFormulirKontak(['email' => '']);

    expect(PesanKontak::count())->toBe(1);

    // Kantor tetap dikabari; yang tidak ada cuma salinan pelanggannya.
    Mail::assertSent(PemberitahuanFormulir::class, fn ($surat) => ! $surat->untukPelanggan);
    Mail::assertNotSent(PemberitahuanFormulir::class, fn ($surat) => $surat->untukPelanggan);
});

test('pesan tetap tersimpan meski penyusunan suratnya gagal', function () {
    /*
     | Aturan yang diwarisi dari KirimPemberitahuan dan paling mudah dilanggar
     | tanpa sadar: pengirim yang pesannya SUDAH tersimpan tidak boleh melihat
     | layar galat lalu mengirim ulang pesan yang sama tiga kali.
     |
     | Kegagalannya dibuat dari alamat kantor yang isinya bukan alamat —
     | Mail::fake() tetap melempar untuk penerima yang tidak sah.
     */
    config()->set('orcha.email_pemberitahuan', 'bukan-alamat');

    kirimFormulirKontak();

    expect(PesanKontak::count())->toBe(1)
        ->and(PesanKontak::first()->nama)->toBe('Pak Dedi Supriyadi');
});

test('perangkap bot tetap menelan kiriman tanpa mengabari siapa pun', function () {
    $komponen = Volt::test('public.kontak.index')
        ->set('nama', 'Bot')
        ->set('whatsapp', '081200000000')
        ->set('pesan', 'Promo backlink murah meriah sekali')
        ->set('situs', 'https://spam.test')
        ->call('kirim');

    $komponen->assertSet('terkirim', true);

    expect(PesanKontak::count())->toBe(0);
    Mail::assertNothingSent();
});
