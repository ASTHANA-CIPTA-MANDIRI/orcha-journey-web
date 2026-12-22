<?php

use App\Models\Rab\Vendor;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\HargaVendorSewa;
use App\Models\SewaKendaraan\PenawaranSewa;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;
use Illuminate\Database\QueryException;

/*
 | Daftar vendor sewa dan armada yang mereka punya.
 |
 | Disendirikan dari vendor RAB 22 Des 2026 atas permintaan pemilik proyek:
 | "untuk vendor dll antara trip dengan sewa kendaraan sendirikan saja jangan
 | digabungkan". Alasannya ditulis panjang di migrasinya; yang dijaga di sini
 | akibatnya — bahwa keduanya benar-benar tidak saling melihat.
 */

function kepalaVendorSewa(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-vendor-sewa');

    return [
        'X-Orcha-Key' => 'kunci-uji-vendor-sewa',
        'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ];
}

function unitVs(string $nama = 'Xpander Ultimate', array $ubah = []): Car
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

test('vendor sewa dibuat, dan nama yang sama tidak jadi dua baris', function () {
    /*
     | Vendor ganda membelah kontaknya: separuh unit menunjuk baris pertama,
     | separuhnya baris kedua, dan memperbarui nomor di salah satunya
     | meninggalkan nomor lama hidup di yang lain — persis keadaan yang
     | hendak dihindari tabel ini.
     */
    test()->postJson('/api/v1/vendor-sewa', [
        'nama' => 'PO Sumber Jaya', 'kontak' => '0812-1111-2222',
    ], kepalaVendorSewa())->assertStatus(201);

    // Spasi berlebih dan beda huruf besar-kecil TIDAK melahirkan baris kedua.
    test()->postJson('/api/v1/vendor-sewa', [
        'nama' => 'po sumber   jaya',
    ], kepalaVendorSewa())
        ->assertOk()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'sudah ada'));

    expect(VendorSewa::count())->toBe(1);
});

test('vendor sewa TIDAK muncul di daftar vendor RAB, dan sebaliknya', function () {
    /*
     | Inti permintaannya, dan satu-satunya cara membuktikannya: dua daftar,
     | dua isi. Digabung, admin sewa menggulir melewati katering dan asuransi
     | sementara admin RAB melihat pemilik armada yang tidak pernah ia pakai.
     */
    VendorSewa::create(['nama' => 'PO Armada Sewa', 'aktif' => true]);
    Vendor::create(['nama' => 'Katering Bu Sri', 'aktif' => true]);

    $sewa = test()->getJson('/api/v1/vendor-sewa?per_halaman=100', kepalaVendorSewa())
        ->assertOk()->json('data');
    $rab = test()->getJson('/api/v1/vendor?per_halaman=100', kepalaVendorSewa())
        ->assertOk()->json('data');

    expect(collect($sewa)->pluck('nama')->all())->toBe(['PO Armada Sewa'])
        ->and(collect($rab)->pluck('nama')->all())->toBe(['Katering Bu Sri']);
});

test('harga unit dicatat lalu diperbarui lewat satu jalan yang sama', function () {
    /*
     | Satu jalan untuk menambah DAN memperbarui: barisnya ditentukan pasangan
     | (vendor, unit), jadi tidak ada id yang perlu diketahui pemanggil lebih
     | dulu — dan tidak ada tebakan "sudah ada atau belum" yang salah tepat
     | saat dua admin menyimpan bersamaan.
     */
    $v = VendorSewa::create(['nama' => 'PO Sumber Jaya']);
    $unit = unitVs();

    test()->postJson("/api/v1/vendor-sewa/{$v->id}/harga", [
        'car_id' => $unit->id, 'harga_per_hari' => 300_000, 'harga_sopir' => 120_000,
    ], kepalaVendorSewa())
        ->assertStatus(201)
        ->assertJsonPath('data.harga_per_hari', 300_000)
        // Margin terhadap harga jual kami dihitung SEKALI di peladen: 450rb
        // jual, 300rb modal = 33,3%. Dihitung di layar, dua layar akan
        // memakai dua rumus — dan selisih margin adalah angka untuk menawar.
        ->assertJsonPath('data.margin_harian', 33.3);

    test()->postJson("/api/v1/vendor-sewa/{$v->id}/harga", [
        'car_id' => $unit->id, 'harga_per_hari' => 280_000,
    ], kepalaVendorSewa())
        ->assertOk()
        ->assertJsonPath('data.harga_per_hari', 280_000);

    expect(HargaVendorSewa::count())->toBe(1);
});

test('baris harga tanpa satu pun harga unit ditolak', function () {
    /*
     | Yang ditahan bukan kecerobohan melainkan baris yang nanti tampil di
     | pilihan vendor tanpa menjawab apa pun: admin melihat namanya, menekan
     | pilih, dan mendapat modal kosong.
     |
     | Tidak bisa ditegakkan di skema — "minimal satu dari lima" bukan
     | batasan kolom — jadi dijaga di sini.
     */
    $v = VendorSewa::create(['nama' => 'PO Sumber Jaya']);
    $unit = unitVs();

    test()->postJson("/api/v1/vendor-sewa/{$v->id}/harga", [
        'car_id' => $unit->id, 'catatan' => 'Nanti dikabari',
    ], kepalaVendorSewa())
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'minimal satu harga unit'));

    // Harga SOPIR saja juga belum cukup: sopir tanpa unit bukan penawaran
    // unit, dan modalnya tetap tidak bisa dihitung.
    test()->postJson("/api/v1/vendor-sewa/{$v->id}/harga", [
        'car_id' => $unit->id, 'harga_sopir' => 120_000,
    ], kepalaVendorSewa())->assertStatus(422);

    expect(HargaVendorSewa::count())->toBe(0);
});

test('harga nol DITERIMA dan tidak sama dengan kosong', function () {
    /*
     | Nol berarti unitnya digratiskan vendor — jarang, tapi nyata pada
     | kerja sama bagi hasil. Yang dilarang bukan nolnya melainkan menebak
     | nol untuk harga yang sebenarnya belum diketahui.
     */
    $v = VendorSewa::create(['nama' => 'PO Bagi Hasil']);
    $unit = unitVs();

    test()->postJson("/api/v1/vendor-sewa/{$v->id}/harga", [
        'car_id' => $unit->id, 'harga_per_hari' => 0,
    ], kepalaVendorSewa())->assertStatus(201);

    $h = HargaVendorSewa::first();

    expect($h->harga_per_hari)->toBe(0)
        ->and($h->harga_12_jam)->toBeNull()
        ->and($h->ada_angka)->toBeTrue();
});

test('harga milik vendor lain tidak bisa dihapus lewat nomor vendor mana pun', function () {
    // Tanpa pemeriksaan ini, wewenang ditentukan oleh tebakan nomor.
    $a = VendorSewa::create(['nama' => 'Vendor A']);
    $b = VendorSewa::create(['nama' => 'Vendor B']);
    $unit = unitVs();

    $milikB = HargaVendorSewa::create([
        'vendor_sewa_id' => $b->id, 'car_id' => $unit->id, 'harga_per_hari' => 300_000,
    ]);

    test()->deleteJson("/api/v1/vendor-sewa/{$a->id}/harga/{$milikB->id}", [], kepalaVendorSewa())
        ->assertStatus(404);

    expect(HargaVendorSewa::count())->toBe(1);
});

test('vendor yang sudah dipakai pesanan tidak dihapus tanpa dipaksa', function () {
    /*
     | vendor_id di pesanan memakai nullOnDelete, jadi menghapus vendor
     | membuat pesanan lama kehilangan keterangan dari siapa unitnya datang —
     | dan itu tidak bisa dibatalkan. Yang hampir selalu dimaksud admin adalah
     | "jangan tawarkan lagi".
     */
    $v = VendorSewa::create(['nama' => 'PO Sumber Jaya']);
    $unit = unitVs();

    PenyewaanKendaraan::create([
        'car_id' => $unit->id, 'vendor_id' => $v->id,
        'nama' => 'Budi', 'whatsapp' => '0812', 'nama_kendaraan' => $unit->name,
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => now()->addDays(5)->toDateString(), 'jam_mulai' => '08:00',
        'estimasi_biaya' => 900_000, 'status' => 'baru',
    ]);

    test()->deleteJson("/api/v1/vendor-sewa/{$v->id}", [], kepalaVendorSewa())
        ->assertStatus(422)
        ->assertJsonPath('dipakai', 1);

    expect(VendorSewa::count())->toBe(1);

    test()->deleteJson("/api/v1/vendor-sewa/{$v->id}?paksa=1", [], kepalaVendorSewa())
        ->assertOk();

    expect(VendorSewa::count())->toBe(0)
        // Pesanannya tetap ada; yang hilang cuma keterangan vendornya.
        ->and(PenyewaanKendaraan::count())->toBe(1)
        ->and(PenyewaanKendaraan::first()->vendor_id)->toBeNull();
});

test('menghapus vendor ikut membuang daftar harganya, bukan meninggalkannya menggantung', function () {
    // Harga milik vendor yang tidak ada lagi tidak menjawab apa pun, dan
    // baris menggantung akan terus muncul di hitungan "berapa unit terdaftar".
    $v = VendorSewa::create(['nama' => 'PO Sumber Jaya']);
    HargaVendorSewa::create([
        'vendor_sewa_id' => $v->id, 'car_id' => unitVs()->id, 'harga_per_hari' => 300_000,
    ]);

    test()->deleteJson("/api/v1/vendor-sewa/{$v->id}", [], kepalaVendorSewa())->assertOk();

    expect(HargaVendorSewa::count())->toBe(0);
});

test('daftar vendor per UNIT dibuka dari unitnya, berikut harga jual kami sebagai pembanding', function () {
    /*
     | Arah sebaliknya, dan arah yang justru paling sering ditanyakan: layar
     | Armada dibuka dari unitnya. Tanpa jalur ini pertanyaan "siapa yang
     | punya Xpander" hanya bisa dijawab dengan membuka tiap vendor satu per
     | satu.
     |
     | Harga jual kami ikut dikirim karena tanpa pembanding, angka vendor cuma
     | angka.
     */
    $unit = unitVs();
    $b = VendorSewa::create(['nama' => 'Vendor B']);
    $c = VendorSewa::create(['nama' => 'Vendor C']);

    HargaVendorSewa::create(['vendor_sewa_id' => $b->id, 'car_id' => $unit->id, 'harga_per_hari' => 320_000]);
    HargaVendorSewa::create(['vendor_sewa_id' => $c->id, 'car_id' => $unit->id, 'harga_per_hari' => 300_000]);

    $data = test()->getJson("/api/v1/vendor-sewa/unit/{$unit->id}", kepalaVendorSewa())
        ->assertOk()->json('data');

    expect(collect($data['vendor'])->pluck('vendor')->all())->toBe(['Vendor C', 'Vendor B'])
        ->and($data['unit']['harga_per_hari'])->toBe(450_000);
});

test('rincian vendor menjumlahkan belanja sewa dan menyebut yang belum dicatat', function () {
    /*
     | "Rp 0 dari 12 pesanan" dan "Rp 0 dari 0 pesanan" adalah dua keadaan
     | yang sangat berbeda, dan angka inilah yang dipakai menawar harga tahun
     | depan.
     */
    $v = VendorSewa::create(['nama' => 'PO Sumber Jaya']);
    $unit = unitVs();

    foreach ([['modal' => 500_000], ['modal' => 300_000], ['modal' => null]] as $ubah) {
        PenyewaanKendaraan::create(array_merge([
            'car_id' => $unit->id, 'vendor_id' => $v->id,
            'nama' => 'Budi', 'whatsapp' => '0812', 'nama_kendaraan' => $unit->name,
            'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
            'tanggal_mulai' => now()->addDays(5)->toDateString(), 'jam_mulai' => '08:00',
            'estimasi_biaya' => 900_000, 'status' => 'selesai',
        ], $ubah));
    }

    $data = test()->getJson("/api/v1/vendor-sewa/{$v->id}/rincian", kepalaVendorSewa())
        ->assertOk()->json('data');

    expect($data['belanja'])->toBe(800_000)
        ->and($data['sewa_jumlah'])->toBe(3)
        ->and($data['sewa_tanpa_modal'])->toBe(1);
});

test('vendor tanpa satu pun unit dihitung tersendiri di ringkasnya', function () {
    /*
     | Vendor tanpa unit tidak akan pernah muncul di pilihan vendor pesanan
     | mana pun, dan tanpa angka ini tidak ada yang memberitahu kenapa. Itu
     | pekerjaan yang belum selesai, bukan keadaan yang wajar.
     */
    $punya = VendorSewa::create(['nama' => 'Punya Unit']);
    VendorSewa::create(['nama' => 'Belum Didaftar']);

    HargaVendorSewa::create([
        'vendor_sewa_id' => $punya->id, 'car_id' => unitVs()->id, 'harga_per_hari' => 300_000,
    ]);

    $ringkas = test()->getJson('/api/v1/vendor-sewa', kepalaVendorSewa())
        ->assertOk()->json('meta.ringkas');

    expect($ringkas['semua'])->toBe(2)
        ->and($ringkas['tanpa_unit'])->toBe(1);
});

test('angka ringkas bisa DIBUKA: tanpa unit dan yang nonaktif benar-benar menyaring', function () {
    /*
     | Angka ringkas yang tidak bisa ditekan adalah jebakan.
     |
     | meta.ringkas sudah menghitung `tanpa_unit` dan `aktif` sejak awal, tetapi
     | daftarnya hanya mengenal `hanya_aktif` dan `tanpa_kontak`. Admin yang
     | membaca "1 vendor tanpa unit" akan menekannya; kalau tekanan itu tidak
     | menyaring apa pun, daftar yang terbit utuh terbaca seolah angkanya salah
     | — dan yang berikutnya ia lakukan adalah berhenti memercayai ringkasnya.
     |
     | `status=nonaktif` tidak bisa diwakili `hanya_aktif`: yang itu hanya bisa
     | MENYEMBUNYIKAN yang mati, sedangkan yang dicari admin justru daftar yang
     | sudah dimatikan, supaya bisa dihidupkan lagi.
     */
    $punya = VendorSewa::create(['nama' => 'Punya Unit']);
    VendorSewa::create(['nama' => 'Belum Didaftar']);
    VendorSewa::create(['nama' => 'Sudah Berhenti', 'aktif' => false]);

    HargaVendorSewa::create([
        'vendor_sewa_id' => $punya->id, 'car_id' => unitVs()->id, 'harga_per_hari' => 300_000,
    ]);

    $tanpaUnit = test()->getJson('/api/v1/vendor-sewa?tanpa_unit=1', kepalaVendorSewa())
        ->assertOk()->json('data');

    expect(collect($tanpaUnit)->pluck('nama')->sort()->values()->all())
        ->toBe(['Belum Didaftar', 'Sudah Berhenti']);

    $mati = test()->getJson('/api/v1/vendor-sewa?status=nonaktif', kepalaVendorSewa())
        ->assertOk()->json('data');

    expect(collect($mati)->pluck('nama')->all())->toBe(['Sudah Berhenti']);

    $hidup = test()->getJson('/api/v1/vendor-sewa?status=aktif', kepalaVendorSewa())
        ->assertOk()->json('data');

    expect(collect($hidup)->pluck('nama')->sort()->values()->all())
        ->toBe(['Belum Didaftar', 'Punya Unit']);

    // Status yang tidak dikenal TIDAK menyaring apa pun, bukan memulangkan
    // daftar kosong: alamat yang salah ketik tidak boleh terbaca sebagai
    // "tidak ada vendor".
    expect(test()->getJson('/api/v1/vendor-sewa?status=entah', kepalaVendorSewa())
        ->assertOk()->json('data'))->toHaveCount(3);
});

test('ketiga kolom vendor jalur sewa benar-benar menunjuk tabel BARU', function () {
    /*
     | Pembuktian bahwa migrasi pemisahannya berlaku, bukan cuma tabelnya ada.
     |
     | Yang dijaga: nomor yang hanya hidup di tbl_vendor (RAB) ditolak basis
     | data. Tanpa penjaga ini, FK yang lupa dipindah akan lolos tanpa gejala
     | — sampai vendor RAB dihapus dan pesanan sewa ikut kehilangan
     | vendornya, atau lebih buruk, menunjuk vendor yang sama sekali lain
     | karena nomornya kebetulan terpakai lagi di tabel sebelah.
     |
     | Satu uji untuk ketiga kolomnya: cars, pesanan, dan penawaran dibedah
     | di migrasi yang sama lewat satu daftar, jadi satu yang terlewat berarti
     | daftarnya yang salah.
     */
    $rab = Vendor::create(['nama' => 'Katering Bu Sri', 'aktif' => true]);
    $unit = unitVs();

    expect(fn () => $unit->update(['vendor_id' => $rab->id]))
        ->toThrow(QueryException::class);

    expect(fn () => PenyewaanKendaraan::create([
        'car_id' => $unit->id, 'vendor_id' => $rab->id,
        'nama' => 'Budi', 'whatsapp' => '0812', 'nama_kendaraan' => $unit->name,
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => now()->addDays(5)->toDateString(), 'jam_mulai' => '08:00',
        'estimasi_biaya' => 900_000, 'status' => 'baru',
    ]))->toThrow(QueryException::class);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $unit->id,
        'nama' => 'Budi', 'whatsapp' => '0812', 'nama_kendaraan' => $unit->name,
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => now()->addDays(5)->toDateString(), 'jam_mulai' => '08:00',
        'estimasi_biaya' => 900_000, 'status' => 'baru',
    ]);

    expect(fn () => PenawaranSewa::create([
        'penyewaan_id' => $sewa->id, 'vendor_id' => $rab->id, 'jawaban' => 'bisa',
    ]))->toThrow(QueryException::class);
});

test('seluruh jalur vendor sewa berkunci', function () {
    // Harga vendor adalah angka belanja kami. Tanpa kunci, siapa pun bisa
    // membaca modal dan margin seluruh armada.
    $v = VendorSewa::create(['nama' => 'PO Sumber Jaya']);

    test()->getJson('/api/v1/vendor-sewa', ['Accept' => 'application/json'])->assertStatus(401);
    test()->getJson("/api/v1/vendor-sewa/{$v->id}/rincian", ['Accept' => 'application/json'])->assertStatus(401);
    test()->postJson("/api/v1/vendor-sewa/{$v->id}/harga", ['car_id' => 1], ['Accept' => 'application/json'])->assertStatus(401);
    /*
     | Unitnya dibuat sungguhan, bukan menebak nomor 1. Dengan nomor yang
     | tidak ada, pengikatan model menjawab 404 lebih dulu dan ujinya hijau
     | tanpa pernah menyentuh kuncinya sama sekali — penjaga yang lolos hampa.
     */
    test()->getJson('/api/v1/vendor-sewa/unit/'.unitVs()->id, ['Accept' => 'application/json'])
        ->assertStatus(401);
});
