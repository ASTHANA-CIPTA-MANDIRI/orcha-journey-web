<?php

namespace App\Support\Rab;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\Keberangkatan;

/**
 * Menutup rombongan PRIVAT yang ditinggalkan tanpa satu pun pendaftar.
 *
 * Perpindahan paket bisa dua arah. Yang masuk ke private trip membuat
 * paketnya sendiri (PaketDariRab::buatPrivat) berikut satu tanggal
 * keberangkatan, kuotanya dipatok sejumlah rombongan itu. Yang keluar lagi —
 * karena keluarganya batal menyewa seluruh trip, atau karena dipindah ke
 * open trip yang tanggalnya lebih cocok — meninggalkan tanggal itu berdiri
 * tanpa seorang pun di dalamnya.
 *
 * Akibatnya bukan galat, dan itu sebabnya ia menumpuk tanpa ada yang
 * menyadarinya: tanggal kosong itu tetap muncul di pemilih tanggal saat admin
 * memindahkan atau mendaftarkan orang berikutnya. Yang memilihnya tidak
 * sedang keliru — tanggalnya memang ada — tetapi ia mendaftarkan orang ke
 * rombongan yang dibuat untuk keluarga lain, dengan kuota yang dipatok untuk
 * jumlah orang yang lain pula.
 *
 * Yang dikerjakan di sini sempit dengan sengaja:
 *
 * - HANYA paket berkategori private_trip. Tanggal open trip yang sedang
 *   kosong adalah tanggal yang menunggu pendaftar, bukan sisa.
 * - HANYA bila tidak ada lagi SATU pun pendaftaran di tanggal itu. Pendaftaran
 *   yang batal ikut dihitung sebagai "ada": ia masih bisa dipulihkan, dan
 *   tanggal yang hilang di bawahnya membuat pemulihannya tidak punya tempat.
 * - Dinonaktifkan, BUKAN dihapus. Paket privat dan tanggalnya memuat angka
 *   yang dipakai laporan keuntungan trip yang sudah lewat, dan admin bisa
 *   menyalakannya lagi dalam satu klik kalau keluarganya berubah pikiran.
 */
class RombonganPrivatKosong
{
    /**
     * @return bool true bila tanggalnya benar-benar baru saja ditutup
     */
    public static function tutup(?int $keberangkatanId, string $sebab): bool
    {
        if (! $keberangkatanId) {
            return false;
        }

        $keberangkatan = Keberangkatan::with('paket')->find($keberangkatanId);

        if (! $keberangkatan || ! $keberangkatan->aktif) {
            return false;
        }

        if (($keberangkatan->paket?->category) !== 'private_trip') {
            return false;
        }

        /*
         | Dihitung dari tabelnya, bukan dari relasi yang sudah dimuat:
         | pemanggilnya baru saja memindahkan satu baris, dan koleksi yang
         | dimuat sebelum perpindahan masih memuat baris itu. Penghitung yang
         | ketinggalan satu baris di sini berarti menutup rombongan yang masih
         | ada orangnya.
         */
        $masihAda = PendaftaranOpenTrip::where('keberangkatan_id', $keberangkatan->id)->exists();

        if ($masihAda) {
            return false;
        }

        /*
         | Catatannya varchar(191). Menyambung tanpa memotong membuat
         | penyimpanannya gagal di MySQL ketat, atau terpangkas diam-diam di
         | MySQL longgar — dan yang terpangkas justru sebab penutupannya, satu
         | -satunya keterangan yang akan dicari orang berikutnya.
         */
        $keberangkatan->forceFill([
            'aktif' => false,
            'catatan' => mb_substr(trim(trim((string) $keberangkatan->catatan)."\n".$sebab), 0, 191),
        ])->save();

        return true;
    }
}
