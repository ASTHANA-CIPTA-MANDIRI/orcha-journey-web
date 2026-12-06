<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengeluaran tak terduga yang TIDAK pernah ada di RAB.
 *
 * Ban bocor, parkir dadakan, denda, tip porter. Sebelum ini tidak ada
 * tempatnya: satu-satunya cara mencatatnya adalah menambahkannya ke RAB —
 * yang menaikkan modal rencana, menggeser untung rencana, dan membuat
 * penawaran yang sudah disetujui pelanggan terbaca berbeda dari yang
 * ditandatangani.
 *
 * Barisnya tetap tinggal di tabel yang sama supaya ikut memakai seluruh
 * perkakas yang sudah ada — tagihan, PIC, pembayaran, bukti transfer,
 * riwayat ganti bukti. Yang membedakannya cuma penanda ini.
 *
 * Harga satuannya SELALU nol: uangnya hidup di realisasi (tagihan), bukan di
 * rencana. Jadi sekalipun ada tempat yang lupa menyaring penanda ini, tidak
 * ada satu rupiah pun yang bergeser — dijaga HitungRabLuarRabTest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_rab_biaya', function (Blueprint $t) {
            $t->boolean('di_luar_rab')->default(false)->after('catatan');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_rab_biaya', function (Blueprint $t) {
            $t->dropColumn('di_luar_rab');
        });
    }
};
