<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Pelanggan\SaldoPelanggan;

/**
 * Kelebihan bayar yang lahir saat admin MENERIMA bukti transfer.
 *
 * Cacatnya nyata dan sudah dibuktikan dengan transaksi yang dibatalkan pada
 * basis lokal sebelum berkas ini ada: pelanggan transfer Rp 1.000.000 untuk
 * sisa Rp 675.000, admin menekan "Terima", dan hasilnya sisa dilaporkan Rp 0,
 * pesanan LUNAS, baris titipan bertambah NOL. Rp 325.000 miliknya tidak
 * tercatat di mana pun — yang mengingatnya cuma pelanggan, dan ia yang
 * menagih setengah tahun kemudian.
 *
 * Pintu ini yang paling sering dilewati uang, dan satu-satunya pintu yang
 * dulu punya penjaganya adalah perpindahan paket. Bentuk penjaganya sengaja
 * ditiru dari sana — satu kosakata ('kembalikan' / 'saldo') untuk satu
 * persoalan, supaya admin tidak belajar dua cara untuk keadaan yang sama.
 *
 * Yang dijaga di sini ARITMETIKANYA dan PENOLAKANNYA. Penjaga yang cuma
 * memeriksa "ada pesan galat" akan tetap hijau kalau angkanya salah.
 */
const KUNCI_LEBIH = 'kunci-rahasia-kelebihan-bayar';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_LEBIH);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaLebih(): array
{
    return ['X-Orcha-Key' => KUNCI_LEBIH, 'Accept' => 'application/json'];
}

/** Pendaftaran bertagihan Rp 5.000.000 (5 peserta × Rp 1.000.000). */
function pesananLebih(int $sudahDibayar = 0): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Open Trip Bromo', 'category' => 'open_trip',
        'price' => 1000000, 'minimal_peserta' => 2,
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 5, 'harga_jual' => 1000000,
        'tanggal_berangkat' => now()->addMonths(2)->toDateString(),
    ]);

    if ($sudahDibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $daftar->kode, 'jenis' => 'dp', 'nominal' => $sudahDibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Bu Eva', 'status' => 'diterima',
        ]);
    }

    return $daftar->fresh();
}

/** Bukti yang masih menunggu diperiksa admin. */
function buktiMenunggu(PendaftaranOpenTrip $daftar, int $nominal): KonfirmasiPembayaran
{
    return KonfirmasiPembayaran::create([
        'kode' => $daftar->kode, 'jenis' => 'pelunasan', 'kanal' => 'transfer',
        'nominal' => $nominal, 'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA', 'atas_nama_pengirim' => 'Bu Eva',
        'status' => 'menunggu',
    ]);
}

it('menolak menerima bukti yang melebihi tagihan sampai nasib uangnya diputuskan', function () {
    // Tagihan 5 juta, sudah masuk 4,5 juta → sisa 500 ribu. Transfernya 800 ribu.
    $daftar = pesananLebih(4_500_000);
    $bukti = buktiMenunggu($daftar, 800_000);

    $balasan = $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", ['status' => 'diterima']);

    $balasan->assertStatus(422)
        ->assertJson(['butuh_keputusan_kelebihan' => true, 'kelebihan' => 300_000]);

    // Yang menentukan: permintaannya benar-benar TIDAK DIJALANKAN. Penolakan
    // yang statusnya terlanjur berubah lebih buruk daripada tidak ada penjaga
    // sama sekali — admin melihat pesan galat lalu menyangka tidak terjadi apa-apa.
    expect($bukti->fresh()->status)->toBe('menunggu');
    expect(SaldoPelanggan::count())->toBe(0);
});

it('menyimpan kelebihannya jadi titipan saat admin memilih begitu', function () {
    $daftar = pesananLebih(4_500_000);
    $bukti = buktiMenunggu($daftar, 800_000);

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", [
            'status' => 'diterima',
            'kelebihan' => 'saldo',
        ])->assertOk();

    expect($bukti->fresh()->status)->toBe('diterima');

    $titipan = SaldoPelanggan::sole();

    // Nominalnya kelebihannya saja — BUKAN seluruh transfer. Titipan sebesar
    // transfer penuh berarti tagihannya dianggap tidak terbayar sama sekali.
    expect((int) $titipan->nominal)->toBe(300_000);
    expect($titipan->whatsapp)->toBe('081234567890');
    // Asalnya pesanan yang melahirkan uangnya: itu yang ditelusuri admin saat
    // pelanggan menanyakannya kembali.
    expect($titipan->asal_kode)->toBe($daftar->kode);
    expect($titipan->terpakai_pada)->toBeNull();
});

it('mencatat kelebihannya JUGA saat admin memilih mengembalikannya (refund)', function () {
    /*
     | Uji ini DIBALIK pada 28 Desember 2026. Sebelumnya ia menuntut
     | SaldoPelanggan::count() === 0 dan hijau — merekam perilaku yang salah,
     | persis pola yang dipakai repo ini untuk cacat yang belum dikerjakan.
     |
     | Yang salah: 'refund' tidak melahirkan satu baris pun. Kewajibannya cuma
     | ada di jejak audit, yang tidak pernah dibuka sampai ada yang
     | mencarinya — jadi akibatnya sama persis dengan cacat yang ditambal
     | pintu ini sendiri sehari sebelumnya: kami berutang sejumlah uang,
     | pesanannya lunas, tripnya jalan, dan yang mengingatnya cuma pelanggan.
     |
     | Yang membedakan 'refund' dari 'saldo' sekarang cuma penanda
     | `minta_kembali`, bukan ada-tidaknya catatan.
     */
    $daftar = pesananLebih(4_500_000);
    $bukti = buktiMenunggu($daftar, 800_000);

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", [
            'status' => 'diterima',
            'kelebihan' => 'refund',
        ])->assertOk();

    expect($bukti->fresh()->status)->toBe('diterima');

    $titipan = SaldoPelanggan::sole();

    expect((int) $titipan->nominal)->toBe(300_000);
    expect($titipan->minta_kembali)->toBeTrue();
    expect($titipan->asal_kode)->toBe($daftar->kode);
    // Masih TERSEDIA: uangnya belum berpindah ke mana pun. Yang menandainya
    // selesai cuma /saldo/{id}/kembalikan, yang dipanggil setelah admin
    // benar-benar mentransfer.
    expect($titipan->dikembalikan_pada)->toBeNull();
    expect(SaldoPelanggan::query()->tersedia()->count())->toBe(1);
});

it('membedakan refund dari saldo lewat penandanya, bukan lewat ada-tidaknya baris', function () {
    /*
     | Penjaga yang memastikan keduanya tidak tertukar. Baris yang dicatat
     | sebagai titipan biasa padahal pelanggannya minta uangnya kembali akan
     | duduk di daftar sebagai "masih bisa dipakai" — dan tidak ada yang
     | mengejarnya sampai pelanggannya menagih.
     */
    $daftar = pesananLebih(4_500_000);

    $buktiA = buktiMenunggu($daftar, 800_000);
    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$buktiA->id}/status", [
            'status' => 'diterima', 'kelebihan' => 'saldo',
        ])->assertOk();

    expect(SaldoPelanggan::query()->mintaKembali()->count())->toBe(0);
    expect(SaldoPelanggan::query()->tersedia()->count())->toBe(1);
});

it('membiarkan pembayaran yang PAS lewat tanpa bertanya apa pun', function () {
    // Pembayaran yang persis menutup sisanya tidak boleh ikut ditahan —
    // penjaga yang menahan pelunasan normal akan dimatikan orang dalam sehari.
    $daftar = pesananLebih(4_500_000);
    $bukti = buktiMenunggu($daftar, 500_000);

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", ['status' => 'diterima'])
        ->assertOk();

    expect($bukti->fresh()->status)->toBe('diterima');
    expect(SaldoPelanggan::count())->toBe(0);
});

it('tidak melaporkan kelebihan khayalan saat bukti yang SUDAH diterima disentuh lagi', function () {
    /*
     | Keadaan yang mudah terlewat: admin membuka baris yang statusnya sudah
     | 'diterima' lalu menyimpan catatan. Kalau nominalnya ikut dihitung lagi
     | di atas yang sudah terhitung, pelunasan yang pas pun akan terbaca
     | sebagai kelebihan sebesar nominalnya sendiri — dan admin diminta
     | memutuskan uang yang tidak pernah ada.
     */
    $daftar = pesananLebih(4_500_000);
    $bukti = buktiMenunggu($daftar, 500_000);

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", ['status' => 'diterima'])
        ->assertOk();

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", [
            'status' => 'diterima',
            'catatan_admin' => 'Sudah dicocokkan dengan mutasi rekening.',
        ])->assertOk();

    expect(SaldoPelanggan::count())->toBe(0);
    expect($bukti->fresh()->catatan_admin)->toBe('Sudah dicocokkan dengan mutasi rekening.');
});

it('tidak menuduh kelebihan pada pesanan yang tagihannya belum berdiri', function () {
    /*
     | Pada data lama sebagian total_tagihan masih null. Membandingkan apa
     | adanya membuat SETIAP pembayaran terbaca sebagai kelebihan penuh — dan
     | saya sendiri sempat tertipu angka itu saat menelusuri cacat ini: empat
     | pesanan dilaporkan "kelebihan" padahal cuma tagihannya yang belum ada.
     */
    $paket = TravelPackage::create([
        'name' => 'Trip tanpa harga', 'category' => 'open_trip',
        'price' => 0, 'minimal_peserta' => 2,
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 1, 'harga_jual' => 0,
        'tanggal_berangkat' => now()->addMonths(2)->toDateString(),
    ])->fresh();

    $bukti = buktiMenunggu($daftar, 250_000);

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", ['status' => 'diterima'])
        ->assertOk();

    expect(SaldoPelanggan::count())->toBe(0);
});

it('tidak menahan bukti yang DITOLAK, berapa pun nominalnya', function () {
    // Menolak bukti tidak memasukkan uang apa pun, jadi tidak ada yang lebih.
    // Penjaga yang ikut menahan penolakan membuat bukti palsu bernominal besar
    // tidak bisa ditolak sama sekali.
    $daftar = pesananLebih(4_500_000);
    $bukti = buktiMenunggu($daftar, 9_000_000);

    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$bukti->id}/status", ['status' => 'ditolak'])
        ->assertOk();

    expect($bukti->fresh()->status)->toBe('ditolak');
    expect(SaldoPelanggan::count())->toBe(0);
});

it('memakai kosakata yang sama dengan pindah paket, bukan kata sendiri', function () {
    /*
     | Penjaga kosakata, dan ia lahir dari kesalahan saya sendiri di putaran
     | ini: pintu baru sempat memvalidasi 'kembalikan' sementara pintu lama
     | mengirim 'refund'. Keduanya hijau sendiri-sendiri — yang patah cuma
     | layar yang kebetulan memakai pintu yang lain.
     |
     | Diperiksa lewat PERILAKUNYA, bukan dengan membaca aturan validasinya:
     | aturan yang dibaca sebagai teks tetap cocok walau rutenya tidak dipakai.
     */
    $daftar = pesananLebih(4_500_000);

    $buktiA = buktiMenunggu($daftar, 800_000);
    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$buktiA->id}/status", [
            'status' => 'diterima', 'kelebihan' => 'kembalikan',
        ])->assertStatus(422);

    $buktiB = buktiMenunggu($daftar, 800_000);
    $this->withHeaders(kepalaLebih())
        ->patchJson("/api/v1/pembayaran/{$buktiB->id}/status", [
            'status' => 'diterima', 'kelebihan' => 'refund',
        ])->assertOk();
});
