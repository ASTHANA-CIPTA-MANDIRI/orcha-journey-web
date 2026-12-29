<?php

/*
| Tangga potongan di /kebijakan-pengembalian MENGIKAT, bukan cuma ditampilkan.
|
| Cacat yang melahirkan berkas ini: satu-satunya pagar pada nominal
| pengembalian adalah "tidak melebihi yang pernah dibayar". Tangganya sendiri
| — 25%, 50%, 100% tergantung kapan pembatalan diajukan — dihitung, dikirim ke
| layar, dan sesudah itu tidak mengikat apa pun. Pembatalan H-2 yang menurut
| kebijakan tidak mendapat pengembalian sama sekali tetap bisa dikembalikan
| penuh, sekali klik, tanpa satu baris keterangan.
|
| Yang hilang bukan cuma uangnya. Kebijakan yang tertulis di halaman publik
| tetapi tidak mengikat di meja kerja berhenti bisa dipakai sebagai jawaban:
| pelanggan berikutnya yang menerima potongan 50% akan mendengar bahwa orang
| lain kemarin menerima penuh, dan tidak ada yang bisa menjelaskan bedanya.
|
| Pintunya TIDAK ditutup — kebijakannya sendiri menyebut pengecualian. Yang
| dituntut alasannya tertulis dan tersimpan.
*/

use App\Models\JejakAudit;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Support\PerkiraanPotongan;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function pkKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-kebijakan');

    return ['X-Orcha-Key' => 'kunci-uji-kebijakan', 'Accept' => 'application/json'];
}

/**
 * Satu pembatalan yang berangkat $hari lagi dan sudah dibayar $dibayar.
 *
 * Jaraknya ditulis sebagai HARI, bukan persen, supaya ujinya membaca tangga
 * yang sama dengan halaman publik. Yang dipakai:
 *   40 hari → 0%   (lebih dari 30 hari)
 *   10 hari → 50%  (7 – 14 hari)
 *    3 hari → 100% (kurang dari 7 hari)
 *
 * Bukan 30 dan 7 persis: `PerkiraanPotongan` menghitung dalam JAM dari
 * tengah malam tanggal berangkat, jadi uji yang berjalan pukul 14.00 pada
 * batas tepat jatuh ke anak tangga di bawahnya dan merah tanpa ada yang
 * rusak. Angka di tengah pita tidak punya masalah itu.
 */
function pkPembatalan(int $hari, int $dibayar = 1_500_000, int $peserta = 2): Pembatalan
{
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Kebijakan',
        'category' => 'open_trip',
        'status' => 'terbit',
        'price' => 1_000_000,
        'tanggal_berangkat' => now()->addDays($hari)->toDateString(),
        'kuota' => 20,
    ]);

    $pendaftaran = PendaftaranOpenTrip::create([
        'nama' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'jumlah_peserta' => $peserta,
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
        'jumlah_dibatalkan' => $peserta,
        'bank' => 'BCA',
        'nomor_rekening' => '1234567890',
        'atas_nama_rekening' => 'Budi Santoso',
        'status' => 'disetujui',
    ]);
}

/** @return array<string, mixed> */
function pkMuatan(int $nominal, array $tambahan = []): array
{
    return array_merge([
        'nominal_dikembalikan' => $nominal,
        'dikembalikan_pada' => now()->toDateString(),
        'bukti' => UploadedFile::fake()->create('bukti.pdf', 40, 'application/pdf'),
    ], $tambahan);
}

test('angka kebijakan dihitung terpisah dari keputusan admin', function () {
    /*
     | Dasar seluruh berkas ini. `kembali` sudah memperhitungkan potongan yang
     | ditetapkan tim, jadi ia tidak bisa jadi pagar: menurunkan potongan
     | menaikkan `kembali` bersamaan. `kembali_kebijakan` tidak bergerak.
     */
    $pembatalan = pkPembatalan(10);          // 50% dari total 2.000.000

    $apaAdanya = PerkiraanPotongan::untuk($pembatalan->pesanan(), null, 2);
    $ditetapkanNol = PerkiraanPotongan::untuk($pembatalan->pesanan(), 0, 2);

    // Pool = 1.500.000 dibayar, sisa tagihan 0. Usulan 50% x 2.000.000 =
    // 1.000.000, jadi menurut kebijakan yang kembali Rp 500.000.
    expect($apaAdanya['kembali_kebijakan'])->toBe(500_000);
    expect($apaAdanya['kembali'])->toBe(500_000);

    // Admin menurunkan potongannya jadi nol: `kembali` melonjak, tetapi
    // angka kebijakannya tidak ikut.
    expect($ditetapkanNol['kembali'])->toBe(1_500_000);
    expect($ditetapkanNol['kembali_kebijakan'])->toBe(500_000);
    expect($ditetapkanNol['di_luar_kebijakan'])->toBeTrue();
});

test('pengembalian yang MELEBIHI tangga kebijakan ditolak tanpa alasan tertulis', function () {
    Storage::fake('rahasia');

    // H-3: kurang dari 7 hari, potongan 100%, tidak ada yang kembali.
    $pembatalan = pkPembatalan(3);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_500_000))
        ->assertStatus(422)
        ->assertJsonValidationErrors('alasan_di_luar_kebijakan');

    // Tidak satu pun tersimpan: penolakan yang separuh menulis lebih buruk
    // daripada tidak menulis sama sekali.
    $segar = $pembatalan->fresh();
    expect($segar->nominal_dikembalikan)->toBeNull();
    expect($segar->alasan_di_luar_kebijakan)->toBeNull();
});

test('pesan penolakannya menyebut tangga yang berlaku dan angkanya', function () {
    /*
     | Pesan "tidak boleh" tanpa angka membuat admin menebak: ia menurunkan
     | nominalnya sedikit demi sedikit sampai diterima, dan yang akhirnya
     | tercatat bukan angka kebijakan melainkan angka tebakan terakhir.
     */
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(10);          // 50%, kembali kebijakan 500.000

    $balasan = $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_500_000));

    $pesan = $balasan->json('pesan');

    expect($pesan)->toContain('Rp 500.000');
    expect($pesan)->toContain('50%');
    expect($pesan)->toContain('7 – 14 hari sebelum keberangkatan');
});

test('alasan yang terlalu pendek tidak dianggap alasan', function () {
    // "ok" memenuhi "ada isinya" dan tidak menjelaskan apa pun. Yang membaca
    // enam bulan kemudian tetap tidak tahu kenapa uangnya dilebihkan.
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(3);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian",
            pkMuatan(1_500_000, ['alasan_di_luar_kebijakan' => 'ok']))
        ->assertStatus(422);

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBeNull();
});

test('dengan alasan tertulis pengembaliannya diterima dan alasannya TERSIMPAN', function () {
    /*
     | Pintunya memang tidak ditutup: kebijakannya sendiri menyebut
     | pembatalan dari pihak kami, unit rusak tanpa pengganti, dan
     | kesepakatan menjadwal ulang. Yang dituntut cuma jejaknya.
     */
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(3);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_500_000, [
            'alasan_di_luar_kebijakan' => 'Tripnya kami batalkan sendiri, cuaca ekstrem di Bromo.',
        ]))
        ->assertOk();

    $segar = $pembatalan->fresh();
    expect($segar->nominal_dikembalikan)->toBe(1_500_000);
    expect($segar->alasan_di_luar_kebijakan)->toContain('cuaca ekstrem');
});

test('pengembalian yang masih di dalam kebijakan tidak dituntut alasan apa pun', function () {
    // Pagarnya tidak boleh melebar. Sebagian besar pengembalian memang di
    // dalam kebijakan, dan menuntut alasan pada semuanya mengajari admin
    // mengetik kalimat yang sama berulang-ulang — lalu kalimat itu berhenti
    // berarti pada yang benar-benar perlu dibaca.
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(10);          // kembali kebijakan 500.000

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(500_000))
        ->assertOk();

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBe(500_000);
});

test('alasan tidak ikut tersimpan pada pengembalian yang di dalam kebijakan', function () {
    /*
     | Alasan yang tertinggal pada angka yang kemudian dibetulkan ke dalam
     | kebijakan terbaca sebagai pengecualian yang tidak pernah ada — dan yang
     | membacanya tidak punya cara mengetahui bahwa angkanya sudah berubah.
     */
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(10);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(500_000, [
            'alasan_di_luar_kebijakan' => 'Dikirim admin padahal tidak diperlukan.',
        ]))
        ->assertOk();

    expect($pembatalan->fresh()->alasan_di_luar_kebijakan)->toBeNull();
});

test('menurunkan potongan yang ditetapkan TIDAK menggeser pagarnya', function () {
    /*
     | Pintu belakang yang paling mungkin: potongan_ditetapkan memang bebas
     | diisi tim, dan kalau pagarnya dibaca dari `kembali` maka menurunkannya
     | jadi nol membuka seluruh uang tanpa alasan apa pun. Pagarnya membaca
     | `kembali_kebijakan`, yang tidak melihat keputusan itu sama sekali.
     */
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(10);

    $this->withHeaders(pkKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", [
            'status' => 'disetujui',
            'potongan_ditetapkan' => 0,
        ])->assertOk();

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_500_000))
        ->assertStatus(422);

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBeNull();
});

test('jejak audit mencatat bahwa pengembaliannya di luar kebijakan', function () {
    // Kolomnya bisa ditimpa pembetulan berikutnya; jejaknya tidak. Pertanyaan
    // "kenapa yang ini dilebihkan" datang berbulan-bulan kemudian, dan yang
    // menjawabnya bukan orang yang mencatatnya.
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(3);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_500_000, [
            'alasan_di_luar_kebijakan' => 'Pembatalan datang dari pihak kami, armada rusak.',
        ]))->assertOk();

    $jejak = JejakAudit::where('aksi', 'catat pengembalian dana pembatalan')->latest('id')->first();

    expect($jejak)->not->toBeNull();
    expect(json_encode($jejak->ringkasan ?? $jejak->toArray()))->toContain('armada rusak');
});

test('pembatalan SEBAGIAN tetap memakai tangga yang sama', function () {
    /*
     | Dua pagar bertumpuk dan mudah tertukar: bagian peserta yang TETAP
     | berangkat tidak boleh ikut kembali (pagar lama), dan bagian yang batal
     | tetap kena potongan kebijakan (pagar ini). Yang kedua pernah tidak ada
     | sama sekali.
     |
     | 4 peserta x Rp 1.000.000 = Rp 4.000.000, dibayar Rp 3.000.000,
     | 2 orang batal. Bagian yang batal Rp 2.000.000, sisa tagihan untuk dua
     | yang berangkat Rp 2.000.000, jadi yang mungkin kembali Rp 1.000.000.
     | Potongan 50% dari bagian yang batal = Rp 1.000.000 — habis. Menurut
     | kebijakan tidak ada yang kembali.
     */
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(10, dibayar: 3_000_000, peserta: 4);
    $pembatalan->update(['jumlah_dibatalkan' => 2]);

    $perkiraan = PerkiraanPotongan::untuk($pembatalan->pesanan(), null, 2);
    expect($perkiraan['dapat_dikembalikan'])->toBe(1_000_000);
    expect($perkiraan['kembali_kebijakan'])->toBe(0);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_000_000))
        ->assertStatus(422);
});

test('pembatalan yang jadwalnya tidak diketahui tidak ikut terpagari', function () {
    /*
     | Tanpa tanggal berangkat tidak ada tangga yang berlaku, dan
     | PerkiraanPotongan memulangkan null. Menolak semuanya di keadaan itu
     | akan mengunci pengembalian yang sah hanya karena datanya kurang —
     | pagar yang menghalangi pekerjaan sah akan dicari jalan memutarnya.
     */
    Storage::fake('rahasia');

    $pembatalan = pkPembatalan(10);
    $pesanan = $pembatalan->pesanan();
    $pesanan->paket->update(['tanggal_berangkat' => null]);
    $pesanan->update(['tanggal_berangkat' => null]);

    $this->withHeaders(pkKepala())
        ->post("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", pkMuatan(1_500_000))
        ->assertOk();

    expect($pembatalan->fresh()->nominal_dikembalikan)->toBe(1_500_000);
});
