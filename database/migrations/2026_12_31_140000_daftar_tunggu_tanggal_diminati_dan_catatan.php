<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tiga hal yang hilang dari daftar tunggu (31 Des 2026).
 *
 * 1. keberangkatan_diminati_id — TANGGAL yang ditunggu orangnya.
 *
 *    Antreannya selama ini per PAKET. Paket Bromo dengan enam tanggal
 *    menampung satu antrean campur: orang yang cuma bisa Februari ikut
 *    dikabari untuk kursi Januari, dan sebaliknya. Boleh kosong — "tanggal
 *    mana saja" adalah jawaban yang sah, dan memaksanya memilih akan
 *    mengurangi orang yang mengisi borangnya.
 *
 * 2. catatan — apa yang dikatakan orangnya di telepon.
 *
 *    "Minta dikabari Februari saja", "rombongannya berubah jadi enam".
 *    Tanpa tempatnya, keterangan itu hidup di kepala satu orang dan ikut
 *    hilang saat ia libur. Persis masalah yang sudah dipecahkan di Pesan
 *    Kontak sehari sebelumnya.
 *
 * 3. Indeks pada travel_package_id + dikabari_pada.
 *
 *    Dipakai pelepas kursi otomatis tiap jam dan hitungan penanda. Tanpa
 *    indeksnya keduanya memindai seluruh tabel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_daftar_tunggu', function (Blueprint $tabel) {
            $tabel->unsignedBigInteger('keberangkatan_diminati_id')->nullable()->after('keberangkatan_id');
            $tabel->text('catatan')->nullable()->after('dihubungi_oleh');

            $tabel->index('keberangkatan_diminati_id', 'tunggu_diminati_idx');
            $tabel->index(['travel_package_id', 'dikabari_pada'], 'tunggu_paket_kabar_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_daftar_tunggu', function (Blueprint $tabel) {
            $tabel->dropIndex('tunggu_diminati_idx');
            $tabel->dropIndex('tunggu_paket_kabar_idx');
            $tabel->dropColumn(['keberangkatan_diminati_id', 'catatan']);
        });
    }
};
