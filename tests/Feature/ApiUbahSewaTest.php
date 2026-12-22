<?php

use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;

/*
 | Mengubah pesanan sewa yang sudah tercatat.
 |
 | Sampai putaran ini pesanan sewa TIDAK bisa diubah sama sekali: yang ada
 | hanya status, vendor, serah terima, dan pembayaran. Salah ketik tanggal,
 | penyewa minta mundur sehari, nomor WhatsApp keliru — satu-satunya jalan
 | keluar membatalkan lalu mencatat ulang. Kodenya berganti, jejaknya putus,
 | dan pesanan yang sebenarnya jalan tercatat sebagai "batal", ikut mengotori
 | rekap pembatalan yang dipakai menilai vendor.
 |
 | Yang dijaga paling keras di sini bukan "datanya tersimpan", melainkan
 | ketiga aturan uangnya: modal tidak pernah dihitung ulang, harga hanya
 | bergeser kalau yang diubah memang menentukannya, dan keduanya
 | diberitahukan — bukan didiamkan.
 */

function kepalaUbah(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-ubah-sewa');

    return ['X-Orcha-Key' => 'kunci-uji-ubah-sewa', 'Accept' => 'application/json'];
}

function mobilUbah(): Car
{
    return Car::create([
        'name' => 'Avanza Ubah', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 7, 'is_available' => true,
    ]);
}

function sewaUbah(Car $mobil, array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name,
        'nama' => 'Budi', 'whatsapp' => '081234567890',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-03-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-03-12', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA',
        'estimasi_biaya' => 700000, 'status' => 'baru',
    ], $ubah));
}

function isiUbah(array $ubah = []): array
{
    return array_merge([
        'nama' => 'Budi', 'whatsapp' => '081234567890',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-03-10', 'jam_mulai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA',
    ], $ubah);
}

test('jadwal yang digeser ikut menggeser tanggal selesainya', function () {
    /*
     | Tanggal selesai DISIMPAN, tidak dihitung saat dibaca. Kalau update
     | hanya menulis tanggal mulai, tenggatnya tertinggal di tanggal lama —
     | dan denda keterlambatan dihitung dari tenggat itu.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['tanggal_mulai' => '2027-03-20']))
        ->assertOk();

    $sewa->refresh();

    expect($sewa->tanggal_mulai->toDateString())->toBe('2027-03-20')
        ->and($sewa->tanggal_selesai->toDateString())->toBe('2027-03-22');
});

test('membetulkan nomor WhatsApp TIDAK menggeser harga yang sudah disepakati', function () {
    /*
     | Cacat uang yang paling mudah lolos: menghitung ulang harga pada
     | setiap penyimpanan. Daftar harga bisa sudah naik sejak pesanan ini
     | dibuat, dan admin yang cuma membetulkan satu digit nomor telepon
     | tidak pernah diberi tahu bahwa tagihan penyewanya baru saja berubah.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['estimasi_biaya' => 500000]); // harga nego, bukan harga katalog

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['whatsapp' => '081999888777']))
        ->assertOk();

    $sewa->refresh();

    // Bentuk bakunya, bukan apa yang diketik: sejak sekarang nomor dirapikan
    // di controller, satu tempat untuk semua pemanggil. Sebelumnya borang
    // publik merapikannya sendiri dan lemon tidak, sehingga satu tabel berisi
    // dua format untuk hal yang sama.
    expect($sewa->whatsapp)->toBe('0819-9988-8777')
        ->and((int) $sewa->estimasi_biaya)->toBe(500000);
});

test('durasi yang berubah MEMANG menghitung ulang harganya', function () {
    // Kebalikan dari penjaga di atas, dan keduanya perlu: penjaga yang
    // cuma menuntut "harga tidak berubah" tetap hijau kalau perhitungan
    // ulangnya dicabut seluruhnya.
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['estimasi_biaya' => 700000]);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['durasi' => 4]))
        ->assertOk();

    expect((int) $sewa->fresh()->estimasi_biaya)->toBe(1400000);
});

test('modal ke vendor TIDAK PERNAH dihitung ulang', function () {
    /*
     | Angka modal adalah harga yang benar-benar disepakati dengan vendor
     | untuk pesanan ini — sering berbeda dari daftar harga. Menghitungnya
     | ulang dari katalog menghapus kesepakatan itu diam-diam, dan yang
     | ketahuan belakangan cuma untungnya yang ganjil.
     */
    $vendor = VendorSewa::create(['nama' => 'CV Rejeki']);
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['vendor_id' => $vendor->id, 'modal' => 480000]);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['durasi' => 4]))
        ->assertOk();

    $sewa->refresh();

    expect((int) $sewa->modal)->toBe(480000)
        ->and($sewa->vendor_id)->toBe($vendor->id);
});

test('modal yang jadi usang DIBERITAHUKAN, bukan didiamkan', function () {
    /*
     | Karena modalnya sengaja tidak dihitung ulang, satu-satunya yang
     | menahan untung palsu di laporan adalah kalimat peringatan ini.
     | Tanpa penjaga ini, mencabut peringatannya tidak menggagalkan apa pun.
     */
    $vendor = VendorSewa::create(['nama' => 'CV Rejeki']);
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['vendor_id' => $vendor->id, 'modal' => 480000]);

    $balasan = $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['durasi' => 4]))
        ->assertOk()
        ->json('peringatan');

    expect(collect($balasan)->pluck('jenis'))->toContain('modal_usang');
});

test('pesanan yang modalnya belum dicatat tidak diperingatkan soal modal', function () {
    // Peringatan yang muncul pada pesanan yang belum punya modal sama
    // sekali mengajari admin mengabaikan peringatan berikutnya.
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil);

    $balasan = $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['durasi' => 4]))
        ->assertOk()
        ->json('peringatan');

    expect(collect($balasan ?? [])->pluck('jenis'))->not->toContain('modal_usang');
});

test('jadwal yang digeser ke jam yang sudah terpakai diperingatkan, tidak ditolak', function () {
    /*
     | Alasannya sama persis dengan store(): armada di katalog itu CONTOH,
     | jadi dua pesanan pada unit yang sama memang sah — yang kedua tinggal
     | dicarikan dari vendor lain. Yang dibutuhkan admin bukan penghalang.
     */
    $mobil = mobilUbah();
    sewaUbah($mobil, ['tanggal_mulai' => '2027-04-01', 'tanggal_selesai' => '2027-04-03']);
    $kedua = sewaUbah($mobil);

    $balasan = $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$kedua->id}", isiUbah(['tanggal_mulai' => '2027-04-01']))
        ->assertOk()
        ->json('peringatan');

    expect(collect($balasan)->pluck('jenis'))->toContain('bentrok_unit');
});

test('tenggat yang bergeser SESUDAH unit diserahkan ikut diperingatkan', function () {
    /*
     | Denda keterlambatan dihitung dari tanggal selesai, dan unit yang
     | sudah di tangan penyewa berarti angka itu sedang dipakai.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['diserahkan_pada' => '2027-03-10 08:00:00']);

    $balasan = $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['durasi' => 5]))
        ->assertOk()
        ->json('peringatan');

    expect(collect($balasan)->pluck('jenis'))->toContain('tenggat_bergeser');
});

test('aturan unit tetap berlaku saat mengubah, tidak cuma saat mencatat', function () {
    /*
     | Aturan harga unit adalah keputusan yang diambil di halaman armada.
     | Longgar di update berarti aturan itu bisa dilewati hanya dengan
     | mencatat dulu lalu mengubahnya — dan muatan Livewire bisa dikirim
     | tanpa pernah melewati borang apa pun.
     */
    $mobil = mobilUbah(); // hanya Manual yang tersedia
    $sewa = sewaUbah($mobil);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['transmisi' => 'Matic']))
        ->assertStatus(422);
});

test('catatan internal tersimpan dan TIDAK menimpa catatan penyewa', function () {
    /*
     | Kolom `catatan` itu milik PENYEWA — datang dari borang publik dan
     | bisa ia baca kembali. Menimpanya dengan catatan admin berarti
     | penyewa membaca penilaian tentang dirinya sendiri.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['catatan' => 'Tolong mobilnya yang bersih ya']);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah([
            'catatan' => 'Tolong mobilnya yang bersih ya',
            'catatan_internal' => 'Pernah telat 2 hari, minta jaminan KTP asli.',
        ]))
        ->assertOk();

    $sewa->refresh();

    expect($sewa->catatan)->toBe('Tolong mobilnya yang bersih ya')
        ->and($sewa->catatan_internal)->toBe('Pernah telat 2 hari, minta jaminan KTP asli.');
});

test('pesanan yang unitnya sudah lenyap dari katalog ditolak dengan kalimat, bukan 500', function () {
    /*
     | car_id boleh menunjuk unit yang sudah dihapus — pesanan lama tidak
     | ikut terhapus bersamanya. Tanpa penjagaan, seluruh pemeriksaan harga
     | melempar pada null dan admin mendapat 500 saat mencoba membetulkan
     | satu huruf nama.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil);
    $mobil->delete();

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah())
        ->assertStatus(422)
        ->assertJsonFragment(['message' => 'Unit pesanan ini sudah tidak ada di katalog, jadi harganya tidak bisa dihitung ulang.']);
});

test('unit yang hanya disewakan bersama sopir tetap menolak sewa lepas kunci', function () {
    /*
     | Aturan KEDUA di halaman armada, dan terpisah dari transmisi.
     | Penjaga transmisi di atas tetap hijau seandainya pemeriksaan lepas
     | kunci dicabut seluruhnya — sudah terbukti lewat uji mutasi, bukan
     | dikira: mutasi yang mencabutnya tidak menggagalkan apa pun.
     */
    // lepas_kunci BERDEFAULT true di basis data, jadi ia harus dimatikan
    // dengan sengaja — fixture yang cuma "tidak menyetelnya" tetap boleh
    // lepas kunci, dan penjaganya lolos hampa.
    $mobil = mobilUbah();
    $mobil->update(['lepas_kunci' => false]);
    $sewa = sewaUbah($mobil, ['dengan_sopir' => true]);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah([
            'dengan_sopir' => false,
        ]))
        ->assertStatus(422)
        ->assertJsonFragment(['message' => $mobil->type_label.' hanya disewakan bersama sopir kami.']);
});

test('pesanan yang sudah dibatalkan tidak bisa diubah', function () {
    /*
     | Catatan pesanan batal adalah BUKTINYA.
     |
     | Layar "Kenapa Sewa Batal" dan rekap vendor sama-sama membaca baris itu
     | untuk menjawab "apa yang dibatalkan, dan kenapa". Jawabannya berubah
     | diam-diam kalau jadwal, unit, atau harganya masih bisa ditulis ulang
     | sesudah pembatalan: alasannya tetap, hal yang dibatalkan berganti.
     |
     | Diperiksa di SISI SERVER, bukan dengan menyembunyikan tombolnya saja —
     | karena itulah uji ini memanggil endpoint-nya langsung, tanpa melewati
     | satu tombol pun, persis seperti muatan yang dikirim tangan.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, ['status' => 'batal', 'alasan_pembatalan' => 'unit_tidak_ada']);

    $balasan = $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['nama' => 'Budi Diubah']));

    $balasan->assertStatus(422);
    expect($balasan->json('message'))->toContain('sudah dibatalkan');

    // Dan benar-benar tidak tersentuh — pesan 422 yang tetap menyimpan
    // perubahannya adalah cacat yang paling sulit terlihat.
    expect($sewa->fresh()->nama)->toBe('Budi');
});

test('alasan pembatalannya tidak ikut tertimpa saat pengubahan ditolak', function () {
    /*
     | Yang dijaga di sini bukan status-nya, melainkan alasannya. Kalau
     | penolakan dipasang SESUDAH baris disimpan — urutan yang gampang
     | tertukar saat penjagaan dipindah ke bawah — statusnya tetap 'batal'
     | sementara alasannya sudah hilang, dan rekap pembatalan kehilangan
     | satu-satunya keterangan yang dipakai menilai vendor.
     */
    $mobil = mobilUbah();
    $sewa = sewaUbah($mobil, [
        'status' => 'batal',
        'alasan_pembatalan' => 'vendor_batal',
        'catatan_pembatalan' => 'Vendor mundur H-1',
    ]);

    $this->withHeaders(kepalaUbah())
        ->patchJson("/api/v1/penyewaan/{$sewa->id}", isiUbah(['durasi' => 9]))
        ->assertStatus(422);

    $sesudah = $sewa->fresh();

    expect($sesudah->status)->toBe('batal')
        ->and($sesudah->alasan_pembatalan)->toBe('vendor_batal')
        ->and($sesudah->catatan_pembatalan)->toBe('Vendor mundur H-1')
        ->and((int) $sesudah->durasi)->toBe(2)
        ->and((int) $sesudah->estimasi_biaya)->toBe(700000);
});
