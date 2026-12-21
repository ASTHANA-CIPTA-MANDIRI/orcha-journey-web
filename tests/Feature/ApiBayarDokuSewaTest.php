<?php

use App\Models\SewaKendaraan\PenyewaanKendaraan;

/*
 | Halaman bayar DOKU untuk pesanan SEWA.
 |
 | MulaiPembayaranDoku::untuk() sudah menerima PenyewaanKendaraan sejak
 | lama — mesinnya lengkap, yang belum ada cuma pintunya. Jadi penyewa yang
 | sudah siap membayar tetap harus transfer manual lalu mengirim tangkapan
 | layarnya, dan admin mencocokkannya sendiri dengan mutasi rekening:
 | pekerjaan yang justru hendak dihapus Bantu Bayar.
 */

function kepalaDokuSewa(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-doku-sewa');

    return ['X-Orcha-Key' => 'kunci-uji-doku-sewa', 'Accept' => 'application/json'];
}

function sewaDoku(array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'nama' => 'Budi', 'whatsapp' => '081234567890', 'car_id' => 1,
        'nama_kendaraan' => 'Avanza', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2027-09-01', 'jam_mulai' => '08:00',
        'dengan_sopir' => false, 'lokasi_antar' => 'Jogja',
        'estimasi_biaya' => 500000, 'status' => 'baru',
    ], $ubah));
}

test('DOKU yang dimatikan dijawab dengan kalimat, bukan 500', function () {
    /*
     | Server yang belum disetel DOKU adalah keadaan yang wajar, bukan
     | kerusakan. Lima ratus membuat lemon menampilkan "ada masalah di
     | server" untuk sesuatu yang sebenarnya tinggal dijelaskan.
     */
    config()->set('doku.aktif', false);
    $sewa = sewaDoku();

    $this->withHeaders(kepalaDokuSewa())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/bayar-doku", ['jenis' => 'dp'])
        ->assertStatus(422)
        ->assertJsonFragment(['pesan' => 'Pembayaran lewat DOKU sedang tidak aktif di server ini.']);
});

test('jenis pembayaran di luar daftar ditolak', function () {
    config()->set('doku.aktif', true);
    $sewa = sewaDoku();

    $this->withHeaders(kepalaDokuSewa())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/bayar-doku", ['jenis' => 'sesukanya'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('jenis');
});

test('jenis sebagian WAJIB menyebut nominalnya', function () {
    /*
     | dp, pelunasan, dan angsuran nominalnya dihitung Orcha — dan memang
     | harus begitu. 'sebagian' satu-satunya yang nominalnya datang dari
     | admin, jadi di situ ia tidak boleh kosong: tagihan tanpa nominal
     | yang lolos akan jadi tagihan sebesar nol.
     */
    config()->set('doku.aktif', true);
    $sewa = sewaDoku();

    $this->withHeaders(kepalaDokuSewa())
        ->postJson("/api/v1/penyewaan/{$sewa->id}/bayar-doku", ['jenis' => 'sebagian'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('nominal');
});

test('aturannya SATU jalur dengan trip, bukan salinan yang bisa bercabang', function () {
    /*
     | Aturan nominal, daftar channel, dan penerjemahan RuntimeException
     | jadi 422 adalah hal yang kalau disalin akan bercabang DIAM-DIAM —
     | dua layar yang menolak dengan kalimat berbeda untuk sebab yang sama,
     | dan tidak ada yang tahu sampai pelanggan menanyakannya.
     */
    $sumber = file_get_contents(
        app_path('Http/Controllers/Api/OpenTrip/PembayaranController.php')
    );

    // Satu badan, dua pintu yang meneruskan ke sana.
    expect(substr_count($sumber, 'private function mulaiTagihanDoku('))->toBe(1)
        ->and(substr_count($sumber, '$this->mulaiTagihanDoku('))->toBe(2)
        // Dan aturan nominalnya hanya ditulis SEKALI.
        ->and(substr_count($sumber, "'required_if:jenis,sebagian'"))->toBe(1);
});
