<?php

namespace App\Models\FindYourJourney;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu peserta kuis "Find Your Journey".
 *
 * Datanya datang dari halaman statis di public/find-your-journey/ — bukan
 * dari borang Livewire seperti halaman publik lain — sehingga satu-satunya
 * jalan masuknya lewat PesertaController.
 */
class Peserta extends Model
{
    protected $table = 'tbl_peserta_fyj';

    protected $fillable = [
        'voucher', 'nama', 'wa', 'email', 'instansi', 'jabatan',
        'minat', 'rencana', 'gathering', 'tipe', 'jawaban',
        'wilayah', 'tempat', 'rute', 'alternatif',
        'diisi_pada', 'ip',
    ];

    protected $casts = [
        'minat' => 'array',
        'rute' => 'array',
        'alternatif' => 'array',
        'diisi_pada' => 'datetime',
    ];

    /** Minat ditulis sebagai satu baris, untuk tabel dan CSV. */
    public function getMinatTeksAttribute(): string
    {
        return implode('; ', $this->minat ?? []);
    }
}
