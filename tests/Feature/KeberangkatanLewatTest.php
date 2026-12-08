<?php

use App\Models\OpenTrip\PendaftaranOpenTrip;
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

/*
|--------------------------------------------------------------------------
| Harga publik di /rujukan
|--------------------------------------------------------------------------
*/

test('harga paket ikut dikirim supaya lemon bisa menyebut angkanya', function () {
    /*
     | Open trip tidak dirundingkan: harganya sudah dipajang di website, dan
     | itulah yang ditagih. Tanpa angka ini, borang "daftarkan rombongan" di
     | lemon cuma punya tiga kotak uang kosong — undangan mengetik dari
     | ingatan, dan harga tahun lalu masuk tanpa satu pun galat.
     */
    $paket = paketJemput(['price' => 1_300_000, 'harga_modal' => 900_000]);

    $satu = collect($this->getJson('/api/v1/rujukan', kepalaLewat())
        ->assertOk()->json('data.paket_wisata'))
        ->firstWhere('id', $paket->id);

    expect($satu['harga'])->toBe(1_300_000)
        ->and($satu['harga_modal'])->toBe(900_000);
});

test('harga tanggal menang atas harga paket', function () {
    // Akhir pekan dan musim ramai dijual lebih mahal lewat harga di
    // keberangkatan, dan ITU yang dibekukan ke pendaftaran.
    $paket = paketJemput(['price' => 1_300_000, 'harga_modal' => 900_000]);

    $biasa = keberangkatanHari($paket, 14);
    $mahal = keberangkatanHari($paket, 21);
    $mahal->update(['price' => 1_650_000, 'harga_modal' => 1_050_000]);

    $daftar = collect(collect($this->getJson('/api/v1/rujukan', kepalaLewat())
        ->assertOk()->json('data.paket_wisata'))
        ->firstWhere('id', $paket->id)['keberangkatan'])
        ->keyBy('id');

    expect($daftar[$biasa->id]['harga'])->toBe(1_300_000)
        ->and($daftar[$biasa->id]['harga_modal'])->toBe(900_000)
        ->and($daftar[$mahal->id]['harga'])->toBe(1_650_000)
        ->and($daftar[$mahal->id]['harga_modal'])->toBe(1_050_000);
});

test('paket yang belum berharga mengirim nol apa adanya', function () {
    /*
     | Private trip & study tour memang belum berharga sampai RAB-nya
     | disusun, dan kolom price-nya NOT NULL — jadi "belum disetel" tersimpan
     | sebagai 0. Angkanya dikirim apa adanya; yang menafsirkannya adalah
     | lemon, supaya artinya diputuskan di satu tempat saja.
     */
    $paket = paketJemput(['price' => 0, 'harga_modal' => null, 'category' => 'private_trip']);
    $kb = keberangkatanHari($paket, 14);

    $satu = collect($this->getJson('/api/v1/rujukan', kepalaLewat())
        ->assertOk()->json('data.paket_wisata'))
        ->firstWhere('id', $paket->id);

    expect($satu['harga'])->toBe(0)
        ->and($satu['harga_modal'])->toBeNull()
        ->and(collect($satu['keberangkatan'])->firstWhere('id', $kb->id)['harga'])->toBe(0);
});

test('rombongan tanpa harga ditagih harga publik tanggalnya', function () {
    /*
     | Inti yang dijaga: admin TIDAK perlu mengetik harga untuk open trip.
     | Dikosongkan, yang dibekukan adalah harga tanggal itu — sama persis
     | dengan yang dibaca pelanggan di website.
     */
    $paket = paketJemput(['price' => 1_300_000]);
    $akhirPekan = keberangkatanHari($paket, 21);
    $akhirPekan->update(['price' => 1_650_000]);

    $kode = $this->postJson('/api/v1/pendaftaran', [
        'nama' => 'Bu Siti', 'whatsapp' => '081234567890', 'jumlah_peserta' => 4,
        'travel_package_id' => $paket->id,
        'keberangkatan_id' => $akhirPekan->id,
    ], kepalaLewat())->assertCreated()->json('data.kode');

    $pendaftaran = PendaftaranOpenTrip::where('kode', $kode)->firstOrFail();

    expect((int) $pendaftaran->harga_jual)->toBe(1_650_000);
});
