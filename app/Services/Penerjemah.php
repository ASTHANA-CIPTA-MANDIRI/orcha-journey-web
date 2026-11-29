<?php

namespace App\Services;

/*
 | Penerjemah isi katalog.
 |
 | Dibuat sebagai antarmuka supaya penyedianya bisa ditukar tanpa menyentuh
 | model: hari ini DeepL, besok boleh yang lain, dan di lingkungan uji
 | dipasang yang palsu supaya uji tidak pernah menembak jaringan.
 */
interface Penerjemah
{
    /**
     * Terjemahkan beberapa teks sekaligus.
     *
     * Dikirim sekaligus, bukan satu per satu, karena satu baris katalog
     * punya beberapa kolom dan tiap panggilan jaringan punya ongkosnya
     * sendiri — baik dalam detik maupun dalam rupiah.
     *
     * @param  array<string, string>  $teks  kunci apa pun, nilainya teks Indonesia
     * @return array<string, string> kunci yang sama, nilainya teks Inggris.
     *                               Kunci yang gagal diterjemahkan DIHILANGKAN,
     *                               bukan dikembalikan apa adanya — teks
     *                               Indonesia yang tersimpan sebagai
     *                               "terjemahan Inggris" jauh lebih sulit
     *                               ditemukan daripada terjemahan yang
     *                               memang belum ada.
     */
    public function terjemahkan(array $teks, string $dari = 'id', string $ke = 'en'): array;

    /** Siap dipakai? Tanpa kunci API, jawabannya false dan tidak ada yang dipanggil. */
    public function aktif(): bool;
}
