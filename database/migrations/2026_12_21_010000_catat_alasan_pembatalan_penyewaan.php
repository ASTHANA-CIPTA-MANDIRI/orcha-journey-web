<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Pembatalan sewa yang beralasan.
 |
 | Sebelum ini status 'batal' bisa dipasang tanpa satu kata pun — dan tiga
 | bulan kemudian tidak ada yang bisa menjawab kenapa pesanan itu batal.
 | Pertanyaannya nyata: vendor yang sering membuat pesanan batal karena
 | unitnya ternyata tidak ada harus bisa dibedakan dari penyewa yang memang
 | berubah rencana, dan itu cuma bisa dilihat kalau alasannya tercatat.
 |
 | Dipisah dari tbl_pembatalan, yang bentuknya pengajuan pengembalian dana
 | lengkap dengan rekening: pembatalan sewa oleh admin bukan pengajuan, dan
 | menaruhnya di sana membuat antrean pengembalian dana penuh baris yang
 | tidak pernah perlu ditransfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_penyewaan_kendaraan', function (Blueprint $table) {
            $table->string('alasan_pembatalan', 40)->nullable()->after('status');
            $table->text('catatan_pembatalan')->nullable()->after('alasan_pembatalan');
            $table->timestamp('dibatalkan_pada')->nullable()->after('catatan_pembatalan');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_penyewaan_kendaraan', function (Blueprint $table) {
            $table->dropColumn(['alasan_pembatalan', 'catatan_pembatalan', 'dibatalkan_pada']);
        });
    }
};
