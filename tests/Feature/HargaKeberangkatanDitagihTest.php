<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Support\RincianBiaya;
use App\Support\TagihanPesanan;

/*
 | Keberangkatan boleh berharga sendiri, dan angka itu DIPAJANG di halaman
 | paket maupun di pemilih tanggal. Sebelum perbaikan ini ia tidak pernah
 | ditagihkan: ringkasan biaya, pembekuan harga_jual, dan tagihannya sama-sama
 | membaca harga PAKET.
 |
 | Terukur pada tanggal yang dipasang Rp 785.000 di paket berharga Rp 675.000:
 | yang tampil Rp 675.000, yang dibekukan Rp 675.000, yang ditagih Rp 675.000.
 | Selisih Rp 110.000 per orang ditanggung perusahaan, tanpa satu pun galat.
 */

function hkPaket(): TravelPackage
{
    return TravelPackage::create([
        'name' => 'Dieng Sunrise',
        'category' => 'open_trip',
        'status' => 'terbit',
        'duration' => '2 Hari 1 Malam',
        'price' => 675_000,
        'kuota' => 20,
        'minimal_peserta' => 1,
    ]);
}

function hkKeberangkatan(TravelPackage $paket, ?int $harga): Keberangkatan
{
    return Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'tanggal_pulang' => now()->addDays(31)->toDateString(),
        'price' => $harga,
        'aktif' => true,
    ]);
}

function hkDaftar(TravelPackage $paket, ?Keberangkatan $kb, array $ubah = []): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create(array_merge([
        'nama' => 'Peserta Uji',
        'whatsapp' => '6281200000777',
        'email' => 'uji@contoh.test',
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $kb?->id,
        'jumlah_peserta' => 1,
        'status' => 'baru',
    ], $ubah))->fresh();
}

test('tanggal yang berharga sendiri ditagih dengan harganya, bukan harga paket', function () {
    $paket = hkPaket();
    $mahal = hkKeberangkatan($paket, 785_000);

    $daftar = hkDaftar($paket, $mahal);

    expect($mahal->harga_dipakai)->toBe(785_000)
        ->and((int) $daftar->harga_jual)->toBe(785_000)
        ->and((int) $daftar->omzet)->toBe(785_000)
        ->and(TagihanPesanan::untuk($daftar)['total_teks'])->toBe('Rp 785.000');
});

test('yang tampil di ringkasan sama dengan yang ditagih', function () {
    /*
     | Penjaga yang paling penting di berkas ini. Cacat aslinya bukan "angkanya
     | salah" melainkan "dua angka yang berbeda untuk hal yang sama": layar
     | menyebut satu harga, basis data membekukan harga lain. Uji ini
     | membandingkan keduanya secara langsung, jadi keduanya tidak bisa lagi
     | berpisah diam-diam.
     */
    $paket = hkPaket();
    $mahal = hkKeberangkatan($paket, 785_000);

    $tampil = RincianBiaya::untuk($paket, 2, null, $mahal->harga_dipakai);
    $daftar = hkDaftar($paket, $mahal, ['jumlah_peserta' => 2]);

    expect($tampil['total'])->toBe((float) 1_570_000)
        ->and((int) $daftar->omzet)->toBe(1_570_000)
        ->and($tampil['total_teks'])->toBe(TagihanPesanan::untuk($daftar)['total_teks']);
});

test('tanggal tanpa harga sendiri tetap ikut harga paket', function () {
    // Jalur yang TIDAK boleh ikut berubah: sebagian besar keberangkatan memang
    // dibiarkan kosong supaya mewarisi harga paketnya.
    $paket = hkPaket();
    $biasa = hkKeberangkatan($paket, null);

    expect((int) hkDaftar($paket, $biasa)->harga_jual)->toBe(675_000);
});

test('pendaftaran yang sudah ada tidak berubah tagihannya', function () {
    /*
     | Keputusannya: yang sudah telanjur mendaftar DIHORMATI. Mereka melihat
     | angka lamanya di ringkasan, di surat, dan di halaman pembayaran —
     | menaikkannya belakangan jauh lebih mahal ongkosnya daripada selisihnya.
     |
     | Yang menjaga itu ??= pada pembekuan harga: baris yang harga_jual-nya
     | sudah terisi tidak pernah disentuh lagi.
     */
    $paket = hkPaket();
    $mahal = hkKeberangkatan($paket, 785_000);

    $lama = hkDaftar($paket, $mahal, ['harga_jual' => 675_000]);

    expect((int) $lama->harga_jual)->toBe(675_000)
        ->and((int) $lama->omzet)->toBe(675_000);

    // Disimpan ulang pun tidak menaikkannya.
    $lama->update(['catatan' => 'disunting admin']);

    expect((int) $lama->fresh()->harga_jual)->toBe(675_000);
});
