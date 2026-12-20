<?php

namespace App\Models\SewaKendaraan;

use App\Models\Rab\Vendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu vendor yang ditanya untuk satu pesanan sewa, berikut jawabannya.
 *
 * Merekam PROSES mencari unit, bukan hasilnya. Hasilnya tetap di
 * PenyewaanKendaraan::vendor_id — lihat alasannya di migrasinya.
 *
 * Kelas yang disebut relasinya ditulis lewat `use` di atas, bukan nama
 * telanjang: model di repo ini terbagi per fitur, jadi `Vendor::class` tanpa
 * `use` akan resolve ke App\Models\SewaKendaraan\Vendor — kelas yang tidak
 * pernah ada. belongsTo() menerima STRING, jadi galatnya baru muncul saat
 * relasinya DIPANGGIL, bukan saat berkasnya dimuat.
 */
class PenawaranSewa extends Model
{
    /** Jawaban yang dikenal, berikut sebutannya di layar. */
    public const JAWABAN = [
        'menunggu' => 'Belum menjawab',
        'bisa' => 'Bisa',
        'tidak' => 'Tidak bisa',
    ];

    protected $table = 'tbl_penawaran_sewa';

    protected $fillable = [
        'penyewaan_id',
        'vendor_id',
        'jawaban',
        'harga',
        'catatan',
        'ditanya_pada',
        'dijawab_pada',
    ];

    protected $casts = [
        'harga' => 'integer',
        'ditanya_pada' => 'datetime',
        'dijawab_pada' => 'datetime',
    ];

    public function penyewaan(): BelongsTo
    {
        return $this->belongsTo(PenyewaanKendaraan::class, 'penyewaan_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function getJawabanLabelAttribute(): string
    {
        return self::JAWABAN[$this->jawaban] ?? $this->jawaban;
    }

    /**
     * Penawaran yang masih menuntut tindakan.
     *
     * Satu-satunya jawaban yang bisa basi: vendor yang belum membalas tidak
     * akan membalas sendiri. "Bisa" dan "tidak" sudah selesai dibaca.
     */
    public function scopeMenunggu($q)
    {
        return $q->where('jawaban', 'menunggu');
    }
}
