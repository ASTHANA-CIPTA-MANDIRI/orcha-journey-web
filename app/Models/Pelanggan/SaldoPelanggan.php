<?php

namespace App\Models\Pelanggan;

use App\Support\NomorTelepon;
use Illuminate\Database\Eloquent\Model;

/**
 * Titipan uang pelanggan yang belum terpakai.
 *
 * Satu baris = satu titipan utuh, dan tidak pernah dipakai separuh. Kalau
 * yang terpakai hanya sebagian, barisnya ditutup lalu sisanya dibuat sebagai
 * baris baru — saldo yang nominalnya diubah-ubah menghapus jejak berapa yang
 * semula dititipkan, dan itu justru angka yang dipersoalkan saat pelanggan
 * menagihnya kembali.
 */
class SaldoPelanggan extends Model
{
    protected $table = 'tbl_saldo_pelanggan';

    protected $fillable = [
        'whatsapp',
        'nama',
        'nominal',
        'asal_kode',
        'alasan',
        'minta_kembali',
        'terpakai_pada',
        'terpakai_kode',
        'dikembalikan_pada',
        'dikembalikan_nominal',
        'dikembalikan_cara',
        'dikembalikan_ke',
        'dikembalikan_oleh',
        'dicatat_oleh',
    ];

    protected $casts = [
        'nominal' => 'integer',
        'minta_kembali' => 'boolean',
        'terpakai_pada' => 'datetime',
        'dikembalikan_nominal' => 'integer',
        'dikembalikan_pada' => 'datetime',
    ];

    /**
     * Nomor disimpan dalam bentuk yang SUDAH dinormalkan.
     *
     * Orang yang sama menulis nomornya "0812-3456-7890", "081234567890", dan
     * "+6281234567890". Tanpa penyeragaman di satu tempat, saldo yang
     * dititipkan lewat satu ejaan tidak akan pernah ditemukan lewat ejaan
     * yang lain — dan pelanggan yang benar dianggap tidak punya titipan.
     */
    public function setWhatsappAttribute($nilai): void
    {
        $this->attributes['whatsapp'] = NomorTelepon::angka((string) $nilai);
    }

    public function scopeMilik($query, ?string $whatsapp)
    {
        return $query->where('whatsapp', NomorTelepon::angka((string) $whatsapp));
    }

    /**
     * Yang masih bisa dipakai.
     *
     * DUA syarat, bukan satu. Titipan yang sudah dikembalikan jadi uang
     * `terpakai_pada`-nya tetap null — tidak ada pesanan yang memakainya —
     * jadi scope yang cuma memeriksa itu akan menawarkannya lagi sebagai
     * uang yang masih kami pegang, padahal uangnya sudah keluar dari
     * rekening. Satu-satunya yang dirugikan pelanggan berikutnya, yang
     * tagihannya "dibayar" dengan uang yang tidak ada.
     */
    public function scopeTersedia($query)
    {
        return $query->whereNull('terpakai_pada')->whereNull('dikembalikan_pada');
    }

    /**
     * Titipan yang MENGENDAP: masih bisa dipakai, tapi sudah lama diam.
     *
     * Bukan tenggat. Titipan tidak pernah hangus dan tidak boleh pernah
     * hangus — ini uang orang. Yang ditandai di sini cuma bahwa pemiliknya
     * sudah LEWAT satu kesempatan memakai uangnya sendiri tanpa memakainya,
     * dan itu hampir selalu berarti satu hal: ia tidak tahu titipannya ada.
     *
     * Dihitung dari `created_at`, bukan dari pemakaian terakhir: setiap
     * baris titipan berdiri sendiri, dan baris sisa hasil pemecahan memang
     * lahir pada hari pemecahannya.
     */
    public function scopeMengendap($query, ?int $hari = null)
    {
        $hari ??= (int) config('orcha.titipan.mengendap_hari', 90);

        return $query->tersedia()->where('created_at', '<=', now()->subDays($hari));
    }

    /**
     * Yang PEMILIKNYA minta uangnya kembali, dan belum dikembalikan.
     *
     * Bukan keadaan tersendiri, melainkan irisan dari "masih bisa dipakai":
     * uangnya masih di kas kami, dan selama belum ditransfer ia memang masih
     * bisa dipakai kalau pelanggannya berubah pikiran. Yang membedakan cuma
     * bahwa ia sudah PUNYA janji — dan janji yang tidak ada daftarnya adalah
     * janji yang ditagih pelanggan, bukan ditepati kami.
     */
    public function scopeMintaKembali($query)
    {
        return $query->tersedia()->where('minta_kembali', true);
    }

    public function getTerpakaiAttribute(): bool
    {
        return $this->terpakai_pada !== null;
    }

    /** Sudah berapa hari diam. Null kalau barisnya sudah berakhir. */
    public function getUmurHariAttribute(): ?int
    {
        if ($this->terpakai || $this->dikembalikan || $this->created_at === null) {
            return null;
        }

        return (int) $this->created_at->startOfDay()->diffInDays(now()->startOfDay());
    }

    public function getDikembalikanAttribute(): bool
    {
        return $this->dikembalikan_pada !== null;
    }

    /** Sudah berakhir — entah jadi pembayaran, entah jadi uang kembali. */
    public function getSelesaiAttribute(): bool
    {
        return $this->terpakai || $this->dikembalikan;
    }
}
