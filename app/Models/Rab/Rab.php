<?php

namespace App\Models\Rab;

use App\Models\PaketWisata\TravelPackage;
use App\Support\Rab\PaketDariRab;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rencana anggaran biaya sebuah private trip, berikut itinerary-nya.
 *
 * Angka totalnya TIDAK disimpan — ia diturunkan dari baris biaya setiap kali
 * dibaca, lewat App\Support\Rab\HitungRab. Menyimpan total berarti dua sumber
 * kebenaran untuk satu angka, dan yang satu pasti tertinggal saat baris
 * biayanya disunting.
 */
class Rab extends Model
{
    protected $table = 'tbl_rab';

    protected $fillable = [
        'kode', 'judul', 'nama_pelanggan', 'whatsapp', 'email',
        'provinsi', 'jenis', 'daerah', 'tanggal_mulai', 'jumlah_hari', 'jumlah_malam',
        'jumlah_peserta', 'peserta_minimum', 'harga_dasar',
        'margin_jenis', 'margin_nilai', 'pembulatan', 'harga_nego', 'alasan_nego',
        'catatan', 'catatan_penawaran', 'status', 'berlaku_sampai',
        'kode_pendaftaran', 'travel_package_id', 'dibuat_oleh',
        // Versi TIDAK ikut fillable: ia hanya boleh naik lewat naikkanVersi(),
        // tidak pernah dari muatan permintaan.
    ];

    /**
     * Menaikkan penanda versi — dipanggil tiap isi RAB berubah.
     *
     * Dua orang bisa menyusun satu RAB bersamaan, dan penyimpanan jadwal
     * menghapus seluruh barisnya lalu menulis ulang dari kiriman pengirim.
     * Tanpa penanda ini, yang menyimpan terakhir menimpa pekerjaan yang lain
     * dengan salinan lama yang masih dipegangnya — diam-diam.
     *
     * Dinaikkan lewat increment() di basis data, BUKAN dibaca lalu ditulis
     * dari PHP: dua permintaan yang berbarengan sama-sama membaca angka yang
     * sama lalu menuliskan angka yang sama, dan versinya berhenti naik tepat
     * saat ia paling dibutuhkan.
     */
    public function naikkanVersi(?string $oleh = null): void
    {
        $this->newQuery()->whereKey($this->getKey())->update([
            'versi' => DB::raw('versi + 1'),
            'versi_oleh' => $oleh ?: $this->versi_oleh,
            'versi_pada' => now(),
        ]);

        $this->refresh();
    }

    /**
     * Jumlah peserta yang dipakai MENGHITUNG HARGA.
     *
     * Pada private trip sama dengan jumlah pesertanya: orangnya sudah pasti.
     * Pada open trip boleh jumlah paling rendah yang masih mau
     * diberangkatkan — harga diumumkan lebih dulu, dan yang datang di atas
     * angka itu jadi untung, bukan penyelamat.
     *
     * Tidak pernah nol: pembagi nol akan meledak di tempat yang jauh dari
     * sebabnya, dan RAB tanpa peserta minimum cukup dihitung seperti biasa.
     *
     * Catatan untuk open trip ber-harga_dasar 'peserta': harganya ikut jumlah
     * yang sedang terdaftar, jadi ia tidak pernah rugi — dan juga tidak
     * pernah bisa diumumkan lebih dulu. Itu perilaku private trip dengan nama
     * lain; pengaman titik impas tidak akan pernah menyala di sana, dan
     * memang tidak ada yang perlu diamankan.
     */
    public function pesertaDasar(): int
    {
        if ($this->jenis === 'open' && $this->harga_dasar === 'minimum' && (int) $this->peserta_minimum > 0) {
            return (int) $this->peserta_minimum;
        }

        return max(1, (int) $this->jumlah_peserta);
    }

    protected $casts = [
        'tanggal_mulai' => 'date',
        'berlaku_sampai' => 'date',
        'jumlah_hari' => 'integer',
        'jumlah_malam' => 'integer',
        'jumlah_peserta' => 'integer',
        'peserta_minimum' => 'integer',
        'margin_nilai' => 'integer',
        'pembulatan' => 'integer',
        'harga_nego' => 'integer',
        'versi' => 'integer',
        'versi_pada' => 'datetime',
        'rekap_dikunci_pada' => 'datetime',
    ];

    /**
     * Rekapnya sudah ditutup — angkanya tidak boleh berubah lagi.
     *
     * Bukan status baru pada kolom status: status menggambarkan perjalanan
     * trip, dan "terkunci" di sana membuat trip yang rekapnya ditutup
     * berhenti terbaca sebagai trip yang selesai.
     */
    public function getRekapTerkunciAttribute(): bool
    {
        return $this->rekap_dikunci_pada !== null;
    }

    protected static function booted(): void
    {
        static::creating(function (self $rab) {
            $rab->kode ??= self::kodeBaru();
            $rab->berlaku_sampai ??= now()->addDays((int) config('orcha.rab.berlaku_hari', 14))->toDateString();
            $rab->pembulatan = $rab->pembulatan ?: (int) config('orcha.rab.pembulatan', 1000);
        });

        /*
         | Kepala RAB berubah — judul, tanggal, jumlah hari, peserta minimum,
         | margin — paket yang dirakit darinya ikut menyesuaikan.
         |
         | Dibatasi pada RAB yang MEMANG punya paket, dan dilewati saat yang
         | berubah cuma kolom tautannya sendiri: tanpa itu, menautkan paket
         | akan memanggil penyelarasan yang menulis balik ke RAB yang sedang
         | disimpan, dan hook-nya memanggil dirinya sendiri.
         */
        static::updated(function (self $rab) {
            if ($rab->travel_package_id && $rab->wasChanged() && ! $rab->wasChanged('travel_package_id')) {
                PaketDariRab::selaraskan($rab);
            }
        });
    }

    /**
     * RAB-2609-A7K3: bulan terbit + empat karakter acak.
     *
     * Huruf yang mudah tertukar (0/O, 1/I/L) dibuang, karena kode ini dibacakan
     * lewat telepon dan diketik ulang pelanggan.
     */
    public static function kodeBaru(): string
    {
        do {
            $acak = collect(str_split('ABCDEFGHJKMNPQRSTUVWXYZ23456789'))
                ->shuffle()->take(4)->implode('');
            $kode = 'RAB-'.now()->format('ym').'-'.$acak;
        } while (self::where('kode', $kode)->exists());

        return $kode;
    }

    public function itinerary()
    {
        return $this->hasMany(RabItinerary::class)->orderBy('hari_ke')->orderBy('urutan')->orderBy('id');
    }

    public function biaya()
    {
        return $this->hasMany(RabBiaya::class)->orderBy('urutan')->orderBy('id');
    }

    /** Fee, komisi, cashback — uang yang MASUK karena trip ini berjalan. */
    public function pemasukan()
    {
        return $this->hasMany(RabPemasukan::class, 'rab_id')->orderBy('tanggal')->orderBy('id');
    }

    /**
     * Paket wisata yang dirakit dari RAB ini — ada hanya bila pernah
     * dijadikan pendaftaran.
     *
     * Dibuat sebagai RELASI, bukan TravelPackage::find() di tempat
     * pemakaiannya. Dua alasan, dan keduanya nyata:
     *
     * - Daftar RAB membaca keadaan paket untuk SETIAP baris. Satu find() per
     *   baris adalah N+1 yang tidak terasa pada tujuh belas RAB dan terasa
     *   sekali pada dua ratus.
     * - Hanya relasi yang bisa dipakai menyaring. "Mana yang sudah tayang di
     *   publik" tidak bisa dijawab lewat find(): pertanyaannya harus sampai
     *   ke basis data sebelum halamannya dipotong, kalau tidak jawabannya
     *   cuma berlaku untuk sepuluh baris yang kebetulan terlihat.
     */
    public function paketWisata(): BelongsTo
    {
        return $this->belongsTo(TravelPackage::class, 'travel_package_id');
    }

    /**
     * Tanggal pulang, DITURUNKAN dari tanggal berangkat dan jumlah hari.
     *
     * Tidak disimpan sebagai kolom sendiri. Dua kolom yang menjawab hal
     * yang sama akan berselisih begitu salah satunya diubah lewat jalur
     * lain — dan yang terbaca pelanggan di penawaran adalah yang salah,
     * tanpa ada yang tahu mana yang benar.
     *
     * Trip 3 hari yang berangkat tanggal 10 pulang tanggal 12, bukan 13:
     * hari keberangkatan ikut terhitung.
     */
    public function getTanggalPulangAttribute(): ?Carbon
    {
        return $this->tanggal_mulai?->copy()->addDays(max(1, (int) $this->jumlah_hari) - 1);
    }

    public function getStatusLabelAttribute(): string
    {
        return config("orcha.rab.status.{$this->status}") ?? ucfirst($this->status);
    }

    /** Nama berkas PDF yang aman untuk sistem berkas mana pun. */
    public function namaBerkas(string $jenis): string
    {
        return Str::slug($jenis.'-'.$this->kode.'-'.$this->nama_pelanggan).'.pdf';
    }
}
