<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;

/*
 | Pembatalan yang TIDAK mengembalikan uang tidak meminta rekening.
 |
 | Pada pembatalan mendadak potongannya 100% dan kembaliannya nol. Formulir
 | lama tetap mewajibkan bank, nomor rekening, dan nama pemilik — tiga medan
 | yang tidak akan pernah dipakai, diminta tepat saat orangnya baru tahu
 | uangnya hangus. Admin pun menerima nomor rekening yang harus diabaikan,
 | dan harus membuka tiap pengajuan untuk tahu mana yang memindahkan uang.
 |
 | Pembatalannya sendiri TETAP diajukan: kursinya dilepas, dan tim tidak
 | menunggu di titik jemput. Kebijakan Orcha membedakan "batal" dari "tidak
 | datang tanpa kabar"; yang kedua tidak menolong siapa pun.
 |
 | Penolong diawali "ptp" — Pest menaruh fungsi penolong di ruang nama GLOBAL.
 */

function ptpPesanan(int $hariLagi, int $dibayar = 500000): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Potongan',
        'category' => 'open_trip',
        'price' => 1000000,
        'status' => 'terbit',
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama' => 'Joko',
        'whatsapp' => '0895-4217-35441',
        'jumlah_peserta' => 1,
        'status' => 'baru',
        'tanggal_berangkat' => now()->addDays($hariLagi)->toDateString(),
    ])->fresh();

    KonfirmasiPembayaran::create([
        'kode' => $daftar->kode,
        'jenis' => 'dp',
        'kanal' => 'transfer',
        'nominal' => $dibayar,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Joko',
        'status' => 'diterima',
    ]);

    return $daftar;
}

function ptpForm(PendaftaranOpenTrip $daftar): Testable
{
    return Volt::test('public.open-trip.pembatalan')
        ->set('kode', $daftar->kode)
        ->set('empatDigit', '5441')
        ->set('nama', 'Joko')
        ->set('whatsapp', '0895-4217-35441')
        ->set('alasan', array_key_first(config('orcha.alasan_pembatalan')))
        ->set('jumlahDibatalkan', 1)
        ->set('setuju', true);
}

test('tanpa pengembalian, rekening tidak diminta di layar', function () {
    $html = ptpForm(ptpPesanan(3))->html();

    expect($html)->not->toContain('id="pb-bank"')
        ->and($html)->not->toContain('id="pb-rek"');

    // Diganti keterangan yang menjelaskan KENAPA tetap perlu dikabari.
    expect(strip_tags($html))->toContain('Tidak ada dana yang kembali untuk tanggal ini');
});

test('dengan pengembalian, rekening tetap diminta', function () {
    $html = ptpForm(ptpPesanan(60))->html();

    expect($html)->toContain('id="pb-bank"')
        ->and($html)->toContain('id="pb-rek"')
        ->and($html)->toContain('id="pb-an"');
});

/*
 | Penjaga yang sebenarnya ada di SERVER, bukan di layar.
 |
 | Medan yang disembunyikan tetap bisa dikirim — atau tidak dikirim — dari
 | peramban. Kalau aturannya cuma di tampilan, pengajuan yang BERHAK atas
 | pengembalian bisa masuk tanpa rekening, dan dananya tidak punya tujuan.
 */
test('pengajuan tanpa rekening DITOLAK bila masih ada pengembalian', function () {
    ptpForm(ptpPesanan(60))
        ->call('ajukan')
        // atasNama TIDAK ikut: ia diisikan sendiri dari nama pemesan, jadi
        // selalu lolos. Yang benar-benar menentukan tujuan dana adalah bank
        // dan nomor rekeningnya.
        ->assertHasErrors(['bank', 'nomorRekening']);

    expect(Pembatalan::count())->toBe(0);
});

test('pengajuan tanpa rekening DITERIMA bila tidak ada pengembalian', function () {
    $daftar = ptpPesanan(3);

    ptpForm($daftar)
        ->call('ajukan')
        ->assertHasNoErrors();

    $pembatalan = Pembatalan::first();

    expect($pembatalan)->not->toBeNull()
        ->and($pembatalan->kode_pendaftaran)->toBe($daftar->kode)
        // Rekening memang kosong — dan itu yang membedakannya di mata admin.
        ->and($pembatalan->bank)->toBeNull()
        ->and($pembatalan->nomor_rekening)->toBeNull();
});
