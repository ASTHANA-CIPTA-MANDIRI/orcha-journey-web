<?php

namespace App\Models\Rab;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu kali uang keluar (atau kembali) untuk sebuah biaya.
 *
 * Nominalnya SELALU positif; arahnya ditentukan `jenis`. Refund yang ditulis
 * sebagai angka negatif akan memaksa setiap penjumlahan di seluruh laporan
 * memeriksa tandanya, dan satu tempat yang lupa membuat totalnya salah tanpa
 * satu pun galat.
 */
class RabRealisasiBayar extends Model
{
    protected $table = 'tbl_rab_realisasi_bayar';

    protected $fillable = [
        'realisasi_id', 'jenis', 'nominal', 'tanggal', 'bukti', 'bukti_lain', 'bukti_riwayat', 'oleh', 'catatan',
    ];

    protected $casts = [
        'realisasi_id' => 'integer',
        'nominal' => 'integer',
        'tanggal' => 'date',
        'bukti_lain' => 'array',
        'bukti_riwayat' => 'array',
    ];

    public function realisasi(): BelongsTo
    {
        return $this->belongsTo(RabRealisasi::class, 'realisasi_id');
    }

    public function getJenisLabelAttribute(): string
    {
        return config("orcha.rab.realisasi_jenis.{$this->jenis}") ?? ucfirst($this->jenis);
    }

    /** Uang KELUAR (+) atau MASUK (−), dari jenisnya. */
    public function getArahAttribute(): int
    {
        return $this->jenis === 'refund' ? -1 : 1;
    }

    public function getTanggalTeksAttribute(): ?string
    {
        return $this->tanggal?->locale('id')->translatedFormat('j M Y');
    }

    /**
     * Semua lembar bukti yang MASIH menempel, lembar utama lebih dulu.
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
     * masuk ke daftar tambahan: pembayaran berbukti satu lembar harus
     * tersimpan persis seperti sebelum kolom ini ada, supaya setiap
     * pembacaan `bukti` di seluruh laporan tetap berarti sama.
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
     * Sama seperti gantiBukti(): yang dilepas diarsipkan ke bukti_riwayat dan
     * berkasnya aman di folder bukti-bayar yang sengaja tidak pernah disentuh
     * orcha:berkas-yatim. Bukti uang keluar tidak pernah benar-benar dibuang —
     * yang berubah hanya lembar mana yang masih diakui.
     *
     * Kalau lembar UTAMA yang dilepas, lembar tambahan pertama naik
     * menggantikannya: pembayaran yang masih punya kertas tidak boleh terbaca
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
     * Yang lama diarsipkan ke bukti_riwayat, berkasnya TIDAK dihapus dari
     * cakram — dan aman di sana karena orcha:berkas-yatim sengaja tidak
     * pernah menyentuh folder bukti-bayar. Polanya sama persis dengan
     * konfirmasi pembayaran peserta.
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
