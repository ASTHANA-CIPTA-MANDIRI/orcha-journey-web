<?php

use App\Models\PaketWisata\TravelPackage;
use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabRealisasi;
use Illuminate\Support\Facades\DB;

/**
 * Tiga penanda di daftar RAB: jenis trip, keadaan jualan, keadaan rekap.
 *
 * Ketiganya menjawab pertanyaan yang sebelumnya hanya bisa dijawab dengan
 * membuka tiap RAB satu per satu:
 *
 *   1. Mana yang open trip, mana yang private — dan atas nama siapa.
 *   2. Mana yang BENAR-BENAR sudah dijual di halaman publik.
 *   3. Mana yang keuangannya belum direkap.
 *
 * Yang dijaga di sini terutama nomor 2 dan 3, karena keduanya punya jawaban
 * yang "hampir benar" dan sangat menggoda: punya travel_package_id dianggap
 * sudah dijual, dan koleksi hasil paginate dianggap mewakili seluruh tabel.
 * Keduanya memulangkan angka yang terbaca meyakinkan dan salah.
 */
function kepalaPenandaRab(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-penanda');

    return ['X-Orcha-Key' => 'kunci-uji-penanda', 'Accept' => 'application/json'];
}

function rabPenanda(array $ubah = []): Rab
{
    return Rab::create(array_merge([
        'judul' => 'Private Trip Dieng',
        'nama_pelanggan' => 'Pak Hendra',
        'provinsi' => 'Jawa Tengah',
        'jenis' => 'private',
        'tanggal_mulai' => '2026-11-01',
        'jumlah_hari' => 3,
        'jumlah_malam' => 2,
        'jumlah_peserta' => 11,
        'margin_jenis' => 'persen',
        'margin_nilai' => 10,
        'status' => 'selesai',
    ], $ubah))->fresh();
}

function biayaPenanda(Rab $rab, string $nama, ?int $tagihan = null): RabBiaya
{
    $b = RabBiaya::create([
        'rab_id' => $rab->id,
        'kategori' => 'akomodasi',
        'nama' => $nama,
        'satuan' => 'rombongan',
        'harga_satuan' => 1_000_000,
        'jumlah' => 1,
        'urutan' => 1,
    ]);

    if ($tagihan !== null) {
        RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => $tagihan]);
    }

    return $b;
}

/** Satu baris daftar, dicari menurut kodenya. */
function barisPenanda($uji, string $kode, array $saringan = []): array
{
    $data = $uji->getJson('/api/v1/rab?'.http_build_query($saringan + ['per_halaman' => 100]), kepalaPenandaRab())
        ->assertOk()->json('data');

    return collect($data)->firstWhere('kode', $kode) ?? [];
}

/* ==================== 1. JENIS & ATAS NAMA SIAPA ==================== */

test('jenis trip dan nama pelanggannya dibawa apa adanya, bukan ditebak dari judul', function () {
    /*
     | Judulnya SENGAJA dibuat berselisih dengan jenisnya.
     |
     | Tulisan "Open Trip" / "Private Trip" yang terbaca admin di daftar
     | selama ini adalah judul yang diketik tangan, sementara saringan jenis
     | memakai kolom `jenis`. Dua sumber untuk satu hal: sekali ada yang
     | mengetik judul yang keliru, daftarnya berbohong tanpa galat apa pun
     | dan hasil saringannya jadi tidak masuk akal.
     |
     | Yang dipulangkan API harus kolomnya, supaya layar punya sumber yang
     | tidak bisa diketik salah.
     */
    $rab = rabPenanda(['judul' => 'Open Trip Bromo', 'jenis' => 'private', 'nama_pelanggan' => 'Bu Eva']);

    $baris = barisPenanda($this, $rab->kode);

    expect($baris['jenis'])->toBe('private')
        ->and($baris['jenis_label'])->toBe('Private Trip')
        ->and($baris['nama_pelanggan'])->toBe('Bu Eva', 'private trip jalan atas nama seseorang');
});

test('open trip tetap punya nama pelanggan, dan bunyinya Umum', function () {
    // Kolomnya tidak boleh kosong — baris tanpa nama di daftar terbaca
    // seperti data yang hilang, bukan seperti trip yang memang milik umum.
    $rab = rabPenanda(['jenis' => 'open', 'nama_pelanggan' => 'Umum']);

    expect(barisPenanda($this, $rab->kode)['nama_pelanggan'])->toBe('Umum');
});

/* ==================== 2. SUDAH DIJUAL DI PUBLIK? ==================== */

test('paket draf tidak terbaca sudah dijual, walau RAB-nya punya travel_package_id', function () {
    /*
     | Keadaan ini NYATA, bukan karangan: RAB-2611-MZBF di produksi adalah
     | private trip yang punya paket berstatus draf. Paketnya cuma wadah
     | supaya pendaftarannya punya tempat bergantung — bukan barang yang
     | dipajang di halaman publik.
     |
     | Itu sebabnya "punya travel_package_id" adalah patokan yang salah.
     | Memakainya membuat trip ini masuk hitungan "sudah dijual", dan
     | menghitung penjualan yang tidak pernah ada.
     */
    $draf = TravelPackage::create(['name' => 'Wadah Pendaftaran', 'category' => 'private_trip', 'price' => 0, 'status' => 'draf']);
    $terbit = TravelPackage::create(['name' => 'Open Trip Bromo', 'category' => 'open_trip', 'price' => 500_000, 'status' => 'terbit']);

    $wadah = rabPenanda(['judul' => 'Private Dieng', 'travel_package_id' => $draf->id]);
    $jualan = rabPenanda(['judul' => 'Open Bromo', 'jenis' => 'open', 'nama_pelanggan' => 'Umum', 'travel_package_id' => $terbit->id]);
    $tanpa = rabPenanda(['judul' => 'Belum jadi paket']);

    expect(barisPenanda($this, $wadah->kode)['paket']['tayang'])->toBeFalse()
        ->and(barisPenanda($this, $wadah->kode)['paket']['status'])->toBe('draf')
        ->and(barisPenanda($this, $jualan->kode)['paket']['tayang'])->toBeTrue()
        ->and(barisPenanda($this, $tanpa->kode)['paket'])->toBeNull();
});

test('saringan jualan memisahkan tayang, draf, dan belum jadi paket', function () {
    $draf = TravelPackage::create(['name' => 'Wadah', 'category' => 'private_trip', 'price' => 0, 'status' => 'draf']);
    $terbit = TravelPackage::create(['name' => 'Dipajang', 'category' => 'open_trip', 'price' => 500_000, 'status' => 'terbit']);

    $wadah = rabPenanda(['judul' => 'Wadah', 'travel_package_id' => $draf->id]);
    $jualan = rabPenanda(['judul' => 'Dipajang', 'travel_package_id' => $terbit->id]);
    $tanpa = rabPenanda(['judul' => 'Tanpa paket']);

    $kode = fn (string $jualan) => collect(
        $this->getJson('/api/v1/rab?jualan='.$jualan.'&per_halaman=100', kepalaPenandaRab())->assertOk()->json('data')
    )->pluck('kode')->all();

    expect($kode('tayang'))->toBe([$jualan->kode])
        ->and($kode('draf'))->toBe([$wadah->kode])
        ->and($kode('belum'))->toBe([$tanpa->kode]);
});

/* ==================== 3. BELUM DIREKAP KEUANGANNYA ==================== */

test('keadaan rekap dipulangkan berikut angkanya, bukan cuma kata', function () {
    $rab = rabPenanda();
    biayaPenanda($rab, 'Hotel', 900_000);
    biayaPenanda($rab, 'Bus', 2_000_000);
    biayaPenanda($rab, 'Tiket masuk');

    $rekap = barisPenanda($this, $rab->kode)['rekap'];

    // "2 dari 3" menentukan apakah pekerjaannya dikerjakan sekarang atau
    // nanti; kata "sebagian" sendirian tidak memberi tahu apa-apa.
    expect($rekap['jumlah_biaya'])->toBe(3)
        ->and($rekap['sudah_direkap'])->toBe(2)
        ->and($rekap['keadaan'])->toBe('sebagian')
        ->and($rekap['perlu'])->toBeTrue();
});

test('tagihan nol terhitung sudah direkap, tagihan kosong tidak', function () {
    /*
     | Destinasi yang ternyata gratis punya rekap dengan tagihan 0 — itu
     | angka yang sah dan sudah diperiksa orang. Yang belum diperiksa sama
     | sekali tidak punya baris rekap. Menyamakan keduanya menghilangkan
     | baris yang terlupa dari daftar ini, dan itu persisnya baris yang
     | dicari.
     */
    $gratis = rabPenanda(['judul' => 'Semua gratis']);
    biayaPenanda($gratis, 'Pantai tanpa retribusi', 0);

    $belum = rabPenanda(['judul' => 'Belum diperiksa']);
    biayaPenanda($belum, 'Pantai tanpa retribusi');

    expect(barisPenanda($this, $gratis->kode)['rekap']['keadaan'])->toBe('lengkap')
        ->and(barisPenanda($this, $belum->kode)['rekap']['keadaan'])->toBe('belum');
});

test('RAB tanpa satu pun baris biaya tidak terbaca rekapnya lengkap', function () {
    // Rekap kosong yang terbaca "lengkap" adalah kabar baik palsu — dan
    // kabar baik palsu dipercaya justru karena menyenangkan.
    $rab = rabPenanda();

    $rekap = barisPenanda($this, $rab->kode)['rekap'];

    expect($rekap['keadaan'])->toBe('tanpa_biaya')
        ->and($rekap['jumlah_biaya'])->toBe(0);
});

test('draf dan penawaran yang baru dikirim tidak dituntut rekapnya', function () {
    // Menandai semua baris "belum direkap" sama dengan tidak menandai apa
    // pun: peringatan yang menyala di mana-mana berhenti dibaca.
    foreach (['draf', 'dikirim', 'batal'] as $status) {
        $rab = rabPenanda(['status' => $status]);
        expect(barisPenanda($this, $rab->kode)['rekap']['perlu'])->toBeFalse($status.' belum punya apa pun untuk direkap');
    }

    foreach (['disetujui', 'selesai'] as $status) {
        $rab = rabPenanda(['status' => $status]);
        expect(barisPenanda($this, $rab->kode)['rekap']['perlu'])->toBeTrue($status.': uangnya sudah bergerak');
    }
});

test('saringan rekap memisahkan belum, sebagian, dan lengkap', function () {
    $belum = rabPenanda(['judul' => 'Belum']);
    biayaPenanda($belum, 'Hotel');

    $sebagian = rabPenanda(['judul' => 'Sebagian']);
    biayaPenanda($sebagian, 'Hotel', 900_000);
    biayaPenanda($sebagian, 'Bus');

    $lengkap = rabPenanda(['judul' => 'Lengkap']);
    biayaPenanda($lengkap, 'Hotel', 900_000);

    $kosong = rabPenanda(['judul' => 'Tanpa biaya']);

    $kode = fn (string $rekap) => collect(
        $this->getJson('/api/v1/rab?rekap='.$rekap.'&per_halaman=100', kepalaPenandaRab())->assertOk()->json('data')
    )->pluck('kode')->all();

    // RAB tanpa biaya ikut "belum": tidak ada satu pun barisnya yang direkap.
    expect($kode('belum'))->toHaveCount(2)
        ->and($kode('belum'))->toContain($belum->kode, $kosong->kode)
        ->and($kode('sebagian'))->toBe([$sebagian->kode])
        // ...dan TIDAK ikut "lengkap", walau ia lolos "tidak ada yang kosong".
        ->and($kode('lengkap'))->toBe([$lengkap->kode]);
});

test('saringan rekap bekerja di basis data, bukan pada halaman yang terlihat', function () {
    /*
     | Jebakan yang paling mudah dibuat: menyaring koleksi hasil paginate.
     | Itu hanya memeriksa baris yang kebetulan terbawa — halaman pertama
     | memulangkan "tidak ada yang belum direkap" sementara halaman tiga
     | penuh dengannya, dan tidak ada apa pun yang menandai selisihnya.
     |
     | Dua belas RAB sudah lengkap, satu belum, dan yang belum itu PALING
     | LAMA — jadi ia ada di halaman terakhir, bukan yang pertama.
     */
    for ($i = 0; $i < 12; $i++) {
        $r = rabPenanda(['judul' => 'Lengkap '.$i]);
        biayaPenanda($r, 'Hotel', 900_000);
    }

    $terlupa = Rab::orderBy('id')->first();
    $terlupa->biaya->first()->realisasi->delete();

    $hasil = $this->getJson('/api/v1/rab?rekap=belum&per_halaman=10', kepalaPenandaRab())->assertOk();

    expect($hasil->json('data'))->toHaveCount(1)
        ->and($hasil->json('data.0.kode'))->toBe($terlupa->kode)
        ->and($hasil->json('meta.total'))->toBe(1);
});

test('angka ringkasan belum direkap dihitung dari seluruh tabel', function () {
    // Yang terlupa selalu yang paling lama menggantung — dan justru itu yang
    // tidak pernah ada di halaman pertama. Angkanya harus dari seluruh tabel.
    $a = rabPenanda(['judul' => 'Menggantung A']);
    biayaPenanda($a, 'Hotel');

    $b = rabPenanda(['judul' => 'Menggantung B', 'status' => 'disetujui']);
    biayaPenanda($b, 'Bus', 2_000_000);
    biayaPenanda($b, 'Hotel');

    $c = rabPenanda(['judul' => 'Sudah beres']);
    biayaPenanda($c, 'Hotel', 900_000);

    // Draf tidak dihitung walau tidak punya rekap sama sekali.
    rabPenanda(['judul' => 'Masih draf', 'status' => 'draf']);

    $meta = $this->getJson('/api/v1/rab?per_halaman=2', kepalaPenandaRab())->assertOk()->json('meta.ringkas');

    expect($meta['belum_direkap'])->toBe(2);
});

/* ==================== HARGA MEMBACANYA ==================== */

test('penanda paket dan rekap tidak menambah kueri per baris', function () {
    /*
     | Penanda yang dibaca per baris adalah tempat lahir N+1 yang paling
     | gampang. Keduanya pernah begitu, dan keduanya diperbaiki bersama
     | penanda ini:
     |
     | - Paketnya diambil lewat TravelPackage::find() di dalam kepala() —
     |   satu query untuk setiap RAB yang punya paket.
     | - sedang_tayang bertanya keberangkatanTersedia()->exists() untuk paket
     |   yang kolom tanggal_berangkat-nya sudah lewat dan belum punya
     |   keberangkatan. Keadaan itu BUKAN langka: kolomnya peninggalan yang
     |   tidak diselaraskan, dan RAB yang dijadikan pendaftaran menuliskan
     |   tanggal mulai trip ke sana — begitu tripnya lewat, setiap baris
     |   daftar menambah satu query.
     |
     | Yang dihitung hanya kueri ke tabel yang DIBACA PENANDA INI. Jumlah
     | kueri seluruh halaman masih tumbuh per baris — itinerary, hari libur,
     | dan musim harga dibaca ulang untuk setiap RAB di dalam
     | HitungRab::ringkas(). Itu N+1 lain yang sudah ada sejak sebelum
     | penanda ini dan tidak disentuh di sini; menghitungnya di penjaga ini
     | hanya membuat penjaganya merah karena hal yang tidak dijaganya.
     */
    $tabel = ['tbl_travel_package', 'tbl_paket_keberangkatan', 'tbl_rab_realisasi', 'tbl_rab_biaya'];

    $hitung = function (int $n) use ($tabel) {
        /*
         | Paketnya sengaja dibuat berkolom tanggal yang SUDAH LEWAT dan
         | tanpa keberangkatan — persis keadaan yang dulu memicu satu query
         | per baris. Tanpa ini penjaganya hijau pada data yang kebetulan
         | tidak memicunya.
         */
        $paket = TravelPackage::create([
            'name' => 'Paket '.$n, 'category' => 'open_trip', 'price' => 1,
            'status' => 'terbit', 'tanggal_berangkat' => now()->subMonth()->toDateString(),
        ]);

        for ($i = 0; $i < $n; $i++) {
            $r = rabPenanda(['judul' => 'Trip '.$i, 'travel_package_id' => $paket->id]);
            biayaPenanda($r, 'Hotel', 900_000);
            biayaPenanda($r, 'Bus');
        }

        $kueri = [];
        DB::listen(function ($q) use (&$kueri, $tabel) {
            foreach ($tabel as $t) {
                if (str_contains($q->sql, $t)) {
                    $kueri[] = $q->sql;

                    return;
                }
            }
        });

        $this->getJson('/api/v1/rab?per_halaman=100', kepalaPenandaRab())->assertOk();

        return $kueri;
    };

    $dua = $hitung(2);
    Rab::query()->delete();
    TravelPackage::query()->delete();
    $sepuluh = $hitung(10);

    expect($dua)->not->toBeEmpty('tidak ada kueri yang tertangkap — penjaganya tidak menjaga apa pun');

    expect(count($sepuluh))->toBe(count($dua),
        '2 baris = '.count($dua).' kueri, 10 baris = '.count($sepuluh)
        ." kueri. Ada yang dikerjakan per baris:\n".implode("\n", $sepuluh));
});
