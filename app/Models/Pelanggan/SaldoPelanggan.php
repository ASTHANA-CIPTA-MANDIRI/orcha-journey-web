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
        'dilimpahkan_pada',
        'dilimpahkan_nominal',
        'dilimpahkan_ke',
        'dilimpahkan_ke_nama',
        'dilimpahkan_bukti',
        'dilimpahkan_oleh',
        'limpahan_dari_id',
        'limpahan_dari',
        'limpahan_dari_nama',
        'dicatat_oleh',
    ];

    protected $casts = [
        'nominal' => 'integer',
        'minta_kembali' => 'boolean',
        'terpakai_pada' => 'datetime',
        'dikembalikan_nominal' => 'integer',
        'dikembalikan_pada' => 'datetime',
        'dilimpahkan_nominal' => 'integer',
        'dilimpahkan_pada' => 'datetime',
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

    /*
     | Nomor penerima dan nomor pemberi dinormalkan di tempat yang SAMA
     | dengan `whatsapp`, bukan di pemanggilnya.
     |
     | Kalau tidak, baris penerima tersimpan dengan nomor berejaan apa pun
     | yang diketik admin, sementara pencariannya lewat bentuk yang sudah
     | dinormalkan — dan Joko yang bertanya "titipan saya saya limpahkan ke
     | siapa" tidak akan menemukan barisnya sendiri. Itu cacat yang persis
     | sama dengan yang sudah dicegah pada `whatsapp`, dan sudah pernah
     | terjadi di kolom lain.
     */
    public function setDilimpahkanKeAttribute($nilai): void
    {
        $this->attributes['dilimpahkan_ke'] = $nilai === null || $nilai === ''
            ? null
            : NomorTelepon::angka((string) $nilai);
    }

    public function setLimpahanDariAttribute($nilai): void
    {
        $this->attributes['limpahan_dari'] = $nilai === null || $nilai === ''
            ? null
            : NomorTelepon::angka((string) $nilai);
    }

    public function scopeMilik($query, ?string $whatsapp)
    {
        return $query->where('whatsapp', NomorTelepon::angka((string) $whatsapp));
    }

    /**
     * Yang masih bisa dipakai.
     *
     * TIGA syarat, bukan satu — satu per akhir yang bisa dialami sebuah
     * titipan, dan tiap syarat lahir dari cacat yang sama bentuknya.
     *
     * Titipan yang sudah DIKEMBALIKAN jadi uang `terpakai_pada`-nya tetap
     * null (tidak ada pesanan yang memakainya), dan titipan yang sudah
     * DILIMPAHKAN ke orang lain kedua kolom itu tetap null. Scope yang
     * kurang satu syarat akan menawarkan keduanya lagi sebagai uang yang
     * masih kami pegang — padahal yang satu sudah keluar dari rekening dan
     * yang satu lagi sudah berdiri sebagai titipan orang lain. Yang
     * dirugikan pelanggan berikutnya, yang tagihannya "dibayar" dengan uang
     * yang tidak ada; dan tidak ada satu pun galat yang melempar saat itu
     * terjadi.
     *
     * Jadi: setiap kali tabel ini mendapat akhir BARU, syaratnya ditambahkan
     * di sini pada menit yang sama.
     */
    public function scopeTersedia($query)
    {
        foreach (self::KOLOM_AKHIR as $kolom) {
            $query->whereNull($kolom);
        }

        return $query;
    }

    /**
     * Kolom yang MENGAKHIRI sebuah titipan — satu per akhir yang mungkin.
     *
     * Berdiri sebagai tetapan, bukan dituliskan di dalam scopeTersedia(),
     * karena aturan "masih bisa dipakai" ternyata punya SALINAN KEDUA:
     * ringkasan per orang menghitungnya dengan SQL mentah demi satu kueri
     * (lihat PakaiSaldo::ringkasBanyak). Dua tempat yang mengeja aturan yang
     * sama akan mengejanya berbeda begitu salah satunya lupa diperbarui —
     * dan itu sudah terjadi: pelimpahan ditambahkan ke scope-nya saja, lalu
     * layar daftar pesanan tetap menjanjikan titipan yang sudah berpindah ke
     * orang lain.
     *
     * Jadi: akhir baru ditambahkan DI SINI, dan kedua jalur ikut.
     */
    public const KOLOM_AKHIR = ['terpakai_pada', 'dikembalikan_pada', 'dilimpahkan_pada'];

    /** Bentuk SQL dari scopeTersedia(), untuk kueri yang butuh CASE WHEN. */
    public static function sqlTersedia(): string
    {
        return implode(' AND ', array_map(
            fn (string $kolom) => $kolom.' IS NULL',
            self::KOLOM_AKHIR,
        ));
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
        if ($this->selesai || $this->created_at === null) {
            return null;
        }

        return (int) $this->created_at->startOfDay()->diffInDays(now()->startOfDay());
    }

    public function getDikembalikanAttribute(): bool
    {
        return $this->dikembalikan_pada !== null;
    }

    public function getDilimpahkanAttribute(): bool
    {
        return $this->dilimpahkan_pada !== null;
    }

    /** Baris ini LAHIR dari pelimpahan orang lain. */
    public function getDariLimpahanAttribute(): bool
    {
        return $this->limpahan_dari_id !== null;
    }

    /**
     * Sudah berakhir — jadi pembayaran, jadi uang kembali, atau jadi
     * titipan orang lain.
     */
    public function getSelesaiAttribute(): bool
    {
        return $this->terpakai || $this->dikembalikan || $this->dilimpahkan;
    }
}
