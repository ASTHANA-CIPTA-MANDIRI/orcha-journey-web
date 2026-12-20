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

test('pita ringkasan hanya terbit saat rentang tanggal diminta', function () {
    /*
     | Patokannya ringkasanRombongan di Pendaftaran Trip: angkanya hanya
     | menjawab sesuatu kalau daftarnya sudah dipersempit. Menjumlahkan
     | seluruh sewa yang pernah ada — dari tahun lalu sampai pesanan besok —
     | menghasilkan satu angka besar yang tidak bisa dipakai memutuskan
     | apa pun.
     */
    sewaUji(['tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04']);

    $tanpa = test()->getJson('/api/v1/penyewaan', kepalaSewaUrut())->assertOk();
    expect($tanpa->json('meta'))->not->toHaveKey('rentang');

    $dengan = test()->getJson('/api/v1/penyewaan?dari=2026-07-01', kepalaSewaUrut())->assertOk();
    expect($dengan->json('meta.rentang'))->not->toBeNull();

    // Satu batas saja sudah cukup — "dari" saja tetap sebuah rentang.
    $hanyaSampai = test()->getJson('/api/v1/penyewaan?sampai=2026-07-31', kepalaSewaUrut())->assertOk();
    expect($hanyaSampai->json('meta.rentang'))->not->toBeNull();
});

test('pita menjumlahkan sewa dan denda, dan tagihannya penjumlahan keduanya', function () {
    sewaUji([
        'tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04',
        'estimasi_biaya' => 1_000_000, 'denda_keterlambatan' => 50_000, 'denda_kerusakan' => 25_000,
    ]);
    sewaUji([
        'tanggal_mulai' => '2026-07-03', 'tanggal_selesai' => '2026-07-05',
        'estimasi_biaya' => 500_000, 'denda_lain' => 10_000,
    ]);

    $r = test()->getJson('/api/v1/penyewaan?dari=2026-07-01&sampai=2026-07-07', kepalaSewaUrut())
        ->assertOk()->json('meta.rentang');

    expect($r['pemesanan'])->toBe(2)
        ->and($r['sewa'])->toBe(1_500_000)
        // Ketiga kolom denda dijumlahkan, bukan cuma keterlambatan.
        ->and($r['denda'])->toBe(85_000)
        // Aturannya sama dengan aksesor total_tagihan pada modelnya, dan
        // dikirim jadi supaya lemon tidak jadi tempat kedua aturan itu hidup.
        ->and($r['tagihan'])->toBe(1_585_000);
});

test('yang batal tidak ikut dihitung di pita', function () {
    /*
     | Pesanan yang dibatalkan bukan uang. Ikut dihitung, minggu yang banyak
     | batalnya terbaca seperti minggu yang ramai — dan itu angka yang dipakai
     | memutuskan apakah perlu menambah unit.
     */
    sewaUji(['tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04', 'estimasi_biaya' => 1_000_000]);
    sewaUji(['tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04', 'estimasi_biaya' => 9_000_000, 'status' => 'batal']);

    $r = test()->getJson('/api/v1/penyewaan?dari=2026-07-01&sampai=2026-07-07', kepalaSewaUrut())
        ->assertOk()->json('meta.rentang');

    expect($r['pemesanan'])->toBe(1)
        ->and($r['sewa'])->toBe(1_000_000);
});

test('pita memakai aturan singgungan yang sama dengan daftarnya', function () {
    /*
     | Cacat yang dicegah: dua aturan sejajar yang cepat atau lambat berbeda
     | jawabannya. Pita yang menghitung baris yang TIDAK terlihat di daftar
     | adalah ringkasan atas daftar yang lain.
     |
     | Dua baris yang mudah membedakan keduanya: satu mulai sebelum rentang
     | tetapi masih berjalan di dalamnya, satu lagi tanggal kembalinya belum
     | diisi.
     */
    sewaUji(['tanggal_mulai' => '2026-06-28', 'tanggal_selesai' => '2026-07-03', 'estimasi_biaya' => 100_000]);
    sewaUji(['tanggal_mulai' => '2026-06-20', 'tanggal_selesai' => null, 'estimasi_biaya' => 200_000]);
    sewaUji(['tanggal_mulai' => '2026-06-01', 'tanggal_selesai' => '2026-06-05', 'estimasi_biaya' => 900_000]);

    $balasan = test()->getJson('/api/v1/penyewaan?dari=2026-07-01&sampai=2026-07-07', kepalaSewaUrut())->assertOk();

    $jumlahBaris = count($balasan->json('data'));
    $r = $balasan->json('meta.rentang');

    expect($r['pemesanan'])->toBe($jumlahBaris)
        ->and($r['pemesanan'])->toBe(2)
        ->and($r['sewa'])->toBe(300_000);
});

test('pita menghitung pesanan yang modalnya belum dicatat', function () {
    /*
     | Sebuah HITUNGAN, bukan uang, dan itu disengaja: menjumlahkan untung
     | dari sebagian pesanan saja sementara tagihannya dari semuanya
     | menghasilkan dua angka yang tidak bisa dibandingkan satu sama lain.
     */
    sewaUji(['tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04', 'modal' => 400_000]);
    sewaUji(['tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04', 'modal' => null]);
    sewaUji(['tanggal_mulai' => '2026-07-02', 'tanggal_selesai' => '2026-07-04', 'modal' => null]);

    $r = test()->getJson('/api/v1/penyewaan?dari=2026-07-01&sampai=2026-07-07', kepalaSewaUrut())
        ->assertOk()->json('meta.rentang');

    expect($r['modal_kosong'])->toBe(2);
});

test('rentang tanpa isi tetap terbit sebagai nol, bukan hilang', function () {
    /*
     | Pita yang menghilang saat kosong membuat admin mengira saringannya
     | belum jalan. Nol yang tertulis adalah jawaban; tidak adanya pita
     | bukan jawaban apa pun.
     */
    sewaUji(['tanggal_mulai' => '2026-01-02', 'tanggal_selesai' => '2026-01-04']);

    $r = test()->getJson('/api/v1/penyewaan?dari=2026-09-01&sampai=2026-09-07', kepalaSewaUrut())
        ->assertOk()->json('meta.rentang');

    expect($r)->not->toBeNull()
        ->and($r['pemesanan'])->toBe(0)
        ->and($r['tagihan'])->toBe(0);
});
