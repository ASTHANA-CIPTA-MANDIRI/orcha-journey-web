<?php

use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Urutan dan saringan rentang pemakaian pada daftar penyewaan.
 *
 * Sebelum ini daftar /penyewaan terkunci pada latest('id') dan hanya
 * menerima cari/status/telat/tanpa_vendor. Akibatnya layar Sewa Kendaraan di
 * lemon cuma punya satu medan saringan — dan admin yang mau tahu "unit apa
 * saja yang dipakai minggu depan" harus membuka halaman satu per satu.
 *
 * Yang paling mudah salah di sini bukan urutannya, melainkan ARTI rentang
 * tanggalnya; uji keempat menjaga persis itu.
 */
function kepalaSewaUrut(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-sewa-urut');

    return ['X-Orcha-Key' => 'kunci-uji-sewa-urut', 'Accept' => 'application/json'];
}

function sewaUji(array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'nama' => 'Penyewa',
        'whatsapp' => '08120000000',
        'nama_kendaraan' => 'Avanza',
        'transmisi' => 'Manual',
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2026-06-10',
        'tanggal_selesai' => '2026-06-12',
        'jam_mulai' => '08:00',
        'dengan_sopir' => false,
        'luar_kota' => false,
        'estimasi_biaya' => 500_000,
        'status' => 'baru',
    ], $ubah));
}

/** Nama penyewa pada daftar, menurut urutan yang dikirim peladen. */
function namaDaftar(array $kueri = []): array
{
    $balasan = test()->getJson('/api/v1/penyewaan?'.http_build_query($kueri), kepalaSewaUrut())
        ->assertOk();

    return array_column($balasan->json('data'), 'nama');
}

test('urut nama mengurutkan A ke Z, dan nama_z membalikkannya', function () {
    sewaUji(['nama' => 'Citra']);
    sewaUji(['nama' => 'Anton']);
    sewaUji(['nama' => 'Bima']);

    expect(namaDaftar(['urut' => 'nama']))->toBe(['Anton', 'Bima', 'Citra'])
        ->and(namaDaftar(['urut' => 'nama_z']))->toBe(['Citra', 'Bima', 'Anton']);
});

test('urut tagihan mengurutkan menurut estimasi biaya, bukan menurut id', function () {
    // Dibuat dengan id menaik tetapi tagihan menurun: kalau urutannya diam-diam
    // jatuh kembali ke latest('id'), hasilnya kebetulan BENAR untuk
    // tagihan_kecil dan salah untuk tagihan_besar — jadi keduanya diuji.
    sewaUji(['nama' => 'Murah', 'estimasi_biaya' => 100_000]);
    sewaUji(['nama' => 'Sedang', 'estimasi_biaya' => 500_000]);
    sewaUji(['nama' => 'Mahal', 'estimasi_biaya' => 900_000]);

    expect(namaDaftar(['urut' => 'tagihan_besar']))->toBe(['Mahal', 'Sedang', 'Murah'])
        ->and(namaDaftar(['urut' => 'tagihan_kecil']))->toBe(['Murah', 'Sedang', 'Mahal']);
});

test('kunci urut yang tidak dikenal jatuh ke urutan bawaan, bukan menjatuhkan daftarnya', function () {
    /*
     | Kunci di lemon dan di sini ditulis dua kali, jadi salah ketik mungkin
     | terjadi. Yang TIDAK boleh terjadi adalah halaman daftar mati karenanya —
     | daftar yang urutannya tidak berubah masih berguna, halaman 500 tidak.
     */
    sewaUji(['nama' => 'Pertama']);
    sewaUji(['nama' => 'Kedua']);

    // Bawaannya terbaru lebih dulu (id menurun).
    expect(namaDaftar(['urut' => 'warna_favorit']))->toBe(['Kedua', 'Pertama']);
});

test('rentang tanggal menyaring yang BERSINGGUNGAN, bukan yang mulai di dalamnya', function () {
    /*
     | Cacat yang dicegah, dan arahnya merugikan.
     |
     | Sewa lima hari yang berangkat 28 Juni masih berjalan sepanjang awal
     | Juli. Disaring menurut tanggal mulai saja, ia HILANG dari daftar
     | "1–7 Juli" — padahal unitnya memang sedang di luar pada minggu itu,
     | dan itu justru pertanyaan yang sedang ditanyakan admin.
     */
    sewaUji(['nama' => 'Mulai sebelum, selesai di dalam', 'tanggal_mulai' => '2026-06-28', 'tanggal_selesai' => '2026-07-03']);
    sewaUji(['nama' => 'Seluruhnya di dalam', 'tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04']);
    sewaUji(['nama' => 'Selesai sebelum rentang', 'tanggal_mulai' => '2026-06-01', 'tanggal_selesai' => '2026-06-05']);
    sewaUji(['nama' => 'Mulai sesudah rentang', 'tanggal_mulai' => '2026-08-01', 'tanggal_selesai' => '2026-08-03']);

    $hasil = namaDaftar(['dari' => '2026-07-01', 'sampai' => '2026-07-07']);

    expect($hasil)->toHaveCount(2)
        ->and($hasil)->toContain('Mulai sebelum, selesai di dalam')
        ->and($hasil)->toContain('Seluruhnya di dalam');
});

test('tanggal kembali yang belum diisi dibaca sebagai masih berjalan', function () {
    /*
     | Sewa yang tanggal_selesai-nya kosong adalah justru yang unitnya masih
     | di luar. Dibaca sebagai "tidak bersinggungan", ia hilang dari daftar
     | tepat pada rentang yang memuatnya.
     */
    sewaUji(['nama' => 'Belum diisi kembalinya', 'tanggal_mulai' => '2026-06-20', 'tanggal_selesai' => null]);

    expect(namaDaftar(['dari' => '2026-07-01']))->toBe(['Belum diisi kembalinya']);
});

test('kedua batas rentang berdiri sendiri-sendiri', function () {
    // "dari" saja berarti sejak tanggal itu sampai kapan pun; "sampai" saja
    // berarti apa pun yang sudah mulai sebelum tanggal itu.
    sewaUji(['nama' => 'Juni', 'tanggal_mulai' => '2026-06-01', 'tanggal_selesai' => '2026-06-03']);
    sewaUji(['nama' => 'Agustus', 'tanggal_mulai' => '2026-08-01', 'tanggal_selesai' => '2026-08-03']);

    expect(namaDaftar(['dari' => '2026-07-01']))->toBe(['Agustus'])
        ->and(namaDaftar(['sampai' => '2026-07-01']))->toBe(['Juni']);
});

test('tanpa parameter apa pun, daftar tetap seperti sebelumnya', function () {
    /*
     | Penjaga kemunduran: layar lama dan pemanggil lain tidak mengirim urut
     | maupun rentang sama sekali, dan keduanya harus tetap menerima daftar
     | terbaru-dulu yang utuh.
     */
    sewaUji(['nama' => 'Pertama']);
    sewaUji(['nama' => 'Kedua']);
    sewaUji(['nama' => 'Ketiga']);

    expect(namaDaftar())->toBe(['Ketiga', 'Kedua', 'Pertama']);
});
