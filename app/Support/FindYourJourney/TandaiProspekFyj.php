<?php

namespace App\Support\FindYourJourney;

use App\Models\FindYourJourney\Peserta;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Support\NomorTelepon;
use Illuminate\Support\Facades\Log;

/**
 * Peserta kuis yang akhirnya MEMESAN ditandai sendiri.
 *
 * Inilah satu-satunya angka yang menjawab apakah boothnya layak diulang:
 * dari dua ratus orang yang mengisi kuis di pameran, berapa yang jadi
 * berangkat. Selama ini tidak ada satu pun cara menjawabnya — kedua tabel
 * tidak pernah saling menyebut, dan staf yang ingin tahu harus mencocokkan
 * nomor WhatsApp satu per satu di dua layar.
 *
 * TERPISAH DARI VOUCHER, dan harus terpisah. Orang bisa memesan tanpa
 * memakai vouchernya — lupa, fotonya hilang, atau kodenya sudah kedaluwarsa —
 * dan voucher bisa dipakai orang lain yang membawa kodenya. Menghitung
 * konversi dari kolom voucher akan melaporkan angka yang terlalu kecil, dan
 * angka yang terlalu kecil di sini berarti pameran berikutnya dibatalkan.
 *
 * Dicocokkan lewat nomor yang sudah dirapikan: "+62812…" dan "0812…" adalah
 * orang yang sama, dan perbandingan mentah menganggapnya berbeda.
 */
class TandaiProspekFyj
{
    public static function karenaMendaftar(PendaftaranOpenTrip $daftar): void
    {
        try {
            $nomor = NomorTelepon::angka($daftar->whatsapp);

            if (blank($nomor)) {
                return;
            }

            /*
             | Yang BELUM pernah ditandai saja.
             |
             | Pesanan pertama yang menjawab "boothnya menghasilkan". Menimpanya
             | dengan pesanan kedua orang yang sama membuat jarak antara
             | mengisi kuis dan memesan — angka yang dipakai memutuskan kapan
             | harus menelepon — bergeser jadi berbulan-bulan kemudian.
             |
             | `where` biasa, bukan memuat tabelnya lalu menyaring di PHP:
             | kolom `wa` kini sudah diseragamkan saat disimpan dan berindeks,
             | dan ini berjalan pada SETIAP pendaftaran yang masuk.
             |
             | SEMUA barisnya, bukan yang pertama: satu orang bisa mengisi
             | kuis di dua pameran dan punya dua voucher. Keduanya prospek
             | yang sama, dan keduanya berakhir di pesanan yang sama.
             */
            Peserta::whereNull('pesanan_pada')
                ->where('wa', $nomor)
                ->update([
                    'pesanan_pada' => now(),
                    'pesanan_kode' => $daftar->kode,
                ]);
        } catch (\Throwable $e) {
            /*
             | Pendaftarannya SUDAH tersimpan saat ini dipanggil. Kegagalan
             | menandai prospek adalah kehilangan satu angka laporan; melempar
             | galat di sini akan membatalkan pendaftaran yang uangnya sudah
             | dihitung.
             */
            Log::warning('Prospek FYJ gagal ditandai jadi pesanan', [
                'pendaftaran' => $daftar->kode,
                'galat' => $e->getMessage(),
            ]);
        }
    }
}
