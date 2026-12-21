<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan internal pada pesanan sewa.
 *
 * Kolom `catatan` yang sudah ada itu milik PENYEWA — datang dari borang
 * publik, dan penyewa bisa membacanya kembali di halaman pesanannya. Jadi
 * "penyewa ini pernah telat dua hari dan susah dihubungi" tidak punya tempat
 * tinggal selain kepala admin yang kebetulan menerima teleponnya.
 *
 * Pendaftaran trip sudah punya kolom ini sejak lama; sewa belum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_penyewaan_kendaraan', function (Blueprint $tabel) {
            $tabel->text('catatan_internal')->nullable()->after('catatan');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_penyewaan_kendaraan', function (Blueprint $tabel) {
            $tabel->dropColumn('catatan_internal');
        });
    }
};
