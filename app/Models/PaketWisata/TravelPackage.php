<?php

namespace App\Models\PaketWisata;

use App\Models\Concerns\PunyaTerjemahan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Support\RincianBiaya;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class TravelPackage extends Model
{
    use HasFactory;
    use PunyaTerjemahan;

    /*
     | Kolom yang punya versi Inggris. Lihat App\Models\Concerns\PunyaTerjemahan.
     |
     | Nama tempat TIDAK ikut: provinsi dan daerah adalah nama di peta, dan
     | menerjemahkannya membuat halaman Inggris menyebut tempat yang tidak
     | bisa dicari siapa pun.
     */
    public array $kolomTerjemahan = [
        'name',
        'duration',
        'titik_jemput',
        'catatan_promo',
        'destination_list',
        'fasilitas',
        'tidak_termasuk',
        'itinerary',
    ];

    protected $table = 'tbl_travel_package';

    protected $fillable = [
        'uuid',
        'name',
        'category',
        'status',
        'tayang_mulai',
        'tayang_sampai',
        'berakhir_otomatis',
        'duration',
        // Dipertahankan meski keberangkatan kini punya tabelnya sendiri:
        // kartu katalog, PDF, dan pendaftaran lama masih membacanya. Yang
        // menulisinya kini penyelaras di Keberangkatan, bukan admin.
        'tanggal_berangkat',
        'tanggal_pulang',
        'titik_jemput',
        'minimal_peserta',
        'kuota',
        'price',
        'original_price',
        'harga_modal',
        'discount_percentage',
        'catatan_promo',
        'promo_rombongan',
        'is_best_choice',
        'destination_list',
        'fasilitas',
        'tidak_termasuk',
        'itinerary',
        'foto',
        'foto_galeri',
    ];

    /**
     * Nilai bawaan yang menyalin bawaan basis data.
     *
     * Model hasil create() TIDAK memuat nilai bawaan yang datang dari basis
     * data — ia null sampai barisnya dibaca ulang. Untuk penanda promo itu
     * berbahaya lewat dua arah: null terbaca "tidak ikut" pada satu jalur dan
     * bisa terbaca lain pada jalur berikutnya, dan yang membedakannya cuma
     * apakah kebetulan ada ->fresh() di antaranya.
     *
     * Disamakan di sini supaya objek yang baru dibuat berkelakuan sama dengan
     * yang sudah tersimpan.
     */
    protected $attributes = [
        'promo_rombongan' => false,
    ];

    protected $casts = [
        'harga_modal' => 'integer',
        'destination_list' => 'array',
        'fasilitas' => 'array',
        'tidak_termasuk' => 'array',
        'itinerary' => 'array',
        'foto_galeri' => 'array',
        'is_best_choice' => 'boolean',
        'promo_rombongan' => 'boolean',
        'tanggal_berangkat' => 'date',
        'tanggal_pulang' => 'date',
        'minimal_peserta' => 'integer',
        'kuota' => 'integer',
        'tayang_mulai' => 'datetime',
        'tayang_sampai' => 'datetime',
        'berakhir_otomatis' => 'boolean',
    ];

    /**
     * Modal tidak pernah ikut keluar saat paketnya diubah jadi larik.
     *
     * Halaman publik menyerahkan model paket apa adanya ke Blade, dan sekali
     * ada yang menuliskannya sebagai JSON — komponen Alpine, atribut data,
     * atau tag ld+json — biaya internal Orcha terbaca siapa pun yang membuka
     * kode sumber halaman. API dashboard tetap bisa membacanya karena Resource
     * mengambil kolomnya langsung, bukan lewat toArray().
     *
     * @var list<string>
     */
    protected $hidden = ['harga_modal'];

    /**
     * UUID dibuat otomatis; dipakai sebagai kunci alamat halaman publik.
     */
    protected static function booted(): void
    {
        static::creating(function (self $paket) {
            if (blank($paket->uuid)) {
                $paket->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Sampul paket untuk hero halaman detail. Bila admin belum mengunggah
     * foto, dipakai ilustrasi bawaan agar hero tidak sama untuk semua paket.
     */
    public function getSampulAttribute(): string
    {
        if (filled($this->foto)) {
            return $this->foto;
        }

        $ilustrasi = 'images/destinasi/'.Str::slug($this->name).'.svg';

        return file_exists(public_path($ilustrasi))
            ? asset($ilustrasi)
            : asset('images/pantai-wide.webp');
    }

    /**
     * Label kategori yang tampil di landing page & admin.
     *
     * Daftarnya di config('orcha.kategori_paket'); jangan diketik ulang di
     * sini. Jatuh-balik 'Open Trip' hanya untuk kategori yang memang tidak
     * dikenal — kategori baru yang lupa didaftarkan akan terbaca sebagai
     * open trip tanpa galat apa pun.
     */
    public function getCategoryLabelAttribute(): string
    {
        return config('orcha.kategori_paket')[$this->category] ?? 'Open Trip';
    }

    /**
     * "19 – 21 Oktober 2026" bila tanggal pulangnya ada, "19 Oktober 2026"
     * bila hanya sehari, dan null bila tanggalnya belum ditetapkan.
     */
    /**
     * Keberangkatan terdekat yang masih bisa dipilih pendaftar.
     *
     * Inilah tanggal yang benar untuk kartu katalog. Kolom tanggal_berangkat
     * milik paket adalah peninggalan dan tidak pernah diselaraskan: paket 7
     * di produksi memajang "27 – 29 November 2026" di kartunya sementara
     * rombongan yang dijual 4–6 dan 11–13 Desember — tanggal yang tidak bisa
     * dipesan siapa pun, dan tidak ada galat yang menyebutkannya.
     */
    public function getKeberangkatanTerdekatAttribute(): ?Keberangkatan
    {
        if ($this->relationLoaded('keberangkatan')) {
            return $this->keberangkatan
                ->where('aktif', true)
                ->filter(fn ($k) => $k->tanggal_berangkat?->gte(today()))
                ->sortBy('tanggal_berangkat')
                ->first();
        }

        return $this->keberangkatanTersedia()->orderBy('tanggal_berangkat')->first();
    }

    /**
     * Menyelaraskan kolom tanggal milik paket dengan keberangkatannya.
     *
     * Kolom `tanggal_berangkat` / `tanggal_pulang` adalah peninggalan dari
     * masa satu paket cuma punya satu tanggal, dan belasan tempat masih
     * membacanya: kartu katalog, PDF penawaran, pengingat, dan aturan
     * berakhir-otomatis. Sampai 16 Nov 2026 tidak ada apa pun yang
     * menyelaraskannya — komentar di $fillable yang menyebut "penyelaras"
     * menggambarkan sesuatu yang tidak pernah ada.
     *
     * Akibatnya terlihat di paket 7 produksi: kolomnya tertinggal di 27
     * November sementara rombongan yang dijual 4–6 dan 11–13 Desember.
     * Kartunya memajang tanggal yang tidak bisa dipesan siapa pun.
     *
     * Yang disalin adalah keberangkatan TERDEKAT yang masih dibuka — itu
     * yang dimaksud orang saat bertanya "paket ini berangkat kapan". Kalau
     * semuanya sudah lewat, yang terakhir, supaya kolomnya tidak pernah
     * kembali kosong dan aturan berakhir-otomatis tetap punya tanggal.
     */
    public function selaraskanTanggal(): void
    {
        $acuan = $this->keberangkatan()
            ->where('aktif', true)
            ->whereDate('tanggal_berangkat', '>=', today())
            ->orderBy('tanggal_berangkat')
            ->first()
            ?? $this->keberangkatan()->orderByDesc('tanggal_berangkat')->first();

        if (! $acuan) {
            // Keberangkatan terakhir baru saja dihapus: kolomnya dibiarkan
            // apa adanya, bukan dikosongkan. Mengosongkannya membuat paket
            // lama kehilangan satu-satunya tanggal yang pernah dimilikinya.
            return;
        }

        $baru = [
            'tanggal_berangkat' => $acuan->tanggal_berangkat?->toDateString(),
            'tanggal_pulang' => $acuan->tanggal_pulang?->toDateString(),
        ];

        // Dibandingkan dulu: simpan tanpa perubahan tetap menggeser
        // updated_at, dan jejak audit lalu penuh baris yang tidak mengubah
        // apa pun.
        $kini = [
            'tanggal_berangkat' => $this->tanggal_berangkat?->toDateString(),
            'tanggal_pulang' => $this->tanggal_pulang?->toDateString(),
        ];

        if ($baru !== $kini) {
            $this->forceFill($baru)->saveQuietly();
        }
    }

    /** Berapa tanggal lain yang masih dibuka selain yang terdekat. */
    public function getJumlahTanggalLainAttribute(): int
    {
        $jumlah = $this->relationLoaded('keberangkatan')
            ? $this->keberangkatan->where('aktif', true)
                ->filter(fn ($k) => $k->tanggal_berangkat?->gte(today()))->count()
            : $this->keberangkatanTersedia()->count();

        return max(0, $jumlah - 1);
    }

    public function getJadwalLabelAttribute(): ?string
    {
        /*
         | Keberangkatan dulu, kolom paket belakangan.
         |
         | Yang dibaca pengunjung harus tanggal yang benar-benar bisa
         | dipesannya. Paket tanpa keberangkatan sama sekali — masih banyak
         | yang begitu — tetap memakai kolom lamanya.
         */
        if ($terdekat = $this->keberangkatan_terdekat) {
            return $terdekat->rentang_tanggal;
        }

        if (! $this->tanggal_berangkat) {
            return null;
        }

        if (! $this->tanggal_pulang || $this->tanggal_pulang->isSameDay($this->tanggal_berangkat)) {
            return $this->tanggal_berangkat->translatedFormat('j F Y');
        }

        $samaBulan = $this->tanggal_berangkat->isSameMonth($this->tanggal_pulang)
            && $this->tanggal_berangkat->isSameYear($this->tanggal_pulang);

        return $samaBulan
            ? $this->tanggal_berangkat->translatedFormat('j').' – '.$this->tanggal_pulang->translatedFormat('j F Y')
            : $this->tanggal_berangkat->translatedFormat('j M Y').' – '.$this->tanggal_pulang->translatedFormat('j M Y');
    }

    /**
     * Batas pelunasan: paling lambat H-5 sebelum keberangkatan.
     */
    public function getBatasPelunasanAttribute(): ?Carbon
    {
        return $this->tanggal_berangkat?->copy()->subDays(config('orcha.pembayaran.pelunasan_hari_sebelum'));
    }

    public function getSudahLewatAttribute(): bool
    {
        return $this->tanggal_berangkat !== null && $this->tanggal_berangkat->isPast();
    }

    /**
     * Paket yang boleh tampil di website saat ini.
     *
     * Semua syaratnya dihitung dari tanggal, jadi paket terjadwal muncul dan
     * paket lewat menghilang dengan sendirinya — tanpa cron, tanpa ada yang
     * perlu menekan tombol.
     */
    /**
     * Titik jemput yang ditawarkan paket ini, sebagai daftar.
     *
     * Tersimpan sebagai satu baris teks ("Jogja, Klaten, Surakarta") karena
     * itulah yang enak diketik admin. Yang dipakai formulir adalah daftarnya,
     * supaya peserta memilih — bukan mengetik ulang dan berisiko salah tulis.
     */
    public function getTitikJemputListAttribute(): array
    {
        return collect(preg_split('/[,;\n\/]+/', (string) $this->titik_jemput))
            ->map(fn ($titik) => trim($titik))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** Benar bila peserta perlu memilih; satu titik saja tidak perlu ditanya. */
    public function getPunyaPilihanJemputAttribute(): bool
    {
        return count($this->titik_jemput_list) > 1;
    }

    /**
     * Kursi yang sudah terpakai.
     *
     * Dihitung dari jumlah peserta pada pendaftaran yang BELUM batal —
     * termasuk yang statusnya masih "baru". Kursi yang sedang ditunggu
     * pembayarannya tetap kursi yang tidak boleh dijual dua kali; menghitung
     * hanya yang sudah lunas berarti menjual kursi yang sama kepada orang
     * kedua selama orang pertama belum sempat mentransfer.
     */
    /**
     * Tanggal-tanggal keberangkatan paket ini.
     *
     * Satu paket boleh dijual untuk beberapa tanggal dengan isi yang sama —
     * itinerary, destinasi, fasilitas, dan fotonya dipakai bersama. Sebelum
     * ada ini, tiga tanggal berarti tiga paket: tiga kali mengetik itinerary,
     * dan tiga tempat yang harus diubah saat satu kegiatan bergeser.
     */
    public function keberangkatan(): HasMany
    {
        return $this->hasMany(Keberangkatan::class, 'travel_package_id')
            ->orderBy('tanggal_berangkat');
    }

    /** Yang masih dibuka dan tanggalnya belum lewat. */
    public function keberangkatanTersedia(): HasMany
    {
        return $this->keberangkatan()->where('aktif', true)
            ->whereDate('tanggal_berangkat', '>=', today());
    }

    public function getKursiTerpakaiAttribute(): int
    {
        /*
         | Hasilnya diingat selama objek ini hidup.
         |
         | Aksesor PHP biasa TIDAK disinggahi Eloquent, jadi tiap kali dibaca ia
         | menembak satu query lagi. Daftar paket di panel admin membaca
         | kursi_terpakai dan sisa_kursi untuk tiap baris — dan sisa_kursi
         | membaca kursi_terpakai lagi — sehingga dua belas paket menghasilkan
         | 51 query. Terukur, bukan dikira.
         |
         | Belum terasa pada dua belas paket; pada enam puluh ia jadi ratusan
         | query untuk satu halaman, di server yang sama yang melayani halaman
         | publik.
         */
        if ($this->kursiTerpakaiTersinggahi !== null) {
            return $this->kursiTerpakaiTersinggahi;
        }

        /*
         | Kalau daftarnya sudah menghitungnya sekaligus lewat scope
         | denganKursiTerpakai(), angkanya dipakai apa adanya — tidak ada query
         | tambahan sama sekali.
         |
         | Singgahan per-objek saja tidak cukup: ia menekan dua query per baris
         | jadi satu, tetapi satu-per-baris tetap tumbuh seiring jumlah paket.
         | Yang benar-benar menyelesaikannya menghitung SEMUANYA dalam satu
         | query, dan itu yang dilakukan scope tersebut.
         */
        if (array_key_exists('kursi_terpakai_agregat', $this->getAttributes())) {
            /*
             | Yang diperiksa KEBERADAAN atributnya, bukan nilainya.
             |
             | withSum mengembalikan null — bukan nol — untuk paket yang belum
             | punya satu pun pendaftaran. Memeriksa `!== null` membuat justru
             | paket-paket kosong itu jatuh kembali ke query per baris, dan
             | perbaikannya cuma bekerja separuh. Terukur: masih 4 query
             | tersisa untuk 5 paket sebelum baris ini dibetulkan.
             */
            return $this->kursiTerpakaiTersinggahi = (int) ($this->getAttributes()['kursi_terpakai_agregat'] ?? 0);
        }

        return $this->kursiTerpakaiTersinggahi = (int) PendaftaranOpenTrip::query()
            ->where('travel_package_id', $this->id)
            ->where('status', '!=', 'batal')
            ->sum('jumlah_peserta');
    }

    /**
     * Singgahan kursi_terpakai, berumur sepanjang objeknya saja.
     *
     * Sengaja tidak lebih lama dari itu: angka ini berubah tiap kali ada yang
     * mendaftar atau batal, dan singgahan yang bertahan antar permintaan akan
     * membuat pemeriksaan kuota memutuskan dengan angka basi — persis pada
     * keadaan yang paling menentukan, saat kursinya tinggal sedikit.
     */
    protected ?int $kursiTerpakaiTersinggahi = null;

    /**
     * Sisa kursi; null bila kuotanya memang belum ditetapkan.
     *
     * DIPAKAI DI SISI DALAM SAJA — pemeriksaan pendaftaran dan layar admin.
     * Angkanya sengaja tidak pernah ditampilkan di halaman publik: ketersediaan
     * dibicarakan lewat WhatsApp, dan angka di layar yang berbeda dari yang
     * dikatakan tim di percakapan melemahkan keduanya. Pernah ada aksesor
     * khusus untuk mengumumkannya; dibuang atas alasan itu.
     */
    public function getSisaKursiAttribute(): ?int
    {
        if (! $this->kuota) {
            return null;
        }

        return max(0, $this->kuota - $this->kursi_terpakai);
    }

    /**
     * Kursinya habis?
     *
     * Paket tanpa kuota TIDAK pernah penuh — perilakunya persis seperti
     * sebelum kolom ini ada. Itu yang membuat migrasinya aman untuk paket lama
     * yang seluruhnya belum punya angka kuota.
     */
    public function getKursiHabisAttribute(): bool
    {
        return $this->sisa_kursi !== null && $this->sisa_kursi <= 0;
    }

    /**
     * Menghitung kursi terpakai untuk SELURUH baris dalam satu query.
     *
     * Dipakai daftar yang menampilkan banyak paket sekaligus — panel admin.
     * Tanpa ini tiap baris menembak query sendiri, dan halaman daftar tumbuh
     * dari puluhan jadi ratusan query seiring bertambahnya paket.
     */
    public function scopeDenganKursiTerpakai($query)
    {
        return $query->withSum(
            ['pendaftaran as kursi_terpakai_agregat' => fn ($q) => $q->where('status', '!=', 'batal')],
            'jumlah_peserta'
        );
    }

    public function scopeTayang($query)
    {
        $sekarang = now();

        return $query->where('status', 'terbit')
            ->where(fn ($q) => $q->whereNull('tayang_mulai')->orWhere('tayang_mulai', '<=', $sekarang))
            ->where(fn ($q) => $q->whereNull('tayang_sampai')->orWhere('tayang_sampai', '>=', $sekarang))
            ->where(fn ($q) => $q->where('berakhir_otomatis', false)

                /*
                 | KEBERANGKATAN yang menentukan, bila paket ini punya.
                 |
                 | Kolom tanggal_berangkat milik paket adalah peninggalan dari
                 | masa satu paket cuma punya satu tanggal, dan tidak ada apa
                 | pun yang menyelaraskannya. Paket 7 di produksi menunjukkan
                 | akibatnya: kolomnya tertinggal di 27 November sementara
                 | rombongan yang benar-benar dijual 4–6 dan 11–13 Desember.
                 | Tanpa syarat ini, paket itu HILANG dari katalog pada 28
                 | November — sepuluh hari sebelum trip pertamanya, dengan dua
                 | rombongan yang masih menerima pendaftar.
                 */
                ->orWhereHas('keberangkatan', fn ($k) => $k
                    ->where('aktif', true)
                    ->whereDate('tanggal_berangkat', '>=', $sekarang->toDateString()))

                // Paket tanpa keberangkatan sama sekali tetap memakai aturan
                // lama: masih banyak paket lama yang begitu.
                ->orWhere(fn ($r) => $r->whereDoesntHave('keberangkatan')
                    ->where(fn ($s) => $s->whereNull('tanggal_berangkat')
                        // Dibandingkan dengan tanggal BESOK, bukan "> hari ini".
                        // MySQL menyimpan kolom ini sebagai DATE, sementara SQLite
                        // menyimpannya sebagai teks '2026-08-15 00:00:00' — dan teks
                        // itu terhitung lebih besar dari '2026-08-15', sehingga paket
                        // yang berangkat hari ini sempat lolos di SQLite tapi tidak di
                        // MySQL. Memakai '>= besok' hasilnya sama di keduanya.
                        ->orWhere('tanggal_berangkat', '>=', $sekarang->copy()->addDay()->toDateString()))));
    }

    /**
     * Menyaring menurut KEADAAN PENAYANGAN, bukan kolom `status`.
     *
     * Keadaan itu hasil hitungan dari tiga hal — kolom status, jendela
     * tayang, dan tanggal berangkat — sehingga tidak bisa disaring dengan
     * `where('status', ...)` begitu saja. Dulu layar admin hanya bisa
     * menyaring kategori: kepala halamannya menulis "2 tampil di website"
     * tetapi angka itu tidak bisa diklik, dan menemukan paket yang sudah
     * berhenti tampil berarti membaca lencananya satu per satu.
     *
     * Aturannya menyalin getStatusTayangAttribute(), dan penyalinan itu
     * memang risiko. Karena itu ada uji yang menjalankan keduanya atas data
     * yang sama dan membandingkan hasilnya.
     */
    public function scopeStatusTayang($query, ?string $nilai)
    {
        if (blank($nilai)) {
            return $query;
        }

        $sekarang = now();

        return match ($nilai) {
            'draf' => $query->where('status', 'draf'),
            'arsip' => $query->where('status', 'arsip'),

            // Sudah terbit, tetapi jendelanya belum dibuka.
            'terjadwal' => $query->where('status', 'terbit')
                ->whereNotNull('tayang_mulai')
                ->where('tayang_mulai', '>', $sekarang),

            /*
             | Terbit, jendelanya sudah dibuka, tetapi sudah lewat batasnya.
             |
             | Sisanya TIDAK dihitung ulang di sini, melainkan diambil sebagai
             | kebalikan scopeTayang(). Dulu memang dihitung ulang — dan
             | hitungan itu cuma membaca kolom tanggal_berangkat milik paket,
             | padahal scopeTayang() sudah lama tahu bahwa yang menentukan
             | adalah KEBERANGKATANNYA bila paket itu punya.
             |
             | Akibat perbedaan itu nyata: paket 7 di produksi — kolom
             | paketnya tertinggal di 27 November sementara rombongan yang
             | dijual 4–6 dan 11–13 Desember — tayang di katalog SEKALIGUS
             | berlencana "Berakhir" di layar admin. Admin yang mencari sebab
             | paket "berakhir" yang masih menerima pendaftar tidak akan
             | menemukan apa pun, karena tidak ada yang salah di paketnya.
             |
             | Sebagai kebalikan, keduanya tidak bisa lagi berbeda.
             */
            'berakhir' => $query->where('status', 'terbit')
                ->where(fn ($q) => $q->whereNull('tayang_mulai')->orWhere('tayang_mulai', '<=', $sekarang))
                ->whereNot(fn ($q) => $q->tayang()),

            'tayang' => $query->tayang(),

            // Nilai yang tidak dikenal TIDAK diam-diam memulangkan semuanya:
            // saringan yang gagal tanpa suara terbaca sebagai data yang hilang.
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Pengurutan daftar admin.
     *
     * `id` ikut jadi pemecah seri di setiap pilihan. Tanpa itu, dua paket
     * yang nilainya sama bisa bertukar tempat antar halaman — satu baris
     * terbit dua kali dan baris lain tidak pernah terlihat sama sekali.
     */
    public function scopeUrutkanDaftar($query, ?string $urut)
    {
        return match ($urut) {
            'nama' => $query->orderBy('name')->orderBy('id'),
            'harga-termurah' => $query->orderBy('price')->orderBy('id'),
            'harga-termahal' => $query->orderByDesc('price')->orderBy('id'),
            'berangkat' => $query->orderByRaw('tanggal_berangkat IS NULL')
                ->orderBy('tanggal_berangkat')->orderBy('id'),
            default => $query->orderByDesc('id'),
        };
    }

    /** Apakah paket ini sedang tampil di website sekarang. */
    public function getSedangTayangAttribute(): bool
    {
        /*
         | Dihitung dari atribut yang SUDAH dimuat, bukan dengan menembak query
         | lagi.
         |
         | Bentuk lamanya `static::whereKey($this->getKey())->tayang()->exists()`
         | — satu query untuk tiap baris yang dibaca. Terukur pada daftar paket
         | di panel admin: lima paket menghasilkan lima query hanya untuk
         | menjawab pertanyaan yang datanya sudah ada di tangan.
         |
         | Aturannya sengaja menyalin scopeTayang(), dan penyalinan itu memang
         | risiko: dua tempat yang memutuskan hal sama bisa berbeda jawabannya
         | suatu saat. Karena itu ada uji yang membandingkan keduanya pada
         | delapan keadaan sekaligus — kalau salah satunya diubah tanpa yang
         | lain, ujinya merah sebelum sampai ke pengguna.
         */
        /*
         | Kalau atributnya belum ada di objek ini, bertanya ke basis data.
         |
         | Model yang baru dibuat dengan create() belum memuat nilai bawaan
         | yang datang dari basis data — status dan berakhir_otomatis di
         | antaranya. Menghitung dari atribut yang belum ada menghasilkan
         | jawaban yang SALAH, bukan sekadar lambat, dan itu jauh lebih mahal
         | daripada satu query yang dihemat.
         |
         | Jadi jalur cepatnya hanya dipakai saat datanya memang sudah di
         | tangan — yaitu pada daftar yang dibaca dari basis data, yang justru
         | satu-satunya tempat N+1 ini terasa.
         */
        foreach (['status', 'berakhir_otomatis'] as $perlu) {
            if (! array_key_exists($perlu, $this->getAttributes())) {
                return static::whereKey($this->getKey())->tayang()->exists();
            }
        }

        if ($this->status !== 'terbit') {
            return false;
        }

        $sekarang = now();

        if ($this->tayang_mulai && $this->tayang_mulai->gt($sekarang)) {
            return false;
        }

        if ($this->tayang_sampai && $this->tayang_sampai->lt($sekarang)) {
            return false;
        }

        if (! $this->berakhir_otomatis) {
            return true;
        }

        /*
         | Urutannya disusun supaya yang MURAH dijawab lebih dulu.
         |
         | Daftar katalog membaca ini untuk tiap baris, dan satu query per
         | baris di sini pernah jadi N+1 yang dijaga ujinya sendiri. Jadi:
         | relasi yang sudah dimuat dipakai apa adanya, kolomnya dipercaya
         | selama belum lewat, dan basis data baru ditanya pada satu-satunya
         | keadaan yang memang tidak bisa dijawab tanpa bertanya.
         */
        /*
         | KEBERANGKATANNYA yang menentukan bila paket ini punya — kolom
         | tanggal_berangkat milik paket hanya dipakai saat tidak ada
         | keberangkatan sama sekali.
         |
         | Urutan itu bukan selera, dan dulu terbalik: kolomnya dipercaya
         | LEBIH DULU, lalu keberangkatan baru ditanya kalau kolomnya sudah
         | lewat. Dua keadaan nyata lolos dari susunan itu, keduanya karena
         | kolom tersebut peninggalan yang tidak selalu selaras:
         |
         |   - kolom LEWAT, rombongan masih ada ke depan → paket 7 di
         |     produksi; tertolong oleh pertanyaan terakhir, jadi benar.
         |   - kolom MASA DEPAN, seluruh rombongan sudah lewat → dijawab
         |     "tayang" tanpa pernah menengok rombongannya. SALAH, dan
         |     lencana admin ikut salah sementara katalog membuangnya.
         |
         | Dengan keberangkatan didahulukan, keduanya terjawab oleh aturan
         | yang sama — dan aturan itu sama persis dengan scopeTayang().
         */
        if ($this->relationLoaded('keberangkatan')) {
            if ($this->keberangkatan->isNotEmpty()) {
                return $this->keberangkatan
                    ->where('aktif', true)
                    ->contains(fn ($k) => $k->tanggal_berangkat?->gte(today()));
            }

            return $this->tanpaKeberangkatanMasihTayang($sekarang);
        }

        /*
         | Kolomnya KOSONG: dijawab tanpa bertanya.
         |
         | Penyelaras menjamin kolom ini terisi begitu paketnya punya
         | keberangkatan, jadi kosong berarti paket ini memang belum punya
         | tanggal di mana pun — tidak ada rombongan yang bisa membantahnya.
         | Jalan pintas inilah yang menahan N+1 pada daftar paket yang
         | kolomnya memang belum diisi, dan ia dijaga PenayanganPaketTest.
         |
         | Kolom yang BERISI tidak mendapat kemurahan yang sama: justru
         | isinya yang bisa tertinggal, dan mempercayainya tanpa menengok
         | rombongan adalah cacat yang sedang diperbaiki di sini.
         */
        if (! $this->tanggal_berangkat) {
            return true;
        }

        /*
         | Relasinya belum dimuat: SATU pertanyaan yang menjawab keduanya
         | sekaligus — ada berapa rombongan, dan berapa yang masih akan
         | berangkat.
         |
         | Satu, bukan dua: daftar yang membaca ini per baris sudah pernah
         | melahirkan N+1 yang punya penjaganya sendiri di
         | DaftarRabPenandaTest, dan dua query per baris berarti melipatkannya.
         | Pemanggil yang peduli tetap sebaiknya memuat relasinya lebih dulu —
         | cabang di atas menjawab tanpa query sama sekali.
         */
        $hitung = $this->keberangkatan()
            ->selectRaw('COUNT(*) AS semua')
            ->selectRaw('SUM(CASE WHEN aktif = 1 AND DATE(tanggal_berangkat) >= ? THEN 1 ELSE 0 END) AS siap',
                [today()->toDateString()])
            ->first();

        if ((int) ($hitung->semua ?? 0) > 0) {
            return (int) ($hitung->siap ?? 0) > 0;
        }

        return $this->tanpaKeberangkatanMasihTayang($sekarang);
    }

    /**
     * Paket yang TIDAK punya keberangkatan sama sekali: kolom tanggalnya yang
     * menentukan.
     *
     * Dibandingkan dengan awal hari BESOK, bukan "> hari ini" — alasan yang
     * sama dengan yang ditulis di scopeTayang(): paket yang berangkat HARI
     * INI tidak lagi tayang, dan MySQL menyimpan kolom ini sebagai DATE
     * sementara SQLite menyimpannya sebagai teks berjam.
     */
    private function tanpaKeberangkatanMasihTayang(Carbon $sekarang): bool
    {
        // Kosong berarti paket ini memang belum punya tanggal di mana pun.
        if (! $this->tanggal_berangkat) {
            return true;
        }

        return $this->tanggal_berangkat->gte($sekarang->copy()->addDay()->startOfDay());
    }

    /**
     * Keterangan singkat kenapa paket tampil atau tidak — dipakai lencana di
     * dashboard supaya admin tidak perlu menebak.
     */
    public function getStatusTayangAttribute(): string
    {
        if ($this->status === 'draf') {
            return 'draf';
        }

        if ($this->status === 'arsip') {
            return 'arsip';
        }

        if ($this->tayang_mulai && $this->tayang_mulai->isFuture()) {
            return 'terjadwal';
        }

        if ($this->tayang_sampai && $this->tayang_sampai->isPast()) {
            return 'berakhir';
        }

        /*
         | Sisanya DITANYAKAN ke sedang_tayang, bukan dihitung ulang di sini.
         |
         | Yang dulu ditulis di tempat ini cuma membaca kolom tanggal_berangkat
         | milik paket — kolom peninggalan yang pada paket berombongan banyak
         | menunjuk tanggal TERAWAL, termasuk yang sudah lewat. sedang_tayang
         | (dan scopeTayang yang sepadan dengannya) sudah lama tahu bahwa yang
         | menentukan adalah keberangkatannya bila paket itu punya.
         |
         | Perbedaannya nyata, bukan teoretis: paket 7 di produksi tayang di
         | katalog sekaligus berlencana "Berakhir" di layar admin. Satu
         | pertanyaan, dua jawaban, dan yang mencari sebabnya tidak akan
         | menemukan apa pun karena tidak ada yang salah di paketnya.
         */
        return $this->sedang_tayang ? 'tayang' : 'berakhir';
    }

    public function getStatusTayangLabelAttribute(): string
    {
        return config('orcha.status_tayang')[$this->status_tayang] ?? 'Tayang';
    }

    /**
     * Apakah paket ini benar-benar sedang diskon.
     *
     * Angka persen tersimpan tidak dipercaya sendirian: data lama sempat punya
     * 75% padahal harga jualnya tidak lebih murah dari harga asli.
     */
    public function getAdaDiskonAttribute(): bool
    {
        return $this->original_price > 0 && $this->original_price > $this->price;
    }

    /**
     * Persen diskon yang DIPAJANG — satu-satunya sumber untuk kartu maupun
     * halaman detail, supaya keduanya tidak pernah menyebut angka berbeda.
     *
     * Yang dipakai adalah angka simpanan, karena admin boleh membulatkannya
     * untuk keperluan promo. Kalau kosong, baru dihitung dari selisih harga.
     */
    public function getDiskonTampilAttribute(): int
    {
        if (! $this->ada_diskon) {
            return 0;
        }

        $tersimpan = (int) $this->discount_percentage;

        if ($tersimpan > 0) {
            return $tersimpan;
        }

        return (int) floor((($this->original_price - $this->price) / $this->original_price) * 100);
    }

    /** Rupiah yang dihemat pembeli. */
    public function getHematRupiahAttribute(): int
    {
        return $this->ada_diskon ? (int) ($this->original_price - $this->price) : 0;
    }

    /* ------------------------------- KEUNTUNGAN ------------------------------- */

    /**
     * Modal paket sudah diisi admin?
     *
     * Dibedakan dari modal bernilai nol: nol berarti paket ini memang tidak
     * berbiaya, kosong berarti belum pernah dihitung. Laporan keuntungan
     * memakai pembedaan itu untuk memisahkan "untung nol" dari "belum tahu".
     */
    public function getModalTerisiAttribute(): bool
    {
        return $this->harga_modal !== null;
    }

    /**
     * Untung per peserta: harga jual dikurangi modal, keduanya per orang.
     *
     * null bila modalnya belum diisi. Boleh negatif — paket yang dijual di
     * bawah modal memang rugi, dan menyembunyikannya dengan max(0) hanya
     * membuat laporan terlihat sehat padahal tidak.
     */
    public function getMarginPerOrangAttribute(): ?int
    {
        return $this->modal_terisi ? (int) $this->price - (int) $this->harga_modal : null;
    }

    /** Margin sebagai persen harga jual, satu angka di belakang koma. */
    public function getMarginPersenAttribute(): ?float
    {
        if (! $this->modal_terisi || (int) $this->price <= 0) {
            return null;
        }

        return round($this->margin_per_orang / (int) $this->price * 100, 1);
    }

    public function getMarginPerOrangTeksAttribute(): string
    {
        return $this->modal_terisi
            ? RincianBiaya::rupiah($this->margin_per_orang)
            : 'Belum dihitung';
    }

    public function scopeOfCategory($query, ?string $category)
    {
        return $query->when($category, fn ($q) => $q->where('category', $category));
    }

    public function pendaftaran(): HasMany
    {
        return $this->hasMany(PendaftaranOpenTrip::class, 'travel_package_id');
    }
}
