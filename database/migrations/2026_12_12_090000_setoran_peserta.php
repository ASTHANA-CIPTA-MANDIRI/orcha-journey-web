<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Setoran per peserta: siapa di rombongan yang sudah menyetor ke panitianya.
 *
 * Pertanyaan ini ditanyakan setiap hari pada rombongan study tour dan tidak
 * punya tempat di mana pun. Yang tersimpan sekarang cuma uang yang sampai ke
 * KAMI — satu baris "transfer Rp 20.000.000 dari panitia" — sementara yang
 * ditanyakan bendahara kelas adalah "Rani sudah bayar belum?". Jawabannya ada
 * di buku tulis, dan buku tulis itu hilang bersama orangnya.
 *
 * YANG MENENTUKAN, dan ini bukan soal teknis: setoran di tabel ini TIDAK
 * mengurangi tagihan pesanan. Uangnya ada di tangan panitia, belum di kas
 * kami. Menjumlahkannya ke pembayaran berarti laporan kami mengakui uang yang
 * belum pernah masuk rekening — dan omzet yang mengakui uang orang lain adalah
 * cacat yang paling sulit ditemukan belakangan, karena angkanya kelihatan
 * masuk akal.
 *
 * Justru SELISIHNYA yang berharga: "panitia sudah mengumpulkan Rp 30 juta,
 * yang sampai ke kami Rp 20 juta". Sebelum tabel ini ada, selisih itu tidak
 * bisa dihitung siapa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_setoran_peserta', function (Blueprint $tabel) {
            $tabel->id();

            /*
             | Pesanannya dipegang lewat KODE, sama seperti konfirmasi
             | pembayaran — bukan relasi keras. Pendaftaran bisa digabungkan
             | atau dipindahkan paketnya, dan kodenya yang ikut dibawa.
             */
            $tabel->string('kode_pendaftaran', 32)->index();

            /*
             | Pesertanya dikenali lewat NAMANYA, dan itu bukan kelalaian:
             | peserta di Orcha tidak punya tabel sendiri maupun id — ia baris
             | dalam larik JSON di pendaftarannya. Menambahkan id peserta
             | sekarang berarti memigrasi seluruh larik peserta yang sudah
             | tersimpan, dan setiap layar yang membacanya.
             |
             | Akibat yang harus diterima: peserta yang namanya DIGANTI
             | kehilangan sambungan ke setorannya. Itu sebabnya penggantian
             | nama sudah punya riwayatnya sendiri di pendaftaran — yang
             | menelusurinya bisa mencocokkan dari sana.
             */
            $tabel->string('nama_peserta', 120);

            $tabel->unsignedBigInteger('nominal');
            $tabel->date('tanggal');

            // Tunai atau transfer — ke PANITIA, bukan ke kami. Dipakai saat
            // ada yang mempersoalkan: uang tunai tidak punya mutasi yang bisa
            // dibuka, dan itu perlu terlihat sebelum dipersoalkan.
            $tabel->string('cara', 20)->nullable();
            $tabel->string('catatan', 191)->nullable();

            $tabel->string('dicatat_oleh', 120)->nullable();
            $tabel->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_setoran_peserta');
    }
};
