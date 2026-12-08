<?php

namespace App\Support\Rab;

use App\Models\JejakAudit;
use App\Models\Rab\Rab;
use Illuminate\Support\Carbon;

/**
 * Menandai RAB yang tripnya SUDAH JALAN sebagai selesai.
 *
 * Status 'selesai' bukan hiasan administratif: ialah yang membuka rekap
 * pengeluaran dan yang membuat pertanyaan "trip mana yang belum direkap?"
 * bisa dijawab sama sekali. Selama ia harus dipasang tangan, satu-satunya
 * trip yang pernah ditandai adalah trip yang kebetulan dibuka admin — dan
 * yang terlupa justru yang paling lama uang vendornya menggantung.
 *
 * Dikerjakan SAAT DAFTARNYA DIBACA, bukan oleh penjadwal. Penjadwal di
 * hosting ini tidak bisa dipercaya jalan (proc_open dimatikan), dan penanda
 * yang bergantung padanya adalah penanda yang tidak pernah terpasang. Pola
 * "penjaga malas" yang sama sudah dipakai poin pelanggan di lemon.
 *
 * Yang DIBIARKAN:
 *
 *   - draf & dikirim — belum disepakati siapa pun, jadi tidak ada trip yang
 *     jalan. Penawaran yang kedaluwarsa punya penandanya sendiri.
 *   - batal — yang dibatalkan tidak pernah jalan.
 *   - tanggal_mulai kosong — tanpa tanggal tidak ada yang bisa disimpulkan,
 *     dan menebaknya dari created_at akan menandai selesai RAB yang
 *     tripnya justru masih bulan depan.
 *
 * Bisa dikembalikan: status tetap boleh diubah tangan sesudahnya. Yang
 * dijaga di sini bukan kemustahilan salahnya, melainkan jejaknya — tiap
 * penandaan menulis satu baris jejak audit atas nama "sistem".
 */
class TandaiTripSelesai
{
    /**
     * @return array<int, string> kode RAB yang baru ditandai
     */
    public static function sapu(): array
    {
        /*
         | Tanggal pulang DITURUNKAN (tanggal_mulai + jumlah_hari - 1), jadi
         | tidak bisa disaring lewat SQL tanpa menulis fungsi tanggal milik
         | satu mesin basis data saja — dan uji berjalan di SQLite sementara
         | produksi MySQL, jadi saringan yang "hijau di uji" justru yang
         | paling berbahaya di sini.
         |
         | Yang disaring di SQL cuma yang pasti: sudah disetujui, punya
         | tanggal, dan tanggal mulainya sudah lewat. Sisanya — apakah hari
         | terakhirnya juga sudah lewat — diperiksa di PHP lewat accessor
         | yang sama dengan yang dipakai seluruh aplikasi.
         */
        $calon = Rab::query()
            ->where('status', 'disetujui')
            ->whereNotNull('tanggal_mulai')
            ->whereDate('tanggal_mulai', '<', Carbon::today())
            ->get(['id', 'kode', 'judul', 'status', 'tanggal_mulai', 'jumlah_hari']);

        $ditandai = [];

        foreach ($calon as $rab) {
            $pulang = $rab->tanggal_pulang;

            // Hari terakhirnya sendiri TIDAK dihitung selesai: trip tiga hari
            // yang pulang hari ini masih berjalan sampai malam, dan rekap
            // yang dibuka siang itu akan berisi angka separuh.
            if ($pulang === null || ! $pulang->isBefore(Carbon::today())) {
                continue;
            }

            $rab->newQuery()->whereKey($rab->getKey())->update(['status' => 'selesai']);

            $ditandai[] = $rab->kode;

            self::jejak($rab, $pulang);
        }

        return $ditandai;
    }

    private static function jejak(Rab $rab, Carbon $pulang): void
    {
        try {
            JejakAudit::create([
                'admin' => 'sistem',
                'aksi' => 'tandai trip selesai otomatis',
                'ringkasan' => 'RAB '.$rab->kode.' ('.$rab->judul.') ditandai selesai: tripnya pulang '
                    .$pulang->locale('id')->translatedFormat('j F Y').'.',
                'kode' => $rab->kode,
                'sebelum' => 'disetujui',
                'sesudah' => 'selesai',
                'ip' => null,
            ]);
        } catch (\Throwable) {
            // Jejak yang gagal ditulis tidak boleh menjatuhkan daftarnya —
            // alasan yang sama dengan JejakAudit::catat().
        }
    }
}
