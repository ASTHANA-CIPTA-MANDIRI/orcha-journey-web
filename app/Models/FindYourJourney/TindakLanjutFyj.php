<?php

namespace App\Models\FindYourJourney;

use App\Support\FindYourJourney\HasilTelepon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu panggilan ke satu prospek Find Your Journey.
 *
 * Barisnya TIDAK pernah diubah dan tidak pernah dihapus satuan — tiap
 * panggilan menambah baris baru. Yang membuat ini penting bukan kerapian
 * arsip: "sudah tiga kali tidak diangkat" adalah keterangan yang mengubah
 * keputusan (berhenti menelepon, ganti nomor, kirim WhatsApp saja), dan
 * keterangan itu hanya ada kalau ketiganya masih tersimpan.
 */
class TindakLanjutFyj extends Model
{
    protected $table = 'tbl_fyj_tindak_lanjut';

    protected $fillable = ['hasil', 'catatan', 'hubungi_lagi_pada', 'oleh'];

    /*
     | `peserta_id` TIDAK fillable, sama alasannya dengan kolom voucher di
     | Peserta: barisnya dibuat lewat relasi pesertanya, dan kiriman yang
     | boleh memilih sendiri milik siapa catatannya adalah kiriman yang bisa
     | menempelkan riwayat telepon ke orang lain.
     */
    protected $casts = [
        'hubungi_lagi_pada' => 'date',
    ];

    public function peserta(): BelongsTo
    {
        return $this->belongsTo(Peserta::class, 'peserta_id');
    }

    /** Label hasilnya dalam bahasa orang yang menelepon. */
    public function getHasilLabelAttribute(): ?string
    {
        return HasilTelepon::label($this->hasil);
    }
}
