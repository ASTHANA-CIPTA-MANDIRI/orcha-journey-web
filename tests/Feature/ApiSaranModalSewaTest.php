<?php

use App\Models\Rab\Vendor;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Saran modal dari katalog unit, di detail penyewaan.
 *
 * Yang dijawabnya: sebelum menelepon vendor, admin tidak punya satu pun angka
 * pembanding — borang modal terbuka kosong, dan apa pun yang diketik di situ
 * tidak bisa dibandingkan dengan apa pun. Katalog unitnya sudah menyimpan
 * modal per satuan sejak lama; yang belum ada cuma jalan dari situ ke borang.
 */
function kepalaSaran(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-saran');

    return ['X-Orcha-Key' => 'kunci-uji-saran', 'Accept' => 'application/json'];
}

function mobilSaran(array $ubah = []): Car
{
    return Car::create(array_merge([
        'name' => 'Avanza Saran',
        'brand' => 'Toyota',
        'type' => 'mobil',
        'price_per_day' => 350_000,
        'harga_per_jam' => 55_000,
        'harga_12_jam' => 280_000,
        'harga_sopir' => 150_000,
        'transmission' => 'Manual',
        'transmisi_tersedia' => ['Manual'],
        'capacity' => 7,
        'is_available' => true,
    ], $ubah));
}

function sewaSaran(Car $mobil, array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobil->id,
        'nama' => 'Penyewa', 'whatsapp' => '08120000001',
        'nama_kendaraan' => $mobil->name, 'transmisi' => 'Manual',
        'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => '2026-06-10', 'tanggal_selesai' => '2026-06-13',
        'jam_mulai' => '08:00', 'dengan_sopir' => false, 'luar_kota' => false,
        'estimasi_biaya' => 1_050_000, 'status' => 'baru',
    ], $ubah));
}

/** Bagian saran_modal dari detail satu penyewaan. */
function saranDari(PenyewaanKendaraan $sewa): mixed
{
    return test()->getJson("/api/v1/penyewaan/{$sewa->id}", kepalaSaran())
        ->assertOk()->json('data.saran_modal');
}

test('saran modal mengikuti satuan dan lama sewa pesanan itu', function () {
    $mobil = mobilSaran(['modal_per_hari' => 200_000]);
    $sewa = sewaSaran($mobil, ['satuan' => 'hari', 'durasi' => 3]);

    $saran = saranDari($sewa);

    // 3 hari × 200.000. Bukan tarif satu hari — borang yang menyarankan tarif
    // harian untuk sewa tiga hari menyarankan sepertiga dari yang sebenarnya.
    expect($saran['jumlah'])->toBe(600_000)
        ->and($saran['rincian'])->not->toBeEmpty();
});

test('saran modal menyebut vendor pemilik unitnya, bukan cuma angkanya', function () {
    /*
     | Inilah yang menjawab pertanyaan aslinya: kalau satu tipe unit bisa
     | dipasok beberapa vendor, mana yang memang punya unit INI. Angka tanpa
     | nama hanya memindahkan tebakannya ke pertanyaan berikutnya.
     */
    $vendor = Vendor::create(['nama' => 'CV Pemilik Unit', 'jenis' => 'Armada', 'aktif' => true]);
    $mobil = mobilSaran(['modal_per_hari' => 200_000, 'vendor_id' => $vendor->id]);

    $saran = saranDari(sewaSaran($mobil));

    expect($saran['vendor']['id'])->toBe($vendor->id)
        ->and($saran['vendor']['nama'])->toBe('CV Pemilik Unit')
        ->and($saran['vendor']['aktif'])->toBeTrue();
});

test('modal katalog yang belum dicatat tidak jadi saran nol', function () {
    /*
     | Nol berarti "unitnya gratis". Saran sebesar nol yang ditekan admin
     | membuat untung terbaca sebesar SELURUH harga sewa — dan angka itu akan
     | dipercaya justru karena tampil seperti hasil hitungan.
     */
    $mobil = mobilSaran(['modal_per_hari' => null]);

    expect(saranDari(sewaSaran($mobil)))->toBeNull();
});

test('saran tidak menimpa modal yang sudah disepakati', function () {
    /*
     | Angka yang diketik admin adalah harga yang benar-benar disepakati untuk
     | pesanan ini — sering berbeda dari katalog. Keduanya harus terbit
     | berdampingan: yang tersimpan tetap milik admin, katalog cuma pembanding.
     */
    $mobil = mobilSaran(['modal_per_hari' => 200_000]);
    $sewa = sewaSaran($mobil, ['modal' => 750_000]);

    $data = test()->getJson("/api/v1/penyewaan/{$sewa->id}", kepalaSaran())
        ->assertOk()->json('data');

    expect($data['modal'])->toBe(750_000)
        ->and($data['saran_modal']['jumlah'])->toBe(600_000);
});

test('sewa luar kota memakai modal luar kota, bukan tarif dalam kota', function () {
    // Tarif luar kota lebih tinggi dan itu sebabnya kolomnya terpisah.
    // Menyarankan tarif dalam kota untuk perjalanan luar kota menyarankan
    // angka yang pasti ditolak vendor.
    $mobil = mobilSaran(['modal_per_hari' => 200_000, 'modal_luar_kota' => 300_000]);
    $sewa = sewaSaran($mobil, ['luar_kota' => true, 'durasi' => 2, 'tanggal_selesai' => '2026-06-12']);

    expect(saranDari($sewa)['jumlah'])->toBe(600_000);
});
