<?php

/*
| Kabar ke pemohon saat keputusan pembatalan diambil dan saat dananya dikirim.
|
| Sebelum ini pemohon mendapat satu surat — tanda terima saat mengajukan —
| lalu tidak ada apa pun lagi. Alamat emailnya dikumpulkan borang dan
| ditampilkan di layar admin, tetapi tidak pernah dipakai untuk apa pun.
*/

use App\Mail\PemberitahuanFormulir;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;

function kpKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-kabar');

    return ['X-Orcha-Key' => 'kunci-uji-kabar', 'Accept' => 'application/json'];
}

function kpPembatalan(?string $email = 'pemohon@contoh.test', int $dibayar = 2_000_000): Pembatalan
{
    $paket = TravelPackage::create([
        'name' => 'Trip Kabar', 'category' => 'open_trip', 'status' => 'terbit',
        'price' => 1_000_000, 'tanggal_berangkat' => now()->addDays(40)->toDateString(), 'kuota' => 20,
    ]);

    $pendaftaran = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama' => 'Budi', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 2, 'nama_paket' => $paket->name,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ]);

    KonfirmasiPembayaran::create([
        'kode' => $pendaftaran->kode, 'jenis' => 'pelunasan', 'nominal' => $dibayar,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);

    return Pembatalan::create([
        'kode_pendaftaran' => $pendaftaran->kode, 'nama_pemohon' => 'Budi',
        'whatsapp' => '081234567890', 'email' => $email, 'alasan' => 'kondisi_kesehatan',
        'jumlah_dibatalkan' => 2, 'bank' => 'BCA', 'nomor_rekening' => '1234567890',
        'atas_nama_rekening' => 'Budi', 'status' => 'diajukan',
    ]);
}

/**
 * Surat yang benar-benar ditujukan ke pemohon, bukan ke kotak kantor.
 *
 * Mail::sent(), BUKAN Mail::assertSent(): yang kedua gagal sendiri saat tidak
 * ada surat sama sekali, jadi ia tidak bisa dipakai untuk menuntut NOL surat —
 * dan justru itu yang diperiksa tiga uji di bawah.
 */
function kpSuratKe(string $email): int
{
    return Mail::sent(PemberitahuanFormulir::class)
        ->filter(fn ($surat) => collect($surat->to)->pluck('address')->contains($email))
        ->count();
}

beforeEach(fn () => Mail::fake());

test('pemohon dikabari saat pembatalannya disetujui', function () {
    $pembatalan = kpPembatalan();

    $this->withHeaders(kpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'disetujui'])
        ->assertOk();

    expect(kpSuratKe('pemohon@contoh.test'))->toBe(1);
});

test('pemohon dikabari saat pembatalannya ditolak', function () {
    $pembatalan = kpPembatalan();

    $this->withHeaders(kpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'ditolak'])
        ->assertOk();

    expect(kpSuratKe('pemohon@contoh.test'))->toBe(1);
});

test('langkah "diproses" tidak mengirim surat apa pun ke pemohon', function () {
    // Langkah dalam, bukan kabar. Surat untuk tiap gerakan di dalam kantor
    // membuat surat yang benar-benar penting ikut berhenti dibaca.
    $pembatalan = kpPembatalan();

    $this->withHeaders(kpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'diproses'])
        ->assertOk();

    expect(kpSuratKe('pemohon@contoh.test'))->toBe(0);
});

test('menyimpan ulang status yang sama tidak mengirim surat kedua', function () {
    // Membetulkan catatan pada pengajuan yang sudah diputuskan adalah hal yang
    // sering; tiap simpan yang berbunyi di kotak masuk pemohon membuat
    // suratnya berhenti dibaca.
    $pembatalan = kpPembatalan();
    $pembatalan->update(['status' => 'disetujui']);

    $this->withHeaders(kpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", [
            'status' => 'disetujui',
            'catatan_admin' => 'Dibetulkan ejaannya.',
        ])
        ->assertOk();

    expect(kpSuratKe('pemohon@contoh.test'))->toBe(0);
});

test('pemohon tanpa email tidak menggagalkan apa pun', function () {
    // Borangnya tidak mewajibkan email. Yang tanpa email tetap dikabari lewat
    // WhatsApp seperti biasa — surat ini TAMBAHAN, bukan pengganti.
    $pembatalan = kpPembatalan(email: null);

    $this->withHeaders(kpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'disetujui'])
        ->assertOk();

    expect($pembatalan->fresh()->status)->toBe('disetujui');
});

test('surat penolakan TIDAK menyebut angka pengembalian', function () {
    /*
     | Aturan yang sama sudah berlaku pada pesan WhatsApp-nya: menyebut angka
     | pada pengajuan yang ditolak berarti menjanjikan yang tidak akan datang.
     | Dua saluran yang mengatakan hal berbeda tentang uang yang sama adalah
     | cara tercepat kehilangan kepercayaan.
     */
    $pembatalan = kpPembatalan();

    $this->withHeaders(kpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'ditolak'])
        ->assertOk();

    $surat = Mail::sent(PemberitahuanFormulir::class)
        ->first(fn ($s) => collect($s->to)->pluck('address')->contains('pemohon@contoh.test'));

    expect($surat)->not->toBeNull();

    $isi = $surat->render();

    expect($isi)->not->toContain('Dikembalikan')
        ->and($isi)->not->toContain('Rp 2.000.000');
});

test('pemohon dikabari saat dananya benar-benar dikirim', function () {
    $pembatalan = kpPembatalan();
    $pembatalan->update(['status' => 'disetujui']);

    $this->withHeaders(kpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 2_000_000,
            'dikembalikan_pada' => now()->toDateString(),
            'bukti' => UploadedFile::fake()->image('bukti.jpg'),
        ])
        ->assertOk();

    expect(kpSuratKe('pemohon@contoh.test'))->toBe(1);
});

test('pengembalian Rp 0 tidak mengirim surat "dana sudah dikirim"', function () {
    // Tidak ada transfer untuk dikabarkan, dan surat berjudul "Dana Sudah
    // Dikirim" berisi Rp 0 menyakitkan sekaligus membingungkan.
    $pembatalan = kpPembatalan();
    $pembatalan->update(['status' => 'disetujui']);

    $this->withHeaders(kpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 0,
            'dikembalikan_pada' => now()->toDateString(),
        ])
        ->assertOk();

    expect(kpSuratKe('pemohon@contoh.test'))->toBe(0);
});
