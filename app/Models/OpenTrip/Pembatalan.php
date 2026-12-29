<?php

namespace App\Models\OpenTrip;

use App\Models\SewaKendaraan\PenyewaanKendaraan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengajuan pembatalan perjalanan yang dikirim lewat formulir publik.
 * Besaran pengembalian dana tetap dihitung manual oleh tim sesuai
 * Kebijakan Pembatalan & Pengembalian Dana.
 */
class Pembatalan extends Model
{
    protected $table = 'tbl_pembatalan';

    protected $fillable = [
        'kode_pendaftaran',
        'nama_pemohon',
        'whatsapp',
        'email',
        'alasan',
        'penjelasan',
        'jumlah_dibatalkan',
        'bank',
        'nomor_rekening',
        'atas_nama_rekening',
        'status',
        'catatan_admin',
        'alasan_di_luar_kebijakan',
        'potongan_ditetapkan',
        'nominal_dikembalikan',
        'dikembalikan_pada',
        'bukti_transfer',
        'cara_pengembalian',
        'saldo_id',
        'dicatat_oleh',
    ];

    protected $casts = [
        'jumlah_dibatalkan' => 'integer',
        'potongan_ditetapkan' => 'integer',
        'nominal_dikembalikan' => 'integer',
        'dikembalikan_pada' => 'date',
        'saldo_id' => 'integer',
    ];

    /**
     * Apakah transfer pengembaliannya sudah punya jejak yang bisa dibantahkan?
     *
     * Bukti tidak dituntut saat yang kembali Rp 0: tidak ada transfer untuk
     * dibuktikan, dan menuntutnya akan memaksa admin mengunggah berkas
     * karangan supaya statusnya bisa maju — jejak palsu lebih buruk daripada
     * tidak ada jejak, karena ia dipercaya.
     */
    public function pengembalianTercatat(): bool
    {
        if ($this->nominal_dikembalikan === null || $this->dikembalikan_pada === null) {
            return false;
        }

        /*
         | Dana yang DISIMPAN jadi titipan tidak punya bukti transfer, dan
         | tidak akan pernah punya: tidak ada uang yang berpindah rekening
         | hari itu. Menuntut buktinya berarti pembatalan yang sudah selesai
         | terbaca selamanya sebagai "belum dikembalikan" — dan admin mencari
         | transfer yang memang tidak pernah ada.
         |
         | Yang membuktikannya baris titipannya sendiri, yang ditaut saldo_id.
         */
        if ($this->disimpanJadiTitipan()) {
            return $this->saldo_id !== null;
        }

        return $this->nominal_dikembalikan === 0 || filled($this->bukti_transfer);
    }

    /** Dananya disimpan sebagai titipan, bukan ditransfer balik. */
    public function disimpanJadiTitipan(): bool
    {
        return $this->cara_pengembalian === 'saldo';
    }

    /**
     * Apakah yang dibatalkan hanya SEBAGIAN pesertanya?
     *
     * Borang publik mengizinkan pemohon membatalkan sebagian rombongannya —
     * "dua dari lima orang batal, tiga lainnya tetap berangkat". Sebelum ini
     * jawabannya tersimpan tetapi tidak pernah dibaca, jadi menyetujuinya
     * membatalkan SELURUH pesanan: tiga orang yang tetap berangkat ikut
     * terhapus, dan yang menemukan biasanya mereka sendiri, di hari H.
     *
     * Sewa kendaraan tidak punya peserta, jadi selalu penuh.
     */
    public function sebagian(): bool
    {
        $pesanan = $this->pesanan();

        if (! $pesanan instanceof PendaftaranOpenTrip) {
            return false;
        }

        $peserta = (int) ($pesanan->jumlah_peserta ?? 0);
        $dibatalkan = (int) ($this->jumlah_dibatalkan ?? 0);

        // Nol atau lebih besar daripada jumlah pesertanya dibaca sebagai
        // penuh: angka yang tidak masuk akal tidak boleh diam-diam
        // menyelamatkan pesanan yang memang harus batal.
        return $peserta > 1 && $dibatalkan > 0 && $dibatalkan < $peserta;
    }

    public function pendaftaran(): BelongsTo
    {
        return $this->belongsTo(PendaftaranOpenTrip::class, 'kode_pendaftaran', 'kode');
    }

    public function penyewaan(): BelongsTo
    {
        return $this->belongsTo(PenyewaanKendaraan::class, 'kode_pendaftaran', 'kode');
    }

    /**
     * Pesanan yang dibatalkan — open trip atau sewa kendaraan.
     *
     * Kodenya sendiri yang menentukan: SK- untuk sewa kendaraan, sisanya open
     * trip. Cara yang sama dipakai KonfirmasiPembayaran, karena keduanya
     * memang menunjuk pesanan lewat kode yang diketik pelanggan.
     */
    public function pesanan(): PendaftaranOpenTrip|PenyewaanKendaraan|null
    {
        // Lewat relasi, bukan query baru: daftar pembatalan memuat banyak baris
        // sekaligus, dan controller-nya bisa memuat keduanya di muka dengan
        // with() — dua query untuk seluruh halaman, bukan dua per baris.
        return str_starts_with((string) $this->kode_pendaftaran, 'SK-')
            ? $this->penyewaan
            : $this->pendaftaran;
    }

    /** Mencari pesanan dari kodenya saja, tanpa perlu ada baris pembatalan. */
    public static function milik(?string $kode): PendaftaranOpenTrip|PenyewaanKendaraan|null
    {
        $kode = strtoupper(trim((string) $kode));

        if (blank($kode)) {
            return null;
        }

        return str_starts_with($kode, 'SK-')
            ? PenyewaanKendaraan::with('kendaraan')->where('kode', $kode)->first()
            : PendaftaranOpenTrip::with('paket')->where('kode', $kode)->first();
    }

    public function getAlasanLabelAttribute(): string
    {
        return config('orcha.alasan_pembatalan')[$this->alasan] ?? 'Lainnya';
    }

    public function getStatusLabelAttribute(): string
    {
        return config('orcha.status_pembatalan')[$this->status] ?? 'Diajukan';
    }
}
