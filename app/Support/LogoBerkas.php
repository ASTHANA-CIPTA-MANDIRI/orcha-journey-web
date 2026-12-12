<?php

namespace App\Support;

/**
 * Logo untuk berkas yang DICETAK dan DIKIRIM — PDF dan surel.
 *
 * Kenapa satu tempat, bukan public_path() di tiap templat: dulu memang
 * tersebar, dan hasilnya persis yang bisa ditebak — situsnya sudah lama
 * memakai lambang baru sementara SETIAP berkas resmi masih mencetak
 * lambang lama, dan tidak ada satu pun berkas yang bisa ditunjuk sebagai
 * "yang benar". Pemilik yang menukar lambangnya harus menemukan sepuluh
 * baris di sepuluh templat; yang terlewat satu akan terbit berbulan-bulan
 * tanpa ada yang sadar, karena tidak ada yang mencetak sepuluh berkas itu
 * dalam satu hari untuk membandingkannya.
 *
 * DUA BENTUK, DAN MEMILIHNYA BUKAN SELERA:
 *
 *   tanda()     — lambang saja, BUJUR SANGKAR. Untuk kotak logo yang
 *                 digambar <img width="44" height="44">, yaitu hampir
 *                 semua kop dan pita kaki kita, karena tulisan "ORCHA
 *                 JOURNEY" di sebelahnya sudah berupa TEKS.
 *   memanjang() — lambang + tulisan, 3,1:1. HANYA untuk tempat yang
 *                 menggambarnya pada nisbah aslinya dan tidak punya teks
 *                 merek di sebelahnya.
 *
 * Salah memilih bukan sekadar kurang rapi. Lockup 560x180 yang dipaksa ke
 * 44x44 dipenyet oleh dompdf apa adanya — tulisannya tidak terbaca, dan
 * karena berkas lama itu RGB TANPA ALFA, latar putihnya ikut tercetak jadi
 * kotak putih di atas pita navy. Itu yang terbit di surat tagihan sampai
 * 2026-12-12.
 *
 * Keduanya BERLATAR TEMBUS, jadi di atas pita navy WAJIB diberi keping
 * putih: hijau tua lambangnya cuma ±2,2:1 di atas navy — nyaris lenyap.
 * Kepingnya disengaja dan dibentuk (sudut membulat), bukan sisa latar PNG.
 */
final class LogoBerkas
{
    /** Lambang saja, bujur sangkar, latar tembus. */
    private const BUJUR = 'orcha-logo-only-v2.png';

    /** Lambang + tulisan "Orcha Journey", 3,1:1, latar tembus. */
    private const MEMANJANG = 'orcha-logo-text.png';

    /**
     * Jalur lambang bujur sangkar, atau null kalau berkasnya tidak ada.
     *
     * null, bukan berkas pengganti seadanya: dompdf menggambar berkas yang
     * nisbahnya salah tanpa mengeluh sedikit pun, jadi pengganti yang
     * "lumayan" justru menyembunyikan bahwa ada yang hilang. Pemanggilnya
     * WAJIB menyiapkan bentuk tanpa logo — kop tetap terbaca karena nama
     * mereknya sudah berupa teks.
     */
    public static function tanda(): ?string
    {
        return self::jalur(self::BUJUR);
    }

    /** Jalur lambang memanjang, atau null kalau berkasnya tidak ada. */
    public static function memanjang(): ?string
    {
        return self::jalur(self::MEMANJANG);
    }

    private static function jalur(string $berkas): ?string
    {
        $jalur = public_path($berkas);

        return file_exists($jalur) ? $jalur : null;
    }
}
