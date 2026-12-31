<?php

use App\Support\NomorTelepon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | Nomor WhatsApp peserta FYJ diseragamkan, sekali, untuk baris yang sudah ada.
 |
 | Tabel ini satu-satunya di Orcha yang menyimpan nomor APA ADANYA seperti
 | yang diketik pengunjung di booth: "+62 812-3456-7890", "62812...",
 | "0812 3456 7890". Dua akibatnya nyata:
 |
 |   1. Mencari "081233344455" di layar admin tidak menemukan orang yang
 |      mengetik "+62 812-3333-44455" — dan admin menyimpulkan datanya hilang.
 |   2. Mencocokkan peserta dengan pendaftarannya mustahil tanpa memuat
 |      seluruh tabel ke memori lebih dulu, karena perbandingan mentah
 |      menganggap kedua bentuk itu orang yang berbeda.
 |
 | Sesudah ini modelnya merapikan sendiri tiap kali menyimpan, jadi baris baru
 | tidak pernah lagi masuk dalam bentuk lain.
 |
 | Tidak ada data yang hilang: yang dibuang cuma spasi, tanda hubung, dan
 | awalan +62 yang diganti 0 — bentuk yang justru lebih dikenali pembacanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tbl_peserta_fyj')
            ->select('id', 'wa')
            ->orderBy('id')
            ->chunk(500, function ($baris) {
                foreach ($baris as $satu) {
                    $rapi = NomorTelepon::angka($satu->wa);

                    // Yang sudah benar tidak disentuh: updated_at yang bergerak
                    // tanpa sebab membuat "terakhir diubah" berhenti berarti.
                    if ($rapi === '' || $rapi === $satu->wa) {
                        continue;
                    }

                    DB::table('tbl_peserta_fyj')->where('id', $satu->id)->update(['wa' => $rapi]);
                }
            });
    }

    /*
     | Tidak bisa dibalik, dan itu jujur: bentuk aslinya tidak disimpan di mana
     | pun. Membalikkannya berarti menebak — dan tebakan atas nomor telepon
     | berarti menelepon orang yang salah.
     */
    public function down(): void {}
};
