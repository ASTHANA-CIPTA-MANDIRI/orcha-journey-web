<?php

namespace App\Console\Commands;

use App\Models\Rab\Rab;
use App\Support\Rab\HitungRab;
use App\Support\Rab\PaketDariRab;
use Illuminate\Console\Command;

/**
 * Membetulkan modal paket yang lahir dari RAB sebelum 2 Jan 2027.
 *
 * Sampai tanggal itu PaketDariRab menyalin modal VARIABEL per orang ke kolom
 * harga_modal paket — tiket dan makan saja. Carter, hotel, guide, dan tol
 * dibayar per rombongan, jadi seluruhnya masuk biaya tetap, dan paket tidak
 * punya kolom untuk menampungnya. Angka itu lenyap tanpa satu pun galat.
 *
 * Akibatnya bukan di layar borang saja: harga_modal paket yang membekukan
 * modal setiap pendaftar baru (PendaftaranOpenTrip::240), yang dibaca
 * Keuntungan Paket, dan yang dipakai SaranPromoRombongan memutuskan berapa
 * potongan yang masih sehat. Trip yang untungnya 4% tercatat untung 65%.
 *
 * Penyelarasan otomatis sudah membetulkannya — tetapi hanya pada RAB yang
 * DISENTUH lagi (Rab::booted menjaganya dengan wasChanged()). Paket yang
 * RAB-nya sudah selesai dan tidak akan disunting lagi tetap memegang angka
 * lamanya selamanya. Perintah inilah yang menghabiskan sisanya.
 *
 * KERING dulu, selalu. Yang diubah angka uang di paket yang sedang dijual,
 * dan daftarnya harus dibaca dulu oleh manusia.
 *
 *   php artisan paket:selaraskan-modal-rab --kering
 *   php artisan paket:selaraskan-modal-rab
 */
class SelaraskanModalPaketRab extends Command
{
    protected $signature = 'paket:selaraskan-modal-rab {--kering : Tampilkan saja, jangan simpan}';

    protected $description = 'Menyamakan modal paket dengan modal per kepala RAB-nya';

    public function handle(): int
    {
        $kering = (bool) $this->option('kering');

        $daftar = Rab::query()
            ->whereNotNull('travel_package_id')
            ->with('paketWisata', 'biaya.master.vendor', 'itinerary')
            ->orderBy('id')
            ->get()
            // Paket yang sudah dihapus admin: tautannya menggantung, dan
            // selaraskan() memang membersihkannya — tetapi tidak ada yang
            // perlu dilaporkan di sini.
            ->filter(fn (Rab $rab) => $rab->paketWisata !== null);

        $this->info($daftar->count().' RAB punya paket.');
        $this->newLine();

        $berubah = 0;
        $kurangPeserta = [];

        foreach ($daftar as $rab) {
            $paket = $rab->paketWisata;
            $sebelum = (int) $paket->harga_modal;
            $sesudah = (int) HitungRab::ringkas($rab)['per_orang']['modal'];

            /*
             | Minimal peserta DILAPORKAN, tidak diubah.
             |
             | Paket yang minimalnya di bawah peserta dasar RAB berangkat
             | dengan sebagian biaya tetap tanpa pembayar — cacat yang sama
             | keluarganya. Tetapi kolom itu milik borang paket: admin boleh
             | menurunkannya dengan sadar, misalnya karena sudah sepakat
             | menanggung selisihnya demi trip perdana. Menimpanya di sini
             | akan menghapus keputusan itu tanpa ada yang meminta.
             */
            if ((int) $paket->minimal_peserta < $rab->pesertaDasar()) {
                $kurangPeserta[] = sprintf('%s — paket minta %d orang, harganya dihitung atas %d',
                    $rab->kode, (int) $paket->minimal_peserta, $rab->pesertaDasar());
            }

            if ($sebelum === $sesudah) {
                continue;
            }

            $berubah++;

            $this->line(sprintf(
                '  %-16s %-42s %14s → %14s',
                $rab->kode,
                mb_strimwidth((string) $paket->name, 0, 42, '…'),
                number_format($sebelum, 0, ',', '.'),
                number_format($sesudah, 0, ',', '.'),
            ));

            if (! $kering) {
                PaketDariRab::selaraskan($rab);
            }
        }

        $this->newLine();
        $this->info($kering
            ? $berubah.' paket AKAN berubah. Jalankan tanpa --kering untuk menyimpannya.'
            : $berubah.' paket dibetulkan.');

        if ($kurangPeserta !== []) {
            $this->newLine();
            $this->warn('Minimal peserta di bawah dasar harganya — betulkan TANGAN di borang paket:');

            foreach ($kurangPeserta as $baris) {
                $this->line('  '.$baris);
            }
        }

        return self::SUCCESS;
    }
}
