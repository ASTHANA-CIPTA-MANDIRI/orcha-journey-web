<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor sewa kendaraan berdiri sendiri, tidak lagi menumpang vendor RAB.
 *
 * Permintaan pemilik proyek 22 Des 2026: "untuk vendor dll antara trip dengan
 * sewa kendaraan sendirikan saja jangan digabungkan".
 *
 * Keduanya memang terlihat mirip — sama-sama "dari siapa kita membeli" — dan
 * itulah yang membuat jalur sewa dulu menumpang tbl_vendor. Tetapi yang
 * dirawat berbeda, dan bedanya bukan selera:
 *
 *   Vendor RAB dipilih per BARIS BIAYA sebuah penawaran: katering, tiket,
 *   pemandu, asuransi, bus. Kolom `jenis` ada karena satu daftar memuat
 *   belasan macam usaha yang tidak saling menggantikan.
 *
 *   Vendor sewa semuanya satu macam: pemilik armada. Yang perlu diketahui
 *   tentang mereka bukan jenisnya melainkan UNIT APA YANG MEREKA PUNYA dan
 *   berapa harganya — pertanyaan yang tidak punya tempat sama sekali di
 *   tbl_vendor, dan yang akan memaksa setengah kolom tabel itu kosong untuk
 *   separuh barisnya kalau dipaksa berbagi.
 *
 * Digabung, dua daftar yang dipakai dua orang berbeda untuk dua pekerjaan
 * berbeda saling memenuhi: admin sewa menggulir melewati vendor dokumentasi
 * dan asuransi, dan admin RAB melihat pemilik armada yang tidak pernah ia
 * pakai. Dengan belasan vendor itu cuma merepotkan; dengan ratusan, yang
 * benar tenggelam.
 *
 * DIKERJAKAN SEKARANG KARENA SEKARANG PALING MURAH. Saat migrasi ini ditulis:
 * nol unit katalog bervendor, nol penawaran, satu pesanan bervendor, dan satu
 * baris di tbl_vendor. Tiap pesanan baru menambah biayanya, dan pemisahan
 * yang ditunda sampai datanya banyak adalah pemisahan yang tidak pernah
 * terjadi.
 */
return new class extends Migration
{
    /** Tiga kolom jalur sewa yang menunjuk vendor, berikut nama FK-nya di MySQL. */
    private const JALUR_SEWA = [
        ['tabel' => 'cars', 'fk' => 'cars_vendor_fk', 'hapus' => 'null'],
        ['tabel' => 'tbl_penyewaan_kendaraan', 'fk' => 'sewa_vendor_fk', 'hapus' => 'null'],
        ['tabel' => 'tbl_penawaran_sewa', 'fk' => 'penawaran_sewa_vendor_fk', 'hapus' => 'cascade'],
    ];

    public function up(): void
    {
        Schema::create('tbl_vendor_sewa', function (Blueprint $t) {
            $t->id();
            $t->string('nama', 120);

            /*
             | Nomor, nama orangnya, atau keduanya — ditulis apa adanya.
             | Memaksa format nomor hanya membuat "0812xxx (Pak Budi)" ditolak
             | padahal itu justru bentuk yang berguna saat menelepon.
             */
            $t->string('kontak', 120)->nullable();

            /*
             | Melayani wilayah mana. Kosong berarti DI MANA SAJA, bukan belum
             | diisi — sebagian pemilik armada memang mengantar lintas
             | provinsi, dan memaksa mereka memilih satu hanya melahirkan
             | isian asal yang kemudian dipakai menyaring dan menyembunyikan
             | vendor yang sebenarnya bisa.
             */
            $t->string('provinsi', 80)->nullable();

            $t->string('catatan', 300)->nullable();
            $t->boolean('aktif')->default(true);
            $t->timestamps();

            $t->index('aktif');
            $t->index('nama');
        });

        /*
         | Vendor yang BENAR-BENAR dipakai jalur sewa disalin, bukan seluruh
         | tbl_vendor. Menyalin semuanya berarti daftar vendor sewa lahir
         | sudah penuh oleh katering dan tiket masuk — persis keadaan yang
         | dihindari pemisahan ini.
         */
        $dipakai = collect()
            ->merge(DB::table('cars')->whereNotNull('vendor_id')->pluck('vendor_id'))
            ->merge(DB::table('tbl_penyewaan_kendaraan')->whereNotNull('vendor_id')->pluck('vendor_id'))
            ->merge(DB::table('tbl_penawaran_sewa')->whereNotNull('vendor_id')->pluck('vendor_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $peta = [];

        foreach (DB::table('tbl_vendor')->whereIn('id', $dipakai)->get() as $v) {
            $peta[(int) $v->id] = DB::table('tbl_vendor_sewa')->insertGetId([
                'nama' => $v->nama,
                'kontak' => $v->kontak,
                'provinsi' => $v->provinsi ?? null,
                'catatan' => $v->catatan,
                'aktif' => $v->aktif,
                'created_at' => $v->created_at,
                'updated_at' => $v->updated_at,
            ]);
        }

        /*
         | FK dibedah di SEMUA basis data, dan yang berbeda cuma CARA
         | menyebutnya.
         |
         | Sempat ditulis dengan anggapan FK ini tidak pernah terbentuk di
         | SQLite — compileForeign() Laravel memang tidak menghasilkan SQL
         | untuk foreign() pada tabel yang sudah ada. Anggapan itu SALAH, dan
         | ujilah yang membuktikannya: Laravel menanganinya "on table
         | alteration", yakni dengan membangun ulang tabelnya berikut FK-nya.
         | Melewatinya di SQLite membuat seluruh uji sewa mati dengan
         | "FOREIGN KEY constraint failed" yang menunjuk tbl_vendor lama.
         |
         | Nama FK dipakai di MySQL karena nama sebenarnya (cars_vendor_fk)
         | bukan nama konvensi yang akan ditebak dropForeign(['vendor_id']).
         | Di SQLite justru sebaliknya: compileDropForeign() menolak
         | penghapusan BY NAME dan hanya menerima kolomnya.
         */
        $sqlite = DB::getDriverName() === 'sqlite';

        foreach (self::JALUR_SEWA as $j) {
            Schema::table($j['tabel'], function (Blueprint $t) use ($j, $sqlite) {
                $sqlite ? $t->dropForeign(['vendor_id']) : $t->dropForeign($j['fk']);
            });

            self::petakan($j['tabel'], $peta);
        }

        foreach (self::JALUR_SEWA as $j) {
            Schema::table($j['tabel'], function (Blueprint $t) use ($j) {
                $fk = $t->foreign('vendor_id', $j['fk'])->references('id')->on('tbl_vendor_sewa');

                $j['hapus'] === 'cascade' ? $fk->cascadeOnDelete() : $fk->nullOnDelete();
            });
        }
    }

    /**
     * Tukar vendor_id sebuah tabel menurut peta lama => baru.
     *
     * Kunci barisnya dikumpulkan DULU, lalu diperbarui per kelompok. Cara
     * yang lebih pendek — satu UPDATE per pasangan, berurutan — punya cacat
     * yang tidak terlihat sampai nomornya kebetulan bertabrakan: vendor lama
     * 3 dipetakan ke 2, lalu giliran vendor lama 2 diproses dan ikut
     * menyeret baris yang baru saja diubah. Hasilnya seluruh pesanan menunjuk
     * vendor yang salah, dan tidak ada galat apa pun yang memberitahu.
     *
     * Yang tidak punya pasangan dibiarkan kosong. Itu menunjuk vendor yang
     * sudah terhapus dari tbl_vendor; membiarkan nomornya berarti penunjuk
     * yang menggantung, dan penunjuk seperti itu terbaca "vendornya ada"
     * oleh setiap layar yang memeriksanya dengan whereNotNull.
     *
     * @param  array<int, int>  $peta
     */
    private static function petakan(string $tabel, array $peta): void
    {
        $baris = DB::table($tabel)->whereNotNull('vendor_id')->get(['id', 'vendor_id']);

        if ($baris->isEmpty()) {
            return;
        }

        DB::table($tabel)->whereNotNull('vendor_id')->update(['vendor_id' => null]);

        foreach ($baris->groupBy('vendor_id') as $lama => $kelompok) {
            $baru = $peta[(int) $lama] ?? null;

            if ($baru === null) {
                continue;
            }

            DB::table($tabel)->whereIn('id', $kelompok->pluck('id'))->update(['vendor_id' => $baru]);
        }
    }

    public function down(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        // Vendor sewa dikembalikan ke tbl_vendor sebagai baris baru, lalu
        // penunjuknya dipetakan ulang. Simetris dengan up(); id-nya tidak
        // sama dengan yang dulu, dan memang tidak bisa — yang dipulihkan
        // pasangannya, bukan nomornya.
        $peta = [];

        foreach (DB::table('tbl_vendor_sewa')->get() as $v) {
            $peta[(int) $v->id] = DB::table('tbl_vendor')->insertGetId([
                'nama' => $v->nama,
                'kontak' => $v->kontak,
                'provinsi' => $v->provinsi,
                'catatan' => $v->catatan,
                'aktif' => $v->aktif,
                'created_at' => $v->created_at,
                'updated_at' => $v->updated_at,
            ]);
        }

        foreach (self::JALUR_SEWA as $j) {
            Schema::table($j['tabel'], function (Blueprint $t) use ($j, $sqlite) {
                $sqlite ? $t->dropForeign(['vendor_id']) : $t->dropForeign($j['fk']);
            });

            self::petakan($j['tabel'], $peta);
        }

        foreach (self::JALUR_SEWA as $j) {
            Schema::table($j['tabel'], function (Blueprint $t) use ($j) {
                $fk = $t->foreign('vendor_id', $j['fk'])->references('id')->on('tbl_vendor');

                $j['hapus'] === 'cascade' ? $fk->cascadeOnDelete() : $fk->nullOnDelete();
            });
        }

        Schema::dropIfExists('tbl_vendor_sewa');
    }
};
