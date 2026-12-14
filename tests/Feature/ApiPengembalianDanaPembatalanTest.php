<?php

/*
| Jejak uang yang dikirim balik pada sebuah pembatalan.
|
| Lahir dari cacat yang tercatat sebagai BERAT: status 'dana_dikirim' bisa
| dipasang tanpa satu angka pun di belakangnya. Berapa yang benar-benar
| ditransfer, hari apa, buktinya, dan siapa yang mencatatnya tidak tersimpan
| di mana pun — jadi saat pelanggan menagih kedua kali, tidak ada yang bisa
| membantahnya.
*/

use App\Models\JejakAudit;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function pdApiKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-pengembalian');

    return ['X-Orcha-Key' => 'kunci-uji-pengembalian', 'Accept' => 'application/json'];
}

/** Satu pembatalan dengan pesanan yang sudah dibayar sebesar $dibayar. */
function pdApiPembatalan(int $dibayar = 1_500_000): Pembatalan
{
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Pengembalian',
        'category' => 'open_trip',
        'status' => 'terbit',
        'price' => 1_000_000,
        'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'kuota' => 20,
    ]);

    $pendaftaran = PendaftaranOpenTrip::create([
        'nama' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'jumlah_peserta' => 2,
        'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ]);

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $pendaftaran->kode,
            'jenis' => 'dp',
            'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(),
            'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Budi Santoso',
            'status' => 'diterima',
        ]);
    }

    return Pembatalan::create([
        'kode_pendaftaran' => $pendaftaran->kode,
        'nama_pemohon' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'alasan' => 'kondisi_kesehatan',
        'jumlah_dibatalkan' => 2,
        'bank' => 'BCA',
        'nomor_rekening' => '1234567890',
        'atas_nama_rekening' => 'Budi Santoso',
        'status' => 'disetujui',
    ]);
}

test('status dana_dikirim DITOLAK selama pengembaliannya belum dicatat', function () {
    /*
     | Inilah cacatnya. Sebelum perbaikan permintaan ini membalas 200 dan
     | pembatalannya berpindah ke 'dana_dikirim' — tanpa nominal, tanpa
     | tanggal, tanpa bukti. Dipagari di SERVER, bukan di layar: muatan
     | seperti ini bisa dikirim tanpa pernah melewati dialog mana pun.
     */
    $pembatalan = pdApiPembatalan();

    $balasan = $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", [
            'status' => 'dana_dikirim',
        ]);

    $balasan->assertStatus(422);

    expect($pembatalan->fresh()->status)->toBe('disetujui');
});

test('status selain dana_dikirim tidak ikut terpagari', function () {
    // Pagarnya tidak boleh melebar: menolak pengajuan atau memprosesnya
    // tidak melibatkan uang yang berpindah sama sekali.
    $pembatalan = pdApiPembatalan();

    $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'ditolak'])
        ->assertOk();

    expect($pembatalan->fresh()->status)->toBe('ditolak');
});

test('pengembalian yang dicatat menyimpan nominal, tanggal, bukti, dan PELAKUNYA', function () {
    Storage::fake('rahasia');

    $pembatalan = pdApiPembatalan(1_500_000);

    $this->withHeaders(pdApiKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 1_000_000,
            'dikembalikan_pada' => now()->toDateString(),
            'bukti' => UploadedFile::fake()->create('bukti.pdf', 40, 'application/pdf'),
        ])
        ->assertOk();

    $segar = $pembatalan->fresh();

    expect($segar->nominal_dikembalikan)->toBe(1_000_000);
    expect($segar->dikembalikan_pada?->toDateString())->toBe(now()->toDateString());
    expect($segar->bukti_transfer)->toContain('pengembalian/');

    // Siapa yang mencatatnya ikut tersimpan DI BARISNYA, bukan hanya di jejak
    // audit: jejak audit bisa terpangkas oleh prune, sedangkan pertanyaan
    // "siapa yang memutuskan transfer ini" datang berbulan-bulan kemudian.
    expect($segar->dicatat_oleh)->not->toBeNull();

    expect(JejakAudit::where('aksi', 'catat pengembalian dana pembatalan')->exists())->toBeTrue();
});

test('sesudah dicatat, status dana_dikirim boleh dipasang', function () {
    Storage::fake('rahasia');

    $pembatalan = pdApiPembatalan(1_500_000);

    $this->withHeaders(pdApiKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 1_000_000,
            'dikembalikan_pada' => now()->toDateString(),
            'bukti' => UploadedFile::fake()->create('bukti.pdf', 40, 'application/pdf'),
        ])->assertOk();

    $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'dana_dikirim'])
        ->assertOk();

    expect($pembatalan->fresh()->status)->toBe('dana_dikirim');
});

test('pengembalian Rp 0 TIDAK menuntut bukti, dan tetap membuka dana_dikirim', function () {
    /*
     | Keadaan yang sah dan mudah terlewat: potongannya sebesar seluruh
     | pembayaran, jadi tidak ada uang yang berangkat. Menuntut bukti di sini
     | akan memaksa admin mengunggah berkas karangan supaya statusnya bisa
     | maju — jejak palsu lebih berbahaya daripada tidak ada jejak, karena ia
     | dipercaya oleh orang berikutnya yang membacanya.
     */
    $pembatalan = pdApiPembatalan(1_500_000);

    $this->withHeaders(pdApiKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 0,
            'dikembalikan_pada' => now()->toDateString(),
        ])
        ->assertOk();

    $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'dana_dikirim'])
        ->assertOk();

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBe(0);
});

test('nominal di atas nol TANPA bukti ditolak', function () {
    $pembatalan = pdApiPembatalan(1_500_000);

    $this->withHeaders(pdApiKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 1_000_000,
            'dikembalikan_pada' => now()->toDateString(),
        ])
        ->assertStatus(422);

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBeNull();
});

test('nominal yang MELEBIHI yang pernah dibayar ditolak', function () {
    /*
     | Satu nol kelebihan mengubah 1.500.000 jadi 15.000.000, dan uangnya
     | sudah berangkat sebelum ada yang membaca ulang angkanya. Server adalah
     | satu-satunya tempat yang tahu berapa yang pernah masuk.
     */
    Storage::fake('rahasia');

    $pembatalan = pdApiPembatalan(1_500_000);

    $this->withHeaders(pdApiKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 15_000_000,
            'dikembalikan_pada' => now()->toDateString(),
            'bukti' => UploadedFile::fake()->create('bukti.pdf', 40, 'application/pdf'),
        ])
        ->assertStatus(422);

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBeNull();
});

test('detail pembatalan mengirim jejak pengembaliannya, dan buktinya bertanda tangan', function () {
    Storage::fake('rahasia');

    $pembatalan = pdApiPembatalan(1_500_000);

    $this->withHeaders(pdApiKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 1_000_000,
            'dikembalikan_pada' => now()->toDateString(),
            'bukti' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertOk();

    $balasan = $this->withHeaders(pdApiKepala())
        ->getJson("/api/v1/pembatalan/{$pembatalan->id}");

    $balasan->assertOk();

    $pengembalian = $balasan->json('data.pengembalian');

    expect($pengembalian['nominal'])->toBe(1_000_000);
    expect($pengembalian['nominal_teks'])->toBe('Rp 1.000.000');
    expect($pengembalian['tercatat'])->toBeTrue();

    // Buktinya tidak boleh berupa alamat yang terbuka selamanya — folder
    // 'pengembalian' ikut daftar putih BerkasRahasia, sama seperti bukti bayar.
    expect($pengembalian['bukti'])->toContain('signature=');
});
