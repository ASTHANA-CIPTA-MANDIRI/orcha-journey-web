<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Channel yang DIKUNCI saat tagihan dibuat — beda dari kolom `channel`.
|
| `channel` diisi BELAKANGAN oleh notifikasi DOKU: lewat apa pelanggan
| akhirnya benar-benar membayar. Kolom ini diisi DI DEPAN: lewat apa ia
| boleh membayar, karena admin sudah menanyakannya di WhatsApp dan memilihkan
| satu saja.
|
| Harus tersimpan, bukan sekadar dikirim ke DOKU sekali jalan, karena
| MulaiPembayaranDoku MEMAKAI ULANG tagihan yang masih hidup. Tanpa kolom ini
| admin yang tadi membuatkan VA BCA lalu diminta pelanggan menggantinya ke
| QRIS akan menerima kembali tautan BCA yang sama — tanpa galat, dan tanpa
| apa pun di layar yang menjelaskan kenapa QRIS-nya tidak muncul.
|
| NULL berarti "semua channel yang aktif di merchant", yaitu perilaku lama
| dan tetap jadi yang dipakai halaman bayar publik.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_pembayaran_doku', function (Blueprint $tabel) {
            $tabel->string('metode')->nullable()->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_pembayaran_doku', function (Blueprint $tabel) {
            $tabel->dropColumn('metode');
        });
    }
};
