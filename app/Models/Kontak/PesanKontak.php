<?php

namespace App\Models\Kontak;

use Illuminate\Database\Eloquent\Model;

class PesanKontak extends Model
{
    protected $table = 'tbl_pesan_kontak';

    protected $fillable = [
        'nama',
        'whatsapp',
        'email',
        'keperluan',
        'pesan',
        'dibaca_pada',
        'dibalas_pada',
        'dibalas_oleh',
        'ditangani_oleh',
        'catatan',
        'diarsip_pada',
        'arsip_alasan',
        'ip',
    ];

    protected $casts = [
        'dibaca_pada' => 'datetime',
        'dibalas_pada' => 'datetime',
        'diarsip_pada' => 'datetime',
    ];

    public function getKeperluanLabelAttribute(): string
    {
        return config('orcha.keperluan_kontak')[$this->keperluan] ?? 'Lainnya';
    }

    public function getSudahDibacaAttribute(): bool
    {
        return $this->dibaca_pada !== null;
    }

    public function getSudahDibalasAttribute(): bool
    {
        return $this->dibalas_pada !== null;
    }

    public function getDiarsipAttribute(): bool
    {
        return $this->diarsip_pada !== null;
    }

    /**
     * Sudah lewat sehari dan belum dibaca.
     *
     * Batas yang sama dengan perhatian(): yang baru masuk hari ini wajar
     * masih menunggu, yang menganggur lewat sehari itulah yang menyakiti.
     */
    public function getMenganggurAttribute(): bool
    {
        return ! $this->sudah_dibaca
            && $this->created_at !== null
            && $this->created_at->lt(now()->subDay());
    }

    public function scopeBelumDibaca($query)
    {
        return $query->whereNull('dibaca_pada');
    }

    public function scopeBelumDibalas($query)
    {
        return $query->whereNull('dibalas_pada');
    }

    /**
     * Kotak masuk yang sebenarnya: tanpa yang sudah diarsip.
     *
     * Dipakai juga oleh angka lonceng. Tanpa ini, mengarsip spam tidak
     * menurunkan angkanya sama sekali — dan arsipnya jadi tidak ada gunanya.
     */
    public function scopeAktif($query)
    {
        return $query->whereNull('diarsip_pada');
    }

    public function scopeTerarsip($query)
    {
        return $query->whereNotNull('diarsip_pada');
    }
}
