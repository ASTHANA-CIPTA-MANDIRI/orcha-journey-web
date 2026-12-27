<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengembalian dana pembatalan boleh DISIMPAN, bukan cuma ditransfer.
 *
 * Sampai 27 Desember 2026 jalur pengembaliannya hanya satu: transfer balik ke
 * rekening. Kolomnya memang cuma itu — bank, nomor rekening, atas nama, bukti
 * transfer. Padahal dua tempat di kode ini sudah MENJANJIKAN jalur kedua:
 * docblock SaldoController dan PakaiSaldo sama-sama menyebut "pembatalan yang
 * dananya dipilih disimpan" sebagai salah satu asal titipan. Jalur itu tidak
 * pernah dibangun; yang ada cuma kalimatnya.
 *
 * Akibatnya pelanggan yang bilang "uangnya simpan saja, saya ikut trip bulan
 * depan" tidak punya tempat di sistem. Yang terjadi di meja kerja: admin
 * mencatatnya di buku, atau mentransfer balik lalu menerima transfer yang
 * sama lagi dua minggu kemudian — dua biaya admin untuk uang yang tidak
 * pernah perlu bergerak.
 *
 * Bawaannya 'transfer' supaya seluruh baris lama terbaca persis seperti
 * sebelumnya. Kolom yang bawaannya null akan membuat setiap pembatalan lama
 * tampil "caranya belum ditentukan" di layar, padahal semuanya memang
 * ditransfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_pembatalan', function (Blueprint $tabel) {
            $tabel->string('cara_pengembalian', 16)
                ->default('transfer')
                ->after('bukti_transfer');

            /*
             | Titipan yang lahir dari pembatalan ini.
             |
             | Ditautkan lewat id, bukan cuma lewat asal_kode: satu pesanan
             | bisa melahirkan lebih dari satu titipan (kelebihan bayar lalu
             | pembatalan sebagian), dan menelusurinya lewat kode saja
             | memulangkan keduanya tanpa bisa dibedakan mana yang dari sini.
             */
            $tabel->unsignedBigInteger('saldo_id')->nullable()->after('cara_pengembalian');
            $tabel->index('saldo_id');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_pembatalan', function (Blueprint $tabel) {
            $tabel->dropIndex(['saldo_id']);
            $tabel->dropColumn(['cara_pengembalian', 'saldo_id']);
        });
    }
};
