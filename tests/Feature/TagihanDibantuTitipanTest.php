<?php

use App\Models\OpenTrip\Angsuran;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\PakaiSaldo;
use App\Support\RencanaAngsuran;
use App\Support\SuratTagihan;
use App\Support\TagihanPesanan;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;

/**
 * Titipan saldo MEMBANTU membayar, bukan menghabiskan tagihannya.
 *
 * Pertanyaan pemilik proyek, 30 Des 2026: "bagaimana jika pembayaran dp atau
 * pelunasan atau cicilan di bantu dengan biaya titipan? misal dp 500 ada
 * titipan 300 maka cust tinggal melakukan pembayaran transfer atau doku 200".
 *
 * Yang ternyata terjadi sebelum berkas ini ada — diukur, bukan diduga:
 *
 *   total Rp 1.000.000 · uang muka Rp 500.000 · titipan Rp 300.000 dipakai
 *   → ditagih kalau pilih DP = Rp 700.000   (seharusnya Rp 200.000)
 *   → ditagih kalau pilih PELUNASAN = Rp 700.000   (sudah benar)
 *   → cicilan termin 1 masih kurang Rp 200.000   (sudah benar)
 *
 * Jadi yang rusak cuma uang mukanya, dan rusaknya di dua tempat: aritmetika
 * TagihanPesanan, dan halaman bayar pelanggan yang menyembunyikan pilihan
 * uang muka begitu ada uang masuk.
 *
 * RUGINYA UANG, bukan tampilan. Menagih Rp 700.000 kepada orang yang tinggal
 * menggenapi Rp 200.000 melahirkan kelebihan bayar baru — yaitu titipan baru.
 * Itu lingkaran yang PakaiSaldo justru dibuat untuk menutupnya.
 */
beforeEach(function () {
    Mail::fake();

    config()->set('doku.aktif', true);
    config()->set('doku.client_id', 'BRN-0227-UJI');
    config()->set('doku.secret_key', 'SK-UJI-RAHASIA');

    // Angka bulat sengaja: 50% dari sejuta = Rp 500.000, persis contoh
    // pemilik proyek, jadi angka di uji ini bisa dibaca tanpa kalkulator.
    config()->set('orcha.pembayaran.dp_persen', 50);

    $this->paket = TravelPackage::create([
        'name' => 'Open Trip Bromo',
        'category' => 'open_trip',
        'price' => 1_000_000,
        'tanggal_berangkat' => now()->addDays(60)->toDateString(),
    ]);
});

function dtPesanan(string $wa = '081200001111'): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'travel_package_id' => test()->paket->id,
        'nama_paket' => test()->paket->name,
        'nama' => 'Bu Eva',
        'whatsapp' => $wa,
        'jumlah_peserta' => 1,
        'tanggal_berangkat' => test()->paket->tanggal_berangkat,
    ]);
}

/** Titipan yang menganggur atas nama pemesan, siap dipakaikan admin. */
function dtTitipan(int $nominal = 300_000, string $wa = '081200001111'): SaldoPelanggan
{
    return SaldoPelanggan::create([
        'whatsapp' => $wa,
        'nama' => 'Bu Eva',
        'nominal' => $nominal,
        'asal_kode' => 'OT-LAMA-'.fake()->unique()->numberBetween(1000, 9999),
        'alasan' => 'kelebihan bayar',
        'terpakai' => false,
        'dicatat_oleh' => 'uji',
    ]);
}

test('uang muka yang terbantu titipan ditagih KEKURANGANNYA, bukan seluruh sisa', function () {
    $p = dtPesanan();
    dtTitipan(300_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    $t = TagihanPesanan::untuk($p->fresh());

    expect($t['dp'])->toBe(500_000)
        ->and($t['sudah'])->toBe(300_000)
        ->and($t['sisa'])->toBe(700_000)
        // Inilah angka yang dulu Rp 700.000.
        ->and(TagihanPesanan::nominalUntukJenis($t, 'dp'))->toBe(200_000)
        // Pelunasan tidak ikut berubah: seluruh sisa memang Rp 700.000.
        ->and(TagihanPesanan::nominalUntukJenis($t, 'pelunasan'))->toBe(700_000);
});

test('selama uang mukanya belum tertutup, yang DISARANKAN tetap uang muka', function () {
    /*
     | jenis_disarankan dibaca SuratTagihan dan Bantu Bayar saat admin tidak
     | memilih jenisnya sendiri. Selama ia melompat ke 'pelunasan' begitu ada
     | uang masuk, surat tagihan yang terkirim otomatis menyebut seluruh sisa
     | — dan admin tidak pernah melihat angka itu sebelum terkirim.
     */
    $p = dtPesanan();
    expect(TagihanPesanan::untuk($p)['jenis_disarankan'])->toBe('dp');

    dtTitipan(300_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    expect(TagihanPesanan::untuk($p->fresh())['jenis_disarankan'])->toBe('dp');
});

test('surat tagihan otomatis menyebut kekurangan uang muka, bukan seluruh sisa', function () {
    $p = dtPesanan();
    dtTitipan(300_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    $surat = SuratTagihan::rakit($p->fresh());

    expect($surat['jenis'])->toBe('dp')
        ->and($surat['nominal'])->toBe(200_000)
        ->and($surat['nominal_teks'])->toBe('Rp 200.000');
});

test('halaman bayar pelanggan tetap menawarkan sisa uang muka', function () {
    /*
     | Cacat kedua, dan yang paling terasa: pilihannya HILANG. Bentuk lamanya
     | menyembunyikan "Uang Muka" begitu $sudah > 0, jadi pemesan yang
     | terbantu titipan hanya disodori "Lunasi Sisa Rp 700.000" — tidak ada
     | jalan membayar Rp 200.000 yang sebenarnya ia butuhkan.
     */
    $p = dtPesanan();
    dtTitipan(300_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    Volt::test('public.open-trip.konfirmasi-pembayaran')
        ->set('kode', $p->kode)
        ->set('empatDigit', '1111')
        ->assertSee('Sisa Uang Muka')
        ->assertSee('Rp 200.000')
        // Melunasi tetap boleh — yang dilarang cuma MENGHILANGKAN yang satunya.
        ->assertSee('Rp 700.000');
});

test('uang muka yang sudah tertutup penuh berhenti ditawarkan', function () {
    /*
     | Alasan bentuk lamanya masih berlaku dan tidak boleh ikut tercabut:
     | menawarkan "DP" kepada orang yang sudah membayar DP cuma membingungkan.
     | Yang berubah hanya SYARATNYA — tertutup, bukan sekadar ada uang masuk.
     */
    $p = dtPesanan();
    dtTitipan(500_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    $t = TagihanPesanan::untuk($p->fresh());

    expect($t['sudah'])->toBe(500_000)
        ->and($t['jenis_disarankan'])->toBe('pelunasan')
        // 'dp' tetap menjawab angka yang sah — sisanya — supaya pemanggil
        // lama tidak mendapat nol yang terbaca "tidak bisa bayar".
        ->and(TagihanPesanan::nominalUntukJenis($t, 'dp'))->toBe(500_000);

    Volt::test('public.open-trip.konfirmasi-pembayaran')
        ->set('kode', $p->kode)
        ->set('empatDigit', '1111')
        ->assertDontSee('Sisa Uang Muka')
        ->assertSee('Lunasi Sisa');
});

test('transfer bulat yang kurang sedikit pun menagih kekurangan uang mukanya', function () {
    /*
     | Bukan cuma titipan. Pemesan yang mentransfer Rp 400.000 bulat untuk
     | uang muka Rp 500.000 dulu langsung ditagih seluruh sisa Rp 600.000 —
     | padahal yang kurang Rp 100.000. Cacat yang sama, pintu masuk berbeda.
     */
    $p = dtPesanan();

    KonfirmasiPembayaran::create([
        'kode' => $p->kode,
        'jenis' => 'dp',
        'nominal' => 400_000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Bu Eva',
        'status' => 'diterima',
    ]);

    $t = TagihanPesanan::untuk($p->fresh());

    expect(TagihanPesanan::nominalUntukJenis($t, 'dp'))->toBe(100_000)
        ->and(TagihanPesanan::nominalUntukJenis($t, 'pelunasan'))->toBe(600_000);
});

test('cicilan memang sudah benar sebelum perbaikan ini — dan tetap benar', function () {
    /*
     | Dibuktikan, bukan diduga: RencanaAngsuran::posisi() menurunkan
     | kekurangan tiap termin dari uang yang sudah DITERIMA, jadi titipan
     | ikut terhitung tanpa satu baris pun ditambahkan. Uji ini ada supaya
     | perbaikan di dp/pelunasan tidak diam-diam merusaknya.
     |
     | Termin pertama sebesar uang muka (Rp 500.000), sisanya dibagi rata.
     */
    $p = dtPesanan();
    $rencana = RencanaAngsuran::terbitkan($p->fresh(), 3, 'uji');

    expect($rencana)->not->toBeNull();

    $sebelum = RencanaAngsuran::posisi($rencana);
    expect($sebelum[0]['nominal'])->toBe(500_000)
        ->and($sebelum[0]['kurang'])->toBe(500_000);

    dtTitipan(300_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    $sesudah = RencanaAngsuran::posisi(Angsuran::aktifUntuk($p->kode));

    expect($sesudah[0]['kurang'])->toBe(200_000)
        ->and($sesudah[1]['kurang'])->toBe(450_000)
        ->and($sesudah[2]['kurang'])->toBe(700_000);
});

test('tagihan yang sudah lunas tidak menawarkan angka apa pun', function () {
    // Penjaga pinggir: min()/?: di nominalUntukJenis tidak boleh membangunkan
    // angka untuk pesanan yang sudah selesai.
    $p = dtPesanan();
    dtTitipan(1_000_000);
    PakaiSaldo::untuk($p->fresh(), null, 'uji');

    $t = TagihanPesanan::untuk($p->fresh());

    expect($t['lunas'])->toBeTrue()
        ->and(TagihanPesanan::nominalUntukJenis($t, 'dp'))->toBeNull()
        ->and(TagihanPesanan::nominalUntukJenis($t, 'pelunasan'))->toBeNull();
});
