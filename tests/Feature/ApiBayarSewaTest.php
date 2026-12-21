<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\TagihanPesanan;

/**
 * Uang masuk untuk sewa kendaraan.
 *
 * Sampai jalur ini ada, TIDAK ADA satu pun tempat mencatatnya. Akibatnya
 * terbaca di layar dan sudah lama: status "DP Masuk" berdiri di daftar status
 * sewa, dan halaman detailnya punya baris "Sudah dibayar / Sisa yang harus
 * dibayar" — tetapi nominalnya hanya bisa terisi kalau penyewa kebetulan
 * mengunggah buktinya sendiri lewat borang publik. Penyewa yang membayar
 * tunai di tempat, atau yang cuma mengabari lewat WhatsApp, tidak tercatat
 * sama sekali: statusnya bisa dimajukan ke "DP Masuk" sementara jumlah
 * uangnya tidak ada di mana pun.
 */
function kepalaBayarSewa(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-bayar-sewa');

    return ['X-Orcha-Key' => 'kunci-uji-bayar-sewa', 'Accept' => 'application/json'];
}

function sewaUntukBayar(array $ubah = []): PenyewaanKendaraan
{
    $mobil = Car::create([
        'name' => 'Avanza Bayar', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 7, 'is_available' => true,
    ]);

    return PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobil->id,
        'nama_kendaraan' => $mobil->name,
        'nama' => 'Pak Budi',
        'whatsapp' => '081234567890',
        'transmisi' => 'Manual',
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2027-01-10',
        'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-12',
        'jam_selesai' => '08:00',
        'dengan_sopir' => false,
        'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA',
        'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 700000,
        'status' => 'baru',
    ], $ubah));
}

test('pembayaran sewa yang dicatat admin langsung terhitung di tagihannya', function () {
    $sewa = sewaUntukBayar();

    $balasan = $this->postJson("/api/v1/penyewaan/{$sewa->id}/pembayaran", [
        'nominal' => 300000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi Santoso',
        'jenis' => array_key_first(config('orcha.jenis_pembayaran')),
    ], kepalaBayarSewa());

    $balasan->assertCreated();

    // Terhubung lewat KODE pesanan, sama seperti bukti dari pelanggan —
    // itulah yang membuatnya otomatis ikut terhitung tanpa relasi keras.
    $bukti = KonfirmasiPembayaran::where('kode', $sewa->kode)->sole();

    expect($bukti->nominal)->toBe(300000)
        // Langsung diterima: yang mencatat justru orang yang SUDAH mengecek
        // mutasi rekening. Menaruhnya di antrean berarti admin menyetujui
        // catatannya sendiri — langkah yang tidak memeriksa apa pun.
        ->and($bukti->status)->toBe('diterima')
        ->and($bukti->catatan_admin)->toContain('Dicatat manual');

    // Dan angkanya benar-benar sampai ke hitungan tagihan, bukan cuma
    // tersimpan di tabelnya sendiri.
    $tagihan = TagihanPesanan::untuk($sewa->fresh(), hanyaDiterima: true);

    expect($tagihan['sudah'])->toBe(300000)
        ->and($tagihan['sisa'])->toBe(400000);
});

test('status sewa ikut maju ke DP Masuk, dan tidak pernah ke Lunas', function () {
    $sewa = sewaUntukBayar();

    /*
     | Dibayar PENUH, dan statusnya tetap "DP Masuk".
     |
     | Sewa kendaraan tidak mengenal "lunas": sesudah dibayar, yang berikutnya
     | terjadi adalah unitnya diserahkan. Aturan itu sudah ada di
     | StatusPendaftaran::selaraskan() sejak lama — yang diuji di sini bahwa
     | jalur baru ini benar-benar memakainya, bukan menebak statusnya sendiri.
     */
    $this->postJson("/api/v1/penyewaan/{$sewa->id}/pembayaran", [
        'nominal' => 700000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi Santoso',
        'jenis' => array_key_first(config('orcha.jenis_pembayaran')),
    ], kepalaBayarSewa())->assertCreated()
        ->assertJsonPath('data.status_penyewaan', 'dp_masuk');

    expect($sewa->fresh()->status)->toBe('dp_masuk');
});

test('pesanan yang sudah berjalan tidak ditarik mundur oleh pelunasan', function () {
    // Pelunasan sering dibayar SAAT unit diserahkan. Kalau statusnya ikut
    // mundur ke "DP Masuk", daftar sewa memperlihatkan unit yang sedang di
    // jalan sebagai pesanan yang belum berangkat.
    $sewa = sewaUntukBayar(['status' => 'berjalan']);

    $this->postJson("/api/v1/penyewaan/{$sewa->id}/pembayaran", [
        'nominal' => 700000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi Santoso',
        'jenis' => array_key_first(config('orcha.jenis_pembayaran')),
    ], kepalaBayarSewa())->assertCreated();

    expect($sewa->fresh()->status)->toBe('berjalan');
});

test('bukti transfer boleh kosong — yang mencatat sudah melihat mutasinya', function () {
    /*
     | Bedanya dengan borang publik, dan sengaja. Di sana bukti wajib karena
     | tanpa gambar tidak ada yang bisa dicek. Mewajibkannya di sini berarti
     | pembayaran yang nyata tidak tercatat karena kurang sebuah gambar — dan
     | yang terjadi berikutnya bukan admin mengejar gambarnya, melainkan
     | pembayarannya tidak dicatat sama sekali.
     */
    $sewa = sewaUntukBayar();

    $this->postJson("/api/v1/penyewaan/{$sewa->id}/pembayaran", [
        'nominal' => 100000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'Tunai',
        'atas_nama_pengirim' => 'Pak Budi',
        'jenis' => array_key_first(config('orcha.jenis_pembayaran')),
    ], kepalaBayarSewa())->assertCreated();

    expect(KonfirmasiPembayaran::where('kode', $sewa->kode)->sole()->bukti)->toBeNull();
});

test('nominal nol atau minus ditolak', function () {
    // Uang divalidasi ketat: satu baris bernominal nol membuat "sudah bayar"
    // bertambah satu baris tanpa menambah satu rupiah pun, dan yang membaca
    // menyangka ada pembayaran yang nominalnya hilang.
    $sewa = sewaUntukBayar();

    foreach ([0, -50000] as $nominal) {
        $this->postJson("/api/v1/penyewaan/{$sewa->id}/pembayaran", [
            'nominal' => $nominal,
            'tanggal_transfer' => now()->toDateString(),
            'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Budi',
            'jenis' => array_key_first(config('orcha.jenis_pembayaran')),
        ], kepalaBayarSewa())->assertStatus(422);
    }

    expect(KonfirmasiPembayaran::where('kode', $sewa->kode)->count())->toBe(0);
});

test('pembayaran pendaftaran tidak ikut berubah bentuk balasannya', function () {
    /*
     | Badan kedua jalur dijadikan SATU dalam putaran ini, dan jalur
     | pendaftaran sudah dipakai lemon. Balasannya memakai kunci
     | status_pendaftaran; kalau refaktornya diam-diam menggantinya jadi
     | status_penyewaan, layar Detail Pendaftaran Trip berhenti memperbarui
     | statusnya tanpa satu pun galat.
     */
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Bayar', 'category' => 'study_tour', 'status' => 'terbit',
        'tanggal_berangkat' => now()->addDays(30)->toDateString(),
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'nama' => 'Panitia', 'whatsapp' => '081234567890',
        'travel_package_id' => $paket->id, 'jumlah_peserta' => 2,
        'harga_per_orang' => 500000, 'status' => 'baru',
    ]);

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/pembayaran", [
        'nominal' => 500000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Panitia',
        'jenis' => array_key_first(config('orcha.jenis_pembayaran')),
    ], kepalaBayarSewa())->assertCreated()
        ->assertJsonStructure(['data' => ['id', 'nominal', 'status_pendaftaran', 'tagihan']]);
});
