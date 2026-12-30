<?php

namespace App\Models\SewaKendaraan;

use App\Exceptions\KodePesananTidakBolehBerubah;
use App\Support\KodePesanan;
use App\Support\Pemeriksaan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pemesanan sewa kendaraan yang masuk lewat formulir publik.
 */
class PenyewaanKendaraan extends Model
{
    protected $table = 'tbl_penyewaan_kendaraan';

    protected $fillable = [
        'kode',
        'car_id',
        'vendor_id',
        'modal',
        'rincian_modal',
        'nama_kendaraan',
        'nama',
        'whatsapp',
        'email',
        'transmisi',
        'satuan',
        'durasi',
        'tanggal_mulai',
        'jam_mulai',
        'dengan_sopir',
        'lokasi_antar',
        'lokasi_kembali',
        'tujuan',
        'luar_kota',
        'tanggal_selesai',
        'jam_selesai',
        'diserahkan_pada',
        'dikembalikan_pada',
        'kilometer_awal',
        'kilometer_akhir',
        'bahan_bakar_awal',
        'bahan_bakar_akhir',
        'kondisi_awal',
        'kondisi_akhir',
        'jaminan',
        'berkas_jaminan',
        'denda_keterlambatan',
        'denda_kerusakan',
        'denda_lain',
        'catatan_denda',
        'rincian_denda',
        'estimasi_biaya',
        'rincian_estimasi',
        'catatan',
        'catatan_internal',
        'status',
        'alasan_pembatalan',
        'catatan_pembatalan',
        'dibatalkan_pada',
    ];

    protected $casts = [
        'tanggal_mulai' => 'date',
        'dengan_sopir' => 'boolean',
        'durasi' => 'integer',
        'estimasi_biaya' => 'integer',
        'tanggal_selesai' => 'date',
        'diserahkan_pada' => 'datetime',
        'dikembalikan_pada' => 'datetime',
        'kondisi_awal' => 'array',
        'kondisi_akhir' => 'array',
        'rincian_denda' => 'array',
        'rincian_estimasi' => 'array',
        'modal' => 'integer',
        'rincian_modal' => 'array',
        'denda_keterlambatan' => 'integer',
        'denda_kerusakan' => 'integer',
        'denda_lain' => 'integer',
        'luar_kota' => 'boolean',
        'dibatalkan_pada' => 'datetime',
    ];

    /**
     * Kode pemesanan, misalnya SK-1408-A7K3.
     */
    protected static function booted(): void
    {
        static::creating(function (self $sewa) {
            if (blank($sewa->kode)) {
                do {
                    $kode = KodePesanan::untuk('SK');
                } while (static::where('kode', $kode)->exists());

                $sewa->kode = $kode;
            }
        });

        /*
         | KODE YANG SUDAH TERBIT TIDAK BOLEH BERGANTI.
         |
         | Hari ini tidak ada satu pun jalur yang mengubahnya: update()
         | memvalidasi daftar medan tertentu dan `kode` tidak ada di
         | dalamnya, dan tidak ada `update($request->all())` di repo ini.
         | Tapi "aman karena tidak ada yang memanggilnya" berbeda dari
         | "tidak bisa" — `kode` tetap fillable, jadi satu baris ceroboh
         | di masa depan sudah cukup.
         |
         | `kode` sengaja DIBIARKAN fillable: hampir dua ratus pemanggil
         | create() di uji dan seeder menetapkan kodenya sendiri, dan yang
         | berbahaya bukan menetapkan kode saat barisnya lahir — melainkan
         | menggantinya sesudah kode itu beredar.
         |
         | Melempar, bukan memulihkan diam-diam: perubahan yang ditolak
         | tanpa suara membuat pemanggilnya mengira berhasil, dan yang
         | mengetahuinya belakangan pelanggan yang kodenya dicari.
         */
        static::updating(function (self $sewa) {
            if (! $sewa->isDirty('kode')) {
                return;
            }

            $lama = (string) $sewa->getOriginal('kode');

            // Baris lama yang kodenya memang belum pernah terisi boleh
            // dilengkapi; yang dijaga penggantian kode yang SUDAH terbit.
            if ($lama === '') {
                return;
            }

            throw new KodePesananTidakBolehBerubah(
                'Penyewaan', $lama, (string) $sewa->kode
            );
        });
    }

    /**
     * Ringkasan satu baris untuk jejak audit.
     *
     * catat() hanya menerima skalar pada 'dari' dan 'ke' — larik di situ
     * melempar "Array to string conversion" dan seluruh permintaannya jadi
     * 500, padahal datanya sendiri sudah tersimpan benar. Pelajaran yang
     * sudah dibayar sekali di vendor().
     *
     * @return array{ringkas: string, selesai: ?string}
     */
    public function ringkasPerubahan(): array
    {
        return [
            'ringkas' => trim(
                $this->nama.' · '
                .($this->tanggal_mulai?->toDateString() ?? '—').' '.($this->jam_mulai ?? '')
                .' · '.$this->durasi.' '.$this->satuan
                .' · Rp '.number_format((int) $this->estimasi_biaya, 0, ',', '.')
            ),
            'selesai' => $this->tanggal_selesai?->toDateString(),
        ];
    }

    public function kendaraan(): BelongsTo
    {
        return $this->belongsTo(Car::class, 'car_id');
    }

    /**
     * Vendor yang sudah ditanya untuk pesanan ini, berikut jawabannya.
     *
     * Berbeda dari vendor(): yang ini PROSES mencari unitnya, vendor() hasilnya.
     * Sebelum ada ini, tiga vendor yang ditelepon dan menolak tidak terekam di
     * mana pun — jadi admin berikutnya menelepon ulang vendor yang kemarin
     * sudah bilang tidak punya unit.
     */
    public function penawaran(): HasMany
    {
        return $this->hasMany(PenawaranSewa::class, 'penyewaan_id');
    }

    public function getSatuanLabelAttribute(): string
    {
        return config('orcha.satuan_sewa')[$this->satuan]['label'] ?? 'Hari';
    }

    public function getDurasiLabelAttribute(): string
    {
        return $this->durasi.' '.($this->satuan === 'jam' ? 'jam' : ($this->satuan === '12jam' ? '× 12 jam' : 'hari'));
    }

    public function getStatusLabelAttribute(): string
    {
        return config('orcha.status_penyewaan')[$this->status] ?? 'Baru';
    }

    /**
     * Kapan unit ini seharusnya kembali.
     *
     * Dihitung dari jam mulai ditambah durasinya, lalu DISIMPAN saat pemesanan
     * dibuat. Kalau dihitung ulang setiap kali dibaca, mengubah aturan durasi
     * di kemudian hari akan diam-diam menggeser tenggat pesanan yang sudah
     * berjalan — dan denda ikut bergeser bersamanya.
     */
    public static function hitungSelesai(string $tanggalMulai, string $jamMulai, string $satuan, int $durasi): Carbon
    {
        $mulai = Carbon::parse($tanggalMulai.' '.$jamMulai);

        return match ($satuan) {
            'jam' => $mulai->copy()->addHours($durasi),
            '12jam' => $mulai->copy()->addHours(12 * $durasi),
            default => $mulai->copy()->addDays($durasi),
        };
    }

    /**
     * Pemesanan lain yang memakai unit yang sama pada rentang waktu bertabrakan.
     *
     * Tanpa ini dua pelanggan bisa memesan satu mobil di tanggal yang sama, dan
     * yang mengetahuinya adalah orang kedua — di pagi keberangkatan, saat
     * unitnya sudah dibawa orang pertama. Itu bukan kekurangan data, itu
     * pelanggan yang batal.
     *
     * Pesanan yang sudah batal tidak menghalangi, dan yang sudah selesai pun
     * tidak: keduanya berarti unitnya bebas.
     */
    public static function bentrok(int $carId, Carbon $mulai, Carbon $selesai, ?int $kecuali = null)
    {
        return static::query()
            ->where('car_id', $carId)
            ->whereNotIn('status', ['batal', 'selesai'])
            ->when($kecuali, fn ($q) => $q->whereKeyNot($kecuali))
            ->get()
            // Dibandingkan di PHP, bukan di SQL: tenggat selesainya bisa
            // tersimpan di kolom atau dihitung dari durasi, dan aturan itu
            // sudah ada di satu tempat — jadwal_selesai.
            ->filter(function (self $lain) use ($mulai, $selesai) {
                $lainMulai = $lain->jadwal_mulai;
                $lainSelesai = $lain->jadwal_selesai;

                if (! $lainMulai || ! $lainSelesai) {
                    return false;
                }

                // Bertabrakan bila mulai sebelum yang lain selesai DAN selesai
                // sesudah yang lain mulai. Bersentuhan tepat di ujung (satu
                // selesai jam 08.00, satunya mulai jam 08.00) tidak dihitung
                // bentrok — itu memang cara unit berpindah tangan.
                return $mulai->lt($lainSelesai) && $selesai->gt($lainMulai);
            })
            ->values();
    }

    /**
     * Perlu dicarikan unit dari vendor rekanan?
     *
     * Armada di katalog bukan unit milik sendiri melainkan contoh: begitu ada
     * yang memesan, unitnya dicarikan. Dua pesanan pada unit dan tanggal yang
     * sama karena itu bukan kesalahan — ia cuma berarti yang kedua perlu
     * dicarikan dari vendor lain.
     *
     * Dihitung saat dibaca, bukan disimpan sebagai kolom. Alasannya jawabannya
     * BERUBAH: begitu pesanan yang bentrok dibatalkan, yang tersisa tidak lagi
     * perlu dicarikan. Kolom yang ditulis sekali akan terus menyuruh tim
     * mencari unit yang sebenarnya sudah bebas.
     */
    public function getPerluDicarikanAttribute(): bool
    {
        if (! $this->car_id || ! $this->jadwal_mulai || ! $this->jadwal_selesai) {
            return false;
        }

        return static::bentrok($this->car_id, $this->jadwal_mulai, $this->jadwal_selesai, $this->id)
            ->isNotEmpty();
    }

    public function getJadwalMulaiAttribute(): ?Carbon
    {
        return $this->tanggal_mulai
            ? Carbon::parse($this->tanggal_mulai->toDateString().' '.($this->jam_mulai ?: '00:00'))
            : null;
    }

    public function getJadwalSelesaiAttribute(): ?Carbon
    {
        if ($this->tanggal_selesai) {
            return Carbon::parse($this->tanggal_selesai->toDateString().' '.($this->jam_selesai ?: '00:00'));
        }

        // Baris lama yang tersimpan sebelum kolomnya ada tetap bisa dibaca.
        return $this->tanggal_mulai
            ? self::hitungSelesai($this->tanggal_mulai->toDateString(), $this->jam_mulai ?: '00:00', $this->satuan, (int) $this->durasi)
            : null;
    }

    /**
     * Terlambat berapa menit — dihitung dari waktu pengembalian sebenarnya,
     * atau dari sekarang bila unit belum kembali.
     */
    public function getTerlambatMenitAttribute(): int
    {
        $tenggat = $this->jadwal_selesai;

        if (! $tenggat || in_array($this->status, ['selesai', 'batal'], true) && ! $this->dikembalikan_pada) {
            return 0;
        }

        $pembanding = $this->dikembalikan_pada ?: now();

        return max(0, (int) $tenggat->diffInMinutes($pembanding, false));
    }

    public function getTerlambatAttribute(): bool
    {
        return $this->terlambat_menit > config('orcha.denda_sewa.tenggang_menit');
    }

    /**
     * Denda keterlambatan yang DIUSULKAN sistem.
     *
     * Angka ini usulan, bukan keputusan: admin yang menetapkan berapa yang
     * benar-benar ditagih, karena alasan telat kadang memang di luar kuasa
     * penyewa. Yang penting angkanya bisa dijelaskan asal-usulnya.
     */
    public function getDendaKeterlambatanUsulanAttribute(): int
    {
        $aturan = config('orcha.denda_sewa');
        $lewat = $this->terlambat_menit - $aturan['tenggang_menit'];

        if ($lewat <= 0) {
            return 0;
        }

        $tarifHarian = $this->kendaraan?->price_per_day ?? 0;

        if ($tarifHarian <= 0) {
            return 0;
        }

        $jam = (int) ceil($lewat / 60);
        $perJam = $tarifHarian * $aturan['persen_tarif_harian_per_jam'] / 100;
        $maksimalPerHari = $tarifHarian * $aturan['maksimal_persen_per_hari'] / 100;

        // Batas atas dihitung per hari keterlambatan, bukan sekali untuk
        // seluruhnya: telat tiga hari memang tiga kali lipat.
        $hari = (int) ceil($jam / 24);

        return (int) round(min($jam * $perJam, $hari * $maksimalPerHari));
    }

    /**
     * Denda kerusakan yang DIUSULKAN dari hasil pemeriksaan.
     *
     * Admin tidak perlu menaksir dari nol setiap kali: ceklis fisik yang sudah
     * diisi langsung menjadi satu angka, dan tiap barisnya bisa ditunjukkan ke
     * penyewa. Hanya bagian yang memburuk selama masa sewa yang dihitung —
     * lecet lama tidak pernah ikut.
     *
     * Angka ini usulan, bukan tagihan: nota bengkel yang sebenarnya selalu
     * menang, dan admin bebas mengubahnya.
     */
    public function getDendaKerusakanUsulanAttribute(): int
    {
        $tarif = Pemeriksaan::tarif();
        $urutan = array_keys(config('orcha.kondisi_pemeriksaan'));
        $awal = $this->kondisi_awal ?? [];
        $jumlah = 0;

        foreach ($this->kondisi_akhir ?? [] as $bagian => $sesudah) {
            $sebelum = $awal[$bagian] ?? 'baik';

            if (array_search($sesudah, $urutan, true) <= array_search($sebelum, $urutan, true)) {
                continue;
            }

            // Yang ditagih selisihnya, bukan biaya penuh: unit yang diserahkan
            // sudah lecet lalu kembali rusak tidak pantas ditagih seolah
            // sebelumnya mulus.
            $jumlah += max(0, ($tarif[$bagian][$sesudah] ?? 0) - ($tarif[$bagian][$sebelum] ?? 0));
        }

        return (int) $jumlah;
    }

    /**
     * Rincian usulan denda kerusakan, satu baris per bagian.
     *
     * @return array<int, array{bagian: string, dari: string, jadi: string, biaya: int}>
     */
    public function getRincianDendaKerusakanAttribute(): array
    {
        $tarif = Pemeriksaan::tarif();
        $urutan = array_keys(config('orcha.kondisi_pemeriksaan'));
        $awal = $this->kondisi_awal ?? [];
        $baris = [];

        foreach ($this->kondisi_akhir ?? [] as $bagian => $sesudah) {
            $sebelum = $awal[$bagian] ?? 'baik';

            if (array_search($sesudah, $urutan, true) <= array_search($sebelum, $urutan, true)) {
                continue;
            }

            $baris[] = [
                // Kuncinya ikut dikirim, bukan cuma namanya. Nama bagian
                // mengandung spasi dan "&" ("Kaca & spion"), dan itu tidak bisa
                // dipakai sebagai penunjuk isian di lemon — ketikan admin hilang
                // begitu isiannya ditinggalkan.
                'kunci' => $bagian,
                'bagian' => Pemeriksaan::label()[$bagian] ?? $bagian,
                'dari' => config('orcha.kondisi_pemeriksaan')[$sebelum] ?? $sebelum,
                'jadi' => config('orcha.kondisi_pemeriksaan')[$sesudah] ?? $sesudah,
                'biaya' => max(0, ($tarif[$bagian][$sesudah] ?? 0) - ($tarif[$bagian][$sebelum] ?? 0)),
            ];
        }

        return $baris;
    }

    public function getTotalDendaAttribute(): int
    {
        return (int) ($this->denda_keterlambatan + $this->denda_kerusakan + $this->denda_lain);
    }

    public function getTotalTagihanAttribute(): int
    {
        return (int) $this->estimasi_biaya + $this->total_denda;
    }

    /**
     * Vendor pemasok unit untuk pesanan INI.
     *
     * Disalin ke pesanan, tidak dibaca ulang dari katalog: unit yang sama bisa
     * dicarikan ke vendor berbeda pada tanggal berbeda, dan pesanan lama tidak
     * boleh berubah vendornya ketika katalog disunting.
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(VendorSewa::class, 'vendor_id');
    }

    /**
     * Sudah dicarikan unitnya?
     *
     * Inilah langkah yang paling mungkin gagal di seluruh alur sewa — dan
     * sampai sekarang ia tidak terekam di mana pun. Sengaja BUKAN status
     * tersendiri: pesanan bisa sudah DP masuk sementara unitnya belum
     * dicarikan, jadi keduanya dua pertanyaan yang berbeda dan harus bisa
     * dijawab terpisah.
     */
    public function getVendorDitentukanAttribute(): bool
    {
        return $this->vendor_id !== null;
    }

    /**
     * Untung kotor: harga sewa dikurangi modal.
     *
     * null berarti modalnya belum dicatat — dan itu harus tampil sebagai
     * "belum dicatat", bukan sebagai untung sebesar seluruh harga sewa.
     *
     * DENDA TIDAK IKUT DIHITUNG. Denda kerusakan hampir selalu habis untuk
     * perbaikan di bengkel vendor, jadi memasukkannya sebagai untung membuat
     * pesanan yang unitnya rusak terbaca paling menguntungkan — persis
     * kebalikan dari kenyataannya.
     */
    public function getUntungAttribute(): ?int
    {
        return $this->untungDari($this->modal);
    }

    /**
     * Untung seandainya modalnya sekian — dipakai membandingkan vendor.
     *
     * Dipisah dari getUntungAttribute() saat pilihan vendor lahir (22 Des
     * 2026). Layar itu harus memperlihatkan untung untuk BEBERAPA vendor
     * sekaligus, sementara pesanannya baru punya satu modal; tanpa pemisahan
     * ini rumusnya tersalin ke tempat kedua, dan dua rumus untuk angka uang
     * yang sama pasti berselisih suatu saat — di layar yang justru dipakai
     * memutuskan vendor mana yang dipilih.
     */
    public function untungDari(?int $modal): ?int
    {
        if ($modal === null) {
            return null;
        }

        return (int) $this->estimasi_biaya - $modal;
    }

    /**
     * Untung dalam persen harga sewa. null bila modal belum dicatat atau
     * harga sewanya nol — bukan 0%, karena keduanya berarti "tidak diketahui".
     */
    public function getMarginPersenAttribute(): ?float
    {
        return $this->marginDari($this->modal);
    }

    /** Margin seandainya modalnya sekian. Pasangan dari untungDari(). */
    public function marginDari(?int $modal): ?float
    {
        $jual = (int) $this->estimasi_biaya;

        if ($modal === null || $jual < 1) {
            return null;
        }

        return round(($jual - $modal) / $jual * 100, 1);
    }

    /**
     * Kerusakan yang BARU muncul selama masa sewa.
     *
     * Inilah alasan kondisi disimpan per bagian: yang ditagihkan ke penyewa
     * hanya bagian yang kondisinya memburuk dibanding saat unit diserahkan.
     * Lecet yang sudah ada sejak awal tidak ikut terhitung.
     *
     * @return array<int, array{bagian: string, dari: string, jadi: string}>
     */
    public function getKerusakanBaruAttribute(): array
    {
        $awal = $this->kondisi_awal ?? [];
        $akhir = $this->kondisi_akhir ?? [];

        if ($akhir === []) {
            return [];
        }

        $urutan = array_keys(config('orcha.kondisi_pemeriksaan'));
        $nilai = fn ($kondisi) => array_search($kondisi, $urutan, true);

        $baru = [];

        foreach ($akhir as $bagian => $sesudah) {
            $sebelum = $awal[$bagian] ?? 'baik';

            if ($nilai($sesudah) > $nilai($sebelum)) {
                $baru[] = [
                    'bagian' => Pemeriksaan::label()[$bagian] ?? $bagian,
                    'dari' => config('orcha.kondisi_pemeriksaan')[$sebelum] ?? $sebelum,
                    'jadi' => config('orcha.kondisi_pemeriksaan')[$sesudah] ?? $sesudah,
                ];
            }
        }

        return $baru;
    }
}
