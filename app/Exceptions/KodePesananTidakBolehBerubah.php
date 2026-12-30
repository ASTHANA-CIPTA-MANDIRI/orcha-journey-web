<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Kode pesanan yang sudah terbit tidak boleh berganti.
 *
 * Kode bukan sekadar pengenal baris. Ia sudah ada di email tagihan, di
 * kwitansi PDF, di percakapan WhatsApp pelanggan, dan di tautan riwayat
 * kesehatan yang dibagikan ke peserta. Mengubahnya berarti seluruh salinan
 * itu menunjuk sesuatu yang tidak ada lagi, dan pelanggan yang menyebutkan
 * kodenya lewat telepon akan dijawab "tidak ketemu".
 *
 * Lebih jauh lagi, beberapa relasi diikat ke KODE, bukan ke id:
 * KonfirmasiPembayaran, Angsuran, RiwayatKesehatan, TautanPendek,
 * SaldoPelanggan.asal_kode, dan JejakAudit.kode. Satu `update(['kode' => …])`
 * memutus semuanya sekaligus — tanpa galat, tanpa baris yang hilang, hanya
 * data yang berhenti saling menemukan.
 *
 * Karena itu pengamannya di kait model, bukan di validasi satu endpoint.
 * Validasi menjaga satu pintu; kait menjaga semua pintu, termasuk yang
 * belum ditulis.
 */
class KodePesananTidakBolehBerubah extends RuntimeException
{
    public function __construct(string $model, string $lama, string $baru)
    {
        parent::__construct(
            $model.' '.$lama.' tidak boleh berganti kode jadi '.$baru.'. '
            .'Kode yang sudah terbit ada di email, kwitansi, dan percakapan '
            .'pelanggan, dan beberapa tabel menautkan dirinya lewat kode itu. '
            .'Kalau pesanannya memang salah, batalkan lalu daftarkan ulang.'
        );
    }
}
