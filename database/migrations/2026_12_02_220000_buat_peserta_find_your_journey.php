<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Peserta kuis "Find Your Journey".
 |
 | Halamannya aslinya menyimpan lewat fasilitas basis data claude.ai. Di situs
 | Orcha fasilitas itu tidak ada, dan kodenya jatuh ke localStorage peramban
 | pengunjung — artinya tiap orang menyimpan di HP-nya sendiri dan tidak ada
 | satu pun yang bisa dikumpulkan. Tabel inilah penggantinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_peserta_fyj', function (Blueprint $t) {
            $t->id();

            /*
             | Kode voucher jadi kunci alami, dan UNIK.
             |
             | Halaman mengirim ulang data yang sempat gagal terkirim (antrean
             | di localStorage). Tanpa kunci unik, satu peserta bisa masuk
             | berkali-kali dan jumlah peserta di laporan menggelembung tanpa
             | ada yang sadar. Kodenya dibuat di peramban dan memang sudah
             | dipakai sebagai identitas di layar hasil.
             */
            $t->string('voucher', 24)->unique();

            $t->string('nama', 120);
            $t->string('wa', 30);
            $t->string('email', 150)->nullable();
            $t->string('instansi', 150)->nullable();
            $t->string('jabatan', 120)->nullable();

            // Boleh lebih dari satu layanan → disimpan sebagai senarai.
            $t->json('minat')->nullable();

            $t->string('rencana', 40)->nullable();
            $t->string('gathering', 40)->nullable();

            // Hasil kuis: tipe pelancong + jawaban mentahnya ("EFKTE"),
            // disimpan supaya hasilnya bisa dihitung ulang bila rumusnya
            // berubah — tanpa itu, riwayat lama tidak bisa ditafsirkan lagi.
            $t->string('tipe', 40)->nullable();
            $t->string('jawaban', 20)->nullable();

            /*
             | Waktu pengisian menurut PERAMBAN, terpisah dari created_at.
             |
             | Antrean yang gagal terkirim bisa baru sampai berjam-jam
             | kemudian; created_at mencatat kapan server menerimanya,
             | kolom ini kapan pesertanya benar-benar mengisi.
             */
            $t->timestamp('diisi_pada')->nullable();

            $t->string('ip', 45)->nullable();
            $t->timestamps();

            $t->index('created_at');
            $t->index('gathering');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_peserta_fyj');
    }
};
