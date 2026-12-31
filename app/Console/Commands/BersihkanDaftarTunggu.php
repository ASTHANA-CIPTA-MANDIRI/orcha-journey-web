<?php

namespace App\Console\Commands;

use App\Models\PaketWisata\DaftarTunggu;
use Illuminate\Console\Command;

/**
 * Mengeluarkan antrean yang sudah tidak mungkin terpenuhi.
 *
 * Dua sebab, dan keduanya berakhir sama: orang itu duduk di antrean
 * selamanya tanpa satu pun kursi yang bisa ditawarkan kepadanya.
 *
 *   1. Tanggal yang DIMINTANYA sudah berangkat.
 *   2. SELURUH tanggal paketnya sudah berangkat atau ditutup, dan ia tidak
 *      menyebut tanggal tertentu.
 *
 * Kenapa ini bukan sekadar kerapian: angka "menunggu kursi" di layar admin
 * adalah salah satu dari dua alasan layar itu ada — ia dipakai memutuskan
 * apakah permintaan yang tertahan cukup besar untuk membuka keberangkatan
 * tambahan. Antrean yang memuat orang-orang dari musim lalu membuat angka itu
 * naik terus tanpa pernah turun, dan keputusan yang diambil dari angka yang
 * tidak pernah turun adalah keputusan yang salah.
 *
 * TENGGANG 30 hari sesudah tanggalnya lewat, bukan hari itu juga: orang yang
 * menunggu tanggal 20 sering masih mau tanggal berikutnya, dan admin biasanya
 * baru sempat menyapu antrean beberapa minggu kemudian. Mengeluarkannya pada
 * tengah malam hari-H menghilangkan jejak percakapan yang belum selesai.
 *
 * DIPANGGIL CRON LANGSUNG, sama seperti orcha:lepas-kursi — hosting yang
 * dipakai mematikan proc_open, sehingga schedule:run gagal diam-diam:
 *
 *     30 2 * * * cd /jalur/ke/orcha && php artisan orcha:bersihkan-antrean >> storage/logs/cron.log 2>&1
 */
class BersihkanDaftarTunggu extends Command
{
    protected $signature = 'orcha:bersihkan-antrean
                            {--hari=30 : Tenggang sesudah tanggalnya lewat}
                            {--percobaan : Hanya menampilkan, tanpa menghapus apa pun}';

    protected $description = 'Mengeluarkan peminat yang menunggu tanggal yang sudah lewat';

    public function handle(): int
    {
        $tenggang = max(0, (int) $this->option('hari'));
        $batas = today()->subDays($tenggang);
        $percobaan = (bool) $this->option('percobaan');

        /*
         | Dimuat dengan relasinya SEKALIGUS.
         |
         | Tanpa itu tiap baris menembak dua query lagi (paket + tanggalnya),
         | dan antrean 400 baris jadi 800 query untuk satu tugas tengah malam
         | di server yang sama yang melayani halaman publik.
         */
        $semua = DaftarTunggu::query()->with(['diminati', 'paket.keberangkatan'])->get();

        $buang = $semua->filter(function (DaftarTunggu $antre) use ($batas) {
            // 1. Tanggal yang dimintanya sendiri sudah lewat.
            if ($antre->diminati) {
                return $antre->diminati->tanggal_berangkat
                    && $antre->diminati->tanggal_berangkat->isBefore($batas);
            }

            /*
             | 2. Tidak menyebut tanggal: baru dibuang kalau SELURUH tanggal
             |    paketnya mati.
             |
             | Paket yang belum punya satu pun tanggal TIDAK dibuang: itu
             | paket yang jadwalnya memang belum disusun, dan orang yang
             | menunggunya justru yang paling layak dikabari begitu tanggalnya
             | terbit. Dibuang di sini, ia hilang tepat sebelum berguna.
             */
            $tanggal = $antre->paket?->keberangkatan ?? collect();

            if ($tanggal->isEmpty()) {
                return false;
            }

            return $tanggal->every(fn ($kb) => ! $kb->aktif
                || ($kb->tanggal_berangkat && $kb->tanggal_berangkat->isBefore($batas)));
        });

        if ($buang->isEmpty()) {
            $this->info('Tidak ada antrean yang perlu dibersihkan.');

            return self::SUCCESS;
        }

        foreach ($buang as $satu) {
            $this->line(sprintf(
                '%s · %s · %s orang · %s',
                $satu->nama,
                $satu->paket?->name ?? '—',
                $satu->jumlah_peserta,
                $satu->diminati?->rentang_tanggal ?? 'tanggal mana saja',
            ));

            if (! $percobaan) {
                $satu->delete();
            }
        }

        $this->info(($percobaan ? 'AKAN dikeluarkan: ' : 'Dikeluarkan: ').$buang->count().' antrean.');

        return self::SUCCESS;
    }
}
