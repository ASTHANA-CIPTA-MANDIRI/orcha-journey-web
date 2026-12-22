<?php

namespace App\Models\SewaKendaraan;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pemilik armada yang memasok unit untuk sewa kendaraan.
 *
 * SENDIRI, tidak menumpang App\Models\Rab\Vendor — permintaan pemilik proyek
 * 22 Des 2026, dan alasannya ada di migrasi
 * 2026_12_22_090000_sendirikan_vendor_sewa_kendaraan. Ringkasnya: vendor RAB
 * dipilih per baris biaya penawaran dan macamnya belasan; vendor sewa
 * semuanya pemilik armada, dan yang perlu diketahui tentang mereka adalah
 * unit apa yang mereka punya — pertanyaan yang tidak punya tempat di sana.
 *
 * Seluruh relasi disebut dengan ::class berikut namespace penuhnya, BUKAN
 * nama telanjang. Model di repo ini terbagi per fitur, jadi nama telanjang
 * resolve ke namespace berkasnya sendiri; dan karena hasMany() menerima
 * STRING, kelas yang salah baru melempar saat relasinya benar-benar
 * dipanggil — bisa lolos dari uji yang tidak menyentuhnya.
 */
class VendorSewa extends Model
{
    protected $table = 'tbl_vendor_sewa';

    protected $fillable = ['nama', 'kontak', 'provinsi', 'catatan', 'aktif'];

    protected $casts = ['aktif' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $v) {
            $v->nama = trim(preg_replace('/\s+/', ' ', (string) $v->nama));
            $v->kontak = trim((string) $v->kontak) ?: null;
            $v->provinsi = trim((string) $v->provinsi) ?: null;
            $v->catatan = trim((string) $v->catatan) ?: null;
        });
    }

    /** Unit yang dipunyai vendor ini, berikut harganya. */
    public function harga(): HasMany
    {
        return $this->hasMany(HargaVendorSewa::class, 'vendor_sewa_id');
    }

    /** Unit katalog yang pemasok tetapnya vendor ini. */
    public function unit(): HasMany
    {
        return $this->hasMany(Car::class, 'vendor_id');
    }

    /** Pesanan sewa yang unitnya dipasok vendor ini. */
    public function penyewaan(): HasMany
    {
        return $this->hasMany(PenyewaanKendaraan::class, 'vendor_id');
    }

    /** Pesanan yang vendor ini pernah ditanya untuknya. */
    public function penawaran(): HasMany
    {
        return $this->hasMany(PenawaranSewa::class, 'vendor_id');
    }

    public function scopeAktif($q)
    {
        return $q->where('aktif', true);
    }

    /**
     * Vendor yang masuk akal untuk provinsi ini.
     *
     * Yang provinsinya kosong ikut terbawa — kosong berarti melayani di mana
     * saja, bukan belum diisi. Menyaringnya keluar berarti menyembunyikan
     * vendor yang justru paling luas jangkauannya.
     */
    public function scopeUntukProvinsi($q, ?string $provinsi)
    {
        return $q->when($provinsi, fn ($s) => $s->where(
            fn ($w) => $w->whereNull('provinsi')->orWhere('provinsi', $provinsi)
        ));
    }

    /**
     * Mencari vendor, dengan nomor yang TAHAN BEDA FORMAT.
     *
     * Satu nomor ditulis bermacam-macam: "+62 895-6302-79695",
     * "0895630279695", "0895 6302 79695". Dicocokkan mentah-mentah, mencari
     * nomor yang persis ada di data pun tidak ketemu — dan yang terbaca admin
     * adalah "vendornya belum didaftarkan", lalu ia mendaftarkannya lagi.
     *
     * REPLACE bersarang, bukan REGEXP_REPLACE: REGEXP_REPLACE ada di MySQL
     * dan TIDAK ada di SQLite yang dipakai uji, jadi aturannya akan terbukti
     * hijau di tempat yang tidak pernah menjalankannya.
     */
    public function scopeCari($q, ?string $cari)
    {
        $cari = trim((string) $cari);

        if ($cari === '') {
            return $q;
        }

        $angka = preg_replace('/\D/', '', $cari);

        return $q->where(function ($s) use ($cari, $angka) {
            $s->where('nama', 'like', "%{$cari}%")
                ->orWhere('kontak', 'like', "%{$cari}%")
                ->orWhere('provinsi', 'like', "%{$cari}%");

            // Tujuh digit: cukup untuk nomor terpendek, dan menyingkirkan
            // "30" dari "DP 30%" yang akan mencocoki hampir semua nomor.
            if (strlen($angka) >= 7) {
                $s->orWhereRaw(self::KOLOM_ANGKA.' LIKE ?', ['%'.self::ekorNomor($angka).'%']);
            }
        });
    }

    /** Kolom kontak tanpa karakter format, dirakit dari REPLACE bersarang. */
    private const KOLOM_ANGKA = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(kontak,' ',''),'-',''),'(',''),')',''),'+',''),'.','')";

    /** Nomor tanpa awalan negara atau nol di depannya. */
    public static function ekorNomor(string $angka): string
    {
        if (str_starts_with($angka, '62')) {
            return substr($angka, 2);
        }

        return ltrim($angka, '0');
    }
}
