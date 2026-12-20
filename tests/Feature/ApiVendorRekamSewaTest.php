<?php

use App\Models\Rab\Vendor;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Rekam jejak vendor di sewa kendaraan, untuk pemilih vendor di lemon.
 *
 * Masalah yang dijawabnya: saat dua vendor sama-sama bisa memasok Avanza
 * dengan harga yang sama, pemilih vendor tidak punya satu pun keterangan yang
 * membedakan mereka — ia cuma daftar nama. "Sudah 7 kali, margin 24%" adalah
 * keterangan itu.
 */
function kepalaRekam(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-rekam');

    return ['X-Orcha-Key' => 'kunci-uji-rekam', 'Accept' => 'application/json'];
}

function vendorRekam(array $ubah = []): Vendor
{
    return Vendor::create(array_merge([
        'nama' => 'Vendor Uji',
        'kontak' => '08120000000',
        'jenis' => 'Armada',
        'aktif' => true,
    ], $ubah));
}

function sewaVendor(Vendor $v, array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'vendor_id' => $v->id,
        'nama' => 'Penyewa',
        'whatsapp' => '08120000001',
        'nama_kendaraan' => 'Avanza',
        'transmisi' => 'Manual',
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2026-06-10',
        'tanggal_selesai' => '2026-06-12',
        'jam_mulai' => '08:00',
        'dengan_sopir' => false,
        'luar_kota' => false,
        'estimasi_biaya' => 1_000_000,
        'modal' => 800_000,
        'status' => 'selesai',
    ], $ubah));
}

/** Satu baris vendor dari daftar, dicari menurut idnya. */
function barisVendor(int $id, string $kueri = 'rekam_sewa=1'): array
{
    $data = test()->getJson('/api/v1/vendor?'.$kueri.'&per_halaman=100', kepalaRekam())
        ->assertOk()->json('data');

    return collect($data)->firstWhere('id', $id) ?? [];
}

test('rekam jejak hanya ikut saat diminta', function () {
    /*
     | Tiga subkueri tambahan, dan layar daftar vendor di RAB tidak
     | membutuhkan satu pun di antaranya.
     |
     | Yang dijaga bukan cuma "hemat kueri": larik KOSONG, bukan kunci berisi
     | nol. Nol berarti "belum pernah dipakai" dan itu keterangan yang tampil
     | di layar — mengirimkannya pada permintaan yang tidak memintanya membuat
     | pemanggil menulis "belum pernah dipakai" untuk vendor yang sering
     | dipakai.
     */
    $v = vendorRekam();
    sewaVendor($v);

    expect(barisVendor($v->id, 'rekam_sewa=1'))->toHaveKey('sewa_pesanan')
        ->and(barisVendor($v->id, ''))->not->toHaveKey('sewa_pesanan');
});

test('rekam jejak menghitung pesanan, margin, dan kapan terakhir dipakai', function () {
    $v = vendorRekam();
    sewaVendor($v, ['estimasi_biaya' => 1_000_000, 'modal' => 800_000, 'tanggal_mulai' => '2026-06-10']);
    sewaVendor($v, ['estimasi_biaya' => 1_000_000, 'modal' => 600_000, 'tanggal_mulai' => '2026-09-01']);

    $baris = barisVendor($v->id);

    expect($baris['sewa_pesanan'])->toBe(2)
        // (2.000.000 - 1.400.000) / 2.000.000 = 30%
        ->and((float) $baris['sewa_margin_persen'])->toBe(30.0)
        ->and($baris['sewa_terakhir'])->toContain('2026-09-01');
});

test('yang batal tidak ikut menilai vendor', function () {
    /*
     | Vendor tidak bisa dinilai dari pesanan yang tidak pernah jadi. Ikut
     | dihitung, vendor yang pesanannya banyak dibatalkan justru terbaca
     | sebagai vendor yang paling sering dipakai.
     */
    $v = vendorRekam();
    sewaVendor($v, ['status' => 'selesai']);
    sewaVendor($v, ['status' => 'batal', 'estimasi_biaya' => 9_000_000, 'modal' => 1_000_000]);

    $baris = barisVendor($v->id);

    expect($baris['sewa_pesanan'])->toBe(1)
        // Margin tetap 20%, bukan terangkat oleh pesanan yang batal.
        ->and((float) $baris['sewa_margin_persen'])->toBe(20.0);
});

test('margin null saat belum ada modal yang dicatat, bukan nol persen', function () {
    /*
     | 0% berarti "dijual seharga modalnya" — jawaban yang sangat berbeda dari
     | "belum bisa dihitung". Yang pertama membuat vendor yang modalnya belum
     | pernah dicatat terbaca sebagai vendor TERBURUK, dan di pemilih yang
     | mengurutkan menurut margin ia akan tenggelam ke dasar.
     */
    $v = vendorRekam();
    sewaVendor($v, ['modal' => null]);

    $baris = barisVendor($v->id);

    expect($baris['sewa_pesanan'])->toBe(1)
        ->and($baris['sewa_margin_persen'])->toBeNull();
});

test('vendor yang belum pernah dipakai tetap terbit, dengan nol', function () {
    // Vendor baru harus tetap bisa dipilih. Hilang dari daftar karena belum
    // punya rekam jejak berarti ia tidak akan pernah punya.
    $v = vendorRekam();

    $baris = barisVendor($v->id);

    expect($baris)->toHaveKey('sewa_pesanan')
        ->and($baris['sewa_pesanan'])->toBe(0)
        ->and($baris['sewa_terakhir'])->toBeNull()
        ->and($baris['sewa_margin_persen'])->toBeNull();
});

test('relasi penyewaan pada Vendor benar-benar bisa dipanggil', function () {
    /*
     | hasMany() menerima STRING, jadi kelas yang salah resolve baru melempar
     | saat relasinya DIPANGGIL — bukan saat berkasnya dimuat. Dan di sini
     | jebakannya nyata: Vendor hidup di App\Models\Rab sementara
     | PenyewaanKendaraan di App\Models\SewaKendaraan, jadi penyebutan tanpa
     | `use` akan resolve ke App\Models\Rab\PenyewaanKendaraan — kelas yang
     | tidak pernah ada.
     */
    $v = vendorRekam();
    sewaVendor($v);

    expect($v->penyewaan()->count())->toBe(1)
        ->and($v->penyewaan->first())->toBeInstanceOf(PenyewaanKendaraan::class);
});

test('saringan hanya_aktif menyaring, dan "aktif" BUKAN namanya', function () {
    /*
     | Cacat yang direkam di sini, dan masih berlaku saat uji ini ditulis:
     | lemon memanggil /vendor dengan ?aktif=1 dan komentarnya berbunyi "Hanya
     | yang aktif: vendor yang sudah tidak bekerja sama tidak boleh bisa
     | dipilih lagi". Peladen tidak pernah membaca parameter bernama `aktif` —
     | yang dibacanya `hanya_aktif` — jadi vendor nonaktif TETAP terkirim dan
     | tetap bisa dipilih.
     |
     | Uji ini merekam perilaku yang sebenarnya, bukan yang diinginkan. Kalau
     | suatu saat `aktif` dijadikan alias, baris terakhir harus DIBALIK.
     */
    $hidup = vendorRekam(['nama' => 'Vendor Hidup', 'aktif' => true]);
    $mati = vendorRekam(['nama' => 'Vendor Mati', 'aktif' => false]);

    expect(barisVendor($mati->id, 'hanya_aktif=1'))->toBe([])
        ->and(barisVendor($hidup->id, 'hanya_aktif=1'))->not->toBe([]);

    // Apa adanya: ?aktif=1 tidak menyaring apa pun.
    expect(barisVendor($mati->id, 'aktif=1'))->not->toBe([]);
});
