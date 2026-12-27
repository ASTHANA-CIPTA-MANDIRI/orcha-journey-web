<?php

namespace App\Support;

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;

/**
 * Menjalarkan keputusan pembatalan ke pesanan dan bukti pembayarannya.
 *
 * Sebelum ini admin harus mengubah tiga tempat sendiri: status pembatalan,
 * status pesanan, lalu memeriksa bukti bayar yang masih menggantung. Yang
 * paling sering tertinggal adalah yang kedua — pesanan tetap terbaca
 * "dp_masuk" padahal sudah dibatalkan dan dananya sedang dikirim balik.
 *
 * BATASAN YANG DISENGAJA
 *
 * Pengajuan yang baru masuk (diajukan) TIDAK membatalkan pesanan. Itu baru
 * permintaan, dan tim masih boleh menolaknya. Pesanan baru berubah jadi batal
 * ketika pembatalannya benar-benar disetujui.
 *
 * Bukti pembayaran yang masih menunggu juga TIDAK diputuskan sendiri di sini.
 * Menolaknya berarti menghapus catatan uang yang mungkin benar-benar sudah
 * masuk — padahal justru jumlah itulah yang menentukan besar pengembalian.
 * Menerimanya berarti mengakui uang tanpa memeriksa mutasi. Keduanya salah,
 * jadi yang dikerjakan hanya menandainya supaya tidak terlewat.
 */
class SelaraskanPembatalan
{
    /** Keputusan yang berarti pesanannya memang batal. */
    private const DISETUJUI = ['disetujui', 'dana_dikirim'];

    public static function jalankan(Pembatalan $pembatalan): void
    {
        $pesanan = $pembatalan->pesanan();

        if (! $pesanan) {
            return;
        }

        if (in_array($pembatalan->status, self::DISETUJUI, true)) {
            /*
             | Pembatalan SEBAGIAN tidak membatalkan pesanannya.
             |
             | Dulu ia membatalkan: "dua dari lima orang batal" disetujui, lalu
             | seluruh pesanan berstatus batal — tiga orang yang tetap berangkat
             | ikut terhapus, dan yang menemukannya biasanya mereka sendiri, di
             | hari keberangkatan.
             |
             | Jumlah pesertanya SENGAJA tidak dikecilkan sendiri di sini.
             | Mengubahnya menyentuh kuota paket, baris peserta, riwayat
             | kesehatan, dan RAB sekaligus — tujuh hal yang harus dibetulkan
             | bersama, dan keliru di salah satunya menghapus nama orang. Yang
             | dikerjakan di sini cuma menahan kerusakan; yang menyesuaikan
             | jumlah pesertanya tetap admin, di layar pesanan, dan layar
             | pembatalan menyuruhnya ke sana dengan jelas.
             */
            if ($pembatalan->sebagian()) {
                self::tandaiBuktiMenunggu($pembatalan);

                return;
            }

            self::batalkan($pembatalan, $pesanan);

            return;
        }

        // Pengajuan yang ditolak mengembalikan pesanan ke jalurnya semula.
        // Statusnya dihitung ulang dari pembayaran yang sudah diterima, bukan
        // ditebak — pesanan yang DP-nya sudah masuk harus kembali ke dp_masuk,
        // bukan ke baru.
        if ($pembatalan->status === 'ditolak' && $pesanan->status === 'batal') {
            $pesanan->update(['status' => 'baru']);
            StatusPendaftaran::selaraskan($pesanan->fresh());
        }
    }

    private static function batalkan(Pembatalan $pembatalan, $pesanan): void
    {
        if ($pesanan->status !== 'batal') {
            $pesanan->update(['status' => 'batal']);
        }

        self::tandaiBuktiMenunggu($pembatalan);
    }

    /**
     * Bukti yang masih menunggu ditandai, bukan diputuskan.
     *
     * Catatannya ditambahkan, tidak menimpa — admin mungkin sudah menulis
     * sesuatu di sana, dan catatan orang tidak boleh hilang karena proses
     * otomatis. Berlaku juga untuk pembatalan sebagian: jumlah yang
     * benar-benar masuk tetap menentukan besar pengembaliannya.
     */
    private static function tandaiBuktiMenunggu(Pembatalan $pembatalan): void
    {
        KonfirmasiPembayaran::where('kode', $pembatalan->kode_pendaftaran)
            ->where('status', 'menunggu')
            ->get()
            ->each(function (KonfirmasiPembayaran $bayar) use ($pembatalan) {
                // Kalimatnya menyebut keadaan yang BENAR. Menandai bukti pada
                // pembatalan sebagian dengan "pesanan ini dibatalkan" membuat
                // admin berikutnya menolak bukti milik tiga orang yang tetap
                // berangkat.
                $tanda = $pembatalan->sebagian()
                    ? 'Sebagian peserta pesanan ini dibatalkan. Periksa bukti ini lebih dulu — '
                        .'jumlah yang benar-benar masuk menentukan besar pengembalian.'
                    : 'Pesanan ini dibatalkan. Periksa bukti ini lebih dulu — '
                        .'jumlah yang benar-benar masuk menentukan besar pengembalian.';

                if (str_contains((string) $bayar->catatan_admin, $tanda)) {
                    return;
                }

                $bayar->update([
                    'catatan_admin' => trim(($bayar->catatan_admin ? $bayar->catatan_admin."\n" : '').$tanda),
                ]);
            });
    }
}
