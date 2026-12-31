<?php

namespace App\Models\FindYourJourney;

use App\Support\FindYourJourney\VoucherFyj;
use App\Support\NomorTelepon;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu peserta kuis "Find Your Journey".
 *
 * Datanya datang dari halaman statis di public/find-your-journey/ — bukan
 * dari borang Livewire seperti halaman publik lain — sehingga satu-satunya
 * jalan masuknya lewat PesertaController.
 */
class Peserta extends Model
{
    protected $table = 'tbl_peserta_fyj';

    protected $fillable = [
        'voucher', 'nama', 'wa', 'email', 'instansi', 'jabatan',
        'minat', 'rencana', 'gathering', 'tipe', 'jawaban',
        'wilayah', 'tempat', 'rute', 'alternatif',
        'diisi_pada', 'ip',
        'dihubungi_pada', 'dihubungi_oleh', 'catatan',
    ];

    /*
     | Kolom voucher dan pesanan SENGAJA tidak fillable.
     |
     | Keduanya diisi oleh mesin, bukan oleh kiriman: VoucherFyj::tandaiDipakai()
     | dan TandaiProspekFyj::karenaMendaftar(). Yang membuat ini penting bukan
     | kerapian — simpan() di controllernya adalah endpoint PUBLIK, dan satu
     | hari di mana kolom ini fillable adalah hari ketika siapa pun bisa
     | mengirim `voucher_dipakai_pada: null` untuk memakai ulang vouchernya.
     */
    protected $casts = [
        'minat' => 'array',
        'rute' => 'array',
        'alternatif' => 'array',
        'diisi_pada' => 'datetime',
        'dihubungi_pada' => 'datetime',
        'voucher_dipakai_pada' => 'datetime',
        'pesanan_pada' => 'datetime',
    ];

    protected static function booted(): void
    {
        /*
         | Nomornya diseragamkan di SATU tempat, bukan di pemanggilnya.
         |
         | Tabel ini dulu menyimpan nomor apa adanya seperti yang diketik di
         | booth, dan akibatnya dua: pencarian "081233344455" tidak menemukan
         | orang yang mengetik "+62 812-3333-44455", dan mencocokkan peserta
         | dengan pendaftarannya mustahil tanpa memuat seluruh tabel ke memori
         | lebih dulu. Di kait modelnya supaya jalan masuk berikutnya tidak
         | perlu mengingatnya.
         */
        static::saving(function (self $peserta) {
            if (filled($peserta->wa)) {
                $peserta->wa = NomorTelepon::angka($peserta->wa);
            }
        });
    }

    /** Minat ditulis sebagai satu baris, untuk tabel dan CSV. */
    public function getMinatTeksAttribute(): string
    {
        return implode('; ', $this->minat ?? []);
    }

    /** Vouchernya masih bisa dipakai hari ini. */
    public function getVoucherBerlakuAttribute(): bool
    {
        return ! $this->voucher_dipakai_pada && VoucherFyj::kedaluwarsa($this) === null;
    }

    /**
     * Sebab vouchernya tidak bisa dipakai, atau null bila masih bisa.
     *
     * Dihitung di sini supaya daftar DAN layar rinci menyebut kalimat yang
     * sama. Dua kalimat berbeda untuk keadaan yang sama membuat staf
     * menelepon menanyakan mana yang benar.
     */
    public function getVoucherSebabAttribute(): ?string
    {
        if ($this->voucher_dipakai_pada) {
            return $this->voucher_kode_pendaftaran
                ? "Sudah dipakai di {$this->voucher_kode_pendaftaran}"
                : 'Sudah dipakai';
        }

        return VoucherFyj::kedaluwarsa($this) ? 'Sudah kedaluwarsa' : null;
    }

    /** Belum pernah ditelepon siapa pun. */
    public function scopeBelumDihubungi($query)
    {
        return $query->whereNull('dihubungi_pada');
    }

    /** Sudah jadi pesanan — satu-satunya angka yang menilai boothnya. */
    public function scopeJadiPesanan($query)
    {
        return $query->whereNotNull('pesanan_pada');
    }

    /**
     * Peserta yang mengisi dalam rentang tanggal tertentu — satu pameran.
     *
     * Memakai `diisi_pada` dengan jalan mundur ke `created_at`: kiriman yang
     * sempat tertahan di antrean peramban baru sampai berjam-jam kemudian,
     * dan memakai created_at saja akan melempar peserta hari terakhir pameran
     * ke hari berikutnya — tepat keluar dari rentang yang dicari.
     */
    public function scopeDiisiAntara($query, ?string $dari, ?string $sampai)
    {
        $kolom = 'COALESCE(diisi_pada, created_at)';

        return $query
            ->when($dari, fn ($q) => $q->whereRaw("$kolom >= ?", [$dari.' 00:00:00']))
            ->when($sampai, fn ($q) => $q->whereRaw("$kolom <= ?", [$sampai.' 23:59:59']));
    }
}
