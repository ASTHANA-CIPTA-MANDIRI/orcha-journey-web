<?php

use App\Models\SewaKendaraan\PenyewaanKendaraan;

/*
 | Mengubah keadaan beberapa pesanan sewa sekaligus.
 |
 | Di musim ramai dua puluh pesanan ditutup satu per satu, dan tiap
 | pesanan berarti membuka halamannya, memilih keadaannya, menunggu
 | balasannya.
 |
 | Yang dijaga paling keras bukan "banyak baris berubah", melainkan dua
 | hal yang TIDAK boleh terjadi: pembatalan massal, dan pesanan batal yang
 | ikut terbangun.
 */

function kepalaMassal(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-massal-sewa');

    return ['X-Orcha-Key' => 'kunci-uji-massal-sewa', 'Accept' => 'application/json'];
}

function sewaMassal(array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'nama' => 'Budi', 'whatsapp' => '0812', 'car_id' => 1,
        'nama_kendaraan' => 'Avanza', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-09-01', 'jam_mulai' => '08:00',
        'dengan_sopir' => false, 'lokasi_antar' => 'Jogja',
        'estimasi_biaya' => 500000, 'status' => 'baru',
    ], $ubah));
}

test('beberapa pesanan berubah keadaan sekaligus', function () {
    $a = sewaMassal();
    $b = sewaMassal();

    $this->withHeaders(kepalaMassal())
        ->patchJson('/api/v1/penyewaan/status-massal', [
            'id' => [$a->id, $b->id], 'status' => 'selesai',
        ])
        ->assertOk();

    expect($a->fresh()->status)->toBe('selesai')
        ->and($b->fresh()->status)->toBe('selesai');
});

test('MEMBATALKAN tidak bisa dilakukan massal', function () {
    /*
     | Sejak pembatalan sewa wajib menyebut alasannya, membatalkan dua
     | puluh pesanan sekaligus berarti dua puluh alasan yang sama — dan
     | rekap "Kenapa Sewa Batal" yang dipakai menilai vendor jadi
     | menghitung satu kejadian sebagai dua puluh.
     */
    $a = sewaMassal();

    $this->withHeaders(kepalaMassal())
        ->patchJson('/api/v1/penyewaan/status-massal', [
            'id' => [$a->id], 'status' => 'batal',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('status');

    expect($a->fresh()->status)->toBe('baru');
});

test('pesanan yang SUDAH batal tidak ikut terbangun', function () {
    /*
     | Menghidupkannya lewat tindakan massal berarti pesanan yang sebabnya
     | sudah tercatat kembali jalan tanpa ada yang memeriksa unitnya masih
     | ada — dan alasan pembatalannya tertinggal, menunjuk keadaan yang
     | tidak lagi benar.
     */
    $hidup = sewaMassal();
    $batal = sewaMassal(['status' => 'batal', 'alasan_pembatalan' => 'unit_tidak_ada']);

    $balasan = $this->withHeaders(kepalaMassal())
        ->patchJson('/api/v1/penyewaan/status-massal', [
            'id' => [$hidup->id, $batal->id], 'status' => 'berjalan',
        ])
        ->assertOk()
        ->json('pesan');

    expect($hidup->fresh()->status)->toBe('berjalan')
        ->and($batal->fresh()->status)->toBe('batal')
        // Dan dikatakan, bukan didiamkan: admin yang mencentang sepuluh
        // baris harus tahu satu di antaranya tidak ikut berubah.
        ->and($balasan)->toContain('1 yang sudah batal dilewati');
});

test('daftar kosong ditolak, bukan dianggap "tidak ada yang perlu diubah"', function () {
    // Permintaan tanpa satu pun id hampir selalu berarti centangnya hilang
    // di jalan. Membalas 200 membuat admin mengira perubahannya tersimpan.
    $this->withHeaders(kepalaMassal())
        ->patchJson('/api/v1/penyewaan/status-massal', ['id' => [], 'status' => 'selesai'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('id');
});

test('rutenya terbaca sebagai status-massal, bukan sebagai nomor pesanan', function () {
    /*
     | PATCH /penyewaan/{penyewaan} terdaftar di berkas yang sama. Kalau
     | yang massal didaftarkan SESUDAHNYA, "status-massal" tertangkap
     | sebagai nomor pesanan dan permintaannya berakhir 404 — cacat yang
     | sudah pernah terjadi pada /penyewaan/baru dan /penyewaan/perhatian.
     */
    $rute = file_get_contents(base_path('routes/api.php'));

    $massal = strpos($rute, "'/penyewaan/status-massal'");
    $satu = strpos($rute, "Route::patch('/penyewaan/{penyewaan}'");

    expect($massal)->not->toBeFalse()
        ->and($satu)->not->toBeFalse()
        ->and($massal)->toBeLessThan($satu);
});
