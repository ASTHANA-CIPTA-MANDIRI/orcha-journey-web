<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kelebihan bayar yang dipilih DIKEMBALIKAN akhirnya punya tempat.
 *
 * Dua pintu kelebihan bayar (verifikasi bukti transfer dan perpindahan
 * paket) sama-sama menanyakan "dikembalikan atau disimpan jadi titipan".
 * Pilihan "titipan" melahirkan satu baris di tbl_saldo_pelanggan. Pilihan
 * "dikembalikan" sampai hari ini melahirkan NOL baris — cuma satu catatan
 * di jejak audit, yang tidak pernah dibuka sampai ada yang mencarinya.
 *
 * Akibatnya persis sama dengan cacat yang ditambal 27 Desember: kami
 * berutang sejumlah uang kepada seseorang, pesanannya sudah lunas, tripnya
 * jalan, dan satu-satunya yang mengingat utang itu adalah pelanggan.
 *
 * Yang ditambahkan BUKAN tabel baru, melainkan satu penanda. Kelebihan yang
 * akan dikembalikan dan kelebihan yang disimpan adalah KEWAJIBAN YANG SAMA;
 * yang berbeda cuma cara menyelesaikannya. Menaruhnya di tabel yang sama
 * berarti satu layar, satu angka "masih kami pegang", dan satu tombol
 * "Kembalikan jadi uang" yang sudah ada sejak 28 Desember.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_saldo_pelanggan', function (Blueprint $table) {
            /*
             | Bawaannya false, dan itu benar untuk SELURUH baris yang sudah
             | ada: sampai hari ini satu-satunya cara sebuah baris lahir
             | adalah pilihan "simpan jadi titipan".
             |
             | Diberi index karena ia dipakai sebagai saringan daftar, bukan
             | cuma dibaca per baris — "siapa saja yang menunggu uangnya
             | kembali" adalah pertanyaan yang ditanyakan ke daftar.
             */
            $table->boolean('minta_kembali')->default(false)->index()->after('alasan');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_saldo_pelanggan', function (Blueprint $table) {
            $table->dropIndex(['minta_kembali']);
            $table->dropColumn('minta_kembali');
        });
    }
};
