<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lembar bukti TAMBAHAN untuk satu pembayaran.
 *
 * Satu kali uang keluar sering punya lebih dari selembar kertas: kwitansi
 * vendor, nota, dan bukti transfer bank — atau satu kwitansi yang difoto dua
 * halaman. Sebelum ini slotnya cuma satu, jadi lembar kedua hanya bisa masuk
 * lewat "Ganti bukti", yang MENGARSIPKAN lembar pertama: berkasnya tetap di
 * cakram, tetapi hilang dari layar, dan itu terbaca seperti bukti hilang.
 *
 * `bukti` tetap jadi lembar utama supaya seluruh pembacaan yang sudah ada
 * tidak berubah artinya; kolom ini menampung sisanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_rab_realisasi_bayar', function (Blueprint $table) {
            $table->json('bukti_lain')->nullable()->after('bukti');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_rab_realisasi_bayar', function (Blueprint $table) {
            $table->dropColumn('bukti_lain');
        });
    }
};
