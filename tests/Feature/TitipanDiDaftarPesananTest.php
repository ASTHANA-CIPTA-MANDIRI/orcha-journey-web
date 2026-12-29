<?php

/*
| Titipan pemesan terlihat dari DAFTAR pesanan, bukan cuma dari detailnya.
|
| Tombol "Pakai titipan" berdiri di halaman detail sejak 27 Desember 2026,
| dan itu menyelesaikan separuh persoalan: ia bekerja untuk admin yang SUDAH
| membuka pesanan yang tepat. Yang tidak diselesaikannya adalah bagaimana
| admin tahu pesanan mana yang perlu dibuka.
|
| Tanpa penanda di daftar, satu-satunya cara adalah membuka semua pesanan
| satu per satu — yang berarti tidak ada yang melakukannya. Yang terjadi di
| meja kerja: pelanggan menyetor ulang penuh untuk trip berikutnya sementara
| titipannya menggantung, dan satu-satunya yang bisa mengingatkannya adalah
| admin yang kebetulan menangani waktu itu.
|
| Yang dijaga di sini: angkanya benar, nomor yang ditulis berbeda ejaan tetap
| ketemu, titipan yang sudah habis tidak ikut, kuncinya SELALU ada walau nol,
| dan daftar dua puluh baris tidak berarti dua puluh kueri.
*/

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use Illuminate\Support\Facades\DB;

function tdpKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-titipan-daftar');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-titipan-daftar', 'Accept' => 'application/json'];
}

function tdpPesanan(string $whatsapp, string $nama = 'Bu Eva'): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'nama' => $nama, 'whatsapp' => $whatsapp, 'jumlah_peserta' => 2,
        'harga_jual' => 1_000_000, 'total_harga' => 2_000_000,
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
    ]);
}

function tdpTitipan(string $whatsapp, int $nominal, array $ubah = []): SaldoPelanggan
{
    return SaldoPelanggan::create(array_merge([
        'whatsapp' => $whatsapp, 'nama' => 'Bu Eva', 'nominal' => $nominal,
        'asal_kode' => 'OT-2412-ABCDEF', 'dicatat_oleh' => 'admin uji',
    ], $ubah));
}

/** Satu baris daftar, dicari lewat kodenya. */
function tdpBaris(array $data, string $kode): array
{
    foreach ($data as $baris) {
        if (($baris['kode'] ?? null) === $kode) {
            return $baris;
        }
    }

    return [];
}

test('baris pesanan membawa titipan pemesannya, dengan angka yang dijumlahkan', function () {
    $eva = tdpPesanan('081234567890');
    tdpTitipan('081234567890', 300_000);
    tdpTitipan('081234567890', 450_000);

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');
    $baris = tdpBaris($data, $eva->kode);

    expect($baris['titipan']['nominal'])->toBe(750_000);
    expect($baris['titipan']['nominal_teks'])->toBe('Rp 750.000');
    expect($baris['titipan']['jumlah'])->toBe(2);
});

test('kuncinya SELALU ada, termasuk pada pemesan yang tidak punya titipan', function () {
    /*
     | Baris tanpa kunci `titipan` tidak bisa dibedakan layar dari baris yang
     | belum sempat dihitung — dan layar yang menerka akan menerka ke arah
     | "tidak ada", yaitu jawaban yang persis ingin dihindari fitur ini.
     */
    $eva = tdpPesanan('081234567890');

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');
    $baris = tdpBaris($data, $eva->kode);

    expect($baris)->toHaveKey('titipan');
    expect($baris['titipan']['nominal'])->toBe(0);
    expect($baris['titipan']['jumlah'])->toBe(0);
    expect($baris['titipan']['minta_kembali'])->toBeFalse();
});

test('nomor yang ditulis berbeda ejaan tetap ketemu', function () {
    /*
     | Orang yang sama menulis nomornya "0812-3456-7890" di satu pesanan dan
     | "+6281234567890" di pesanan berikutnya. Pencocokan mentah membuat
     | titipannya tidak pernah muncul di baris yang membutuhkannya — dan itu
     | sama saja dengan tidak ada penandanya sama sekali.
     */
    $eva = tdpPesanan('+62 812-3456-7890');
    tdpTitipan('081234567890', 300_000);

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');

    expect(tdpBaris($data, $eva->kode)['titipan']['nominal'])->toBe(300_000);
});

test('titipan yang sudah terpakai atau sudah dikembalikan TIDAK ikut dijumlahkan', function () {
    /*
     | Penjaga uang. Angka yang memuat titipan yang sudah habis membuat admin
     | menawarkan potongan yang tidak ada uangnya — lalu servernya menolak,
     | di depan pelanggan yang sudah diberi tahu.
     */
    $eva = tdpPesanan('081234567890');
    tdpTitipan('081234567890', 300_000);
    tdpTitipan('081234567890', 500_000, [
        'terpakai_pada' => now(), 'terpakai_kode' => 'OT-2411-LAMA',
    ]);
    tdpTitipan('081234567890', 700_000, [
        'dikembalikan_pada' => now(), 'dikembalikan_nominal' => 700_000,
        'dikembalikan_cara' => 'transfer',
    ]);

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');

    expect(tdpBaris($data, $eva->kode)['titipan']['nominal'])->toBe(300_000);
    expect(tdpBaris($data, $eva->kode)['titipan']['jumlah'])->toBe(1);
});

test('janji pengembalian ikut terbawa, supaya titipannya tidak ditawarkan begitu saja', function () {
    /*
     | Satu baris yang dijanjikan kembali sudah cukup untuk menandai seluruh
     | titipan orang ini. Menawarkannya sebagai "pakai saja" kepada orang
     | yang sudah dijanjikan uangnya balik berarti memakai uang yang sudah
     | punya tujuan lain — dan yang mengetahuinya belakangan pelanggannya.
     */
    $eva = tdpPesanan('081234567890');
    tdpTitipan('081234567890', 300_000);
    tdpTitipan('081234567890', 200_000, ['minta_kembali' => true]);

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');

    expect(tdpBaris($data, $eva->kode)['titipan']['minta_kembali'])->toBeTrue();
});

test('titipan orang lain tidak bocor ke baris yang bukan miliknya', function () {
    $eva = tdpPesanan('081234567890');
    $hari = tdpPesanan('081298765432', 'Pak Hari');
    tdpTitipan('081234567890', 300_000);

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');

    expect(tdpBaris($data, $eva->kode)['titipan']['nominal'])->toBe(300_000);
    expect(tdpBaris($data, $hari->kode)['titipan']['nominal'])->toBe(0);
});

test('daftar dua belas baris tidak berarti dua belas kueri titipan', function () {
    /*
     | Yang dijaga BUKAN kerapian, melainkan apakah fitur ini boleh ada.
     |
     | Jalan yang paling jelas — memanggil PakaiSaldo::ringkas() per baris —
     | menghitung TagihanPesanan untuk tiap pesanan, dan tagihan satu pesanan
     | menyentuh basis data sendiri. Di layar yang paling sering dibuka
     | sepanjang hari, itu berarti penanda ini dicabut orang dalam sebulan.
     |
     | Dihitung dengan MENGHITUNG kueri sungguhan, bukan dengan membaca
     | kodenya: kode yang terlihat berkelompok tetap bisa melahirkan kueri
     | per baris lewat relasi yang belum dimuat.
     */
    for ($i = 0; $i < 12; $i++) {
        $nomor = '08120000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
        tdpPesanan($nomor, 'Pemesan '.$i);
        tdpTitipan($nomor, 100_000 * ($i + 1));
    }

    $kepala = tdpKepala();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $this->getJson('/api/v1/pendaftaran?per_halaman=12', $kepala)->assertOk();

    $kueriTitipan = collect(DB::getQueryLog())
        ->filter(fn ($q) => str_contains($q['query'], 'tbl_saldo_pelanggan'))
        ->count();

    DB::disableQueryLog();

    // SATU, bukan dua belas. Angkanya ditulis apa adanya supaya pelanggaran
    // berikutnya kelihatan sebagai angka, bukan sebagai "agak lambat".
    expect($kueriTitipan)->toBe(1);
});

test('daftar penyewaan kendaraan mendapat penanda yang sama', function () {
    /*
     | Dua daftar, satu perlakuan. Penanda yang cuma ada di salah satunya
     | mengajari admin bahwa "tidak ada lencana" berarti "tidak punya
     | titipan" — kesimpulan yang benar di satu layar dan salah di layar
     | sebelahnya.
     */
    $mobil = Car::create([
        'name' => 'Avanza Titipan', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 500_000, 'harga_sopir' => 150_000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 7, 'is_available' => true,
    ]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name,
        'nama' => 'Bu Eva', 'whatsapp' => '081234567890',
        'transmisi' => 'Manual', 'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => '2027-01-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-13', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 1_500_000, 'total_tagihan' => 1_500_000,
    ]);

    tdpTitipan('081234567890', 400_000);

    $data = $this->getJson('/api/v1/penyewaan', tdpKepala())->assertOk()->json('data');

    expect(tdpBaris($data, $sewa->kode)['titipan']['nominal'])->toBe(400_000);
});

test('baris pesanan ikut membawa riwayat titipannya, dan angkanya MENUTUP', function () {
    /*
     | Lencana di daftar menyebut satu angka: yang masih bisa dipakai.
     | Pemilik proyek menghitung tangan baris-baris titipan orang yang sama
     | dan mendapat angka lain (29 Des 2026) — keduanya benar, tapi layar
     | tidak punya satu pun tempat untuk menjelaskan bedanya, jadi yang
     | menghitung tangan menyimpulkan layarnya salah.
     |
     | Angkanya ditata persis seperti data yang diperiksa waktu itu: satu
     | setoran utuh, satu setoran yang terpakai, dan sisa pemecahannya.
     */
    $eva = tdpPesanan('081234567890');

    tdpTitipan('081234567890', 3_400_000);
    tdpTitipan('081234567890', 3_225_000, [
        'terpakai_pada' => now()->subMonth(), 'terpakai_kode' => 'OT-1911-QQ55TT',
    ]);
    tdpTitipan('081234567890', 175_000);

    $baris = tdpBaris(
        $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data'),
        $eva->kode
    );

    $titipan = $baris['titipan'];

    expect($titipan['nominal'])->toBe(3_575_000);
    expect($titipan['terpakai'])->toBe(3_225_000);
    expect($titipan['dikembalikan'])->toBe(0);
    expect($titipan['pernah'])->toBe(6_800_000);
    expect($titipan['pernah_teks'])->toBe('Rp 6.800.000');

    // Inti penjaganya: ketiganya harus menutup, bukan sekadar ada. Angka
    // yang tidak bisa dijumlahkan sendiri lebih buruk daripada tidak ada
    // angka sama sekali — admin menghitung ulang, gagal, lalu berhenti
    // memercayai ketiganya.
    expect($titipan['pernah'])
        ->toBe($titipan['nominal'] + $titipan['terpakai'] + $titipan['dikembalikan']);
});

test('kunci riwayatnya ADA juga pada pemesan yang titipannya nol', function () {
    /*
     | Bentuk nol yang kuncinya lebih sedikit memaksa tiap pembacanya
     | memagari dua kali, dan yang lupa memagari baru ketahuan pada baris
     | yang kebetulan nol — baris yang paling banyak jumlahnya.
     */
    $eva = tdpPesanan('081234567890');

    $titipan = tdpBaris(
        $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data'),
        $eva->kode
    )['titipan'];

    expect($titipan)->toHaveKeys([
        'pernah', 'pernah_teks', 'terpakai', 'terpakai_teks',
        'dikembalikan', 'dikembalikan_teks',
    ]);
    expect($titipan['pernah'])->toBe(0);
    expect($titipan['terpakai'])->toBe(0);
});

test('pemesan yang titipannya SUDAH HABIS tetap menyebut berapa yang pernah masuk', function () {
    /*
     | Keadaan yang paling mudah salah: tidak ada lagi yang bisa dipakai,
     | tetapi uangnya pernah ada. Lencana memang tidak terbit (nominal nol),
     | dan itu benar — tetapi angkanya harus tetap terkirim, supaya layar
     | yang mau menjelaskan "titipannya sudah habis dipakai" bisa melakukannya
     | tanpa kueri sendiri.
     |
     | Dulu baris seperti ini TIDAK ADA di petanya sama sekali: kuerinya
     | memakai tersedia(), jadi orang yang titipannya habis tersaring
     | seluruhnya. Sesudah pagarnya pindah ke dalam CASE WHEN, barisnya ada
     | dengan sisa nol — dan itu data yang lebih banyak, bukan lebih sedikit.
     */
    $eva = tdpPesanan('081234567890');

    tdpTitipan('081234567890', 900_000, [
        'terpakai_pada' => now()->subWeek(), 'terpakai_kode' => 'OT-2512-AAAAAA',
    ]);

    $titipan = tdpBaris(
        $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data'),
        $eva->kode
    )['titipan'];

    expect($titipan['nominal'])->toBe(0);
    expect($titipan['jumlah'])->toBe(0);
    expect($titipan['minta_kembali'])->toBeFalse();
    expect($titipan['pernah'])->toBe(900_000);
    expect($titipan['terpakai'])->toBe(900_000);
});

test('uang yang DIKEMBALIKAN disebut terpisah dari yang dipakai', function () {
    /*
     | Dua jalan keluar yang artinya sangat berbeda: dipakai berarti uangnya
     | jadi pembayaran pesanan lain, dikembalikan berarti uangnya ditransfer
     | balik. Satu angka gabungan membuat admin tidak bisa menjawab "sudah
     | kami kirim balik belum?".
     */
    $eva = tdpPesanan('081234567890');

    tdpTitipan('081234567890', 200_000);
    tdpTitipan('081234567890', 800_000, [
        'dikembalikan_pada' => now()->subDays(3), 'dikembalikan_nominal' => 800_000,
        'dikembalikan_cara' => 'transfer', 'dikembalikan_ke' => 'BCA 123 a.n. Eva',
    ]);

    $titipan = tdpBaris(
        $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data'),
        $eva->kode
    )['titipan'];

    expect($titipan['nominal'])->toBe(200_000);
    expect($titipan['dikembalikan'])->toBe(800_000);
    expect($titipan['terpakai'])->toBe(0);
    expect($titipan['pernah'])->toBe(1_000_000);
});

test('riwayat orang lain tidak bocor ke baris yang bukan miliknya', function () {
    // Satu kueri yang mengelompokkan salah akan menempelkan angka yang sama
    // ke semua orang — dan angkanya kelihatan masuk akal, cuma terlalu
    // besar. Tidak ada yang curiga sampai ada yang menghitung tangan.
    $eva = tdpPesanan('081234567890', 'Bu Eva');
    $hari = tdpPesanan('082222222222', 'Pak Hari');

    tdpTitipan('081234567890', 100_000);
    tdpTitipan('081234567890', 400_000, [
        'terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-AAAAAA',
    ]);
    tdpTitipan('082222222222', 9_000_000, [
        'terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-BBBBBB',
    ]);

    $data = $this->getJson('/api/v1/pendaftaran', tdpKepala())->assertOk()->json('data');

    expect(tdpBaris($data, $eva->kode)['titipan']['pernah'])->toBe(500_000);
    expect(tdpBaris($data, $hari->kode)['titipan']['pernah'])->toBe(9_000_000);
});
