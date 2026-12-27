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

test('jejak ubah status pembatalan BISA ditemukan lewat kode pesanannya', function () {
    /*
     | Cacat yang terbukti: catat() dipanggil dengan kunci 'kode_pendaftaran',
     | padahal yang dibacanya 'kode'. Kolom yang dicari /jejak-audit?kode=...
     | tertinggal NULL, jadi keputusan pembatalan tidak pernah muncul di
     | riwayat pesanannya — pertanyaan "siapa yang menyetujui ini, kapan"
     | tidak bisa dijawab sama sekali.
     */
    $pembatalan = pdApiPembatalan();
    $pembatalan->update(['status' => 'diajukan']);

    $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'diproses'])
        ->assertOk();

    $jejak = JejakAudit::where('aksi', 'ubah status pembatalan')->firstOrFail();

    expect($jejak->kode)->toBe($pembatalan->kode_pendaftaran);

    $ketemu = $this->withHeaders(pdApiKepala())
        ->getJson('/api/v1/jejak-audit?kode='.$pembatalan->kode_pendaftaran)
        ->json('data');

    expect(collect($ketemu)->pluck('aksi')->all())->toContain('ubah status pembatalan');
});

test('status TIDAK boleh mundur dari dana_dikirim selama catatan transfernya masih ada', function () {
    /*
     | Terbukti bisa: pembatalan yang dananya sudah dikirim diubah jadi
     | 'ditolak', dan pesanannya dihidupkan kembali jadi 'baru' — pesanan
     | aktif yang uangnya sudah berada di rekening pelanggan. Ia berangkat
     | tanpa membayar, dan catatan transfernya tetap tersimpan sebagai bukti
     | bahwa kami yang mengirimnya.
     */
    $pembatalan = pdApiPembatalan();
    $pembatalan->update([
        'nominal_dikembalikan' => 1_500_000,
        'dikembalikan_pada' => now()->toDateString(),
        'bukti_transfer' => 'bukti-pengembalian/x.webp',
        'status' => 'dana_dikirim',
    ]);

    // Pesanannya sudah batal, sebagaimana sesudah pembatalan disetujui.
    $pesanan = PendaftaranOpenTrip::where('kode', $pembatalan->kode_pendaftaran)->first();
    $pesanan->update(['status' => 'batal']);

    $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'ditolak'])
        ->assertStatus(422)
        ->assertJsonPath('errors.status.0', 'Status tidak bisa mundur dari Dana Dikirim.');

    expect($pembatalan->fresh()->status)->toBe('dana_dikirim');

    // Pesanan yang uangnya sudah dikirim balik tidak boleh hidup lagi.
    expect($pesanan->fresh()->status)->toBe('batal');
});

test('dana_dikirim boleh tetap dana_dikirim — menyimpan catatan admin tidak ikut terhalang', function () {
    // Pagarnya cuma menahan MUNDUR. Membetulkan catatan admin pada pengajuan
    // yang sudah selesai adalah hal yang wajar dan sering.
    $pembatalan = pdApiPembatalan();
    $pembatalan->update([
        'nominal_dikembalikan' => 1_500_000,
        'dikembalikan_pada' => now()->toDateString(),
        'bukti_transfer' => 'bukti-pengembalian/x.webp',
        'status' => 'dana_dikirim',
    ]);

    $this->withHeaders(pdApiKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", [
            'status' => 'dana_dikirim',
            'catatan_admin' => 'Ditransfer lewat BCA pagi ini.',
        ])
        ->assertOk();

    expect($pembatalan->fresh()->catatan_admin)->toBe('Ditransfer lewat BCA pagi ini.');
});

test('pengembalian pada pembatalan sebagian dibatasi bagiannya, bukan seluruh yang dibayar', function () {
    /*
     | Pagar lama berbunyi "tidak boleh melebihi yang pernah dibayar". Pada
     | pembatalan sebagian itu terlalu longgar: seluruh uang rombongan boleh
     | dikirim balik hanya karena dua orang batal.
     */
    $pembatalan = pdApiPembatalan(dibayar: 5_000_000);

    $pendaftaran = PendaftaranOpenTrip::where('kode', $pembatalan->kode_pendaftaran)->first();
    $pendaftaran->update(['jumlah_peserta' => 5]);
    $pembatalan->update(['jumlah_dibatalkan' => 2, 'potongan_ditetapkan' => null]);

    $this->withHeaders(pdApiKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 5_000_000,
            'dikembalikan_pada' => now()->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.nominal_dikembalikan.0', 'Melebihi yang boleh dikembalikan.');

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBeNull();
});
