<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Terjemahan ISI katalog — destinasi, paket, kendaraan.
 |
 | Bukan terjemahan teks program; yang itu tetap di lang/en.json. Yang ini
 | untuk yang diketik admin lewat lemon: nama destinasi, keterangannya, nama
 | paket, daftar fasilitas, dan seterusnya.
 |
 | Disimpan di tabel terpisah, BUKAN sebagai kolom tambahan di tiap tabel.
 | Alasannya:
 |
 | 1. Menambah bahasa ketiga nanti tidak perlu migrasi baru lagi.
 | 2. Tabel katalognya tidak ikut melebar, dan lemon yang menulis lewat API
 |    tidak perlu tahu apa-apa soal kolom baru.
 | 3. Baris terjemahan boleh tidak ada. Itu keadaan yang normal, bukan cacat:
 |    halaman Inggris memulangkan teks Indonesianya, bukan kolom kosong.
 |
 | KUNCINYA sidik jari teks sumber, dan itu bagian terpenting di sini.
 | Tanpa sidik jari, admin yang memperbaiki satu kata di lemon meninggalkan
 | terjemahan Inggris yang masih bercerita versi lama — dua halaman yang
 | mengatakan hal berbeda, tanpa satu pun galat yang menandainya, dan yang
 | menemukannya pelanggan. Dengan sidik jari, terjemahan yang sumbernya
 | berubah otomatis dianggap kedaluwarsa dan halaman Inggris jatuh kembali ke
 | Bahasa Indonesia sampai terjemahan barunya jadi. Jatuh ke bahasa yang
 | benar jauh lebih baik daripada tampil dalam bahasa yang salah isinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_terjemahan', function (Blueprint $tabel) {
            $tabel->id();

            // Morph ditulis manual, bukan morphs(), supaya nama indeksnya
            // pendek — lihat catatan soal batas 64 huruf di migrasi lain.
            $tabel->string('sumber_tipe', 120);
            $tabel->unsignedBigInteger('sumber_id');

            $tabel->string('kolom', 60);
            $tabel->string('bahasa', 5)->default('en');

            $tabel->longText('teks');

            /*
             | sha1 teks sumbernya saat terjemahan ini dibuat. Begitu teks
             | Indonesianya diubah, sidik jarinya tidak cocok lagi dan
             | terjemahan ini berhenti dipakai dengan sendirinya.
             */
            $tabel->char('sidik_jari', 40);

            /*
             | otomatis = hasil mesin, boleh ditimpa mesin lagi kapan saja.
             | manual   = ditulis atau diperbaiki orang; mesin TIDAK pernah
             |            menimpanya, karena perbaikan tangan selalu lebih
             |            benar daripada tebakan mesin.
             */
            $tabel->enum('sumber', ['otomatis', 'manual'])->default('otomatis');

            $tabel->timestamps();

            $tabel->unique(['sumber_tipe', 'sumber_id', 'kolom', 'bahasa'], 'terjemahan_satu_baris');
            $tabel->index(['sumber_tipe', 'sumber_id'], 'terjemahan_pemilik');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_terjemahan');
    }
};
