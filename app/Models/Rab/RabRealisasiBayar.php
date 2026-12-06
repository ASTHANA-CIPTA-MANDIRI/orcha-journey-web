<?php

namespace App\Models\Rab;

use App\Models\Concerns\PunyaLembarBukti;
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
    /** Lembar buktinya berperilaku sama dengan pemasukan lain. */
    use PunyaLembarBukti;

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
}
