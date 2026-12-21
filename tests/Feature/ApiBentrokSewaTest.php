<?php

use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Peringatan unit yang sudah terpesan.
 *
 * PenyewaanKendaraan::bentrok() sudah ada sejak lama dan lengkap, tetapi
 * sampai putaran ini satu-satunya pemakainya atribut perlu_dicarikan —
 * store() tidak pernah memanggilnya. Dua pesanan untuk unit dan jam yang sama
 * karena itu bisa masuk tanpa satu pun tanda, dan yang mengetahuinya orang
 * kedua, di pagi keberangkatan.
 *
 * Yang dijaga di sini DUA hal yang sama pentingnya: peringatannya muncul, DAN
 * ia tidak pernah menolak. Armada di katalog bukan unit milik sendiri
 * melainkan contoh — pesanan kedua memang sah, ia cuma perlu dicarikan dari
 * vendor lain. Penjaga yang cuma memeriksa "ada peringatan" akan tetap hijau
 * seandainya seseorang mengubahnya jadi 422.
 */
function kepalaBentrok(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-bentrok');

    return ['X-Orcha-Key' => 'kunci-uji-bentrok', 'Accept' => 'application/json'];
}

function mobilBentrok(): Car
{
    return Car::create([
        'name' => 'Avanza Bentrok', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350000, 'harga_sopir' => 150000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 7, 'is_available' => true,
    ]);
}

function isiBentrok(Car $mobil, array $ubah = []): array
{
    return array_merge([
        'car_id' => $mobil->id,
        'nama' => 'Pak Budi',
        'whatsapp' => '081234567890',
        'transmisi' => 'Manual',
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2027-03-10',
        'jam_mulai' => '08:00',
        'dengan_sopir' => true,
        'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA',
        'tujuan' => 'Borobudur',
    ], $ubah);
}

test('pesanan kedua pada unit yang sama TETAP tercatat, tapi diperingatkan', function () {
    $mobil = mobilBentrok();

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil), kepalaBentrok())
        ->assertCreated()
        // Yang pertama tidak bentrok dengan siapa pun.
        ->assertJsonMissingPath('peringatan');

    $kedua = $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'nama' => 'Bu Sari',
    ]), kepalaBentrok());

    // TETAP 201. Menolaknya berarti menolak pesanan yang sebenarnya bisa
    // dilayani — unitnya tinggal dicarikan ke vendor lain.
    $kedua->assertCreated()
        ->assertJsonPath('peringatan.jenis', 'bentrok_unit')
        ->assertJsonPath('peringatan.pesanan.0.nama', 'Pak Budi');

    expect(PenyewaanKendaraan::count())->toBe(2);
});

test('nomor WhatsApp penyewa lain tidak ikut terbawa di peringatan', function () {
    // Yang bertanya "kenapa bentrok" perlu tahu pesanan MANA, bukan nomor
    // telepon orang lain — dan layar ini bisa dibuka siapa pun yang boleh
    // mencatat sewa.
    $mobil = mobilBentrok();

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil), kepalaBentrok())->assertCreated();

    $isi = $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'nama' => 'Bu Sari',
    ]), kepalaBentrok())->assertCreated()->json('peringatan.pesanan.0');

    expect($isi)->toHaveKeys(['kode', 'nama', 'status', 'mulai', 'selesai'])
        ->and($isi)->not->toHaveKey('whatsapp');
});

test('jadwal yang hanya bersentuhan di ujung bukan bentrok', function () {
    /*
     | Satu selesai jam 08.00, satunya mulai jam 08.00 — itu memang cara unit
     | berpindah tangan. Menandainya bentrok membuat hampir SETIAP pesanan
     | beruntun berperingatan, dan peringatan yang muncul terus-menerus
     | berhenti dibaca tepat pada hari ia benar.
     */
    $mobil = mobilBentrok();

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'tanggal_mulai' => '2027-03-10', 'durasi' => 2,
    ]), kepalaBentrok())->assertCreated();

    // Yang pertama selesai 12 Maret 08.00; yang ini mulai persis di situ.
    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'nama' => 'Bu Sari', 'tanggal_mulai' => '2027-03-12', 'jam_mulai' => '08:00',
    ]), kepalaBentrok())->assertCreated()->assertJsonMissingPath('peringatan');
});

test('pesanan yang batal atau selesai tidak menghalangi', function () {
    // Keduanya berarti unitnya bebas. Kalau ikut dihitung, satu pesanan batal
    // akan memperingatkan setiap pesanan berikutnya selamanya.
    $mobil = mobilBentrok();

    foreach (['batal', 'selesai'] as $status) {
        $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
            'status' => $status,
        ]), kepalaBentrok())->assertCreated();
    }

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'nama' => 'Bu Sari',
    ]), kepalaBentrok())->assertCreated()->assertJsonMissingPath('peringatan');
});

test('borang bisa bertanya SEBELUM pesanannya dibuat', function () {
    /*
     | Peringatan sesudah tersimpan tetap berguna, tapi yang datang sebelum
     | itu bisa mengubah keputusan — misalnya memilih unit lain yang bebas.
     */
    $mobil = mobilBentrok();

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil), kepalaBentrok())->assertCreated();

    $this->getJson('/api/v1/penyewaan/cek-bentrok?'.http_build_query([
        'car_id' => $mobil->id,
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2027-03-10',
        'jam_mulai' => '08:00',
    ]), kepalaBentrok())
        ->assertOk()
        ->assertJsonPath('data.bentrok', true)
        ->assertJsonPath('data.jumlah', 1)
        // Tenggatnya ikut dikembalikan: itu yang dipakai layar untuk
        // menyebut rentang yang bertabrakan, dan menghitungnya sendiri di
        // lemon berarti dua rumus sejajar untuk satu tenggat.
        ->assertJsonPath('data.sampai', '2027-03-12 08:00');

    // Dan tidak membuat apa pun.
    expect(PenyewaanKendaraan::count())->toBe(1);
});

test('memeriksa untuk pesanan yang sudah ada tidak bentrok dengan dirinya sendiri', function () {
    $mobil = mobilBentrok();

    $id = $this->postJson('/api/v1/penyewaan', isiBentrok($mobil), kepalaBentrok())
        ->assertCreated()->json('data.id');

    $this->getJson('/api/v1/penyewaan/cek-bentrok?'.http_build_query([
        'car_id' => $mobil->id,
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2027-03-10',
        'jam_mulai' => '08:00',
        'kecuali' => $id,
    ]), kepalaBentrok())
        ->assertOk()
        ->assertJsonPath('data.bentrok', false);
});

test('perkiraan biayanya ikut di jawaban yang sama, bukan di putaran kedua', function () {
    /*
     | Borang publik memperlihatkan perkiraan biaya sejak sebelum Pesan
     | ditekan; borang catat sewa di lemon tidak, padahal pemakainya justru
     | sedang MENYEBUTKAN angka itu lewat telepon.
     |
     | Ikut di jawaban cek-bentrok, bukan endpoint sendiri: pemicunya sama
     | persis — unit, satuan, durasi, tanggal, jam — jadi endpoint terpisah
     | berarti dua putaran jaringan untuk satu perubahan isian, dan dua
     | putaran yang bisa sampai dengan urutan terbalik. Peringatan bentrok
     | milik pilihan baru berdampingan dengan angka milik pilihan lama adalah
     | satu layar yang menunjukkan dua keadaan sekaligus.
     |
     | Dan angkanya dihitung DI SINI, satu tempat dengan yang menyimpannya
     | nanti: dua rumus sejajar untuk satu angka uang sudah pernah baru
     | ketahuan berbeda berbulan-bulan kemudian di repo ini.
     */
    $mobil = mobilBentrok();

    $jawab = $this->getJson('/api/v1/penyewaan/cek-bentrok?'.http_build_query([
        'car_id' => $mobil->id,
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2027-03-10',
        'jam_mulai' => '08:00',
        'dengan_sopir' => 1,
        'luar_kota' => 0,
    ]), kepalaBentrok())->assertOk();

    // Dibandingkan dengan sumbernya, bukan dengan angka yang diketik ulang di
    // uji: angka yang diketik ulang tetap hijau seandainya tarifnya berubah.
    $harusnya = $mobil->estimasiBiaya('hari', 2, true, false);

    expect($harusnya)->toBeGreaterThan(0);
    $jawab->assertJsonPath('data.estimasi', $harusnya);

    // Perinciannya baris demi baris — angka tunggal tanpa penjelasan membuat
    // admin ditanya "kok segitu" dan tidak punya jawabannya.
    $rincian = $jawab->json('data.rincian');

    expect($rincian)->toBeArray()->not->toBeEmpty()
        ->and(array_sum(array_column($rincian, 'jumlah')))->toBe($harusnya)
        ->and($rincian[0])->toHaveKeys(['label', 'keterangan', 'jumlah']);

    // Sopir 150.000 × 2 hari memang ikut terhitung saat dengan_sopir dikirim.
    expect(collect($rincian)->pluck('label')->all())->toContain('Sopir');
});

test('tanpa dengan_sopir dan luar_kota, perkiraannya tetap terhitung', function () {
    /*
     | Keduanya opsional dan itu disengaja: pemanggil lama yang cuma
     | menanyakan bentrok tidak boleh ikut rusak karena endpoint ini bertambah
     | isi. Yang berubah cuma isi perkiraannya — tanpa sopir, dalam kota.
     */
    $mobil = mobilBentrok();

    $jawab = $this->getJson('/api/v1/penyewaan/cek-bentrok?'.http_build_query([
        'car_id' => $mobil->id,
        'satuan' => 'hari',
        'durasi' => 2,
        'tanggal_mulai' => '2027-03-10',
        'jam_mulai' => '08:00',
    ]), kepalaBentrok())->assertOk();

    $jawab->assertJsonPath('data.estimasi', $mobil->estimasiBiaya('hari', 2, false, false));

    expect(collect($jawab->json('data.rincian'))->pluck('label')->all())
        ->not->toContain('Sopir');
});

test('satuan yang tidak dijual unit ini menjawab perkiraan KOSONG, bukan nol', function () {
    /*
     | Nol rupiah adalah harga; "belum bisa diperkirakan" bukan. Layar yang
     | menggambar "Rp 0" untuk unit yang tidak punya tarif per jam membuat
     | admin menyebutkan angka itu lewat telepon.
     */
    $mobil = mobilBentrok(); // tanpa harga_per_jam

    expect($mobil->tarif('jam'))->toBeNull();

    $this->getJson('/api/v1/penyewaan/cek-bentrok?'.http_build_query([
        'car_id' => $mobil->id,
        'satuan' => 'jam',
        'durasi' => 3,
        'tanggal_mulai' => '2027-03-10',
        'jam_mulai' => '08:00',
    ]), kepalaBentrok())
        ->assertOk()
        ->assertJsonPath('data.estimasi', null)
        ->assertJsonPath('data.rincian', []);
});
