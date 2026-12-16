<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Seluruh perjalanan peserta, bukan cuma tempat ia berhenti.
 |
 | Kuisnya menerbangkan peserta melewati LIMA singgahan sebelum sampai di
 | destinasi akhirnya, dan dua wilayah lagi disodorkan di layar hasil sebagai
 | "kalau bukan ke sana". Semuanya tampil di layar, lalu hilang begitu layar
 | itu bersih sendiri: yang tersimpan hanya destinasi terakhir.
 |
 | Dua kolom ini menyimpan sisanya, dan keduanya dibaca dengan cara yang
 | BERBEDA — itu sebabnya mereka tidak digabung jadi satu kolom:
 |
 |   rute       Singgahan di peta, berurutan. Dipilih dari kecocokan jawaban
 |              DIKURANGI jarak dari singgahan sebelumnya, ditambah undian
 |              kecil pemecah seri — jadi ia bercerita tentang perjalanannya,
 |              bukan tentang minat peserta, dan isinya BOLEH memuat wilayah
 |              yang tidak ada di katalog Orcha. Berguna sebagai bahan
 |              pembuka ("tadi sempat lewat Raja Ampat, ya?"), bukan sebagai
 |              daftar tawaran.
 |   alternatif Dua wilayah terbaik sesudah juaranya. Dinilai dengan aturan
 |              yang sama persis dengan destinasi akhir, DAN sudah disaring
 |              ke katalog Orcha serta ke waktu yang dipunya peserta. Inilah
 |              yang dipakai kalau tawaran pertama ditolak — tanpa disimpan,
 |              staf mengarang gantinya sendiri.
 |
 | Keduanya nullable: baris lama tidak punya isinya, dan peserta yang
 | mengirim ulang dari antrean peramban lama pun harus tetap bisa tersimpan.
 | Data peserta lebih berharga daripada kelengkapan satu kolom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->json('rute')->nullable()->after('tempat');
            $t->json('alternatif')->nullable()->after('rute');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->dropColumn(['rute', 'alternatif']);
        });
    }
};
