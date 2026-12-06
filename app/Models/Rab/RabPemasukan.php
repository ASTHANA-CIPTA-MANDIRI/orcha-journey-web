<?php

namespace App\Models\Rab;

use App\Models\Concerns\PunyaLembarBukti;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uang yang MASUK karena trip ini berjalan.
 *
 * Fee booking dari kolam renang, komisi resto, cashback vendor. Bukan harga
 * jual ke pelanggan, bukan pula potongan tagihan.
 *
 * KENAPA BUKAN POTONGAN TAGIHAN. Godaannya adalah menurunkan tagihan vendor
 * sebesar fee-nya — hasil angkanya memang benar, tetapi tagihan di layar
 * lalu tidak sama lagi dengan angka di invoice vendor, dan selisih itulah
 * yang paling menyulitkan saat catatannya dipersoalkan berbulan kemudian.
 * Di sini invoice tetap tercatat apa adanya, dan fee-nya berdiri sendiri.
 *
 * KENAPA BUKAN BARIS BIAYA BERTANDA MINUS. Baris biaya dijumlahkan di
 * belasan tempat — total RAB, per kategori, per vendor, PDF internal — dan
 * angka minus di sana akan mengurangi modal RENCANA, menggeser untung
 * rencana, lalu membuat penawaran yang sudah disetujui pelanggan terbaca
 * berbeda dari yang ditandatangani.
 */
class RabPemasukan extends Model
{
    /** Buktinya berlembar-lembar, sama seperti bukti pembayaran. */
    use PunyaLembarBukti;

    protected $table = 'tbl_rab_pemasukan';

    protected $fillable = [
        'rab_id', 'vendor_id', 'nama', 'nominal', 'tanggal',
        'bukti', 'bukti_lain', 'bukti_riwayat', 'catatan', 'oleh',
    ];

    protected $casts = [
        'rab_id' => 'integer',
        'vendor_id' => 'integer',
        'nominal' => 'integer',
        'tanggal' => 'date',
        'bukti_lain' => 'array',
        'bukti_riwayat' => 'array',
    ];

    public function rab(): BelongsTo
    {
        return $this->belongsTo(Rab::class, 'rab_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function getTanggalTeksAttribute(): ?string
    {
        return $this->tanggal?->locale('id')->translatedFormat('j M Y');
    }
}
