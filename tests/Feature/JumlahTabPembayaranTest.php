<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Angka di tab daftar bukti pembayaran.
 *
 * Angka itulah yang membuat tabnya berguna. Tanpanya "Kode tak dikenal"
 * adalah tombol yang harus ditekan dulu untuk tahu apakah ada pekerjaan di
 * baliknya — dan tombol semacam itu berhenti ditekan setelah dua kali kosong,
 * termasuk pada hari ia berisi.
 */

/*
 | Nama penolongnya diberi akhiran sendiri.
 |
 | Penolong Pest hidup di ruang nama GLOBAL, bukan per berkas: kepalaTab() dan
 | daftarUji() sudah dipakai JumlahTabPendaftaranTest, dan menulis ulang
 | namanya di sini membuat seluruh rangkaian mati dengan "cannot redeclare" —
 | hijau saat berkas ini dijalankan sendirian, merah begitu dijalankan bersama.
 */
function kepalaTabBayar(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-tab-bayar');

    return ['X-Orcha-Key' => 'kunci-uji-tab-bayar', 'Accept' => 'application/json'];
}

function buktiUji(array $ubah = []): KonfirmasiPembayaran
{
    static $n = 0;
    $n++;

    return KonfirmasiPembayaran::create(array_merge([
        'kode' => 'OT-BAYAR-'.$n,
        'jenis' => 'dp',
        'kanal' => 'transfer',
        'nominal' => 500_000,
        'tanggal_transfer' => now()->subDay()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Pengirim '.$n,
        'status' => 'menunggu',
    ], $ubah));
}

function pesananTabBayar(string $kode): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'kode' => $kode,
        'nama' => 'Pemesan '.$kode,
        'whatsapp' => '081200001234',
        'email' => strtolower($kode).'@contoh.test',
        'jumlah_peserta' => 2,
        'status' => 'baru',
        'nama_paket' => 'Open Trip Uji',
        'tanggal_berangkat' => now()->addDays(40)->toDateString(),
    ]);
}

it('menghitung tiap status dari seluruh data, bukan halaman yang tampil', function () {
    buktiUji(['status' => 'menunggu']);
    buktiUji(['status' => 'menunggu']);
    buktiUji(['status' => 'diterima']);
    buktiUji(['status' => 'ditolak']);

    $tab = $this->getJson('/api/v1/pembayaran?per_halaman=1', kepalaTabBayar())
        ->assertOk()->json('meta.jumlah_tab');

    // per_halaman=1, tapi angkanya tetap menghitung keempatnya.
    expect($tab['semua'])->toBe(4)
        ->and($tab['menunggu'])->toBe(2)
        ->and($tab['diterima'])->toBe(1)
        ->and($tab['ditolak'])->toBe(1);
});

it('menyediakan kunci untuk setiap status di config', function () {
    buktiUji();

    $tab = $this->getJson('/api/v1/pembayaran', kepalaTabBayar())->assertOk()->json('meta.jumlah_tab');

    foreach (array_keys(config('orcha.status_pembayaran')) as $status) {
        expect($tab)->toHaveKey($status);
    }
});

it('angka tab tidak ikut tersaring oleh status yang sedang dibuka', function () {
    buktiUji(['status' => 'menunggu']);
    buktiUji(['status' => 'diterima']);

    $tab = $this->getJson('/api/v1/pembayaran?status=diterima', kepalaTabBayar())
        ->assertOk()->json('meta.jumlah_tab');

    /*
     | Pertanyaan yang dijawab angka tab adalah "kalau saya pindah ke sana, ada
     | berapa" — bukan "ada berapa di tab yang sedang saya buka". Angka yang
     | ikut tersaring membuat seluruh tab lain jatuh ke nol begitu satu tab
     | dibuka, dan admin menyimpulkan datanya hilang.
     */
    expect($tab['menunggu'])->toBe(1)
        ->and($tab['diterima'])->toBe(1)
        ->and($tab['semua'])->toBe(2);
});

it('pencarian ikut mempersempit angka tabnya', function () {
    buktiUji(['atas_nama_pengirim' => 'Rahmat Hidayat', 'status' => 'menunggu']);
    buktiUji(['atas_nama_pengirim' => 'Siti Aminah', 'status' => 'menunggu']);

    $tab = $this->getJson('/api/v1/pembayaran?cari=Rahmat', kepalaTabBayar())
        ->assertOk()->json('meta.jumlah_tab');

    // Daftarnya tersaring, jadi angkanya harus ikut: tab yang menjanjikan dua
    // baris sementara daftarnya cuma memuat satu terbaca sebagai data hilang.
    expect($tab['semua'])->toBe(1)->and($tab['menunggu'])->toBe(1);
});

it('menghitung bukti yang kodenya tidak menunjuk pesanan mana pun', function () {
    pesananTabBayar('OT-ADA-1');

    buktiUji(['kode' => 'OT-ADA-1']);
    buktiUji(['kode' => 'OT-SALAH-KETIK']);
    buktiUji(['kode' => 'OT-SALAH-LAGI']);

    $tab = $this->getJson('/api/v1/pembayaran', kepalaTabBayar())->assertOk()->json('meta.jumlah_tab');

    expect($tab['tak_dikenal'])->toBe(2);
});

it('pembayaran sewa tidak dianggap kode tak dikenal', function () {
    /*
     | Kode "SK-…" memang tidak pernah ada di tabel pendaftaran, dan itu bukan
     | kesalahan siapa-siapa. Memeriksa pendaftaran saja akan menyapu SELURUH
     | pembayaran sewa ke dalam tab ini — ratusan baris yang menunggu
     | dibereskan padahal tidak ada yang salah dengan satu pun.
     */
    $mobil = Car::create([
        'name' => 'Avanza Tab Bayar', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350_000, 'transmission' => 'Manual',
        'capacity' => 7, 'is_available' => true,
    ]);

    // Kodenya "SK-…", dirakit sendiri oleh model saat dibuat.
    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Penyewa Uji',
        'whatsapp' => '081200005678', 'email' => 'sewa@contoh.test', 'transmisi' => 'Manual',
        'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => now()->addDays(3)->toDateString(), 'jam_mulai' => '08:00',
        'tanggal_selesai' => now()->addDays(5)->toDateString(), 'jam_selesai' => '08:00',
        'estimasi_biaya' => 700_000, 'status' => 'baru',
    ]);

    buktiUji(['kode' => $sewa->kode, 'jenis' => 'sewa']);

    $tab = $this->getJson('/api/v1/pembayaran', kepalaTabBayar())->assertOk()->json('meta.jumlah_tab');

    expect($tab['tak_dikenal'])->toBe(0);
});

it('menyaring daftarnya ke yang kodenya tak dikenal saja', function () {
    pesananTabBayar('OT-ADA-2');

    buktiUji(['kode' => 'OT-ADA-2', 'atas_nama_pengirim' => 'Punya Pesanan']);
    buktiUji(['kode' => 'OT-ENTAH', 'atas_nama_pengirim' => 'Tanpa Pesanan']);

    $data = $this->getJson('/api/v1/pembayaran?tak_dikenal=1', kepalaTabBayar())
        ->assertOk()->json('data');

    expect($data)->toHaveCount(1)
        ->and($data[0]['atas_nama_pengirim'])->toBe('Tanpa Pesanan');
});
