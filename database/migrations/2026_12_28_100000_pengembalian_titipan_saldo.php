<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akhir KETIGA sebuah titipan: dikembalikan jadi uang.
 *
 * Sampai 28 Desember 2026 satu baris titipan cuma punya dua akhir — dipakai
 * untuk sebuah pesanan, atau dihapus karena salah catat. Pelanggan yang
 * bilang "saya tidak jadi jalan, tolong dikembalikan saja" tidak punya jalur
 * sama sekali, dan yang terjadi di meja kerja adalah admin mentransfernya
 * lalu MENGHAPUS barisnya supaya tidak terhitung lagi.
 *
 * Itulah cacat yang ditutup kolom-kolom ini. Menghapus baris menghilangkan
 * jejak uang yang BENAR-BENAR keluar dari rekening kantor: titipannya lenyap
 * dari daftar, transfernya ada di mutasi bank, dan tidak ada satu pun baris
 * yang menghubungkan keduanya. Enam bulan kemudian yang tersisa cuma
 * pengeluaran tanpa sebab.
 *
 * Kenapa `dikembalikan_nominal` berdiri sendiri, tidak cukup `nominal`:
 * baris titipan TIDAK BOLEH diubah nominalnya — itu doktrin tabel ini sejak
 * awal, karena justru angka semula yang dipersoalkan pelanggan setengah
 * tahun kemudian. Jadi kalau yang dikembalikan cuma sebagian, barisnya
 * ditutup apa adanya, sisanya berdiri sebagai baris baru, dan kolom ini yang
 * menyimpan berapa yang sungguh-sungguh berpindah rekening.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_saldo_pelanggan', function (Blueprint $tabel) {
            $tabel->timestamp('dikembalikan_pada')->nullable()->after('terpakai_kode')->index();

            // Berapa yang SUNGGUH kembali. Lihat docblock di atas: bukan
            // kemubaziran atas `nominal`, melainkan satu-satunya tempat
            // angka itu ada pada pengembalian sebagian.
            $tabel->unsignedBigInteger('dikembalikan_nominal')->nullable()->after('dikembalikan_pada');

            // transfer | tunai. Dibedakan, bukan dilebur jadi keterangan
            // bebas: yang mencocokkan mutasi bank di akhir bulan perlu bisa
            // MENYARING yang lewat rekening, dan "Tunai di loket" yang
            // terselip di kolom teks bebas akan ikut tercari.
            $tabel->string('dikembalikan_cara', 16)->nullable()->after('dikembalikan_nominal');

            // Ke mana: "BCA 1234567890 a.n. Bu Eva", atau "Tunai di loket".
            $tabel->string('dikembalikan_ke', 191)->nullable()->after('dikembalikan_cara');
            $tabel->string('dikembalikan_oleh', 120)->nullable()->after('dikembalikan_ke');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_saldo_pelanggan', function (Blueprint $tabel) {
            $tabel->dropIndex(['dikembalikan_pada']);
            $tabel->dropColumn([
                'dikembalikan_pada',
                'dikembalikan_nominal',
                'dikembalikan_cara',
                'dikembalikan_ke',
                'dikembalikan_oleh',
            ]);
        });
    }
};
