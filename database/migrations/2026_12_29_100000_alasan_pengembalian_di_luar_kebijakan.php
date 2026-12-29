<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengembalian yang MELAMPAUI kebijakan harus menyebutkan alasannya.
 *
 * Sampai 29 Desember 2026 satu-satunya pagar pada nominal pengembalian adalah
 * "tidak melebihi yang pernah dibayar" (dikurangi bagian peserta yang tetap
 * berangkat). Tangga potongan di /kebijakan-pengembalian — 25%, 50%, 100%
 * tergantung kapan pembatalan diajukan — dihitung, ditampilkan, dan setelah
 * itu tidak mengikat apa pun. Admin bisa mengembalikan seluruh uang pada
 * pembatalan H-2 yang menurut kebijakan tidak mendapat pengembalian sama
 * sekali, dengan satu klik dan tanpa satu baris keterangan pun.
 *
 * Yang hilang bukan cuma uangnya. Kebijakan yang tertulis di halaman publik
 * tetapi tidak pernah mengikat di meja kerja berhenti bisa dipakai sebagai
 * jawaban: pelanggan berikutnya yang menerima potongan 50% akan mendengar
 * bahwa orang lain kemarin menerima penuh, dan tidak ada yang bisa
 * menjelaskan bedanya.
 *
 * Kolom ini TIDAK menutup pintunya — kebijakannya sendiri menyebut
 * pengecualian: pembatalan yang datang dari pihak kami, unit rusak tanpa
 * pengganti, kesepakatan menjadwal ulang. Yang dituntut cuma alasannya
 * tertulis dan tersimpan, supaya pengecualian bisa dibedakan dari kelalaian
 * saat dibaca kembali enam bulan kemudian.
 *
 * Nullable, dan baris lama tetap null: pengembalian yang masih di dalam
 * kebijakan memang tidak perlu alasan apa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_pembatalan', function (Blueprint $tabel) {
            $tabel->text('alasan_di_luar_kebijakan')->nullable()->after('catatan_admin');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_pembatalan', function (Blueprint $tabel) {
            $tabel->dropColumn('alasan_di_luar_kebijakan');
        });
    }
};
