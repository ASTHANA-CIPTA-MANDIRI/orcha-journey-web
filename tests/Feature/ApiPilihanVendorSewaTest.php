<?php

use App\Models\Rab\Vendor;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\HargaVendorSewa;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;

/*
 | "Vendor mana yang punya unit ini, dan untungnya berapa."
 |
 | Permintaan pemilik proyek 22 Des 2026, ditulis apa adanya karena inilah
 | ukuran benarnya: "misal ada cust sewa Xpander Ultimate. Di vendor A tidak
 | ada Xpander tapi vendor B dan C ada Xpander, maka ditampilkan langsung
 | vendor B dan C serta harga dari vendornya berapa, supaya langsung
 | kelihatan yang harus kita bayar ke vendor dan untungnya berapa. Nantinya
 | admin tinggal pilih mau vendor B atau C."
 |
 | Yang digantikannya: kartu Vendor & Modal yang kosong dengan satu tombol
 | "Tanya vendor" yang menuntut admin SUDAH TAHU siapa yang punya unitnya.
 | Pengetahuan itu hidup di kepala satu-dua orang.
 */

function kepalaPilihan(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-pilihan-vendor');

    return ['X-Orcha-Key' => 'kunci-uji-pilihan-vendor', 'Accept' => 'application/json'];
}

function unitPilihan(string $nama, array $ubah = []): Car
{
    return Car::create(array_merge([
        'name' => $nama,
        'brand' => 'Mitsubishi',
        'type' => 'mobil',
        'price_per_day' => 450_000,
        'harga_12_jam' => 350_000,
        'harga_per_jam' => 60_000,
        'harga_sopir' => 150_000,
        'transmission' => 'Manual',
        'capacity' => 7,
        'is_available' => true,
    ], $ubah));
}

function vendorPilihan(string $nama, array $ubah = []): VendorSewa
{
    return VendorSewa::create(array_merge(['nama' => $nama, 'aktif' => true], $ubah));
}

function hargaPilihan(VendorSewa $v, Car $unit, array $ubah = []): HargaVendorSewa
{
    return HargaVendorSewa::create(array_merge([
        'vendor_sewa_id' => $v->id,
        'car_id' => $unit->id,
        'harga_per_hari' => 300_000,
        'aktif' => true,
    ], $ubah));
}

function sewaPilihan(Car $unit, array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'car_id' => $unit->id,
        'nama' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'nama_kendaraan' => $unit->name,
        'transmisi' => 'Manual',
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => now()->addDays(10)->toDateString(),
        'jam_mulai' => '08:00',
        'dengan_sopir' => false,
        'estimasi_biaya' => 900_000,
        'status' => 'baru',
    ], $ubah));
}

/** @return array<int, array<string, mixed>> */
function pilihanVendor(PenyewaanKendaraan $sewa): array
{
    return test()->getJson('/api/v1/penyewaan/'.$sewa->id, kepalaPilihan())
        ->assertOk()
        ->json('data.pilihan_vendor');
}

test('vendor yang punya unitnya tampil, yang tidak punya TIDAK', function () {
    /*
     | Skenario pemilik proyek, dibangun persis seperti kalimatnya. Ini satu-
     | satunya uji di berkas ini yang memakai nama Xpander: yang dijaga bukan
     | namanya melainkan bahwa daftarnya disaring menurut UNIT, bukan
     | menampilkan seluruh vendor yang ada.
     */
    $xpander = unitPilihan('Xpander Ultimate');
    $avanza = unitPilihan('All New Avanza', ['brand' => 'Toyota']);

    $a = vendorPilihan('Vendor A');   // cuma punya Avanza
    $b = vendorPilihan('Vendor B');
    $c = vendorPilihan('Vendor C');

    hargaPilihan($a, $avanza);
    hargaPilihan($b, $xpander, ['harga_per_hari' => 320_000]);
    hargaPilihan($c, $xpander, ['harga_per_hari' => 300_000]);

    $pilihan = pilihanVendor(sewaPilihan($xpander));

    expect(collect($pilihan)->pluck('nama')->all())
        // Termurah lebih dulu: C 300rb sebelum B 320rb.
        ->toBe(['Vendor C', 'Vendor B'])
        ->and(collect($pilihan)->pluck('sumber')->unique()->all())->toBe(['terdaftar']);
});

test('modal dan untung dihitung untuk DURASI pesanan ini, bukan harga semalam', function () {
    /*
     | Yang dibaca admin adalah "berapa yang harus kita bayar ke vendor" untuk
     | pesanan DI DEPANNYA. Menampilkan harga per hari saja memindahkan
     | perkaliannya ke kepala orang, dan perkalian di kepala pada angka uang
     | adalah tempat kesalahan paling sering terjadi.
     */
    $unit = unitPilihan('Xpander Ultimate');
    $v = vendorPilihan('Vendor B');
    hargaPilihan($v, $unit, ['harga_per_hari' => 300_000]);

    // 2 hari × 450.000 dijual 900.000; modal 2 × 300.000 = 600.000.
    $baris = pilihanVendor(sewaPilihan($unit, ['durasi' => 2, 'estimasi_biaya' => 900_000]))[0];

    expect($baris['modal'])->toBe(600_000)
        ->and($baris['untung'])->toBe(300_000)
        ->and((float) $baris['margin_persen'])->toBe(33.3)
        // Rinciannya ikut, supaya angkanya bisa DIPERIKSA — bukan cuma
        // dipercaya. Satu baris "Modal unit, Rp 300.000 × 2 hari".
        ->and($baris['rincian_modal'])->toHaveCount(1)
        ->and($baris['rincian_modal'][0]['jumlah'])->toBe(600_000);
});

test('modal sopir ikut hanya bila sopirnya memang dipesan', function () {
    $unit = unitPilihan('Xpander Ultimate');
    $v = vendorPilihan('Vendor B');
    hargaPilihan($v, $unit, ['harga_per_hari' => 300_000, 'harga_sopir' => 120_000]);

    $tanpa = pilihanVendor(sewaPilihan($unit, ['dengan_sopir' => false]))[0];
    $dengan = pilihanVendor(sewaPilihan($unit, ['dengan_sopir' => true]))[0];

    expect($tanpa['modal'])->toBe(600_000)
        // 2 × 300.000 + 2 × 120.000
        ->and($dengan['modal'])->toBe(840_000)
        ->and($dengan['rincian_modal'])->toHaveCount(2);
});

test('vendor yang tidak melayani satuannya tetap tampil, tapi modalnya NULL bukan nol', function () {
    /*
     | Penjaga uang, dan arah salahnya cuma satu: nol membuat untungnya
     | terbaca sebesar SELURUH harga sewa — angka terbesar di layar, pada
     | baris yang akan diurutkan paling atas, tepat di tempat admin memilih
     | vendor. Kosong berarti "belum diketahui" dan terbaca begitu.
     |
     | Barisnya tetap ditampilkan karena nomor teleponnya tetap berguna: yang
     | hilang cuma angkanya, bukan vendornya.
     */
    $unit = unitPilihan('Xpander Ultimate');
    $v = vendorPilihan('Vendor Harian Saja');
    // Punya unitnya, tapi tidak menyewakan per jam.
    hargaPilihan($v, $unit, ['harga_per_hari' => 300_000, 'harga_per_jam' => null]);

    $baris = pilihanVendor(sewaPilihan($unit, ['satuan' => 'jam', 'durasi' => 6]))[0];

    expect($baris['nama'])->toBe('Vendor Harian Saja')
        ->and($baris['modal'])->toBeNull()
        ->and($baris['untung'])->toBeNull()
        ->and($baris['margin_persen'])->toBeNull()
        ->and($baris['rincian_modal'])->toBe([]);
});

test('yang belum punya angka diurutkan PALING BAWAH, bukan dianggap termurah', function () {
    // Kosong bukan nol. Di urutan pertama ia terbaca sebagai penawaran
    // terbaik, dan itu pembacaan yang persis terbalik.
    $unit = unitPilihan('Xpander Ultimate');
    hargaPilihan(vendorPilihan('Vendor Berangka'), $unit, ['harga_per_hari' => 400_000]);
    hargaPilihan(vendorPilihan('Vendor Tanpa Angka'), $unit, [
        'harga_per_hari' => null, 'harga_12_jam' => 350_000,
    ]);

    $pilihan = pilihanVendor(sewaPilihan($unit, ['satuan' => 'hari']));

    expect(collect($pilihan)->pluck('nama')->all())
        ->toBe(['Vendor Berangka', 'Vendor Tanpa Angka']);
});

test('vendor dimatikan dan harga dimatikan tidak ikut ditawarkan', function () {
    /*
     | Dua saklar, dua sebab berbeda: vendornya berhenti bekerja sama, atau
     | unit itu saja yang sedang tidak ada padanya. Keduanya harus menutup
     | barisnya — baris yang tidak bisa dipilih hanya memanjangkan daftar dan
     | membuat admin menelepon untuk mendengar "tidak ada".
     */
    $unit = unitPilihan('Xpander Ultimate');

    hargaPilihan(vendorPilihan('Vendor Hidup'), $unit);
    hargaPilihan(vendorPilihan('Vendor Mati', ['aktif' => false]), $unit);
    hargaPilihan(vendorPilihan('Unitnya Kosong'), $unit, ['aktif' => false]);

    expect(collect(pilihanVendor(sewaPilihan($unit)))->pluck('nama')->all())
        ->toBe(['Vendor Hidup']);
});

test('vendor yang PERNAH memasok unit ini ikut tampil, dengan sumber riwayat', function () {
    /*
     | Inilah yang membuat kartunya berisi pada hari pertama, sebelum satu
     | baris harga pun didaftarkan. Pemilik proyek memilih dua sumber justru
     | untuk ini.
     |
     | Angkanya ditampilkan apa adanya berikut durasinya, dan untungnya
     | SENGAJA tidak dihitung: modal Rp 600.000 untuk 2 hari tidak bisa
     | dipakai menghitung untung sewa 5 hari tanpa membagi lalu mengali, dan
     | hasil bagi karangan seperti itu masuk ke angka yang dipakai memilih
     | vendor.
     */
    $unit = unitPilihan('Xpander Ultimate');
    $lama = vendorPilihan('Vendor Langganan');

    sewaPilihan($unit, [
        'vendor_id' => $lama->id, 'modal' => 600_000, 'durasi' => 2,
        'status' => 'selesai', 'tanggal_mulai' => '2026-11-01',
    ]);

    $baris = pilihanVendor(sewaPilihan($unit, ['durasi' => 5]))[0];

    expect($baris['nama'])->toBe('Vendor Langganan')
        ->and($baris['sumber'])->toBe('riwayat')
        ->and($baris['modal_terakhir'])->toBe(600_000)
        ->and($baris['durasi_terakhir'])->toContain('2')
        ->and($baris['terakhir_dipakai'])->toBe('2026-11-01')
        ->and($baris['dipakai'])->toBe(1)
        // Yang tidak boleh ada: angka untung yang dikarang dari durasi lain.
        ->and($baris['modal'])->toBeNull()
        ->and($baris['untung'])->toBeNull();
});

test('vendor terdaftar TIDAK diulang lagi sebagai riwayat', function () {
    /*
     | Dua baris untuk vendor yang sama — satu berangka penuh, satu cuma
     | kenangan — membuat admin memilih yang salah separuh waktu, dan tidak
     | ada di layar yang menjelaskan kenapa vendor itu muncul dua kali.
     */
    $unit = unitPilihan('Xpander Ultimate');
    $v = vendorPilihan('Vendor Langganan');

    hargaPilihan($v, $unit);
    sewaPilihan($unit, ['vendor_id' => $v->id, 'modal' => 600_000, 'status' => 'selesai']);

    $pilihan = pilihanVendor(sewaPilihan($unit));

    expect($pilihan)->toHaveCount(1)
        ->and($pilihan[0]['sumber'])->toBe('terdaftar');
});

test('pesanan batal tidak melahirkan saran vendor', function () {
    // Harganya sering justru harga yang membuatnya batal, dan vendor yang
    // membatalkan bukan vendor yang ingin direkomendasikan lebih dulu.
    $unit = unitPilihan('Xpander Ultimate');
    $v = vendorPilihan('Vendor Batal');

    sewaPilihan($unit, ['vendor_id' => $v->id, 'modal' => 600_000, 'status' => 'batal']);

    expect(pilihanVendor(sewaPilihan($unit)))->toBe([]);
});

test('jawaban yang sudah didapat menempel di barisnya', function () {
    /*
     | Tanpa ini admin menelepon ulang vendor yang kemarin sudah bilang tidak
     | punya unit — persis cacat yang melahirkan tabel penawaran, cuma pindah
     | layar.
     */
    $unit = unitPilihan('Xpander Ultimate');
    $v = vendorPilihan('Vendor B');
    hargaPilihan($v, $unit);

    $sewa = sewaPilihan($unit);

    test()->postJson('/api/v1/penyewaan/'.$sewa->id.'/penawaran', [
        'vendor_id' => $v->id, 'jawaban' => 'tidak', 'catatan' => 'Unitnya keluar sampai Jumat',
    ], kepalaPilihan())->assertOk();

    $baris = pilihanVendor($sewa->fresh())[0];

    expect($baris['sudah_ditanya'])->toBe('tidak')
        ->and($baris['sudah_ditanya_label'])->toBe('Tidak bisa');
});

test('DAFTAR pesanan tidak ikut menghitung pilihan vendor', function () {
    /*
     | Satu kueri per baris, untuk kolom yang tidak ditampilkan sama sekali di
     | layar daftar — dan di dasbor ia menempel pada halaman yang dibuka
     | paling sering.
     |
     | Dijaga di sini karena bawaannya NYALA: arah itu dipilih supaya tidak
     | ada pemanggil tunggal yang bisa lupa menyalakannya, dan konsekuensinya
     | yang harus dijaga justru sisi sebaliknya.
     */
    $unit = unitPilihan('Xpander Ultimate');
    hargaPilihan(vendorPilihan('Vendor B'), $unit);
    sewaPilihan($unit);

    $daftar = test()->getJson('/api/v1/penyewaan', kepalaPilihan())
        ->assertOk()->json('data');

    expect($daftar)->not->toBeEmpty()
        ->and($daftar[0]['pilihan_vendor'])->toBe([]);
});

test('vendor RAB tidak pernah bocor ke pilihan vendor sewa', function () {
    /*
     | Penjaga pemisahan, dan sisi yang paling mudah terlewat: keduanya
     | sama-sama bernama "vendor", jadi satu relasi yang keliru menunjuk
     | tbl_vendor akan memulangkan daftar yang kelihatan masuk akal —
     | nama-nama vendor sungguhan — padahal tidak satu pun dari mereka punya
     | unitnya.
     */
    $unit = unitPilihan('Xpander Ultimate');

    Vendor::create(['nama' => 'Katering Bu Sri', 'aktif' => true]);
    Vendor::create(['nama' => 'PO Bus RAB', 'jenis' => 'transportasi', 'aktif' => true]);

    expect(pilihanVendor(sewaPilihan($unit)))->toBe([]);
});

test('pilihan vendor ikut terbit lewat jalur berkunci saja', function () {
    // Harga vendor adalah angka belanja kami. Tanpa kunci, siapa pun yang
    // menebak nomor pesanan bisa membaca modal dan margin seluruh armada.
    $unit = unitPilihan('Xpander Ultimate');
    hargaPilihan(vendorPilihan('Vendor B'), $unit);
    $sewa = sewaPilihan($unit);

    test()->getJson('/api/v1/penyewaan/'.$sewa->id, ['Accept' => 'application/json'])
        ->assertStatus(401);
});
