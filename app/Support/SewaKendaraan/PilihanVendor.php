<?php

namespace App\Support\SewaKendaraan;

use App\Models\SewaKendaraan\HargaVendorSewa;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use Illuminate\Support\Collection;

/**
 * Vendor mana saja yang bisa memasok unit pesanan ini, dan untungnya berapa.
 *
 * Permintaan pemilik proyek 22 Des 2026: "misal ada cust sewa Xpander
 * Ultimate. Di vendor A tidak ada Xpander tapi vendor B dan C ada Xpander,
 * maka ditampilkan langsung vendor B dan C serta harga dari vendornya berapa,
 * supaya langsung kelihatan yang harus kita bayar ke vendor dan untungnya
 * berapa. Nantinya admin tinggal pilih mau vendor B atau C."
 *
 * Yang digantikannya: kartu Vendor & Modal yang kosong, dengan satu tombol
 * "Tanya vendor" yang menuntut admin SUDAH TAHU siapa yang punya unitnya.
 * Pengetahuan itu hidup di kepala satu-dua orang, dan admin baru menelepon
 * berurutan dari atas daftar.
 *
 * DUA SUMBER, dan bedanya dinyatakan terang karena yang satu boleh dipakai
 * memutuskan dan yang satu tidak:
 *
 *   TERDAFTAR — harga yang dicatat di tbl_harga_vendor_sewa untuk unit ini.
 *   Satuannya sama dengan satuan pesanan, jadi modal dan untungnya dihitung
 *   penuh dan boleh dipercaya.
 *
 *   RIWAYAT — vendor yang PERNAH memasok unit yang sama di pesanan lain.
 *   Angkanya ditampilkan apa adanya berikut durasi dan tanggalnya, dan
 *   untungnya SENGAJA TIDAK DIHITUNG. Modal Rp 600.000 untuk sewa 2 hari
 *   tidak bisa dipakai menghitung untung sewa 5 hari tanpa membagi dan
 *   mengali — dan pembagian karangan seperti itu masuk ke angka untung yang
 *   dibaca sebagai fakta, lalu dipakai memilih vendor. Yang ditawarkan di
 *   situ nomor teleponnya, bukan hitungannya.
 *
 * TIDAK MEMILIHKAN. Vendor termurah lebih dulu, tetapi yang dipilih tetap
 * admin: harga bukan satu-satunya yang menentukan — unit yang lebih baru,
 * sopir yang sudah dikenal, dan vendor yang membalas cepat tidak punya kolom
 * di tabel mana pun.
 */
class PilihanVendor
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function untuk(?PenyewaanKendaraan $sewa): array
    {
        if (! $sewa || ! $sewa->car_id) {
            return [];
        }

        $terdaftar = self::terdaftar($sewa);

        /*
         | Vendor yang sudah punya baris harga TIDAK diulang dari riwayat.
         | Dua baris untuk vendor yang sama — satu berangka penuh, satu cuma
         | kenangan — membuat admin memilih yang salah separuh waktu, dan
         | tidak ada di layar yang menjelaskan kenapa vendor itu muncul dua
         | kali.
         */
        $riwayat = self::riwayat($sewa, $terdaftar->pluck('vendor_id')->all());

        /*
         | Jawaban yang sudah didapat untuk pesanan INI ditempelkan ke
         | barisnya. Tanpa itu admin menelepon ulang vendor yang kemarin sudah
         | bilang tidak punya unit — persis cacat yang melahirkan tabel
         | penawaran, cuma pindah layar.
         */
        $jawaban = $sewa->penawaran->keyBy('vendor_id');

        return $terdaftar->concat($riwayat)
            ->map(function (array $baris) use ($jawaban) {
                $p = $jawaban->get($baris['vendor_id']);

                return $baris + [
                    'sudah_ditanya' => $p?->jawaban,
                    'sudah_ditanya_label' => $p?->jawaban_label,
                    'harga_ditawarkan' => $p?->harga,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Vendor yang harganya sudah dicatat untuk unit ini.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function terdaftar(PenyewaanKendaraan $sewa): Collection
    {
        $satuan = (string) $sewa->satuan;
        $durasi = (int) $sewa->durasi;
        $sopir = (bool) $sewa->dengan_sopir;
        $luarKota = (bool) $sewa->luar_kota;

        return HargaVendorSewa::query()
            ->aktif()
            ->where('car_id', $sewa->car_id)
            ->with(['vendor', 'unit'])
            // Vendor yang dimatikan tidak ikut: ia tidak bisa dipilih, dan
            // baris yang tidak bisa dipilih hanya memanjangkan daftar.
            ->whereHas('vendor', fn ($q) => $q->where('aktif', true))
            ->get()
            ->map(function (HargaVendorSewa $h) use ($sewa, $satuan, $durasi, $sopir, $luarKota) {
                $rincian = $h->rincianModal($satuan, $durasi, $sopir, $luarKota);
                $modal = $rincian === [] ? null : (int) array_sum(array_column($rincian, 'jumlah'));

                return [
                    'vendor_id' => (int) $h->vendor_sewa_id,
                    'nama' => $h->vendor?->nama ?? 'Vendor terhapus',
                    'kontak' => $h->vendor?->kontak,
                    'provinsi' => $h->vendor?->provinsi,
                    'sumber' => 'terdaftar',
                    'harga_id' => (int) $h->id,
                    /*
                     | null berarti vendornya tidak melayani satuan yang
                     | dipesan — Xpander-nya ada, tapi ia tidak menyewakan
                     | per jam. Barisnya tetap ditampilkan karena nomornya
                     | tetap berguna; yang hilang cuma angkanya.
                     */
                    'modal' => $modal,
                    'rincian_modal' => $rincian,
                    'untung' => $sewa->untungDari($modal),
                    'margin_persen' => $sewa->marginDari($modal),
                    'catatan' => $h->catatan,
                    'berlaku_sejak' => $h->berlaku_sejak?->toDateString(),
                ];
            })
            /*
             | Termurah lebih dulu, dan yang tanpa angka di belakang semuanya.
             | Yang tanpa angka bukan "paling murah" — ia belum diketahui, dan
             | nol di urutan pertama terbaca sebagai penawaran terbaik.
             */
            ->sortBy(fn (array $b) => [$b['modal'] === null ? 1 : 0, $b['modal'] ?? 0])
            ->values();
    }

    /**
     * Vendor yang pernah memasok unit ini di pesanan lain.
     *
     * @param  array<int, int>  $kecuali
     * @return Collection<int, array<string, mixed>>
     */
    private static function riwayat(PenyewaanKendaraan $sewa, array $kecuali): Collection
    {
        return PenyewaanKendaraan::query()
            ->where('car_id', $sewa->car_id)
            ->whereKeyNot($sewa->getKey())
            ->whereNotNull('vendor_id')
            ->whereNotNull('modal')
            // Pesanan batal tidak dihitung: harganya sering harga yang justru
            // membuatnya batal, dan vendor yang membatalkan bukan vendor yang
            // ingin direkomendasikan lebih dulu.
            ->where('status', '!=', 'batal')
            ->whereNotIn('vendor_id', $kecuali)
            ->with('vendor')
            ->orderByDesc('tanggal_mulai')
            ->get()
            ->groupBy('vendor_id')
            ->map(function (Collection $pesanan, $vendorId) {
                /** @var PenyewaanKendaraan $terakhir */
                $terakhir = $pesanan->first();

                return [
                    'vendor_id' => (int) $vendorId,
                    'nama' => $terakhir->vendor?->nama ?? 'Vendor terhapus',
                    'kontak' => $terakhir->vendor?->kontak,
                    'provinsi' => $terakhir->vendor?->provinsi,
                    'sumber' => 'riwayat',
                    'harga_id' => null,
                    /*
                     | Modal dan untung SENGAJA null, walaupun angkanya ada di
                     | modal_terakhir. Angka itu untuk durasi yang lain;
                     | memakainya di sini menuntut membagi lalu mengali, dan
                     | hasil bagi karangan seperti itu masuk ke angka untung
                     | yang dipakai memilih vendor.
                     */
                    'modal' => null,
                    'rincian_modal' => [],
                    'untung' => null,
                    'margin_persen' => null,
                    'catatan' => null,
                    'berlaku_sejak' => null,
                    'dipakai' => $pesanan->count(),
                    'modal_terakhir' => (int) $terakhir->modal,
                    'durasi_terakhir' => $terakhir->durasi_label,
                    'terakhir_dipakai' => $terakhir->tanggal_mulai?->toDateString(),
                ];
            })
            ->sortByDesc('terakhir_dipakai')
            ->values();
    }
}
