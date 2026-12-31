<?php

namespace App\Support;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\DaftarTunggu;
use Illuminate\Support\Facades\Log;

/**
 * Mengeluarkan orang dari antrean begitu ia benar-benar mendaftar.
 *
 * Sampai 31 Des 2026 tidak ada satu baris pun di seluruh alur pendaftaran
 * yang menyentuh daftar tunggu. Akibatnya orang yang SUDAH membeli kursinya
 * tetap duduk di antrean:
 *
 *   - ia ikut terhitung "menunggu kursi" di layar dan di penanda menu;
 *   - kursi berikutnya yang terbuka dipakai untuk mengabarinya lagi, dan
 *     jatah kabar itu habis untuk orang yang tidak membutuhkannya —
 *     sementara yang di belakangnya tidak kebagian;
 *   - admin meneleponnya untuk menawarkan kursi yang sudah dibelinya
 *     sendiri.
 *
 * Dipanggil dari kait `created` modelnya, bukan dari ketiga pemanggil
 * PendaftaranOpenTrip::create() satu per satu — jalan masuk yang ditambahkan
 * besok akan lupa, dan lupanya tidak menimbulkan galat apa pun.
 *
 * DICOCOKKAN DENGAN NOMOR, bukan nama. Nama diketik ulang dengan ejaan
 * berbeda ("Bu Yanti" lawan "Yanti Kusumawardani"); nomor WhatsApp sudah
 * diseragamkan NomorTelepon::angka() di kedua tabel.
 *
 * Hanya antrean PAKET YANG SAMA. Orang yang mendaftar Bromo tidak berhenti
 * menunggu Dieng, dan menghapus keduanya berarti menghilangkan antrean yang
 * masih hidup tanpa ada yang memintanya.
 */
class KeluarkanDariDaftarTunggu
{
    public static function karenaMendaftar(PendaftaranOpenTrip $daftar): void
    {
        $nomor = NomorTelepon::angka((string) $daftar->whatsapp);

        if ($nomor === '' || ! $daftar->travel_package_id) {
            return;
        }

        /*
         | Gagalnya DIAM, tetapi dicatat.
         |
         | Ini pembersihan yang menumpang pada pembuatan pendaftaran — satu
         | pemesanan yang sudah tersimpan tidak boleh gagal hanya karena
         | antreannya tidak bisa dibersihkan. Yang rugi kalau ini diam total:
         | tidak ada seorang pun yang tahu kenapa antreannya menumpuk lagi.
         */
        try {
            $keluar = DaftarTunggu::query()
                ->where('travel_package_id', $daftar->travel_package_id)
                ->where('whatsapp', $nomor)
                ->get();

            foreach ($keluar as $satu) {
                $satu->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('Antrean daftar tunggu gagal dibersihkan sesudah pendaftaran.', [
                'pendaftaran' => $daftar->kode,
                'galat' => $e->getMessage(),
            ]);
        }
    }
}
