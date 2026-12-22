<?php

use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;

/*
 | Pembatalan sewa yang beralasan.
 |
 | Status 'batal' dulu bisa dipasang tanpa satu kata pun, dan tiga bulan
 | kemudian tidak ada yang bisa menjawab kenapa pesanan itu batal. Yang
 | hilang bukan rasa ingin tahu: vendor yang sering membuat pesanan batal
 | karena unitnya ternyata tidak ada harus bisa dibedakan dari penyewa yang
 | berubah rencana, dan itu cuma terlihat kalau sebabnya tercatat.
 */

function kepalaBatalSewa(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-batal-sewa');

    return ['X-Orcha-Key' => 'kunci-uji-batal-sewa', 'Accept' => 'application/json'];
}

function sewaUntukBatal(array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'nama' => 'Budi', 'whatsapp' => '0812', 'car_id' => 1,
        'nama_kendaraan' => 'Avanza', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-01', 'jam_mulai' => '08:00',
        'dengan_sopir' => false, 'lokasi_antar' => 'Jogja',
        'estimasi_biaya' => 500000, 'status' => 'baru',
    ], $ubah));
}

test('membatalkan WAJIB menyebut alasannya', function () {
    $sewa = sewaUntukBatal();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", ['status' => 'batal'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('alasan_pembatalan');

    // Dan pesanannya TIDAK berubah: penolakan yang separuh jadi lebih buruk
    // daripada tidak menolak sama sekali.
    expect($sewa->fresh()->status)->toBe('baru');
});

test('alasan tercatat beserta waktunya, dan labelnya ikut dikirim', function () {
    $sewa = sewaUntukBatal();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", [
        'status' => 'batal',
        'alasan_pembatalan' => 'unit_tidak_ada',
        'catatan_pembatalan' => 'Vendor bilang Avanza-nya sedang dipakai.',
    ])->assertOk()
        ->assertJsonPath('data.alasan_pembatalan', 'unit_tidak_ada')
        // Labelnya dari server: lemon yang menerjemahkan sendiri akan
        // berbeda begitu satu alasan ditambahkan di sini.
        ->assertJsonPath('data.alasan_pembatalan_label', 'Unit tidak tersedia');

    $segar = $sewa->fresh();

    expect($segar->status)->toBe('batal')
        ->and($segar->catatan_pembatalan)->toBe('Vendor bilang Avanza-nya sedang dipakai.')
        ->and($segar->dibatalkan_pada)->not->toBeNull();
});

test('status LAIN tidak pernah menuntut alasan', function () {
    /*
     | Mewajibkannya di mana-mana salah dengan cara yang lebih buruk: admin
     | yang cuma memajukan pesanan ke "berjalan" dipaksa mengarang alasan,
     | dan kolom yang diisi karangan berhenti bisa dijumlahkan.
     */
    $sewa = sewaUntukBatal();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", ['status' => 'berjalan'])
        ->assertOk();

    expect($sewa->fresh()->status)->toBe('berjalan');
});

test('alasan di luar daftar ditolak, bukan disimpan apa adanya', function () {
    $sewa = sewaUntukBatal();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", [
        'status' => 'batal',
        'alasan_pembatalan' => 'karena-saya-mau',
    ])->assertStatus(422)->assertJsonValidationErrors('alasan_pembatalan');
});

test('dibatalkan dua kali tetap batal pada tanggal yang PERTAMA', function () {
    /*
     | Tanggal pembatalan dipakai menghitung tenggat pengembalian dana.
     | Diperbarui tiap kali statusnya disentuh, pesanan yang alasannya
     | dibetulkan sebulan kemudian tampak baru saja dibatalkan.
     */
    $sewa = sewaUntukBatal();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", [
        'status' => 'batal', 'alasan_pembatalan' => 'penyewa_batal',
    ])->assertOk();

    $pertama = $sewa->fresh()->dibatalkan_pada;

    $this->travel(3)->days();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", [
        'status' => 'batal', 'alasan_pembatalan' => 'unit_tidak_ada',
    ])->assertOk();

    $segar = $sewa->fresh();

    expect($segar->dibatalkan_pada->toIso8601String())->toBe($pertama->toIso8601String())
        // Alasannya SENDIRI boleh dibetulkan — itu memang yang dibetulkan.
        ->and($segar->alasan_pembatalan)->toBe('unit_tidak_ada');
});

test('dihidupkan kembali MENCABUT jejak pembatalannya', function () {
    /*
     | Alasan yang tertinggal pada pesanan yang kembali berjalan terbaca
     | sebagai pesanan yang batal — dan di rekap, pesanan itu ikut terhitung
     | sebagai pembatalan vendor yang sama.
     */
    $sewa = sewaUntukBatal();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", [
        'status' => 'batal', 'alasan_pembatalan' => 'unit_tidak_ada',
    ])->assertOk();

    $this->withHeaders(kepalaBatalSewa())->patchJson("/api/v1/penyewaan/{$sewa->id}/status", ['status' => 'berjalan'])
        ->assertOk()
        ->assertJsonPath('data.alasan_pembatalan', null);

    $segar = $sewa->fresh();

    expect($segar->alasan_pembatalan)->toBeNull()
        ->and($segar->catatan_pembatalan)->toBeNull()
        ->and($segar->dibatalkan_pada)->toBeNull();
});

/*
 |--------------------------------------------------------------------------
 | Rekap pembatalan — inilah gunanya alasan dicatat
 |--------------------------------------------------------------------------
 |
 | Satu pembatalan selalu terasa wajar sendirian. Yang tidak kelihatan
 | polanya: vendor yang tiga kali sebulan membatalkan karena "unitnya
 | ternyata tidak ada" sedang menjual armada yang tidak ia punya, dan sampai
 | angkanya dijumlahkan, tiap kejadian dimaafkan satu per satu.
 */

test('rekap menjumlahkan pembatalan per alasan, terbanyak lebih dulu', function () {
    foreach (['unit_tidak_ada', 'unit_tidak_ada', 'penyewa_batal'] as $alasan) {
        $sewa = sewaUntukBatal();
        $this->withHeaders(kepalaBatalSewa())
            ->patchJson("/api/v1/penyewaan/{$sewa->id}/status", [
                'status' => 'batal', 'alasan_pembatalan' => $alasan,
            ])->assertOk();
    }

    $balasan = $this->withHeaders(kepalaBatalSewa())
        ->getJson('/api/v1/penyewaan/rekap-pembatalan')->assertOk();

    $balasan->assertJsonPath('data.jumlah_batal', 3)
        ->assertJsonPath('data.per_alasan.0.alasan', 'unit_tidak_ada')
        ->assertJsonPath('data.per_alasan.0.jumlah', 2)
        // Labelnya ikut: "unit_tidak_ada" mentah tidak terbaca siapa pun.
        ->assertJsonPath('data.per_alasan.0.label', 'Unit tidak tersedia')
        ->assertJsonPath('data.per_alasan.1.alasan', 'penyewa_batal');
});

test('rekap menyebut PEMBANDINGNYA, bukan cuma jumlah batal', function () {
    /*
     | "Tujuh pembatalan" tidak bisa dinilai tanpa tahu dari berapa pesanan.
     | Tujuh dari sepuluh dan tujuh dari tiga ratus adalah dua keadaan yang
     | berbeda, dan yang dibaca orang dari angka telanjang selalu yang
     | menakutkan.
     */
    sewaUntukBatal();
    sewaUntukBatal();

    $batal = sewaUntukBatal();
    $this->withHeaders(kepalaBatalSewa())
        ->patchJson("/api/v1/penyewaan/{$batal->id}/status", [
            'status' => 'batal', 'alasan_pembatalan' => 'lainnya',
        ])->assertOk();

    $this->withHeaders(kepalaBatalSewa())
        ->getJson('/api/v1/penyewaan/rekap-pembatalan')->assertOk()
        ->assertJsonPath('data.jumlah_batal', 1)
        ->assertJsonPath('data.jumlah_pesanan', 3);
});

test('pembatalan yang sebabnya di pihak PENYEWA tidak dibebankan ke vendor', function () {
    /*
     | Menghitungnya ke vendor membuat vendor tersibuk tampak paling buruk —
     | ia cuma kebagian pesanan terbanyak. Yang dicari daftar ini vendor
     | yang pesanannya batal KARENA dia.
     */
    $vendor = VendorSewa::create(['nama' => 'CV Rejeki Transport', 'aktif' => true]);

    $milikVendor = sewaUntukBatal(['vendor_id' => $vendor->id]);
    $this->withHeaders(kepalaBatalSewa())
        ->patchJson("/api/v1/penyewaan/{$milikVendor->id}/status", [
            'status' => 'batal', 'alasan_pembatalan' => 'unit_tidak_ada',
        ])->assertOk();

    $bukanVendor = sewaUntukBatal(['vendor_id' => $vendor->id]);
    $this->withHeaders(kepalaBatalSewa())
        ->patchJson("/api/v1/penyewaan/{$bukanVendor->id}/status", [
            'status' => 'batal', 'alasan_pembatalan' => 'penyewa_batal',
        ])->assertOk();

    $balasan = $this->withHeaders(kepalaBatalSewa())
        ->getJson('/api/v1/penyewaan/rekap-pembatalan')->assertOk();

    $balasan->assertJsonPath('data.jumlah_batal', 2)
        ->assertJsonCount(1, 'data.per_vendor')
        ->assertJsonPath('data.per_vendor.0.vendor_id', $vendor->id)
        // Namanya ikut, bukan cuma nomornya.
        ->assertJsonPath('data.per_vendor.0.nama', 'CV Rejeki Transport')
        ->assertJsonPath('data.per_vendor.0.jumlah', 1);
});

test('rekap bawaannya 90 hari, bukan seumur hidup', function () {
    /*
     | Pola yang dicari pola yang SEDANG berjalan. Vendor yang bermasalah dua
     | tahun lalu lalu berbenah tidak boleh tampak sama buruknya dengan yang
     | sekarang — dan kalau rekapnya seumur hidup, ia memang begitu selamanya.
     */
    $lama = sewaUntukBatal();
    $this->withHeaders(kepalaBatalSewa())
        ->patchJson("/api/v1/penyewaan/{$lama->id}/status", [
            'status' => 'batal', 'alasan_pembatalan' => 'unit_tidak_ada',
        ])->assertOk();

    $lama->forceFill(['dibatalkan_pada' => now()->subDays(120)])->save();

    $baru = sewaUntukBatal();
    $this->withHeaders(kepalaBatalSewa())
        ->patchJson("/api/v1/penyewaan/{$baru->id}/status", [
            'status' => 'batal', 'alasan_pembatalan' => 'penyewa_batal',
        ])->assertOk();

    $this->withHeaders(kepalaBatalSewa())
        ->getJson('/api/v1/penyewaan/rekap-pembatalan')->assertOk()
        ->assertJsonPath('data.jumlah_batal', 1)
        ->assertJsonPath('data.per_alasan.0.alasan', 'penyewa_batal');

    // Dan rentangnya bisa dilebarkan kalau memang itu yang dicari.
    $this->withHeaders(kepalaBatalSewa())
        ->getJson('/api/v1/penyewaan/rekap-pembatalan?dari='.now()->subYear()->toDateString())
        ->assertOk()
        ->assertJsonPath('data.jumlah_batal', 2);
});
