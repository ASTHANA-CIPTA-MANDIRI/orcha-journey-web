<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Absensi hari H: siapa yang sudah benar-benar naik.
 *
 * Dikerjakan di kertas sampai hari ini. Akibatnya bukan soal kerapian: peserta
 * yang tertinggal baru diketahui setelah bus jalan, dan satu-satunya daftar
 * yang bisa dicocokkan ada di tangan satu tour leader di jalan tol.
 *
 * SATU BARIS = SATU ORANG HADIR. Tidak ada baris "tidak hadir", dan itu
 * disengaja: ketiadaan baris sudah berarti belum naik, sedangkan menyimpan
 * keduanya berarti ada keadaan ketiga — baris bertanda tidak hadir yang
 * sebenarnya belum diperiksa siapa pun — dan keadaan ketiga itulah yang
 * membuat angka "40 dari 44" tidak bisa dipercaya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_absensi_peserta', function (Blueprint $tabel) {
            $tabel->id();

            $tabel->foreignId('keberangkatan_id')->constrained('tbl_paket_keberangkatan')->cascadeOnDelete();

            /*
             | Pesertanya dikenali lewat KUNCI "idPendaftaran:urutan"
             | (App\Support\KunciPeserta), bukan lewat namanya.
             |
             | Dua peserta bernama sama dalam satu rombongan bukan hal aneh —
             | ayah dan anak, dua Rani di satu kelas — dan kunci bernama
             | membuat satu centang menghadirkan dua orang. Di hari H, di
             | parkiran, kesalahan itu tidak akan pernah ketahuan sampai
             | busnya kurang satu orang.
             */
            $tabel->string('kunci', 32);
            $tabel->string('kode_pendaftaran', 32)->index();

            // Nama disimpan sebagai POTRET, untuk dibaca manusia. Kuncinya
            // tetap yang menentukan: peserta yang namanya diganti setelah
            // dicentang tetap orang yang sama di kursi yang sama.
            $tabel->string('nama_peserta', 120)->nullable();

            $tabel->timestamp('hadir_pada');
            $tabel->string('catatan', 191)->nullable();
            $tabel->string('dicatat_oleh', 120)->nullable();
            $tabel->timestamps();

            /*
             | Satu orang tidak bisa hadir dua kali.
             |
             | Tanpa ini, dua tour leader yang mencentang orang yang sama
             | menghasilkan dua baris, dan hitungan "sudah naik" melampaui
             | jumlah pesertanya — angka yang mustahil, dan yang membacanya
             | akan menyimpulkan absensinya rusak seluruhnya.
             */
            $tabel->unique(['keberangkatan_id', 'kunci']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_absensi_peserta');
    }
};
