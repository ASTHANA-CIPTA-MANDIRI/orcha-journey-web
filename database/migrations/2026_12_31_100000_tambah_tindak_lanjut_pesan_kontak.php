<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tindak lanjut pesan kontak: dibalas, ditangani siapa, catatan, dan arsip.
 *
 * Sampai hari ini satu-satunya yang tercatat dari sebuah pesan kontak adalah
 * "sudah dibaca". PesanController sendiri sudah menuliskan keberatannya:
 * yang sebenarnya ingin diketahui admin adalah mana yang belum DIJAWAB, dan
 * "dibaca" cuma dipakai sebagai pengganti karena balasannya dikirim lewat
 * WhatsApp di luar sistem ini.
 *
 * Keberatan itu benar untuk balasan yang diketik sendiri di ponsel. Tetapi
 * tombol "Balas via WA" ADA di lemon, dan penekanannya bisa dicatat — jadi
 * penggantinya tidak perlu dipakai selamanya.
 *
 * Empat hal yang ditambahkan, masing-masing karena satu hal yang selama ini
 * tidak punya tempat:
 *
 *   dibalas_pada / dibalas_oleh  Pesan yang sudah dijawab berhenti ikut
 *                                antre. Tanpa ini kotak masuk yang semuanya
 *                                "sudah dibaca" tidak membedakan yang sudah
 *                                dijawab dari yang cuma dibuka lalu ditutup.
 *   ditangani_oleh               Dua admin bisa membalas pesan yang sama,
 *                                dan pelanggan menerima dua jawaban berbeda.
 *   catatan                      "Sudah ditelepon, minta ditawari Januari"
 *                                selama ini tidak punya tempat selain ingatan.
 *   diarsip_pada / arsip_alasan  Spam yang lolos honeypot menginap selamanya
 *                                dan ikut menggelembungkan angka di lonceng.
 *                                DIARSIP, bukan dihapus: yang sudah masuk
 *                                adalah kiriman orang, dan menghapusnya
 *                                menghilangkan jejak kalau ternyata keliru.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_pesan_kontak', function (Blueprint $table) {
            $table->timestamp('dibalas_pada')->nullable()->after('dibaca_pada');
            $table->string('dibalas_oleh', 120)->nullable()->after('dibalas_pada');
            $table->string('ditangani_oleh', 120)->nullable()->after('dibalas_oleh');
            $table->text('catatan')->nullable()->after('ditangani_oleh');
            $table->timestamp('diarsip_pada')->nullable()->after('catatan');
            $table->string('arsip_alasan', 160)->nullable()->after('diarsip_pada');

            // Dua saringan yang dipakai di SETIAP pemuatan daftar: yang
            // terarsip disingkirkan, dan angka lonceng dihitung dari yang
            // belum dibaca & belum diarsip.
            $table->index('diarsip_pada');
            $table->index('dibalas_pada');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_pesan_kontak', function (Blueprint $table) {
            $table->dropIndex(['diarsip_pada']);
            $table->dropIndex(['dibalas_pada']);
            $table->dropColumn([
                'dibalas_pada', 'dibalas_oleh', 'ditangani_oleh',
                'catatan', 'diarsip_pada', 'arsip_alasan',
            ]);
        });
    }
};
