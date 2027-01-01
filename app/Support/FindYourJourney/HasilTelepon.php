<?php

namespace App\Support\FindYourJourney;

/**
 * Hasil satu panggilan ke prospek Find Your Journey.
 *
 * Daftarnya TERTUTUP dan ada di satu tempat, bukan diketik ulang di lemon.
 * Dua alasan, keduanya sudah pernah merugikan di repo ini:
 *
 *  - Yang dipakai MENYARING harus bisa dibandingkan. "Tidak berminat",
 *    "ga minat", "tidak tertarik" adalah tiga baris basis data untuk satu
 *    keadaan, dan saringan "jangan telepon lagi yang sudah menolak" akan
 *    melewatkan dua dari tiganya — diam-diam, tanpa satu pun galat.
 *  - Label yang diketik dua kali akan bercabang. Pesan Kontak dan Daftar
 *    Tunggu sudah menyebut keadaan yang sama dengan kalimat yang berbeda,
 *    dan staf menelepon bertanya mana yang benar.
 *
 * Kuncinya bahasa mesin (`tidak_diangkat`), labelnya bahasa orang yang
 * menelepon. Yang tampil di layar tidak pernah kunci mentahnya: "nomor_salah"
 * di layar adalah kebocoran bentuk basis data ke muka orang.
 */
class HasilTelepon
{
    /**
     * Kunci => [label, warna lencana, ikon].
     *
     * Warnanya ikut di sini, bukan dipilih tiap layar: warna adalah bagian
     * dari artinya. "Tidak berminat" yang hijau di satu layar dan merah di
     * layar lain membuat warnanya berhenti dibaca sebagai keterangan.
     *
     * @return array<string, array{label: string, warna: string, ikon: string}>
     */
    public static function daftar(): array
    {
        return [
            'diangkat' => [
                'label' => 'Diangkat, masih dipikirkan',
                'warna' => 'is-biru',
                'ikon' => 'bi-telephone-inbound',
            ],
            'minta_dihubungi_lagi' => [
                'label' => 'Minta dihubungi lagi',
                'warna' => 'is-kuning',
                'ikon' => 'bi-calendar-check',
            ],
            'tidak_diangkat' => [
                'label' => 'Tidak diangkat',
                'warna' => 'is-abu',
                'ikon' => 'bi-telephone-x',
            ],
            'nomor_salah' => [
                'label' => 'Nomornya salah atau tidak aktif',
                'warna' => 'is-merah',
                'ikon' => 'bi-telephone-minus',
            ],
            'tidak_berminat' => [
                'label' => 'Tidak berminat',
                'warna' => 'is-merah',
                'ikon' => 'bi-hand-thumbs-down',
            ],
            'jadi_pesanan' => [
                'label' => 'Jadi pesanan',
                'warna' => 'is-hijau',
                'ikon' => 'bi-bag-check',
            ],
        ];
    }

    /** @return array<int, string> */
    public static function kunci(): array
    {
        return array_keys(self::daftar());
    }

    /**
     * Label satu hasil — apa adanya kalau kuncinya tidak dikenali.
     *
     * Tidak dikenali BISA terjadi: kunci yang dicabut dari daftar ini nanti
     * tetap tersimpan di baris lama. Memulangkan null akan membuat riwayat
     * lama tampak kosong, seolah panggilannya tidak pernah dicatat.
     */
    public static function label(?string $kunci): ?string
    {
        if (blank($kunci)) {
            return null;
        }

        return self::daftar()[$kunci]['label'] ?? $kunci;
    }

    /** @return array{label: string, warna: string, ikon: string}|null */
    public static function rupa(?string $kunci): ?array
    {
        if (blank($kunci)) {
            return null;
        }

        return self::daftar()[$kunci] ?? [
            'label' => $kunci,
            'warna' => 'is-abu',
            'ikon' => 'bi-telephone',
        ];
    }

    /**
     * Hasil yang berarti "jangan ditelepon lagi".
     *
     * Dipakai saringan daftar. Nomor salah ikut, dan itu disengaja: menelepon
     * ulang nomor yang tidak aktif bukan kesopanan, itu pekerjaan yang pasti
     * gagal. Yang membetulkan nomornya cuma orangnya sendiri di pameran
     * berikutnya.
     *
     * @return array<int, string>
     */
    public static function selesai(): array
    {
        return ['tidak_berminat', 'nomor_salah', 'jadi_pesanan'];
    }

    /** Hasil ini menuntut tanggal "hubungi lagi" diisi. */
    public static function butuhTanggal(?string $kunci): bool
    {
        return $kunci === 'minta_dihubungi_lagi';
    }
}
