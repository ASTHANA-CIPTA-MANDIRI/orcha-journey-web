<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Siapa saja yang sudah ditanya untuk satu pesanan sewa, dan jawabannya apa.
 *
 * Yang hilang selama ini: kolom vendor_id di pesanan hanya merekam vendor yang
 * AKHIRNYA dipakai. Tiga vendor yang ditelepon lebih dulu — satu tidak punya
 * unit, satu minta harga terlalu tinggi, satu belum membalas — tidak terekam
 * di mana pun. Akibatnya nyata dan berulang: admin kedua menelepon ulang
 * vendor yang kemarin sudah bilang tidak punya unit, dan admin yang sama lupa
 * siapa yang belum membalas lalu menunggu balasan yang tidak akan datang.
 *
 * Satu baris per (pesanan, vendor), BUKAN per telepon. Menanya ulang vendor
 * yang sama karena harganya berubah memperbarui barisnya, tidak menambah
 * baris: yang dicari di layar adalah "siapa sudah ditanya dan jawabannya apa",
 * dan daftar yang memuat vendor yang sama tiga kali tidak menjawabnya lagi.
 *
 * TIDAK menggantikan vendor_id di pesanan. Penawaran adalah proses mencari;
 * vendor_id adalah hasilnya. Menyimpulkan hasil dari penawaran yang jawabannya
 * "bisa" akan salah pada keadaan yang justru paling sering: dua vendor
 * sama-sama bisa, dan yang dipilih tetap keputusan admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_penawaran_sewa', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('penyewaan_id');
            $t->unsignedBigInteger('vendor_id');

            /*
             | 'menunggu' adalah keadaan AWAL dan keadaan yang paling berguna:
             | itulah satu-satunya jawaban yang menuntut tindakan. Disimpan
             | sebagai string biasa, bukan enum, supaya menambah keadaan tidak
             | menuntut migrasi — pola yang sama dipakai kategori RAB.
             */
            $t->string('jawaban', 20)->default('menunggu');

            /*
             | Harga yang DISEBUT vendor. Boleh kosong, dan kosong berarti
             | "belum menyebut harga" — bukan nol. Vendor yang menjawab "bisa"
             | tanpa menyebut harga adalah keadaan sehari-hari (harganya
             | menyusul setelah ia cek unit), dan nol di situ akan terbaca
             | sebagai unit gratis begitu angkanya dipakai jadi modal.
             */
            $t->unsignedBigInteger('harga')->nullable();

            // Kenapa tidak bisa, atau syaratnya apa ("bisa tapi tanpa sopir").
            // Di situlah keterangan yang membuat admin berikutnya tidak
            // menelepon ulang dengan pertanyaan yang sama.
            $t->string('catatan', 500)->nullable();

            $t->timestamp('ditanya_pada')->nullable();
            // Dipisah dari updated_at: memperbaiki salah ketik pada catatan
            // tidak boleh terbaca sebagai "vendornya baru saja menjawab".
            $t->timestamp('dijawab_pada')->nullable();

            $t->timestamps();

            /*
             | Unik per pasangan — ini yang menegakkan "satu baris per vendor".
             | Tanpa indeks ini aturannya cuma ada di kode, dan dua permintaan
             | yang datang bersamaan tetap menghasilkan baris kembar.
             */
            $t->unique(['penyewaan_id', 'vendor_id'], 'penawaran_sewa_pasangan_unik');

            $t->foreign('penyewaan_id', 'penawaran_sewa_pesanan_fk')
                ->references('id')->on('tbl_penyewaan_kendaraan')->cascadeOnDelete();

            /*
             | Vendor dihapus → penawarannya ikut hilang, dan itu DISENGAJA
             | berbeda dari vendor_id di pesanan yang memakai nullOnDelete.
             | Di sana yang disimpan hasil yang masih ditagihkan; di sini cuma
             | catatan pencarian, dan baris "ditanya ke vendor #tidak ada lagi"
             | tidak menjawab apa pun.
             */
            $t->foreign('vendor_id', 'penawaran_sewa_vendor_fk')
                ->references('id')->on('tbl_vendor')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_penawaran_sewa');
    }
};
