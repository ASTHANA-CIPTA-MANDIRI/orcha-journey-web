<?php

namespace App\Models\Concerns;

/**
 * Berkas bukti yang BERLEMBAR-LEMBAR, dengan satu lembar utama.
 *
 * Dipakai pembayaran ke vendor dan pemasukan lain. Keduanya catatan uang
 * yang harus bisa dipertanggungjawabkan, dan keduanya punya masalah yang
 * sama: satu kali uang bergerak sering punya lebih dari selembar kertas —
 * kwitansi, nota, bukti transfer — atau satu kwitansi yang difoto dua
 * halaman.
 *
 * Kolom `bukti` tetap jadi lembar UTAMA, `bukti_lain` menampung sisanya,
 * dan `bukti_riwayat` menyimpan yang pernah diganti atau dilepas. Berkasnya
 * TIDAK pernah dihapus dari cakram: folder bukti-bayar sengaja tidak
 * disentuh orcha:berkas-yatim.
 *
 * @property string|null $bukti
 * @property array|null $bukti_lain
 * @property array|null $bukti_riwayat
 */
trait PunyaLembarBukti
{
    /**
     * Semua lembar yang MASIH menempel, lembar utama lebih dulu.
     *
     * @return list<string>
     */
    public function getSemuaBuktiAttribute(): array
    {
        return array_values(array_filter(array_merge(
            [$this->bukti],
            $this->bukti_lain ?? [],
        ), fn ($j) => filled($j)));
    }

    /**
     * Menempelkan lembar tambahan.
     *
     * Lembar PERTAMA mengisi slot utama kalau masih kosong, bukan langsung
     * masuk ke daftar tambahan: catatan berbukti satu lembar harus tersimpan
     * persis seperti sebelum kolom tambahan ini ada, supaya setiap pembacaan
     * `bukti` di seluruh laporan tetap berarti sama.
     *
     * @param  list<string>  $jalurBaru
     */
    public function tambahBukti(array $jalurBaru): void
    {
        $lain = $this->bukti_lain ?? [];
        $utama = $this->bukti;

        foreach ($jalurBaru as $jalur) {
            if (blank($utama)) {
                $utama = $jalur;

                continue;
            }

            $lain[] = $jalur;
        }

        $this->update(['bukti' => $utama, 'bukti_lain' => $lain ?: null]);
    }

    /**
     * Melepas satu lembar; berkasnya TIDAK dihapus dari cakram.
     *
     * Kalau lembar UTAMA yang dilepas, lembar tambahan pertama naik
     * menggantikannya: catatan yang masih punya kertas tidak boleh terbaca
     * sebagai "belum ada bukti".
     */
    public function buangBukti(string $jalur, ?string $oleh = null): bool
    {
        $lain = $this->bukti_lain ?? [];

        if ($this->bukti !== $jalur && ! in_array($jalur, $lain, true)) {
            return false;
        }

        $riwayat = $this->bukti_riwayat ?? [];
        $riwayat[] = [
            'jalur' => $jalur,
            'aksi' => 'buang',
            'diganti_pada' => now()->toIso8601String(),
            'oleh' => $oleh,
        ];

        if ($this->bukti === $jalur) {
            $utama = array_shift($lain);
        } else {
            $utama = $this->bukti;
            $lain = array_values(array_filter($lain, fn ($j) => $j !== $jalur));
        }

        $this->update([
            'bukti' => $utama,
            'bukti_lain' => $lain ?: null,
            'bukti_riwayat' => $riwayat,
        ]);

        return true;
    }

    /**
     * Menyimpan bukti baru tanpa membuang yang lama.
     *
     * Yang lama diarsipkan ke bukti_riwayat dan berkasnya tetap di cakram.
     */
    public function gantiBukti(string $jalurBaru, ?string $oleh = null): void
    {
        $riwayat = $this->bukti_riwayat ?? [];

        if (filled($this->bukti)) {
            $riwayat[] = [
                'jalur' => $this->bukti,
                // Dibedakan dari lembar yang DILEPAS (buangBukti), supaya
                // hitungan "pernah diganti n×" di layar tidak ikut naik
                // setiap kali admin melepas lampiran yang salah foto.
                'aksi' => 'ganti',
                'diganti_pada' => now()->toIso8601String(),
                'oleh' => $oleh,
            ];
        }

        $this->update(['bukti' => $jalurBaru, 'bukti_riwayat' => $riwayat ?: null]);
    }
}
