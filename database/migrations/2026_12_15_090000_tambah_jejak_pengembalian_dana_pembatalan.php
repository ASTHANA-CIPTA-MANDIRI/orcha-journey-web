<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uang yang dikirim balik harus meninggalkan jejak: berapa, kapan, buktinya,
 * dan siapa yang mencatatnya.
 *
 * Sebelum ini yang tersimpan pada sebuah pembatalan hanya statusnya. Status
 * 'dana_dikirim' berarti "sudah ditransfer" tanpa satu pun angka di
 * belakangnya — berapa yang benar-benar berangkat, ke rekening mana, hari apa,
 * dan atas keputusan siapa tidak tercatat di mana pun. Yang ada cuma
 * potongan_ditetapkan, dan itu niat, bukan peristiwa: potongan boleh berubah
 * sesudah transfernya berangkat dan tidak ada yang tahu.
 *
 * Akibatnya persis cacat yang dulu melahirkan tabel titipan saldo: pelanggan
 * menagih kedua kali, dan tidak ada satu angka pun yang bisa membantahnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_pembatalan', function (Blueprint $table) {
            // Nullable, bukan default 0. Nol adalah jawaban yang sah —
            // "potongannya sebesar seluruh pembayaran, tidak ada yang
            // kembali" — dan itu harus bisa dibedakan dari "belum dicatat".
            // Default 0 menghapus perbedaan itu untuk selamanya.
            $table->unsignedBigInteger('nominal_dikembalikan')->nullable()->after('potongan_ditetapkan');

            // Tanggal, bukan timestamp: yang dipersoalkan pelanggan adalah
            // hari transfernya, dan itu yang tertera di mutasi bank.
            $table->date('dikembalikan_pada')->nullable()->after('nominal_dikembalikan');

            $table->string('bukti_transfer')->nullable()->after('dikembalikan_pada');
            $table->string('dicatat_oleh')->nullable()->after('bukti_transfer');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_pembatalan', function (Blueprint $table) {
            $table->dropColumn([
                'nominal_dikembalikan',
                'dikembalikan_pada',
                'bukti_transfer',
                'dicatat_oleh',
            ]);
        });
    }
};
