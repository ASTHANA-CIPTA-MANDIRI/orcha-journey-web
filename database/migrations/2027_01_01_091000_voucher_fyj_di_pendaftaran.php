<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Voucher pameran bisa dipakai saat mendaftar.
 |
 | Bentuknya SENGAJA kembar dengan kode rujukan yang sudah ada — kolom kode,
 | kolom potongan yang dibekukan, indeks pada kodenya. Dua potongan yang
 | mekanismenya mirip tetapi bentuk datanya berbeda akan dibaca salah oleh
 | laporan berikutnya; yang kembar bisa dibaca sekali.
 |
 | Bedanya dengan kode rujukan tegas, dan keduanya memang boleh dipakai
 | bersamaan dalam satu pendaftaran:
 |
 |   kode rujukan — dibawa ALUMNI untuk mengajak orang baru, berlaku selamanya
 |                  selama kodenya aktif, dan pemiliknya mendapat imbalan.
 |   voucher FYJ  — dibawa PENGUNJUNG BOOTH yang mengisi kuis, berlaku sekali
 |                  saja, kedaluwarsa, dan tidak ada imbalan untuk siapa pun.
 |
 | potongan_voucher DIBEKUKAN di barisnya, persis seperti potongan_promo dan
 | potongan_rujukan: nilainya berubah tiap musim pameran, dan tanpa dibekukan
 | laporan bulan lalu ikut bergeser tiap kali angka hari ini disunting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_pendaftaran_open_trip', function (Blueprint $t) {
            $t->string('voucher_fyj', 24)->nullable()->after('imbalan_dibayar_pada');
            $t->unsignedInteger('potongan_voucher')->default(0)->after('voucher_fyj');
            $t->index('voucher_fyj', 'pendaftaran_voucher_fyj_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_pendaftaran_open_trip', function (Blueprint $t) {
            $t->dropIndex('pendaftaran_voucher_fyj_idx');
            $t->dropColumn(['voucher_fyj', 'potongan_voucher']);
        });
    }
};
