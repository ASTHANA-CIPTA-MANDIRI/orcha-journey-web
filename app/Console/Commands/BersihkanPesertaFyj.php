<?php

namespace App\Console\Commands;

use App\Models\FindYourJourney\Peserta;
use Illuminate\Console\Command;

/**
 * Mengosongkan alamat IP peserta kuis yang sudah lama.
 *
 * BARISNYA TIDAK DIHAPUS — yang hilang cuma alamat IP-nya. Bedanya penting:
 * peserta pameran adalah daftar prospek yang nilainya justru bertambah
 * seiring waktu (orang yang mengisi tahun lalu masih bisa ditelepon tahun
 * ini), sedangkan IP-nya tidak berguna bagi siapa pun sesudah beberapa
 * minggu.
 *
 * Kenapa IP disimpan sama sekali: endpoint penyimpanannya TERBUKA untuk umum
 * — halaman booth statis, tanpa sesi dan tanpa token CSRF — jadi satu-satunya
 * cara menelusuri kiriman karangan adalah dari alamat pengirimnya. Itu
 * keperluan beberapa minggu, bukan beberapa tahun.
 *
 * Yang rugi kalau ini tidak ada: kami menyimpan data lokasi kasar ratusan
 * pengunjung booth selamanya, tanpa satu pun pekerjaan yang membutuhkannya.
 * Data yang tidak dipakai tetap data yang bisa bocor.
 *
 * DIPANGGIL CRON LANGSUNG, sama seperti orcha:bersihkan-antrean — hosting
 * yang dipakai mematikan proc_open, sehingga schedule:run gagal diam-diam:
 *
 *     40 2 * * * cd /jalur/ke/orcha && php artisan orcha:bersihkan-fyj >> storage/logs/cron.log 2>&1
 */
class BersihkanPesertaFyj extends Command
{
    protected $signature = 'orcha:bersihkan-fyj
                            {--hari= : Umur IP yang dikosongkan; bawaannya dari config}
                            {--percobaan : Hanya menghitung, tanpa mengubah apa pun}';

    protected $description = 'Mengosongkan alamat IP peserta Find Your Journey yang sudah lama';

    public function handle(): int
    {
        $hari = (int) ($this->option('hari') ?? config('orcha.voucher_fyj.simpan_ip_hari', 90));

        if ($hari <= 0) {
            $this->info('Penyimpanan IP tidak dibatasi (simpan_ip_hari = 0). Tidak ada yang dikerjakan.');

            return self::SUCCESS;
        }

        $batas = now()->subDays($hari);

        $kueri = Peserta::whereNotNull('ip')->where('created_at', '<', $batas);
        $jumlah = (clone $kueri)->count();

        if ($jumlah === 0) {
            $this->info("Tidak ada IP yang lebih tua dari {$hari} hari.");

            return self::SUCCESS;
        }

        if ($this->option('percobaan')) {
            $this->warn("PERCOBAAN: {$jumlah} alamat IP akan dikosongkan (lebih tua dari {$batas->toDateString()}).");

            return self::SUCCESS;
        }

        /*
         | update() langsung, bukan memuat lalu menyimpan satu per satu: ini
         | berjalan tiap malam atas tabel yang terus tumbuh, dan kait
         | modelnya tidak punya urusan apa pun dengan kolom ini.
         |
         | toBase() melewati Eloquent sama sekali, jadi updated_at TIDAK ikut
         | bergerak. Itu disengaja: "terakhir diubah" yang melompat tiap
         | malam untuk seluruh tabel membuat kolom itu berhenti berarti, dan
         | yang berubah di sini memang bukan datanya melainkan jejak
         | teknisnya.
         */
        $kueri->toBase()->update(['ip' => null]);

        $this->info("{$jumlah} alamat IP dikosongkan (lebih tua dari {$batas->toDateString()}).");

        return self::SUCCESS;
    }
}
