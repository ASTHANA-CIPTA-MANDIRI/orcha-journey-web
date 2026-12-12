<?php

namespace App\Models\OpenTrip;

use App\Models\PaketWisata\Keberangkatan;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu peserta yang sudah benar-benar naik.
 *
 * Tidak ada baris "tidak hadir": ketiadaan baris sudah berarti belum naik.
 * Menyimpan keduanya berarti ada keadaan ketiga — baris bertanda tidak hadir
 * yang sebenarnya belum diperiksa siapa pun — dan keadaan ketiga itulah yang
 * membuat angka "40 dari 44" tidak bisa dipercaya.
 */
class AbsensiPeserta extends Model
{
    protected $table = 'tbl_absensi_peserta';

    protected $fillable = [
        'keberangkatan_id',
        'kunci',
        'kode_pendaftaran',
        'nama_peserta',
        'hadir_pada',
        'catatan',
        'dicatat_oleh',
    ];

    protected $casts = [
        'hadir_pada' => 'datetime',
    ];

    public function keberangkatan()
    {
        return $this->belongsTo(Keberangkatan::class, 'keberangkatan_id');
    }
}
