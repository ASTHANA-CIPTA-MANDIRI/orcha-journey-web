<?php

use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;

/**
 * Rombongan baru tidak boleh masuk ke perjalanan yang sudah pulang.
 *
 * Paket open trip dipakai berulang tahun ke tahun, jadi daftar tanggalnya
 * memanjang ke belakang — dan tanggal lama justru berada di ATAS karena
 * diurutkan menaik. Admin yang mendaftarkan rombongan lewat WhatsApp memilih
 * dari daftar itu, dan tanggal yang sudah lewat tidak pernah terlihat salah:
 * kuotanya terpakai, tagihannya terbit dengan batas pelunasan yang sudah
 * kedaluwarsa sejak detik pertama, dan pesertanya tidak ada di manifes mana
 * pun karena manifesnya sudah dicetak.
 *
 * Pemilih di lemon sudah menyaringnya, tetapi penjaganya harus di sini:
 * jawaban /rujukan disinggahi cache selama beberapa menit, jadi tanggal yang
 * baru lewat tengah malam masih bisa terkirim dari layar yang sudah terbuka
 * sejak sebelumnya.
 *
 * Yang kedua di berkas ini: titik jemput paket ikut dikirim ke /rujukan.
 * Tanpa itu admin mengetiknya ulang dari ingatan, dan "Terminal Jombor" vs
 * "Terminal Jombor Jogja" menjadi dua kelompok jemput — satu pesertanya
 * berdiri sendirian di titik yang tidak didatangi siapa pun.
 */
function kepalaLewat(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-lewat');

    return ['X-Orcha-Key' => 'kunci-uji-lewat', 'Accept' => 'application/json'];
}

function paketJemput(array $ubah = []): TravelPackage
{
    return TravelPackage::create(array_merge([
        'name' => 'Open Trip Banyuwangi',
        'category' => 'open_trip',
        'price' => 1_300_000,
        'kuota' => 30,
        'status' => 'terbit',
        'titik_jemput' => 'Terminal Jombor Jogja, Masjid Agung Klaten',
    ], $ubah));
}

/** Satu keberangkatan dengan tanggal relatif terhadap hari ini. */
function keberangkatanHari(TravelPackage $paket, int $hari): Keberangkatan
{
    return Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => now()->addDays($hari)->toDateString(),
        'tanggal_pulang' => now()->addDays($hari + 2)->toDateString(),
        'aktif' => true,
    ]);
}

/*
|--------------------------------------------------------------------------
| Tanggal yang sudah lewat
|--------------------------------------------------------------------------
*/

test('rombongan ditolak saat tanggalnya sudah lewat', function () {
    $paket = paketJemput();
    $lewat = keberangkatanHari($paket, -30);

    $jawab = $this->postJson('/api/v1/pendaftaran', [
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 4,
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $lewat->id,
    ], kepalaLewat())->assertStatus(422);

    // Tanggalnya DISEBUT: "tidak bisa" tanpa menyebut yang mana membuat admin
    // mencoba ulang tanggal yang sama, menyangka galatnya soal yang lain.
    expect($jawab->json('pesan'))
        ->toContain($lewat->rentang_tanggal)
        ->toContain('sudah lewat');
});

test('tanggal yang akan datang tetap diterima', function () {
    $paket = paketJemput();
    $nanti = keberangkatanHari($paket, 21);

    $this->postJson('/api/v1/pendaftaran', [
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 4,
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $nanti->id,
    ], kepalaLewat())->assertCreated();
});

test('trip yang berangkat HARI INI masih bisa diisi', function () {
    /*
     | Batasnya tengah malam, bukan jam keberangkatan. Rombongan yang
     | menyusul di hari H — keluarga yang tadi pagi memutuskan ikut, kursinya
     | masih kosong di bus — adalah pemesanan yang benar-benar terjadi, dan
     | menolaknya berarti uangnya diterima tanpa pernah tercatat.
     */
    $paket = paketJemput();
    $hariIni = keberangkatanHari($paket, 0);

    $this->postJson('/api/v1/pendaftaran', [
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 2,
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $hariIni->id,
    ], kepalaLewat())->assertCreated();
});

test('paket yang seluruh tanggalnya lewat tidak dipilihkan sendiri', function () {
    // Tanpa keberangkatan_id, paketnya memilihkan tanggal terdekat yang
    // tersedia — dan "tersedia" tidak boleh berarti "yang sudah pulang".
    $paket = paketJemput();
    keberangkatanHari($paket, -30);

    $jawab = $this->postJson('/api/v1/pendaftaran', [
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 4,
        'travel_package_id' => $paket->id,
    ], kepalaLewat())->assertCreated();

    expect($jawab->json('data.keberangkatan'))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Titik jemput paket di /rujukan
|--------------------------------------------------------------------------
*/

test('titik jemput paket ikut dikirim ke panel admin', function () {
    $paket = paketJemput();

    $satu = collect($this->getJson('/api/v1/rujukan', kepalaLewat())
        ->assertOk()->json('data.paket_wisata'))
        ->firstWhere('id', $paket->id);

    expect($satu['titik_jemput'])->toBe(['Terminal Jombor Jogja', 'Masjid Agung Klaten']);
});

test('paket tanpa titik jemput mengirim senarai kosong, bukan null', function () {
    /*
     | Bentuknya harus tetap senarai: lemon memutuskan memakai pemilih atau
     | kotak ketikan dengan membaca panjangnya, dan null membuatnya galat di
     | tengah render — halaman putih, bukan kotak ketikan.
     */
    $paket = paketJemput(['titik_jemput' => null]);

    $satu = collect($this->getJson('/api/v1/rujukan', kepalaLewat())
        ->assertOk()->json('data.paket_wisata'))
        ->firstWhere('id', $paket->id);

    expect($satu['titik_jemput'])->toBe([]);
});

test('titik jemput dipisah per tanda baca, bukan satu kalimat panjang', function () {
    // Admin menulisnya bebas: koma, titik koma, garis miring, atau baris
    // baru. Satu kalimat panjang di pemilih tidak bisa dipilih sebagiannya.
    $paket = paketJemput(['titik_jemput' => "Terminal Jombor\nMasjid Agung Klaten / Pom Prambanan"]);

    $satu = collect($this->getJson('/api/v1/rujukan', kepalaLewat())
        ->assertOk()->json('data.paket_wisata'))
        ->firstWhere('id', $paket->id);

    expect($satu['titik_jemput'])->toBe(['Terminal Jombor', 'Masjid Agung Klaten', 'Pom Prambanan']);
});
