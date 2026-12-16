<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Destinasi akhir dan tempat yang DIPILIH peserta di kuis Find Your Journey.
 |
 | Sebelumnya rute kuisnya tetap: tujuh destinasi yang sama untuk semua orang,
 | dan jawaban cuma menentukan kalimat di layar hasil. Jadi tidak ada yang
 | perlu disimpan — semua peserta "pergi" ke tempat yang sama.
 |
 | Sekarang destinasi akhirnya diturunkan dari jawaban, dan di sana peserta
 | memilih SENDIRI tempat mana yang ingin ia datangi lebih dulu. Dua kolom ini
 | menyimpan jawaban itu, dan itulah keterangan paling berguna yang dibawa
 | pulang dari pameran: bukan sekadar "tipe pelancong", melainkan "orang ini
 | mau ke Kawah Ijen". Tanpa menyimpannya, pilihan itu hilang begitu layar
 | hasil ditutup dan staf kembali menebak-nebak saat menghubungi.
 |
 | Keduanya nullable: baris lama tidak punya nilainya, dan peserta yang
 | mengisi borang tanpa sempat memilih tempat tetap harus bisa tersimpan —
 | data peserta lebih berharga daripada kelengkapan satu kolom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->string('wilayah', 80)->nullable()->after('jawaban');
            $t->string('tempat', 120)->nullable()->after('wilayah');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->dropColumn(['wilayah', 'tempat']);
        });
    }
};
