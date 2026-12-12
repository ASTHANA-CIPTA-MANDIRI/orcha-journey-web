<?php

namespace App\Models\OpenTrip;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu kali setor dari satu peserta ke PANITIANYA.
 *
 * Bukan pembayaran kepada kami: uangnya masih di tangan panitia sampai ia
 * mentransfernya, dan transfer itulah yang dicatat sebagai
 * KonfirmasiPembayaran. Dua hal berbeda, dan menjumlahkannya berarti omzet
 * mengakui uang yang belum pernah masuk rekening.
 */
class SetoranPeserta extends Model
{
    protected $table = 'tbl_setoran_peserta';

    protected $fillable = [
        'kode_pendaftaran',
        'nama_peserta',
        'nominal',
        'tanggal',
        'cara',
        'catatan',
        'dicatat_oleh',
    ];

    protected $casts = [
        'nominal' => 'integer',
        'tanggal' => 'date',
    ];

    public function pendaftaran()
    {
        return $this->belongsTo(PendaftaranOpenTrip::class, 'kode_pendaftaran', 'kode');
    }

    public function scopeMilik($query, string $kode)
    {
        return $query->where('kode_pendaftaran', $kode);
    }
}
