<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pemasukan lain sebuah trip: fee, komisi, cashback dari vendor.
 *
 * Uang yang MASUK karena trip ini berjalan — fee booking dari kolam renang,
 * komisi dari resto, cashback vendor. Sebelum ini tidak punya tempat sama
 * sekali: ketiga angka rekap (RAB, tagihan vendor, dibayar) semuanya tentang
 * uang keluar, dan baris biaya menolak nominal di bawah satu.
 *
 * TABEL SENDIRI, bukan baris biaya bertanda minus. Baris biaya dijumlahkan
 * di belasan tempat — total RAB, per kategori, per vendor, PDF internal,
 * peringatan "harga masih Rp 0" — dan angka bertanda minus di sana akan
 * mengurangi modal rencana, menggeser untung rencana, lalu membuat penawaran
 * yang sudah disetujui pelanggan terbaca berbeda dari yang ditandatangani.
 * Pemisahan inilah yang membuatnya mustahil.
 *
 * Buktinya berlembar-lembar seperti bukti pembayaran, dan ditaruh di folder
 * rahasia yang sama: kwitansi fee memuat nama dan nominal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_rab_pemasukan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rab_id')->constrained('tbl_rab')->cascadeOnDelete();
            /*
             | Vendor BOLEH kosong: fee sering datang dari pihak yang tidak
             | punya baris di RAB sama sekali — justru itu sebabnya jalur ini
             | ada. Yang wajib cuma namanya.
             */
            $table->foreignId('vendor_id')->nullable()->constrained('tbl_vendor')->nullOnDelete();
            $table->string('nama', 150);
            // SELALU positif, sama seperti nominal pembayaran. Arahnya
            // ditentukan oleh tabelnya, bukan oleh tanda angkanya.
            $table->unsignedBigInteger('nominal');
            $table->date('tanggal')->nullable();
            $table->string('bukti')->nullable();
            $table->json('bukti_lain')->nullable();
            $table->json('bukti_riwayat')->nullable();
            $table->string('catatan', 500)->nullable();
            $table->string('oleh', 120)->nullable();
            $table->timestamps();

            $table->index('rab_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_rab_pemasukan');
    }
};
