<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Peserta Find Your Journey akhirnya punya TINDAK LANJUT — dan vouchernya
 | punya wujud.
 |
 | Layar ini duduk di menu "Calon Pelanggan" bersama Pesan Kontak dan Daftar
 | Tunggu. Keduanya mencatat siapa yang sudah dihubungi, oleh siapa, dan apa
 | hasilnya; FYJ tidak mencatat apa pun. Sesudah pameran dua ratus peserta,
 | dua staf yang menelepon tidak punya cara menghindari menelepon orang yang
 | sama dua kali, dan tidak ada yang bisa menjawab "tinggal berapa".
 |
 | Dan kode voucher yang dijanjikan halaman kuis ("Diskon spesial pameran")
 | selama ini tidak muncul di satu baris pun di luar tabel ini: tidak ada
 | penukaran, tidak ada batas pakai, tidak ada kedaluwarsa. Orang datang
 | membawa kode, staf memutuskan sendiri potongannya, dan kode yang sama bisa
 | dipakai sepuluh kali tanpa ada yang tahu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            // ===== Tindak lanjut =====
            $t->timestamp('dihubungi_pada')->nullable()->after('diisi_pada');
            $t->string('dihubungi_oleh', 120)->nullable()->after('dihubungi_pada');
            $t->text('catatan')->nullable()->after('dihubungi_oleh');

            /*
             | ===== Voucher =====
             |
             | Dipakai SEKALI. Waktunya disimpan, bukan sekadar penanda
             | benar/salah: pertanyaan yang sungguh diajukan nanti "kapan
             | dipakainya", dan penanda benar/salah tidak bisa menjawabnya
             | tanpa menebak dari kolom lain.
             |
             | Pendaftarannya ditautkan lewat KODE, bukan id — sama seperti
             | kode rujukan, dan dengan alasan yang sama: kodenya tidak pernah
             | berganti, jadi tautannya tetap sah bahkan bila barisnya suatu
             | saat dibuat ulang.
             */
            $t->timestamp('voucher_dipakai_pada')->nullable()->after('catatan');
            $t->string('voucher_kode_pendaftaran', 32)->nullable()->after('voucher_dipakai_pada');

            /*
             | ===== Jadi pesanan =====
             |
             | Terpisah dari voucher, dan harus terpisah: orang bisa memesan
             | tanpa memakai vouchernya (lupa, hilang, atau kedaluwarsa), dan
             | voucher bisa dipakai orang lain yang membawa kodenya. Yang
             | menjawab "boothnya menghasilkan berapa pesanan" kolom INI,
             | bukan kolom voucher.
             */
            $t->timestamp('pesanan_pada')->nullable()->after('voucher_kode_pendaftaran');
            $t->string('pesanan_kode', 32)->nullable()->after('pesanan_pada');
        });

        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            /*
             | Indeks untuk saringan yang BARU BISA ADA sesudah ini.
             |
             | `rencana` yang paling mendesak: saringannya sudah lama ada di
             | layar lemon dan selama ini DIABAIKAN diam-diam oleh API —
             | terukur, 78 baris tetap 78 baris. Begitu ia benar-benar
             | menyaring, ia juga benar-benar memindai tabel.
             |
             | `wa` untuk mengenali orang yang sama mengisi dua kali, dan
             | `diisi_pada` untuk menyaring per pameran: satu booth, satu
             | rentang tanggal, satu daftar untuk ditelepon.
             */
            $t->index('rencana', 'fyj_rencana_idx');
            $t->index('tipe', 'fyj_tipe_idx');
            $t->index('wa', 'fyj_wa_idx');
            $t->index('diisi_pada', 'fyj_diisi_idx');
            $t->index('dihubungi_pada', 'fyj_dihubungi_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->dropIndex('fyj_rencana_idx');
            $t->dropIndex('fyj_tipe_idx');
            $t->dropIndex('fyj_wa_idx');
            $t->dropIndex('fyj_diisi_idx');
            $t->dropIndex('fyj_dihubungi_idx');
            $t->dropColumn([
                'dihubungi_pada', 'dihubungi_oleh', 'catatan',
                'voucher_dipakai_pada', 'voucher_kode_pendaftaran',
                'pesanan_pada', 'pesanan_kode',
            ]);
        });
    }
};
