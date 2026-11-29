<?php

namespace App\Services\Penerjemah;

use App\Services\Penerjemah;

/*
 | Penerjemah yang tidak menerjemahkan apa pun.
 |
 | Inilah bawaan sampai kunci API dipasang, dan itu DISENGAJA. Tanpa
 | penyedia, isi katalog tetap tampil Bahasa Indonesia di halaman /en —
 | keadaan yang jujur dan bisa dibaca. Yang tidak boleh terjadi adalah
 | halaman Inggris menampilkan teks kosong karena terjemahannya tidak ada.
 */
class PenerjemahMati implements Penerjemah
{
    public function terjemahkan(array $teks, string $dari = 'id', string $ke = 'en'): array
    {
        return [];
    }

    public function aktif(): bool
    {
        return false;
    }
}
