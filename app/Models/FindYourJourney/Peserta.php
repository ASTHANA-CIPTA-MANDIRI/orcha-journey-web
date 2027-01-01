<?php

namespace App\Models\FindYourJourney;

use App\Support\FindYourJourney\HasilTelepon;
use App\Support\FindYourJourney\VoucherFyj;
use App\Support\NomorTelepon;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'hubungi_lagi_pada' => 'date',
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

    /**
     * Riwayat panggilan, terbaru lebih dulu.
     *
     * Urutannya DITETAPKAN di relasinya, bukan diserahkan ke pemanggil:
     * riwayat telepon yang dibaca dari yang paling lama membuat orang
     * menyimpulkan keadaan terakhir dari baris pertama yang dilihatnya —
     * dan baris pertama itu justru yang paling usang.
     */
    public function tindakLanjut(): HasMany
    {
        return $this->hasMany(TindakLanjutFyj::class, 'peserta_id')->latest('id');
    }

    /** Label hasil telepon terakhir, dalam bahasa orang yang menelepon. */
    public function getHasilLabelAttribute(): ?string
    {
        return HasilTelepon::label($this->hasil);
    }

    /**
     * Tanggal terakhir vouchernya masih bisa dipakai — null bila tanpa batas.
     *
     * Dihitung di model, bukan di layar, karena tiga tempat menanyakannya:
     * pemeriksa voucher di borang pendaftaran, daftar peserta, dan layar
     * rinci. Tiga hitungan sendiri-sendiri akan menjawab tiga tanggal
     * berbeda pada hari pergantian bulan.
     */
    public function getVoucherBerlakuSampaiAttribute(): ?string
    {
        $hari = (int) config('orcha.voucher_fyj.berlaku_hari', 0);

        if ($hari <= 0) {
            return null;
        }

        $mulai = $this->diisi_pada ?? $this->created_at;

        return $mulai?->copy()->addDays($hari)->toDateString();
    }

    /**
     * Sisa hari sebelum vouchernya hangus; negatif berarti sudah lewat.
     *
     * Dibulatkan dari AWAL HARI, bukan dari jam sekarang. "Berlaku sampai
     * 3 Februari" yang dihitung dari jam 14:00 memulangkan 0 hari pada
     * tanggal 3 — dan staf membaca 0 sebagai "sudah hangus" lalu tidak
     * menawarkan potongan yang hari itu masih sah.
     */
    public function getVoucherSisaHariAttribute(): ?int
    {
        $sampai = $this->voucher_berlaku_sampai;

        if ($sampai === null) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays(
            Carbon::parse($sampai)->startOfDay(),
            false,
        );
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

    /**
     * Sudah ditelepon, dan hasilnya menutup urusannya.
     *
     * Dipakai untuk MENGELUARKANNYA dari daftar telepon, bukan untuk
     * menampilkannya: orang yang sudah bilang tidak berminat dan tetap
     * muncul di daftar akan ditelepon lagi oleh staf berikutnya, dan
     * panggilan kedua itu merugikan dua-duanya.
     */
    public function scopeSudahSelesai($query)
    {
        return $query->whereIn('hasil', HasilTelepon::selesai());
    }

    /**
     * Janji menelepon lagi yang sudah jatuh tempo hari ini atau lewat.
     *
     * Yang LEWAT ikut, dan itu bukan kelonggaran: janji kemarin yang
     * terlewat tidak menjadi tidak perlu ditelepon — ia menjadi terlambat,
     * dan menyembunyikannya berarti menghapus satu-satunya prospek yang
     * terang-terangan minta dihubungi.
     */
    public function scopePerluDihubungiLagi($query)
    {
        return $query
            ->whereNotNull('hubungi_lagi_pada')
            ->whereDate('hubungi_lagi_pada', '<=', now()->toDateString())
            ->whereNotIn('hasil', HasilTelepon::selesai());
    }
}
