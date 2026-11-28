<?php

use App\Support\Bahasa;

if (! function_exists('shortNumber')) {
    /**
     * Format angka jadi singkat (contoh: 1200 -> 1.2k)
     */
    function shortNumber($num)
    {
        if ($num >= 1000000000) {
            return number_format($num / 1000000000, 1).'B';
        } elseif ($num >= 1000000) {
            return number_format($num / 1000000, 1).'M';
        } elseif ($num >= 1000) {
            return number_format($num / 1000, 1).'k';
        }

        return $num;
    }
}

if (! function_exists('tautan')) {
    /*
     | route() yang tahu bahasa halaman yang sedang dibuka.
     |
     | Di halaman /en, tautan menu HARUS menuju kembaran Inggrisnya. Memakai
     | route() polos, pengunjung yang sedang membaca halaman Inggris terlempar
     | kembali ke halaman Indonesia begitu ia mengklik menu — dan tidak ada
     | yang memberitahunya bahwa itu akan terjadi.
     |
     | Halaman yang belum punya kembaran tetap dilayani alamat Indonesianya,
     | karena itu memang satu-satunya yang ada. Itu disengaja dan bukan cacat:
     | menautkannya ke /en yang belum terdaftar hanya akan memberi 404.
     */
    function tautan(string $nama, mixed $parameter = []): string
    {
        return Bahasa::tautan($nama, $parameter);
    }
}
