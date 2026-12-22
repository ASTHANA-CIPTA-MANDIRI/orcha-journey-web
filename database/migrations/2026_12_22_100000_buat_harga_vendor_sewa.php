<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit apa yang dipunyai tiap vendor sewa, dan berapa harganya.
 *
 * Inti permintaan pemilik proyek 22 Des 2026: "misal ada cust sewa Xpander
 * Ultimate. Di vendor A tidak ada Xpander tapi vendor B dan C ada Xpander,
 * maka ditampilkan langsung vendor B dan C serta harga dari vendornya berapa,
 * supaya langsung kelihatan yang harus kita bayar ke vendor dan untungnya
 * berapa."
 *
 * Pertanyaan itu TIDAK BISA dijawab data yang ada hari ini, dan ini perlu
 * dikatakan terang supaya tidak dicari-cari lagi nanti: katalog `cars` adalah
 * katalog JUAL — satu baris per model yang kita tawarkan, dan kolom
 * vendor_id-nya menyimpan paling banyak SATU pemasok per unit. Dengan bentuk
 * itu "vendor B dan C sama-sama punya Xpander" tidak punya tempat untuk
 * ditulis. Menambah baris cars per vendor pernah terpikir dan ditolak: daftar
 * sewa di situs publik membaca tabel yang sama, dan Xpander akan muncul tiga
 * kali kepada pelanggan.
 *
 * Jadi: satu baris per (vendor, unit). Banyak vendor untuk satu unit, banyak
 * unit untuk satu vendor.
 *
 * SENGAJA TERPISAH DARI tbl_master_harga. Master harga RAB dipakai menyusun
 * penawaran paket wisata: namanya teks bebas, kategorinya belasan macam, dan
 * ia tidak terikat ke unit katalog mana pun. Mencocokkan "Xpander Ultimate"
 * di katalog dengan baris master harga bernama bebas berarti mencocokkan
 * TEKS — dan pencocokan teks yang meleset di sini tidak memunculkan galat,
 * ia memunculkan vendor yang salah beserta angka untung yang dibaca sebagai
 * fakta. Dengan car_id, cocoknya pasti atau tidak sama sekali.
 *
 * HARGANYA SEBENTUK SATU LAWAN SATU dengan tarif jual di `cars`. Tanpa itu,
 * modal per jam harus ditebak dari modal harian dengan pembagi karangan
 * sendiri, dan tebakan itu masuk ke angka untung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_harga_vendor_sewa', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('vendor_sewa_id');
            $t->unsignedBigInteger('car_id');

            /*
             | Semua harga BOLEH KOSONG, dan kosong berarti VENDORNYA TIDAK
             | MELAYANI satuan itu — atau harganya belum ditanyakan. Bedanya
             | dari nol menentukan: nol membuat untungnya terbaca sebesar
             | seluruh harga jual, dan angka itu dipakai memutuskan vendor
             | mana yang dipilih.
             |
             | Yang WAJIB ada minimal satu, ditegakkan di lapisan aplikasi
             | bukan di sini: baris tanpa satu pun harga tidak menjawab apa
             | pun, tapi aturan "minimal satu dari lima" tidak bisa ditulis
             | sebagai batasan kolom tanpa trigger yang tidak dipakai repo ini.
             */
            $t->unsignedBigInteger('harga_per_hari')->nullable();
            $t->unsignedBigInteger('harga_12_jam')->nullable();
            $t->unsignedBigInteger('harga_per_jam')->nullable();

            /*
             | Luar kota dan sopir dipisah karena memang ditagihkan terpisah
             | oleh vendor, dan karena pesanannya sendiri sudah membedakannya:
             | PenyewaanKendaraan punya dengan_sopir dan tarif luar kota
             | sendiri. Menyatukannya berarti satu angka modal dipakai untuk
             | dua pesanan yang biayanya ke vendor berbeda.
             */
            $t->unsignedBigInteger('harga_sopir')->nullable();
            $t->unsignedBigInteger('harga_luar_kota')->nullable();

            /*
             | Syarat yang tidak muat jadi angka: "minimal 2 hari", "sopir
             | menginap ditanggung penyewa", "unit warna putih saja". Inilah
             | yang membuat admin berikutnya tidak menelepon ulang untuk
             | pertanyaan yang jawabannya sudah pernah didapat.
             */
            $t->string('catatan', 300)->nullable();

            /*
             | Kapan harga ini terakhir ditegaskan vendornya.
             |
             | Harga vendor berubah tanpa memberi tahu, dan harga tahun lalu
             | yang tampil tanpa tanggal terbaca sama meyakinkannya dengan
             | harga kemarin. Yang membaca lalu menjanjikan margin yang sudah
             | tidak ada. Kosong berarti belum pernah ditegaskan.
             */
            $t->date('berlaku_sejak')->nullable();

            /*
             | Dimatikan, bukan dihapus. Vendor yang unitnya sedang tidak ada
             | akan ada lagi bulan depan, dan menghapus barisnya berarti
             | harga yang sudah susah payah ditanyakan ikut hilang.
             */
            $t->boolean('aktif')->default(true);

            $t->timestamps();

            /*
             | Satu baris per pasangan. Tanpa indeks ini aturannya cuma ada di
             | kode, dan dua admin yang menyimpan bersamaan tetap melahirkan
             | dua harga untuk vendor dan unit yang sama — lalu layar
             | pemilihnya menampilkan vendor yang sama dua kali dengan angka
             | berbeda, dan tidak ada cara memilih mana yang benar.
             */
            $t->unique(['vendor_sewa_id', 'car_id'], 'harga_vendor_sewa_pasangan_unik');

            // Dipakai menjawab "siapa saja yang punya unit ini" — arah yang
            // justru paling sering ditanyakan, dan arah yang TIDAK dilayani
            // indeks unik di atas karena car_id bukan kolom pertamanya.
            $t->index('car_id', 'harga_vendor_sewa_unit_idx');

            $t->foreign('vendor_sewa_id', 'harga_vendor_sewa_vendor_fk')
                ->references('id')->on('tbl_vendor_sewa')->cascadeOnDelete();

            /*
             | Unit dihapus dari katalog → harganya ikut hilang. Berbeda dari
             | vendor_id di pesanan yang memakai nullOnDelete: di sana yang
             | disimpan hasil yang masih ditagihkan, di sini cuma daftar
             | belanja, dan "harga vendor untuk unit yang tidak ada lagi"
             | tidak menjawab apa pun.
             */
            $t->foreign('car_id', 'harga_vendor_sewa_unit_fk')
                ->references('id')->on('cars')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tbl_harga_vendor_sewa');
    }
};
