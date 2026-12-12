<?php

namespace App\Support;

/**
 * Identitas satu peserta di dalam sebuah rombongan: "12:3".
 *
 * Bukan namanya, dan itu keputusan yang sudah berdarah: dua peserta bernama
 * sama dalam satu rombongan bukan hal aneh (ayah dan anak, dua Rani di satu
 * kelas), dan kunci bernama membuat keduanya menempati satu kursi — atau,
 * sejak ada absensi, membuat satu centang menghadirkan dua orang.
 *
 * Dirakit dari id PENDAFTARAN + urutan di daftar pesertanya. Peserta di Orcha
 * tidak punya tabel sendiri maupun id; ia baris dalam larik JSON di
 * pendaftarannya, dan urutan baris itulah satu-satunya yang membedakan dua
 * nama yang sama.
 *
 * Ditaruh di satu tempat karena DUA layar memakainya untuk hal yang berbeda —
 * pembagian kursi/kamar dan absensi hari H — dan centang kehadiran yang
 * memakai aturan kunci yang sedikit berbeda dari pembagian akan menempel pada
 * orang yang salah tanpa satu pun galat. Yang menahan itu bukan kehati-hatian,
 * melainkan tidak adanya tempat kedua untuk salah.
 */
class KunciPeserta
{
    public static function buat(int|string $pendaftaranId, int|string $urutan): string
    {
        return $pendaftaranId.':'.$urutan;
    }

    /**
     * @return array{pendaftaran: int, urutan: int} urutan -1 bila kuncinya
     *                                              tidak berbentuk "id:urutan"
     */
    public static function urai(string $kunci): array
    {
        $pecah = explode(':', $kunci);

        return [
            'pendaftaran' => (int) ($pecah[0] ?? 0),
            // -1, bukan 0: urutan 0 adalah peserta PERTAMA yang sah, jadi
            // memakainya sebagai tanda "tidak terbaca" berarti kunci rusak
            // diam-diam menempel pada orang pertama di daftar.
            'urutan' => isset($pecah[1]) && $pecah[1] !== '' ? (int) $pecah[1] : -1,
        ];
    }
}
