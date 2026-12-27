<?php

/*
| Titipan dikembalikan jadi uang — akhir KETIGA sebuah titipan.
|
| Sampai 28 Desember 2026 satu baris titipan cuma punya dua akhir: dipakai
| untuk sebuah pesanan, atau dihapus karena salah catat. Pelanggan yang
| bilang "saya tidak jadi jalan, tolong dikembalikan saja" tidak punya jalur
| sama sekali.
|
| Yang terjadi tanpa jalur ini bukan "admin tidak bisa" — ia tetap bisa,
| lewat jalan yang merusak catatannya: transfer lewat m-banking, lalu HAPUS
| barisnya supaya tidak terhitung lagi. Hasilnya uang keluar dari rekening
| kantor tanpa satu pun baris yang menjelaskannya, dan di penutupan kas
| bulan itu yang tersisa cuma pengeluaran tanpa sebab.
|
| Yang dijaga di berkas ini, semuanya soal uang:
|   - barisnya BERHENTI tersedia (tidak bisa dipakai membayar pesanan lagi),
|   - pengembalian sebagian memecah barisnya, bukan mengubah nominalnya,
|   - sekali saja, walau permintaannya tiba dua kali,
|   - yang sudah dikembalikan tidak bisa dihapus.
*/

use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\PakaiSaldo;

function ktKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-kembali-titipan');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-kembali-titipan', 'Accept' => 'application/json'];
}

function ktTitipan(int $nominal = 2_000_000, string $wa = '081234567890'): SaldoPelanggan
{
    return SaldoPelanggan::create([
        'whatsapp' => $wa, 'nama' => 'Bu Eva', 'nominal' => $nominal,
        'asal_kode' => 'OT-2412-ABCDEF', 'alasan' => 'Rombongan berkurang 2 orang',
        'dicatat_oleh' => 'admin uji',
    ]);
}

/** Muatan transfer yang sah, supaya tiap uji cuma menyebut yang berbeda. */
function ktTransfer(array $ubah = []): array
{
    return array_merge([
        'cara' => 'transfer', 'bank' => 'BCA',
        'nomor_rekening' => '1234567890', 'atas_nama' => 'Eva Rahmawati',
    ], $ubah);
}

test('pengembalian penuh menutup barisnya dan mencatat ke mana uangnya pergi', function () {
    $saldo = ktTitipan();

    $balas = $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", ktTransfer(), ktKepala());

    $balas->assertOk()
        ->assertJsonPath('data.dikembalikan', true)
        ->assertJsonPath('data.dikembalikan_nominal', 2000000)
        ->assertJsonPath('data.dikembalikan_cara', 'transfer')
        ->assertJsonPath('data.keadaan', 'dikembalikan')
        // Tidak ada sisa: yang dikembalikan seluruhnya.
        ->assertJsonPath('sisa', null);

    // Ke mana uangnya pergi ditulis apa adanya. Baris inilah satu-satunya
    // yang menjelaskan transfer keluar itu saat mutasi bank dicocokkan.
    expect($balas->json('data.dikembalikan_ke'))
        ->toContain('BCA')->toContain('1234567890')->toContain('Eva Rahmawati');

    // Nominal ASLINYA tidak diubah: justru angka itu yang dipersoalkan
    // pelanggan setengah tahun kemudian.
    expect((int) $saldo->fresh()->nominal)->toBe(2000000);
});

test('barisnya BERHENTI tersedia — uangnya sudah keluar dari rekening', function () {
    /*
     | Penjaga yang paling menentukan di berkas ini.
     |
     | `terpakai_pada` baris yang dikembalikan tetap null — memang tidak ada
     | pesanan yang memakainya. Scope tersedia() yang cuma memeriksa kolom itu
     | akan terus menawarkannya sebagai uang yang masih kami pegang, dan
     | pelanggan BERIKUTNYA tagihannya "dibayar" dengan uang yang sudah
     | ditransfer balik ke orang lain.
     */
    $saldo = ktTitipan();

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", ktTransfer(), ktKepala())->assertOk();

    expect(SaldoPelanggan::query()->tersedia()->milik('081234567890')->sum('nominal'))->toBe(0);

    /*
     | Dan jalur PEMAKAIANNYA ikut tahu — itu yang sebenarnya dijaga di sini.
     | `tersedia()` di atas cuma membuktikan scope-nya; yang merugikan uang
     | adalah PakaiSaldo tetap mau memakainya. Pesanannya dibuat sungguhan,
     | bukan dipalsukan, karena PakaiSaldo berangkat dari tagihan pesanan.
     */
    $mobil = Car::create([
        'name' => 'Hiace Kembali', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 1_000_000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 15, 'is_available' => true,
    ]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-01-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-12', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 2_000_000, 'total_tagihan' => 2_000_000,
        'status' => 'dikonfirmasi',
    ]);

    expect(fn () => PakaiSaldo::untuk($sewa->fresh()))
        ->toThrow(RuntimeException::class, 'Tidak ada titipan saldo');

    // Dan tawarannya di layar nol — tombolnya tidak akan pernah terbit.
    expect(PakaiSaldo::ringkas($sewa->fresh())['bisa_dipakai'])->toBe(0);
});

test('pengembalian sebagian memecah barisnya, bukan mengurangi nominalnya', function () {
    /*
     | Doktrin tabelnya: nominal baris tidak pernah diubah. Yang dikembalikan
     | dicatat di kolomnya sendiri, dan sisanya berdiri sebagai baris baru
     | dengan asal yang SAMA — yang menelusurinya nanti tetap berangkat dari
     | kode pesanan yang melahirkan uangnya.
     */
    $saldo = ktTitipan(2_000_000);

    $balas = $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan",
        ktTransfer(['nominal' => 500_000]), ktKepala());

    $balas->assertOk()
        ->assertJsonPath('data.dikembalikan_nominal', 500000)
        ->assertJsonPath('sisa.nominal', 1500000)
        ->assertJsonPath('sisa.asal_kode', 'OT-2412-ABCDEF')
        ->assertJsonPath('sisa.keadaan', 'tersedia');

    expect((int) $saldo->fresh()->nominal)->toBe(2000000);

    // Yang masih bisa dipakai tinggal sisanya — bukan nol, dan bukan dua juta.
    expect(SaldoPelanggan::query()->tersedia()->milik('081234567890')->sum('nominal'))
        ->toBe(1500000);
});

test('tidak bisa mengembalikan lebih daripada isi barisnya', function () {
    $saldo = ktTitipan(500_000);

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan",
        ktTransfer(['nominal' => 900_000]), ktKepala())
        ->assertStatus(422)
        ->assertJsonPath('pesan', 'Titipan ini cuma Rp 500.000 — yang dikembalikan jangan lebih dari itu.');

    expect($saldo->fresh()->dikembalikan_pada)->toBeNull();
});

test('SEKALI SAJA — permintaan kedua ditolak, bukan menimpa yang pertama', function () {
    /*
     | Dua tab terbuka, atau satu klik ganda. Tanpa pagar ini yang kedua
     | menimpa catatan yang pertama dengan nominal yang sama, sehingga DUA
     | transfer sungguhan terbaca sebagai satu — dan penutupan kas bulan itu
     | kurang sejumlah transfer yang kedua.
     */
    $saldo = ktTitipan();

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", ktTransfer(), ktKepala())->assertOk();

    $kedua = $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", ktTransfer(), ktKepala());

    $kedua->assertStatus(422);
    expect($kedua->json('pesan'))->toContain('sudah dikembalikan');

    // Satu baris pengembalian, bukan dua.
    expect(SaldoPelanggan::query()->whereNotNull('dikembalikan_pada')->count())->toBe(1);
});

test('yang sudah DIPAKAI tidak bisa dikembalikan — uangnya sudah jadi pembayaran', function () {
    $saldo = ktTitipan();
    $saldo->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-XYZXYZ']);

    $balas = $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", ktTransfer(), ktKepala());

    $balas->assertStatus(422);
    expect($balas->json('pesan'))->toContain('OT-2512-XYZXYZ');

    expect($saldo->fresh()->dikembalikan_pada)->toBeNull();
});

test('yang sudah dikembalikan tidak bisa DIHAPUS', function () {
    /*
     | Kebalikan dari alasan "sudah dipakai tidak bisa dihapus": di sini
     | uangnya BENAR-BENAR keluar dari rekening kantor, dan barisnya
     | satu-satunya yang menjelaskan transfer keluar itu. Menghapusnya
     | meninggalkan pengeluaran tanpa sebab — persis keadaan yang membuat
     | jalur ini dibangun.
     */
    $saldo = ktTitipan();

    $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan", ktTransfer(), ktKepala())->assertOk();

    $this->deleteJson("/api/v1/saldo/{$saldo->id}", [], ktKepala())
        ->assertStatus(422);

    expect(SaldoPelanggan::query()->whereKey($saldo->id)->exists())->toBeTrue();
});

test('transfer WAJIB menyebut rekeningnya, tunai tidak', function () {
    /*
     | Wajib bersyarat, bukan wajib selalu. Pengembalian tunai di loket tidak
     | punya rekening, dan memaksa admin mengarang nomor rekening untuk uang
     | yang diserahkan langsung membuat kolom itu berhenti bisa dipercaya
     | pada baris yang benar-benar transfer.
     */
    $a = ktTitipan(1_000_000, '081111111111');
    $b = ktTitipan(1_000_000, '082222222222');

    $this->postJson("/api/v1/saldo/{$a->id}/kembalikan", ['cara' => 'transfer'], ktKepala())
        ->assertStatus(422)
        ->assertJsonValidationErrors(['bank', 'nomor_rekening', 'atas_nama']);

    $this->postJson("/api/v1/saldo/{$b->id}/kembalikan", ['cara' => 'tunai'], ktKepala())
        ->assertOk()
        ->assertJsonPath('data.dikembalikan_cara', 'tunai')
        ->assertJsonPath('data.dikembalikan_ke', 'Tunai, diserahkan langsung');
});

test('daftarnya bisa disaring keadaan=dikembalikan, dan ringkasannya tidak menghitungnya', function () {
    /*
     | Keadaan ketiga tidak bisa diturunkan dari dua yang lain: bukan
     | "terpakai" (tidak ada pesanan yang memakainya) dan bukan "tersedia"
     | (uangnya sudah keluar). Tanpa saringan sendiri, barisnya tidak bisa
     | ditemukan sama sekali kecuali dengan mengosongkan saringan.
     */
    $dikembalikan = ktTitipan(2_000_000, '081111111111');
    ktTitipan(750_000, '082222222222');

    $this->postJson("/api/v1/saldo/{$dikembalikan->id}/kembalikan", ktTransfer(), ktKepala())->assertOk();

    $balas = $this->getJson('/api/v1/saldo?keadaan=dikembalikan', ktKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(1);
    expect($balas->json('data.0.id'))->toBe($dikembalikan->id);

    // Ringkasan "yang masih kami pegang" cuma menghitung yang tersedia.
    $tersedia = $this->getJson('/api/v1/saldo?keadaan=tersedia', ktKepala())->assertOk();

    expect($tersedia->json('meta.ringkasan.tersedia_nominal'))->toBe(750000);
    expect($tersedia->json('data'))->toHaveCount(1);
});

test('nominal nol atau minus ditolak validator, bukan dicatat sebagai pengembalian hampa', function () {
    // Uang divalidasi ketat. Baris pengembalian senilai nol tetap menutup
    // titipannya, dan pelanggan kehilangan uangnya tanpa menerima apa pun.
    $saldo = ktTitipan();

    foreach ([0, -500_000, 999] as $salah) {
        $this->postJson("/api/v1/saldo/{$saldo->id}/kembalikan",
            ktTransfer(['nominal' => $salah]), ktKepala())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nominal']);
    }

    expect($saldo->fresh()->dikembalikan_pada)->toBeNull();
});
