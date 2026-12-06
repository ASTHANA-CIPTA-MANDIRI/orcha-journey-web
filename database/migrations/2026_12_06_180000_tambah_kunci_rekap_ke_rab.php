<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penutup buku rekap sebuah trip.
 *
 * Status RAB berhenti di "Selesai", dan sesudah itu angka rekapnya tetap
 * bisa diubah siapa saja kapan saja — berbulan sesudah laporannya
 * dibacakan. Jejak auditnya ada, penguncinya tidak, dan untuk catatan uang
 * itu biasanya yang pertama ditanya pemeriksa.
 *
 * Kuncinya BUKAN status baru pada kolom status. Status menggambarkan
 * perjalanan trip (draf → dikirim → disetujui → selesai → batal);
 * menambahkan "terkunci" ke sana membuat trip yang rekapnya ditutup
 * berhenti terbaca sebagai trip yang selesai, dan setiap saringan status di
 * seluruh aplikasi harus ikut tahu tentangnya.
 *
 * Membuka kunci TIDAK dilarang — yang dilarang adalah membukanya tanpa
 * jejak. Larangan yang tidak bisa ditembus pada akhirnya ditembus lewat
 * basis data, dan di sana tidak ada jejak sama sekali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_rab', function (Blueprint $table) {
            $table->timestamp('rekap_dikunci_pada')->nullable();
            $table->string('rekap_dikunci_oleh', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tbl_rab', function (Blueprint $table) {
            $table->dropColumn(['rekap_dikunci_pada', 'rekap_dikunci_oleh']);
        });
    }
};
