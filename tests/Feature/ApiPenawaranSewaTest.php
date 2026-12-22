<?php

use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenawaranSewa;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;

/**
 * Rekam penawaran: siapa saja yang sudah ditanya untuk satu pesanan sewa.
 *
 * Yang hilang sebelumnya: vendor_id di pesanan hanya merekam vendor yang
 * AKHIRNYA dipakai. Tiga vendor yang ditelepon lebih dulu — satu tidak punya
 * unit, satu minta terlalu tinggi, satu belum membalas — tidak terekam di mana
 * pun, jadi admin kedua menelepon ulang vendor yang kemarin sudah menolak.
 */
function kepalaPenawaran(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-penawaran');

    return ['X-Orcha-Key' => 'kunci-uji-penawaran', 'Accept' => 'application/json'];
}

function sewaPenawaran(): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Avanza Penawaran', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350_000, 'transmission' => 'Manual',
        'transmisi_tersedia' => ['Manual'], 'capacity' => 7, 'is_available' => true,
    ]);

    return PenyewaanKendaraan::create([
        'car_id' => $mobil->id,
        'nama' => 'Penyewa', 'whatsapp' => '08120000001',
        'nama_kendaraan' => $mobil->name, 'transmisi' => 'Manual',
        'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-06-10', 'tanggal_selesai' => '2026-06-12',
        'jam_mulai' => '08:00', 'dengan_sopir' => false, 'luar_kota' => false,
        'estimasi_biaya' => 700_000, 'status' => 'baru',
    ]);
}

function vendorPenawaran(string $nama): VendorSewa
{
    return VendorSewa::create(['nama' => $nama, 'aktif' => true]);
}

/** Daftar penawaran satu pesanan, apa adanya dari API. */
function daftarPenawaran(PenyewaanKendaraan $sewa): array
{
    return test()->getJson("/api/v1/penyewaan/{$sewa->id}", kepalaPenawaran())
        ->assertOk()->json('data.penawaran');
}

test('vendor yang ditanya tercatat, lengkap dengan jawaban dan harganya', function () {
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran", [
        'vendor_id' => $v->id, 'jawaban' => 'bisa', 'harga' => 500_000,
        'catatan' => 'Bisa, tapi tanpa sopir',
    ], kepalaPenawaran())->assertOk();

    $baris = daftarPenawaran($sewa);

    expect($baris)->toHaveCount(1)
        ->and($baris[0]['vendor'])->toBe('CV Satu')
        ->and($baris[0]['jawaban'])->toBe('bisa')
        ->and($baris[0]['harga'])->toBe(500_000)
        ->and($baris[0]['catatan'])->toBe('Bisa, tapi tanpa sopir')
        ->and($baris[0]['ditanya_pada'])->not->toBeNull();
});

test('menanya ulang vendor yang sama memperbarui barisnya, tidak menambah', function () {
    /*
     | Harga vendor berubah dan ia ditanya lagi — itu kejadian sehari-hari.
     | Baris kembar membuat daftar yang seharusnya menjawab "siapa sudah
     | ditanya" malah memuat vendor yang sama tiga kali, dan pertanyaannya
     | kembali tidak terjawab.
     */
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    foreach ([['menunggu', null], ['bisa', 480_000]] as [$jawaban, $harga]) {
        test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran", [
            'vendor_id' => $v->id, 'jawaban' => $jawaban, 'harga' => $harga,
        ], kepalaPenawaran())->assertOk();
    }

    $baris = daftarPenawaran($sewa);

    expect($baris)->toHaveCount(1)
        ->and($baris[0]['jawaban'])->toBe('bisa')
        ->and($baris[0]['harga'])->toBe(480_000);
});

test('harga yang tidak disebut tersimpan null, bukan nol', function () {
    /*
     | Vendor yang menjawab "bisa" tanpa menyebut harga adalah keadaan biasa —
     | harganya menyusul setelah ia cek unit. Nol di situ terbaca sebagai unit
     | gratis begitu angkanya dipakai jadi modal.
     */
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran", [
        'vendor_id' => $v->id, 'jawaban' => 'bisa',
    ], kepalaPenawaran())->assertOk();

    expect(daftarPenawaran($sewa)[0]['harga'])->toBeNull();
});

test('dijawab_pada tidak bergerak saat cuma catatannya dibetulkan', function () {
    /*
     | Salah ketik pada catatan tidak boleh terbaca sebagai "vendornya baru
     | saja menjawab" — itu yang membuat admin berhenti menunggu balasan yang
     | sebenarnya belum datang.
     */
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'bisa', 'harga' => 500_000], kepalaPenawaran())->assertOk();

    $pertama = daftarPenawaran($sewa)[0]['dijawab_pada'];

    test()->travel(5)->minutes();

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'bisa', 'harga' => 500_000, 'catatan' => 'Betul: 500rb'],
        kepalaPenawaran())->assertOk();

    expect(daftarPenawaran($sewa)[0]['dijawab_pada'])->toBe($pertama);
});

test('dikembalikan ke belum menjawab, tanggal jawabnya ikut dikosongkan', function () {
    // Salah catat "bisa" lalu dibetulkan. Tanggal jawab yang tertinggal
    // membuat baris itu terbaca sudah dijawab padahal kembali menunggu.
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    foreach (['bisa', 'menunggu'] as $jawaban) {
        test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
            ['vendor_id' => $v->id, 'jawaban' => $jawaban], kepalaPenawaran())->assertOk();
    }

    expect(daftarPenawaran($sewa)[0]['dijawab_pada'])->toBeNull();
});

test('yang bisa di atas, yang menunggu di tengah, yang menolak paling bawah', function () {
    /*
     | Urutannya ditulis, tidak diwariskan dari abjad. Abjad kebetulan
     | menghasilkan urutan yang sama hari ini — dan itu jebakannya: menambah
     | jawaban baru akan menggeser urutannya tanpa ada yang mengubah apa pun.
     */
    $sewa = sewaPenawaran();

    foreach ([
        ['CV Menolak', 'tidak', null],
        ['CV Mahal', 'bisa', 700_000],
        ['CV Diam', 'menunggu', null],
        ['CV Murah', 'bisa', 450_000],
    ] as [$nama, $jawaban, $harga]) {
        test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran", [
            'vendor_id' => vendorPenawaran($nama)->id, 'jawaban' => $jawaban, 'harga' => $harga,
        ], kepalaPenawaran())->assertOk();
    }

    expect(array_column(daftarPenawaran($sewa), 'vendor'))
        // Di dalam "bisa": yang termurah lebih dulu.
        ->toBe(['CV Murah', 'CV Mahal', 'CV Diam', 'CV Menolak']);
});

test('jumlah yang belum membalas dihitung terpisah', function () {
    // Satu-satunya jawaban yang menuntut tindakan, dan yang menjawab
    // "sekarang masih menunggu siapa".
    $sewa = sewaPenawaran();

    foreach ([['CV Satu', 'menunggu'], ['CV Dua', 'menunggu'], ['CV Tiga', 'bisa']] as [$nama, $jawaban]) {
        test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
            ['vendor_id' => vendorPenawaran($nama)->id, 'jawaban' => $jawaban], kepalaPenawaran())->assertOk();
    }

    expect(test()->getJson("/api/v1/penyewaan/{$sewa->id}", kepalaPenawaran())
        ->assertOk()->json('data.penawaran_menunggu'))->toBe(2);
});

test('mencatat penawaran TIDAK memasang vendor maupun modal pesanan', function () {
    /*
     | Penawaran adalah proses mencari; vendor terpasang adalah hasilnya.
     | Menyimpulkan hasil dari jawaban "bisa" salah justru pada keadaan yang
     | paling sering: dua vendor sama-sama bisa, dan yang dipilih tetap
     | keputusan admin.
     */
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'bisa', 'harga' => 500_000], kepalaPenawaran())->assertOk();

    $sewa->refresh();

    expect($sewa->vendor_id)->toBeNull()
        ->and($sewa->modal)->toBeNull();
});

test('penawaran milik pesanan lain tidak bisa dihapus lewat nomor pesanan ini', function () {
    /*
     | Wewenang yang ditentukan oleh tebakan nomor. Dialog dan tombol di layar
     | tidak menahan apa pun — muatan bisa dikirim langsung ke endpoint-nya,
     | dan uji ini memang memanggilnya langsung.
     */
    $sewaA = sewaPenawaran();
    $sewaB = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewaB->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'bisa'], kepalaPenawaran())->assertOk();

    $milikB = PenawaranSewa::where('penyewaan_id', $sewaB->id)->firstOrFail();

    test()->deleteJson("/api/v1/penyewaan/{$sewaA->id}/penawaran/{$milikB->id}", [], kepalaPenawaran())
        ->assertNotFound();

    expect(PenawaranSewa::find($milikB->id))->not->toBeNull();
});

test('catatan penawaran bisa dihapus untuk salah catat', function () {
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'menunggu'], kepalaPenawaran())->assertOk();

    $baris = PenawaranSewa::where('penyewaan_id', $sewa->id)->firstOrFail();

    test()->deleteJson("/api/v1/penyewaan/{$sewa->id}/penawaran/{$baris->id}", [], kepalaPenawaran())
        ->assertOk();

    expect(daftarPenawaran($sewa))->toBe([]);
});

test('relasi penawaran dan vendornya benar-benar bisa dipanggil', function () {
    /*
     | hasMany/belongsTo menerima STRING, jadi kelas yang salah resolve baru
     | melempar saat relasinya DIPANGGIL. Dan di sini jebakannya nyata:
     | PenawaranSewa hidup di App\Models\SewaKendaraan sementara Vendor di
     | App\Models\Rab.
     */
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    PenawaranSewa::create([
        'penyewaan_id' => $sewa->id, 'vendor_id' => $v->id,
        'jawaban' => 'bisa', 'ditanya_pada' => now(),
    ]);

    expect($sewa->penawaran()->count())->toBe(1)
        ->and($sewa->penawaran->first()->vendor->nama)->toBe('CV Satu')
        ->and($sewa->penawaran->first()->penyewaan->id)->toBe($sewa->id);
});

test('jawaban di luar daftar ditolak', function () {
    // Kolomnya string biasa supaya menambah keadaan tidak menuntut migrasi —
    // justru karena itu validatornya yang menjaga, bukan basis datanya.
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'mungkin'], kepalaPenawaran())
        ->assertStatus(422);
});

test('harga negatif ditolak', function () {
    // Uang divalidasi ketat: modal negatif membuat untung terbaca lebih besar
    // daripada seluruh harga sewa.
    $sewa = sewaPenawaran();
    $v = vendorPenawaran('CV Satu');

    test()->postJson("/api/v1/penyewaan/{$sewa->id}/penawaran",
        ['vendor_id' => $v->id, 'jawaban' => 'bisa', 'harga' => -1], kepalaPenawaran())
        ->assertStatus(422);
});
