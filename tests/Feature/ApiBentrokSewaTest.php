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

test('"24 jam" ditolak — di atas 23 jam satuannya memang hari', function () {
    /*
     | Cacat yang paling mahal di layar catat sewa, dan ia sudah berdiri
     | sejak lama tanpa satu pun uji merah.
     |
     | config('orcha.satuan_sewa') menetapkan maks per satuan — jam 23,
     | paket 12 jam 2, hari 30 — dan TIDAK ADA satu pun yang membacanya:
     | store(), update(), cek-bentrok, dan borang publik sama-sama memakai
     | max:30 untuk semua satuan.
     |
     | Terukur pada armada sungguhan, rentang yang SAMA PERSIS
     | (23 Des 08:00 → 24 Des 08:00):
     |     Per hari × 1  = Rp   350.000
     |     Per jam  × 24 = Rp 1.320.000   ← 3,8 kali lipat
     |
     | Penyewa menelepon menyebut "24 jam" dan admin mengetikkannya apa
     | adanya. Itu urutan yang wajar, bukan kelalaian — dan yang menahannya
     | harus aturan, bukan kehati-hatian orang.
     */
    $mobil = mobilBentrok();
    $mobil->update(['harga_per_jam' => 55000]);

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'satuan' => 'jam', 'durasi' => 24,
    ]), kepalaBentrok())
        ->assertStatus(422)
        ->assertJsonValidationErrors('durasi');

    // 23 jam masih sah: yang dijaga batasnya, bukan satuannya.
    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'satuan' => 'jam', 'durasi' => 23,
    ]), kepalaBentrok())->assertCreated();

    // Paket 12 jam: maksimal dua paket. Yang ketiga sudah 36 jam.
    $mobil->update(['harga_12_jam' => 280000]);

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'satuan' => '12jam', 'durasi' => 3,
    ]), kepalaBentrok())
        ->assertStatus(422)
        ->assertJsonValidationErrors('durasi');

    // Dan hari tetap sampai 30 — batas lamanya tidak ikut diperketat.
    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'satuan' => 'hari', 'durasi' => 30,
    ]), kepalaBentrok())->assertCreated();
});

test('cek-bentrok memakai batas yang sama dengan yang menyimpannya', function () {
    /*
     | Kalau pratinjaunya mau menghitung 24 jam sementara penyimpanannya
     | menolak, admin melihat angka yang tidak akan pernah bisa dicatat —
     | lalu menyebutkannya lewat telepon.
     */
    $mobil = mobilBentrok();
    $mobil->update(['harga_per_jam' => 55000]);

    $this->getJson('/api/v1/penyewaan/cek-bentrok?'.http_build_query([
        'car_id' => $mobil->id, 'satuan' => 'jam', 'durasi' => 24,
        'tanggal_mulai' => '2027-03-10', 'jam_mulai' => '08:00',
    ]), kepalaBentrok())
        ->assertStatus(422)
        ->assertJsonValidationErrors('durasi');
});

test('nomor WhatsApp disimpan dalam satu bentuk baku, apa pun cara menulisnya', function () {
    /*
     | Borang publik merapikannya sendiri sebelum menyimpan; lemon tidak.
     | Satu tabel karena itu berisi "0812-3456-7890" dan "08123457890" untuk
     | hal yang sama, dan pencarian nomor tidak pernah menemukan separuhnya.
     |
     | Dirapikan di controller, bukan di tiap pemanggil: menambal pemanggil
     | berarti menunggu pemanggil berikutnya lupa.
     */
    $mobil = mobilBentrok();

    foreach ([
        '081234567890' => '0812-3456-7890',
        '+62 812-3456-7890' => '0812-3456-7890',
        '62812 3456 7890' => '0812-3456-7890',
        '812 3456 7890' => '0812-3456-7890',
    ] as $diketik => $tersimpan) {
        $id = $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
            'whatsapp' => $diketik,
        ]), kepalaBentrok())->assertCreated()->json('data.id');

        expect(PenyewaanKendaraan::find($id)->whatsapp)->toBe($tersimpan);
    }
});

test('sewa bersopir tanpa tujuan ditolak, lepas kunci tidak', function () {
    /*
     | Sewa bersopir tanpa tujuan adalah perintah jalan tanpa alamat: lembar
     | serah terima dan sopirnya sama-sama tidak tahu ke mana. Borang publik
     | sudah mewajibkannya sejak awal; API-nya tidak, jadi pesanan dari lemon
     | bisa tersimpan dengan lubang yang tidak pernah dihasilkan borang
     | publik.
     |
     | Lepas kunci tetap boleh kosong — penyewa membawa unitnya ke mana pun
     | ia perlu, dan menanyakannya cuma menambah isian tanpa guna.
     */
    $mobil = mobilBentrok();

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'dengan_sopir' => true, 'tujuan' => null,
    ]), kepalaBentrok())
        ->assertStatus(422)
        ->assertJsonValidationErrors('tujuan');

    $this->postJson('/api/v1/penyewaan', isiBentrok($mobil, [
        'dengan_sopir' => false, 'tujuan' => null,
        'lokasi_kembali' => 'Bandara YIA',
    ]), kepalaBentrok())->assertCreated();
});
