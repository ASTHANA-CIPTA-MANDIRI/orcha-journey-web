<?php

use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;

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

function vendorRekam(array $ubah = []): VendorSewa
{
    return VendorSewa::create(array_merge([
        'nama' => 'Vendor Uji',
        'kontak' => '08120000000',
        'aktif' => true,
    ], $ubah));
}

function sewaVendor(VendorSewa $v, array $ubah = []): PenyewaanKendaraan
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
function barisVendor(int $id, string $kueri = ''): array
{
    $data = test()->getJson('/api/v1/vendor-sewa?'.$kueri.'&per_halaman=100', kepalaRekam())
        ->assertOk()->json('data');

    return collect($data)->firstWhere('id', $id) ?? [];
}

test('rekam jejak SELALU ikut di daftar vendor sewa, tanpa perlu diminta', function () {
    /*
     | DIBALIK saat vendor sewa disendirikan (22 Des 2026). Dulu rekam jejak
     | ini menumpang daftar vendor RAB di balik saringan `rekam_sewa=1`, dan
     | saringannya benar di sana: tiga subkueri tambahan untuk keterangan yang
     | layar RAB tidak pernah tampilkan.
     |
     | Di daftar vendor SEWA keadaannya terbalik. "Sudah 7 kali, margin 24%"
     | adalah satu-satunya keterangan yang membedakan dua vendor yang
     | sama-sama bisa memasok Avanza dengan harga yang sama — itu isi
     | layarnya, bukan tambahan. Di balik saringan, satu pemanggil yang lupa
     | mengirimnya membuat seluruh kolom kosong tanpa ada yang tahu kenapa.
     |
     | Perubahan ini AMAN karena endpointnya baru: tidak ada pemanggil lama
     | yang bergantung pada larik tanpa kunci-kunci ini.
     */
    $v = vendorRekam();
    sewaVendor($v);

    expect(barisVendor($v->id))->toHaveKey('sewa_pesanan')
        ->and(barisVendor($v->id)['sewa_pesanan'])->toBe(1);
});

test('daftar vendor RAB TIDAK lagi memulangkan rekam jejak sewa', function () {
    /*
     | Sisi lain dari pemisahan, dan wajib ada: mencabutnya dari satu tempat
     | tanpa penjaga di tempat asalnya membuat kedua salinan hidup
     | berdampingan sampai salah satunya pelan-pelan berbeda — tepat keadaan
     | yang membuat pemisahan ini diminta.
     |
     | Vendor RAB dan vendor sewa kini dua tabel, jadi vendor sewa di bawah
     | tidak akan muncul di sana sama sekali. Yang dijaga: parameter
     | `rekam_sewa` sudah tidak berarti apa-apa di endpoint lama.
     */
    $v = vendorRekam();
    sewaVendor($v);

    $data = test()->getJson('/api/v1/vendor?rekam_sewa=1&per_halaman=100', kepalaRekam())
        ->assertOk()->json('data');

    expect(collect($data)->firstWhere('id', $v->id))->toBeNull()
        ->and(collect($data)->filter(fn ($b) => array_key_exists('sewa_pesanan', $b)))->toBeEmpty();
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

test('keempat relasi VendorSewa benar-benar bisa dipanggil', function () {
    /*
     | hasMany() menerima STRING, jadi kelas yang salah resolve baru melempar
     | saat relasinya DIPANGGIL — bukan saat berkasnya dimuat, dan karena itu
     | bisa lolos dari uji yang tidak menyentuhnya. VendorSewa punya EMPAT
     | relasi sekaligus (harga, unit, penyewaan, penawaran) dan semuanya lahir
     | pada hari yang sama; satu salah ketik di antaranya tidak akan terlihat
     | sampai layar yang memakainya dibuka.
     */
    $v = vendorRekam();
    sewaVendor($v);

    expect($v->penyewaan()->count())->toBe(1)
        ->and($v->penyewaan->first())->toBeInstanceOf(PenyewaanKendaraan::class)
        ->and($v->harga()->count())->toBe(0)
        ->and($v->unit()->count())->toBe(0)
        ->and($v->penawaran()->count())->toBe(0);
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
