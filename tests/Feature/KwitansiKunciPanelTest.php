<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\NotaSewa;
use App\Support\RincianBiaya;
use App\Support\TagihanPesanan;

/**
 * Panel uang di kwitansi membaca kuncinya langsung, tanpa ?? sebagai jaring.
 *
 * Itu bukan kelalaian: nilai bawaan pada angka uang justru lebih berbahaya
 * daripada tidak ada nilainya. "Rp 0" yang dicetak karena kuncinya hilang
 * tidak bisa dibedakan dari "Rp 0" yang memang benar, dan pelanggan yang
 * membacanya berhenti membayar. Jadi yang tepat memang membaca langsung —
 * SELAMA penyusun dan pembacanya tidak pernah berselisih kunci.
 *
 * Yang menjaga itu selama ini cuma kebiasaan, dan kebiasaan tidak menangkap
 * apa pun. Kalau RincianBiaya mengganti nama satu kunci, atau seseorang
 * menambah baris baru di kwitansi dengan kunci yang belum pernah disusun
 * siapa pun, yang terjadi BUKAN galat: dompdf mencetak selnya KOSONG dan
 * berkasnya terbit utuh. BerkasKwitansi::buat() pun tidak menolongnya —
 * ia menangkap Throwable, sedangkan kunci yang hilang cuma Warning.
 *
 * Jadi: berkas uang yang salah, tanpa satu baris log pun. Uji ini
 * mencocokkan apa yang DIBACA kwitansi dengan apa yang sungguh DISUSUN
 * ketiga penyusunnya.
 *
 * Catatan kenapa uji ini ada: delapan Warning "Undefined array key" pernah
 * muncul saat berkas ini dicetak. Penyebabnya ternyata pemanggil uji coba
 * yang mengirim `biaya:` padahal yang dimaksud `nota:` — BUKAN cacat di
 * jalur sungguhan. Tapi mudahnya kekeliruan itu lolos tanpa galat justru
 * yang perlu dijaga: ketiga panel ini menerima array lepas, dan tidak ada
 * apa pun yang memeriksa bentuknya.
 */
function kunciDibaca(string $peubah): array
{
    $isi = file_get_contents(resource_path('views/pdf/kwitansi.blade.php'));

    // Yang dicari pembacaan TANPA ?? di belakangnya. Yang memakai ?? memang
    // sudah menyatakan kuncinya boleh tidak ada — mis. $biaya['tempo'],
    // yang dipasang controller belakangan, bukan oleh penyusunnya.
    preg_match_all('/\$'.$peubah."\['([a-z_]+)'\](\s*\?\?)?/", $isi, $cocok, PREG_SET_ORDER);

    return collect($cocok)
        ->reject(fn ($c) => isset($c[2]))
        ->pluck(1)
        ->unique()
        ->values()
        ->all();
}

test('kunci $biaya yang dibaca kwitansi memang disusun RincianBiaya', function () {
    $paket = TravelPackage::create([
        'name' => 'Open Trip Banyuwangi',
        'category' => 'open_trip',
        'price' => 1_430_000,
        'status' => 'terbit',
    ]);

    $biaya = RincianBiaya::untuk($paket, 4);

    $dibaca = kunciDibaca('biaya');
    expect($dibaca)->not->toBeEmpty('pemindainya tidak membaca satu pun kunci $biaya');

    $hilang = array_values(array_diff($dibaca, array_keys($biaya)));

    expect($hilang)->toBe([], implode("\n", [
        'Kwitansi membaca kunci $biaya yang tidak pernah disusun RincianBiaya::untuk().',
        'Selnya akan tercetak KOSONG, tanpa galat dan tanpa log:',
        ...$hilang,
    ]));
});

test('kunci $tagihan yang dibaca kwitansi memang disusun TagihanPesanan', function () {
    $paket = TravelPackage::create([
        'name' => 'Open Trip Banyuwangi',
        'category' => 'open_trip',
        'price' => 1_430_000,
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
    ]);

    $pendaftaran = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name,
        'nama' => 'Siti',
        'whatsapp' => '0812',
        'jumlah_peserta' => 2,
    ]);

    $tagihan = TagihanPesanan::untuk($pendaftaran);

    $dibaca = kunciDibaca('tagihan');
    expect($dibaca)->not->toBeEmpty('pemindainya tidak membaca satu pun kunci $tagihan');

    $hilang = array_values(array_diff($dibaca, array_keys($tagihan)));

    expect($hilang)->toBe([], implode("\n", [
        'Kwitansi membaca kunci $tagihan yang tidak pernah disusun TagihanPesanan::untuk():',
        ...$hilang,
    ]));
});

test('kunci $nota yang dibaca kwitansi memang disusun NotaSewa', function () {
    $mobil = Car::create([
        'name' => 'Avanza Uji',
        'brand' => 'Toyota',
        'type' => 'mobil',
        'price_per_day' => 350_000,
        'harga_per_jam' => 55_000,
        'harga_12_jam' => 280_000,
        'harga_sopir' => 150_000,
        'transmission' => 'Manual',
        'transmisi_tersedia' => ['Manual', 'Matic'],
        'capacity' => 7,
        'is_available' => true,
    ]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id,
        'nama_kendaraan' => $mobil->name,
        'nama' => 'Budi',
        'whatsapp' => '0812',
        'email' => 'a@b.test',
        'transmisi' => 'Matic',
        'satuan' => 'hari',
        'durasi' => 1,
        'tanggal_mulai' => '2026-09-10',
        'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11',
        'jam_selesai' => '08:00',
        'estimasi_biaya' => 500_000,
        'status' => 'berjalan',
    ]);

    $nota = NotaSewa::untuk($sewa);

    $dibaca = kunciDibaca('nota');
    expect($dibaca)->not->toBeEmpty('pemindainya tidak membaca satu pun kunci $nota');

    $hilang = array_values(array_diff($dibaca, array_keys($nota)));

    expect($hilang)->toBe([], implode("\n", [
        'Kwitansi membaca kunci $nota yang tidak pernah disusun NotaSewa::untuk():',
        ...$hilang,
    ]));
});
