<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dokumen tagihan vendor dan jatuh temponya.
 *
 * DOKUMEN. Selama ini bukti hanya bisa menempel pada PEMBAYARAN, jadi rekap
 * bisa membuktikan uangnya keluar tetapi tidak bisa membuktikan kenapa
 * segitu: invoice vendor yang jadi dasar angka "Rp 7.000.000" tidak punya
 * tempat sama sekali, dan yang tersisa cuma angka yang diketik orang.
 * Kolomnya sengaja sama bentuknya dengan bukti pembayaran — satu lembar
 * utama plus lembar tambahan — karena satu tagihan pun sering berkertas
 * banyak: penawaran, invoice, lalu revisinya.
 *
 * JATUH TEMPO. "Masih kurang bayar Rp 2.000.000" tidak menyebut kapan harus
 * dibayar, jadi tidak ada yang bisa mengingatkan dan tidak ada yang bisa
 * diurutkan. Boleh kosong: sebagian vendor memang dibayar di tempat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_rab_realisasi', function (Blueprint $table) {
            $table->string('bukti')->nullable()->after('tagihan');
            $table->json('bukti_lain')->nullable()->after('bukti');
            $table->json('bukti_riwayat')->nullable()->after('bukti_lain');
            $table->date('jatuh_tempo')->nullable()->after('bukti_riwayat');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_rab_realisasi', function (Blueprint $table) {
            $table->dropColumn(['bukti', 'bukti_lain', 'bukti_riwayat', 'jatuh_tempo']);
        });
    }
};
