<?php

namespace App\Models\SewaKendaraan;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Harga satu unit katalog menurut satu vendor.
 *
 * Inilah yang menjawab "vendor mana saja yang punya Xpander, dan berapa yang
 * harus kita bayar ke mereka" — pertanyaan yang sebelum ini tidak punya
 * tempat untuk ditulis sama sekali, karena `cars` cuma menyimpan satu
 * vendor_id per unit.
 *
 * Harga yang kosong berarti vendornya TIDAK MELAYANI satuan itu, atau
 * harganya belum ditanyakan. Dibedakan dari nol dengan sengaja, dan bedanya
 * menentukan: nol membuat untungnya terbaca sebesar seluruh harga jual, dan
 * angka itu tampil seperti hasil hitungan sehingga dipercaya.
 */
class HargaVendorSewa extends Model
{
    protected $table = 'tbl_harga_vendor_sewa';

    protected $fillable = [
        'vendor_sewa_id', 'car_id',
        'harga_per_hari', 'harga_12_jam', 'harga_per_jam',
        'harga_sopir', 'harga_luar_kota',
        'catatan', 'berlaku_sejak', 'aktif',
    ];

    protected $casts = [
        'vendor_sewa_id' => 'integer',
        'car_id' => 'integer',
        'harga_per_hari' => 'integer',
        'harga_12_jam' => 'integer',
        'harga_per_jam' => 'integer',
        'harga_sopir' => 'integer',
        'harga_luar_kota' => 'integer',
        'berlaku_sejak' => 'date',
        'aktif' => 'boolean',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(VendorSewa::class, 'vendor_sewa_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Car::class, 'car_id');
    }

    protected static function booted(): void
    {
        static::saving(function (self $h) {
            $h->catatan = trim((string) $h->catatan) ?: null;
        });
    }

    public function scopeAktif(Builder $q): Builder
    {
        return $q->where('aktif', true);
    }

    /**
     * Harga per satuan waktu — pasangan satu lawan satu dari Car::tarif().
     *
     * Dibuat sebentuk dengan tarif jualnya supaya untungnya adalah
     * pengurangan dua angka yang satuannya sama. Tanpa itu, modal per jam
     * harus ditebak dari modal harian dengan pembagi karangan sendiri, dan
     * tebakan itu masuk ke angka untung yang dibaca sebagai fakta.
     */
    public function tarif(string $satuan): ?int
    {
        return match ($satuan) {
            'jam' => $this->harga_per_jam,
            '12jam' => $this->harga_12_jam,
            default => $this->harga_per_hari,
        };
    }

    /** Ada harga yang bisa dipakai sama sekali? Baris kosong tidak menjawab apa pun. */
    public function getAdaAngkaAttribute(): bool
    {
        return $this->harga_per_hari !== null
            || $this->harga_12_jam !== null
            || $this->harga_per_jam !== null
            || $this->harga_luar_kota !== null;
    }

    /**
     * Rincian modal menurut vendor ini, untuk bentuk pesanan tertentu.
     *
     * Aturannya DIPINJAM dari unitnya — Car::rincianModalDari() — bukan
     * ditulis ulang di sini. Yang berbeda cuma dari mana angkanya datang.
     * Aturan uang yang disalin ke tempat kedua selalu berselisih suatu saat,
     * dan selisihnya muncul sebagai dua angka untung berbeda untuk pesanan
     * yang sama tanpa satu pun galat.
     *
     * @return array<int, array{label: string, keterangan: string, jumlah: int}>
     */
    public function rincianModal(string $satuan, int $durasi, bool $denganSopir = false, bool $luarKota = false): array
    {
        $unit = $this->unit;

        if (! $unit) {
            return [];
        }

        return $unit->rincianModalDari(
            $this->tarif($satuan),
            // Sama seperti unitnya: luar kota yang kosong jatuh ke tarif
            // HARIAN. Sebagian vendor tidak membedakan keduanya, dan nol di
            // situ membuat untungnya terbaca sebesar seluruh harga jual.
            $this->harga_luar_kota ?? $this->harga_per_hari,
            $this->harga_sopir,
            $satuan, $durasi, $denganSopir, $luarKota,
        );
    }

    /** Total modal menurut vendor ini. null berarti belum bisa dihitung. */
    public function modal(string $satuan, int $durasi, bool $denganSopir = false, bool $luarKota = false): ?int
    {
        $rincian = $this->rincianModal($satuan, $durasi, $denganSopir, $luarKota);

        return $rincian === [] ? null : (int) array_sum(array_column($rincian, 'jumlah'));
    }
}
