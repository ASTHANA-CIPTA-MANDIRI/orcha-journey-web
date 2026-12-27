<?php

namespace App\Support;

use App\Models\OpenTrip\KonfirmasiPembayaran;

/**
 * Daftar bukti pembayaran sebuah pesanan, siap dikirim ke layar detailnya.
 *
 * SATU perakit untuk pendaftaran trip dan penyewaan kendaraan, dan itu bukan
 * penghematan baris — kelas ini lahir dari cacat yang sudah dicatat dua kali
 * di tempat ia dipanggil:
 *
 *   "Ini kali KEDUA endpoint ini tertinggal dari PembayaranResource untuk
 *    kolom yang sama — pertama 'kanal', sekarang 'bukti'. Dua tempat menyusun
 *    daftar pembayaran; yang lupa disalin tidak menghasilkan galat, ia cuma
 *    menampilkan hal yang salah, diam-diam."
 *
 * Menambahkan sewa sebagai penyusun KETIGA berarti mengundang kejadian
 * ketiga, dan kali ini pada layar yang paling sering dibuka saat uang sedang
 * dipersoalkan. Jadi yang ditambahkan pemanggil, bukan salinan.
 *
 * Bentuknya sengaja SAMA PERSIS untuk kedua jenis pesanan: kartu "Uang Masuk"
 * di lemon satu partial untuk keduanya, dan partial yang harus memeriksa
 * "ini sewa atau trip" sebelum membaca satu kolom adalah partial yang akan
 * bercabang lagi pada kolom berikutnya.
 */
class BarisPembayaran
{
    /**
     * Terbaru lebih dulu — urutan yang dipakai admin saat mencocokkan dengan
     * mutasi rekening, karena yang baru saja masuk itulah yang sedang dicari.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function untuk(string $kode): array
    {
        return KonfirmasiPembayaran::where('kode', $kode)
            ->latest('id')
            ->get()
            ->map(fn (KonfirmasiPembayaran $bayar) => [
                'id' => $bayar->id,
                'jenis' => $bayar->jenis,
                'jenis_label' => $bayar->jenis_label,

                // Kanal dan pecahannya ikut dikirim: layar pesanan perlu tahu
                // baris mana yang tidak punya bukti untuk ditampilkan, dan
                // memang tidak seharusnya punya.
                'kanal' => $bayar->kanal ?? 'transfer',
                // Labelnya dari sini, bukan dirakit ulang di lemon: begitu
                // kanal ketiga lahir (titipan saldo), penebakan "bukan doku
                // berarti transfer" di seberang menjadi salah tanpa ada yang
                // memberi tahu.
                'kanal_label' => $bayar->kanal_label,
                'rincian' => $bayar->rincian_gerbang,
                'nominal' => $bayar->nominal,
                'nominal_formatted' => $bayar->nominal_formatted,
                'tanggal_transfer' => $bayar->tanggal_transfer?->toDateString(),
                'bank_pengirim' => $bayar->bank_pengirim,
                'atas_nama_pengirim' => $bayar->atas_nama_pengirim,

                /*
                 | Alamat BERTANDA TANGAN, bukan jalur simpanannya.
                 |
                 | Berkasnya ada di disk privat (BerkasRahasia::FOLDER), di
                 | luar public/storage — jadi jalur mentah "/storage/bukti-
                 | bayar/x.webp" yang dikirim apa adanya tidak menunjuk apa
                 | pun: lemon menempelkannya ke asal Orcha, peramban dapat
                 | 404, dan yang terlihat admin hanyalah ikon gambar rusak
                 | tanpa satu pun pesan galat.
                 */
                'bukti' => BerkasRahasia::tautan($bayar->bukti),

                /*
                 | Bukti yang PERNAH dipakai catatan ini, terbaru lebih dulu.
                 |
                 | Sempat tertinggal saat kelas ini lahir, dan itu persis
                 | kejadian yang kelas ini dibuat untuk mencegah: kali
                 | KETIGA daftar pembayaran menyimpang dari PembayaranResource
                 | pada satu kolom — 'kanal', lalu 'bukti', lalu ini.
                 |
                 | Supaya tidak ada kali keempat, perakitnya sekarang DI SINI
                 | dan PembayaranResource memanggilnya. Satu-satunya cara dua
                 | daftar berhenti berbeda adalah berhenti menyusunnya dua
                 | kali.
                 |
                 | Yang hilang kalau ia tidak ikut: bukti yang diganti
                 | diam-diam. Catatan uang yang buktinya berganti tanpa jejak
                 | adalah hal yang paling sulit dijelaskan saat dipersoalkan,
                 | dan yang mempersoalkannya biasanya bukan kita.
                 */
                'bukti_riwayat' => self::riwayatBukti($bayar),
                'catatan' => $bayar->catatan,
                'status' => $bayar->status,
                'status_label' => $bayar->status_label,
                'catatan_admin' => $bayar->catatan_admin,
                'dibuat_pada' => $bayar->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Bukti yang pernah dipakai satu catatan, terbaru lebih dulu.
     *
     * Dipakai perakit di atas DAN PembayaranResource. Jalurnya ditandatangani
     * di sini juga: berkasnya ada di disk privat, jadi jalur mentah yang
     * dikirim apa adanya tidak menunjuk apa pun.
     *
     * @return array<int, array<string, string|null>>
     */
    public static function riwayatBukti(KonfirmasiPembayaran $bayar): array
    {
        $hasil = [];

        foreach (array_reverse($bayar->bukti_riwayat ?? []) as $satu) {
            $hasil[] = [
                'bukti' => BerkasRahasia::tautan($satu['jalur'] ?? null),
                'diganti_pada' => $satu['diganti_pada'] ?? null,
                'oleh' => $satu['oleh'] ?? null,
            ];
        }

        return $hasil;
    }
}
