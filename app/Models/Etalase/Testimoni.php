<?php

namespace App\Models\Etalase;

use App\Models\Concerns\PunyaTerjemahan;
use App\Support\Bahasa;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Testimoni extends Model
{
    use HasFactory;
    use PunyaTerjemahan;

    /*
     | HANYA isi testimoninya. Nama penulisnya TIDAK pernah diterjemahkan —
     | itu nama orang, bukan kalimat.
     |
     | Terjemahannya selalu DIBERI KETERANGAN di halaman (lihat
     | sudahDiterjemahkan()), bukan dipajang seolah pelanggan menulisnya
     | dalam bahasa Inggris. Ini kutipan langsung: menampilkan kalimat yang
     | tidak pernah ia ucapkan sebagai ucapannya adalah salah, sebagus apa
     | pun terjemahannya.
     */
    public array $kolomTerjemahan = [
        'testimonial',
    ];

    /** Yang dibaca pengunjung sekarang hasil terjemahan? Dipakai untuk menandainya. */
    public function sudahDiterjemahkan(): bool
    {
        return Bahasa::inggris()
            && is_string($this->testimonial)
            && $this->teks('testimonial') !== $this->testimonial;
    }

    protected $table = 'tbl_testimoni';

    protected $fillable = [
        'customer_name',
        'rating',
        'testimonial',
        'avatar',
        'status',
        'kode_pesanan',
    ];

    /**
     * Testimoni yang boleh dilihat pengunjung.
     *
     * Yang ditulis pelanggan masuk sebagai 'menunggu' dan TIDAK langsung
     * tayang. Bukan karena penulisnya diragukan — ia sudah membuktikan
     * pesanannya — melainkan karena halaman ini terbaca sebagai suara
     * perusahaan: satu kalimat kasar yang lolos ke beranda merugikan pembacanya
     * maupun yang menulisnya.
     */
    public function scopeTayang($query)
    {
        return $query->where('status', 'tayang');
    }

    /**
     * Ditulis pelanggan yang pesanannya terbukti, bukan diketikkan admin.
     *
     * Ditandai di halaman publik. Testimoni yang jelas dikurasi penjual dibaca
     * sebagai bahan pemasaran; yang bisa ditelusuri ke sebuah pesanan nyata
     * dibaca sebagai kesaksian — dan bedanya justru yang dicari calon pembeli.
     */
    public function getTerverifikasiAttribute(): bool
    {
        return filled($this->kode_pesanan);
    }
}
