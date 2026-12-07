<?php

use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabPemasukan;
use App\Models\Rab\RabRealisasi;
use App\Models\Rab\RabRealisasiBayar;
use App\Support\Rab\RekapRab;
use Illuminate\Support\Facades\DB;

/**
 * Daftar RAB menyebut uang NYATA, bukan cuma rencana.
 *
 * Sebelum ini daftar hanya bisa bicara soal rencana — harga dan untung
 * menurut margin. "Trip bulan lalu jadinya untung berapa?" tidak terjawab di
 * mana pun kecuali dengan membuka layar rekap tiap trip satu per satu.
 *
 * Yang dijaga di sini terutama DUA hal yang jawabannya "hampir benar" dan
 * sangat menggoda:
 *
 *   1. Trip yang belum direkap tetap punya tagihan (sebesar RAB-nya) dan
 *      untung nyata yang sama dengan rencana. Angka lengkap yang terbaca
 *      sebagai fakta, padahal belum satu invoice pun masuk — karena itu
 *      'ada' harus mati di sana.
 *   2. Ringkasannya dihitung dari SELURUH trip yang uangnya bergerak, bukan
 *      dari halaman yang sedang tersaring. Ringkasan yang ikut mengecil saat
 *      orang mengetik di kotak cari berhenti jadi angka perusahaan.
 */
function kepalaUangRab(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-uang');

    return ['X-Orcha-Key' => 'kunci-uji-uang', 'Accept' => 'application/json'];
}

function rabUang(array $ubah = []): Rab
{
    return Rab::create(array_merge([
        'judul' => 'Private Trip Dieng',
        'nama_pelanggan' => 'Pak Hendra',
        'provinsi' => 'Jawa Tengah',
        'jenis' => 'private',
        'tanggal_mulai' => '2026-11-01',
        'jumlah_hari' => 3,
        'jumlah_malam' => 2,
        'jumlah_peserta' => 10,
        'margin_jenis' => 'persen',
        'margin_nilai' => 10,
        'status' => 'selesai',
    ], $ubah))->fresh();
}

function biayaUang(Rab $rab, string $nama, int $harga): RabBiaya
{
    return RabBiaya::create([
        'rab_id' => $rab->id,
        'kategori' => 'akomodasi',
        'nama' => $nama,
        'satuan' => 'rombongan',
        'harga_satuan' => $harga,
        'jumlah' => 1,
        'urutan' => 1,
    ]);
}

/** Satu baris daftar RAB, dicari menurut kodenya. */
function barisUang(Rab $rab, array $saringan = []): array
{
    $data = test()->getJson('/api/v1/rab?'.http_build_query($saringan + ['per_halaman' => 100]), kepalaUangRab())
        ->assertOk()
        ->json('data');

    return collect($data)->firstWhere('kode', $rab->fresh()->kode) ?? [];
}

/* ====================== ANGKA PER BARIS ====================== */

it('menyebut untung nyata tiap baris, dan angkanya sama dengan layar rekapnya', function () {
    $rab = rabUang();
    $b = biayaUang($rab, 'Hotel Fave', 8_000_000);

    // Tagihan turun jadi 7jt (cashback), baru dibayar 5jt.
    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 5_000_000]);

    $layarRekap = RekapRab::untuk($rab->fresh());
    $uang = barisUang($rab)['uang'];

    expect($uang['ada'])->toBeTrue();
    expect($uang['untung_nyata'])->toBe($layarRekap['untung_nyata'], 'satu sumber angka dengan layar rekap');
    expect($uang['tagihan'])->toBe(7_000_000);
    expect($uang['dibayar'])->toBe(5_000_000);
    expect($uang['kurang_bayar'])->toBe(2_000_000);
    expect($uang['hemat'])->toBe(1_000_000, 'cashback 1jt tetap terbaca hemat, bukan kurang bayar');
    expect($uang['untung_rencana'])->toBe($layarRekap['untung_rencana']);
});

it('tidak mengaku punya angka nyata saat tagihannya belum satu pun masuk', function () {
    $rab = rabUang();
    biayaUang($rab, 'Hotel Fave', 8_000_000);

    $uang = barisUang($rab)['uang'];

    /*
     | Angkanya tetap ada — tagihan dianggap sebesar RAB supaya rekap yang
     | baru separuh tidak melonjak. Yang harus mati justru penandanya, sebab
     | itulah satu-satunya yang membedakan "untung nyata 800rb" dari
     | "belum ada yang nyata".
     */
    expect($uang['ada'])->toBeFalse();
    expect($uang['sudah_direkap'])->toBe(0);
    expect($uang['jumlah_baris'])->toBe(1);
    expect($uang['tagihan'])->toBe(8_000_000, 'ditebak sebesar RAB, bukan nol');
});

it('menghitung fee sebagai pemasukan, tanpa menurunkan tagihan vendornya', function () {
    $rab = rabUang();
    $b = biayaUang($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 8_000_000]);

    RabPemasukan::create([
        'rab_id' => $rab->id,
        'nama' => 'Fee booking hotel',
        'nominal' => 350_000,
        'tanggal' => '2026-11-05',
    ]);

    $uang = barisUang($rab)['uang'];

    expect($uang['pemasukan_total'])->toBe(350_000);
    expect($uang['tagihan'])->toBe(8_000_000, 'fee tidak mengurangi tagihan vendor');
    expect($uang['untung_nyata'])->toBe($uang['harga_jual'] + 350_000 - 8_000_000);
});

/* ====================== RINGKASAN SELURUH TRIP ====================== */

it('menjumlahkan seluruh trip yang uangnya sudah bergerak', function () {
    foreach ([6_000_000, 4_000_000] as $i => $harga) {
        $rab = rabUang(['judul' => 'Trip '.$i]);
        $b = biayaUang($rab, 'Hotel', $harga);
        $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => $harga]);
        RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => $harga]);
    }

    $uang = test()->getJson('/api/v1/rab?per_halaman=1', kepalaUangRab())
        ->assertOk()
        ->json('meta.ringkas.uang');

    expect($uang['jumlah_trip'])->toBe(2);
    expect($uang['trip_lengkap'])->toBe(2);
    expect($uang['tagihan'])->toBe(10_000_000, 'kedua trip dijumlah, bukan cuma yang terlihat di halaman');
    expect($uang['dibayar'])->toBe(10_000_000);
    expect($uang['kurang_bayar'])->toBe(0);
});

it('ringkasannya tidak ikut mengecil saat daftarnya disaring', function () {
    $a = rabUang(['judul' => 'Trip Dieng']);
    $ba = biayaUang($a, 'Hotel', 6_000_000);
    RabRealisasi::create(['rab_biaya_id' => $ba->id, 'tagihan' => 6_000_000]);

    $b = rabUang(['judul' => 'Trip Bromo']);
    $bb = biayaUang($b, 'Hotel', 4_000_000);
    RabRealisasi::create(['rab_biaya_id' => $bb->id, 'tagihan' => 4_000_000]);

    $hasil = test()->getJson('/api/v1/rab?cari=Bromo&per_halaman=100', kepalaUangRab())->assertOk();

    expect($hasil->json('data'))->toHaveCount(1, 'saringannya memang bekerja');
    expect($hasil->json('meta.ringkas.uang.tagihan'))->toBe(10_000_000, 'ringkasannya tetap seluruh perusahaan');
});

it('tidak menjumlahkan draf dan penawaran yang baru dikirim', function () {
    foreach (['draf', 'dikirim', 'batal'] as $status) {
        $rab = rabUang(['status' => $status]);
        $biaya = biayaUang($rab, 'Hotel', 5_000_000);
        RabRealisasi::create(['rab_biaya_id' => $biaya->id, 'tagihan' => 5_000_000]);
    }

    $uang = test()->getJson('/api/v1/rab?per_halaman=100', kepalaUangRab())
        ->assertOk()
        ->json('meta.ringkas.uang');

    expect($uang['jumlah_trip'])->toBe(0);
    expect($uang['tagihan'])->toBe(0, 'untung RENCANA tidak boleh menyusup ke angka yang mengaku nyata');
});

/* ====================== KECEPATAN ====================== */

it('tidak menambah query per baris saat daftarnya memanjang', function () {
    /*
     | Yang dijaga: untung nyata butuh pembayaran dan pemasukan tiap trip.
     | Keduanya relasi, dan tanpa ikut dimuat di index() tiap baris daftar
     | menambah dua query sendiri — pada dua puluh baris itu empat puluh
     | query untuk satu kolom, dan halaman daftar adalah halaman yang paling
     | sering dibuka.
     |
     | Dibandingkan satu baris lawan empat baris: ambang query yang dipatok
     | angka tetap akan basi tiap kali ada satu query baru di tempat lain.
     */
    $hitung = function (int $jumlah) {
        Rab::query()->delete();

        for ($i = 0; $i < $jumlah; $i++) {
            $rab = rabUang(['judul' => 'Trip '.$i]);
            $b = biayaUang($rab, 'Hotel', 5_000_000);
            $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 5_000_000]);
            RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 1_000_000]);
            RabPemasukan::create(['rab_id' => $rab->id, 'nama' => 'Fee', 'nominal' => 100_000, 'tanggal' => '2026-11-05']);
        }

        /*
         | Dipanaskan dulu sekali, baru dihitung.
         |
         | Hari libur dan musim harga dibaca sekali per permintaan lalu
         | diingat di wadah — dan di dalam satu uji wadahnya tidak dibuat
         | ulang antar permintaan. Tanpa pemanasan ini, permintaan PERTAMA
         | selalu dua query lebih banyak daripada berikutnya, dan ukuran
         | "bertambah per baris" jadi mengukur pemanasan, bukan baris.
         */
        test()->getJson('/api/v1/rab?per_halaman=100', kepalaUangRab())->assertOk();

        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });

        test()->getJson('/api/v1/rab?per_halaman=100', kepalaUangRab())->assertOk();

        return $n;
    };

    $satu = $hitung(1);
    $empat = $hitung(4);

    expect($empat)->toBe($satu, "query tidak boleh bertambah per baris (1 baris: {$satu}, 4 baris: {$empat})");
});
