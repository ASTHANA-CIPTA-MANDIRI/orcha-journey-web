<?php

namespace App\Support;

use App\Models\OpenTrip\PembayaranDoku;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Tagihan DOKU sebuah pesanan yang MASIH bisa dibayar hari ini.
 *
 * Lahir dari satu kehilangan yang nyata di lemon: tautan Bantu Bayar hanya ada
 * di layar yang membuatnya. Admin yang menyegarkan halaman — atau membukanya
 * lagi dari daftar, atau dari komputer lain — tidak menemukan apa pun, lalu
 * menekan "Buatkan Tagihan" sekali lagi karena menyangka yang tadi gagal.
 *
 * MulaiPembayaranDoku memang memakai ulang tagihan yang setara, jadi klik
 * kedua itu biasanya memulangkan tautan yang sama persis dan tidak ada
 * kerugian. "Biasanya" yang jadi soal: begitu jenis atau channel-nya tidak
 * sama dengan yang tadi, yang lahir adalah tagihan KEDUA yang juga hidup —
 * dan dua tautan hidup untuk satu pesanan berarti keduanya bisa dibayar.
 * Alasan yang sama dipakai MulaiPembayaranDoku untuk memakai ulang; di sini
 * alasan itu dipakai supaya admin melihat yang sudah ada sebelum membuat lagi.
 */
class TagihanDokuHidup
{
    /**
     * Tagihan terakhir yang masih benar-benar bisa dibayar. Null kalau tidak ada.
     *
     * Syaratnya TIDAK menyertakan jenis, pokok, maupun channel — berbeda dari
     * syarat pakai-ulang di MulaiPembayaranDoku, dan bedanya disengaja.
     * Pakai-ulang bertanya "apakah tagihan ini setara dengan yang diminta";
     * yang ditanyakan di sini "apakah ada tautan yang bisa dibayar pelanggan
     * sekarang". Yang kedua harus menjawab ya untuk tagihan jenis apa pun,
     * karena uang bisa masuk lewatnya apa pun jenisnya.
     *
     * Batas atas umur tagihan juga sengaja TIDAK dipasang di sini. Pakai-ulang
     * menyingkirkan tagihan yang lahir saat batasnya masih 24 jam, supaya
     * aturan 30 menit hari ini benar-benar berlaku. Menyembunyikannya dari
     * layar justru kebalikan dari aman: tautannya tetap hidup di DOKU dan
     * tetap bisa dibayar, dan admin yang tidak melihatnya akan membuat yang
     * kedua. Yang disembunyikan tidak jadi tidak ada.
     *
     * `whereNotNull('url')` bukan kehati-hatian berlebih: MulaiPembayaranDoku
     * menulis barisnya SEBELUM memanggil DOKU, jadi panggilan yang gagal di
     * tengah meninggalkan baris "menunggu" tanpa URL. Tidak ada yang bisa
     * dikirim dari baris itu, dan menampilkannya berarti menyodorkan tombol
     * "Kirim ke Pelanggan" yang mengirim tautan kosong.
     */
    public static function untuk(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): ?PembayaranDoku
    {
        return PembayaranDoku::where('kode', $pesanan->kode)
            ->where('status', 'menunggu')
            ->whereNotNull('url')
            ->where('kedaluwarsa_pada', '>', now())
            ->latest('id')
            ->first();
    }

    /**
     * Bentuk yang dikirim ke lemon.
     *
     * SATU bentuk untuk dua jalur: jawaban POST /bayar-doku (tagihan yang baru
     * dibuat) dan kunci tagihan_doku di GET /pendaftaran/{id} (tagihan yang
     * sudah ada). Keduanya menggambar panel yang sama persis di lemon, jadi
     * dua penyusun bentuk berarti panel yang berbeda antara "baru dibuat" dan
     * "dibuka lagi" — perbedaan yang tidak akan ketahuan sampai salah satu
     * kuncinya hilang dan satu petak di layar berubah jadi tanda pisah.
     *
     * @return array<string, mixed>
     */
    public static function ringkas(PembayaranDoku $bayar): array
    {
        return [
            'invoice' => $bayar->invoice,
            'url' => $bayar->url,
            'jenis' => $bayar->jenis,
            // Labelnya ikut dipulangkan, bukan disusun ulang di lemon: pesan
            // WhatsApp di sana menyebut jenisnya dalam kalimat ("tautan
            // pembayaran uang muka"), dan dua daftar jenis di dua aplikasi
            // akan menyimpang begitu salah satu bertambah.
            'jenis_label' => config('orcha.jenis_pembayaran')[$bayar->jenis] ?? 'Pembayaran',
            'nominal' => (int) $bayar->nominal,
            'nominal_teks' => 'Rp '.number_format((int) $bayar->nominal, 0, ',', '.'),
            'nominal_pokok' => (int) $bayar->nominal_pokok,
            'kode_unik' => (int) $bayar->kode_unik,
            'metode' => $bayar->metode,
            'metode_label' => self::labelMetode($bayar->metode),
            'kedaluwarsa_pada' => $bayar->kedaluwarsa_pada?->toIso8601String(),
        ];
    }

    /**
     * Nama channel yang terbaca orang, dari kode yang tersimpan di barisnya.
     *
     * Dibaca dari BARISNYA, bukan dari permintaan yang sedang diproses. Yang
     * tersimpan itulah yang menentukan halaman apa yang dilihat pelanggan —
     * termasuk saat tagihannya dipakai ulang dan permintaannya sendiri tidak
     * lagi menyebut channel apa pun.
     *
     * Null kalau kosong, dan itu keadaan yang sah: pelanggan yang menjawab
     * "terserah" dibuatkan halaman DOKU biasa dengan seluruh channel aktif.
     */
    private static function labelMetode(?string $metode): ?string
    {
        if (blank($metode)) {
            return null;
        }

        $cocok = collect(config('doku.pilihan_metode', []))
            ->firstWhere('kode', $metode);

        return $cocok['label'] ?? null;
    }
}
