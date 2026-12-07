<?php

namespace App\Support\Rab;

use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabPemasukan;
use App\Models\Rab\RabRealisasiBayar;
use App\Support\BerkasRahasia;
use App\Support\RincianBiaya;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Rekap pengeluaran sesudah trip jalan: RAB vs tagihan vs yang dibayar.
 *
 * Satu-satunya tempat yang memutuskan arti ketiga angka itu. Tersebar di
 * beberapa tempat, "sisa" akan berbeda tafsir antara layar dan laporan — dan
 * selisihnya adalah uang.
 *
 * ================= KENAPA TIGA ANGKA, BUKAN DUA =================
 *
 * Godaan terbesarnya adalah menyimpan RAB dan "yang dibayar" saja, lalu
 * menyebut selisihnya sisa. Itu membuat DUA HAL YANG BERLAWANAN terlihat
 * sama persis:
 *
 *   RAB 8jt, tagihan 7jt, dibayar 7jt  ->  HEMAT 1jt   (untung bertambah)
 *   RAB 8jt, tagihan 8jt, dibayar 7jt  ->  KURANG 1jt  (masih utang)
 *
 * Keduanya "RAB − dibayar = 1jt". Hotel yang lupa dilunasi akan tampil
 * sebagai cashback satu juta, dan laporan menjanjikan untung yang uangnya
 * justru masih harus keluar.
 *
 * Dengan tagihan dicatat terpisah, tandanya JATUH SENDIRI — tidak ada yang
 * perlu memutuskan "ini plus atau minus".
 */
class RekapRab
{
    /**
     * Rekap lengkap sebuah RAB: per baris, per kategori, dan totalnya.
     *
     * @return array<string, mixed>
     */
    public static function untuk(Rab $rab): array
    {
        $rab->loadMissing('biaya.realisasi.bayar', 'biaya.vendor', 'pemasukan.vendor');

        $baris = $rab->biaya->map(fn (RabBiaya $b) => self::baris($b, $rab))->values();

        /*
         | Pemasukan lain: fee booking, komisi, cashback vendor. Uang yang
         | MASUK karena trip ini berjalan, dan satu-satunya angka di rekap
         | ini yang arahnya ke dalam.
         */
        $pemasukan = $rab->pemasukan->map(fn (RabPemasukan $p) => self::pemasukan($p));

        return [
            'baris' => $baris->all(),
            'per_kategori' => self::perKategori($baris),
            'per_vendor' => self::perVendor($baris),
            'pemasukan' => $pemasukan->all(),
        ] + self::total($baris, $rab, (int) $pemasukan->sum('nominal'));
    }

    /**
     * Angka-angkanya SAJA: tanpa rincian per baris, tanpa tautan berkas.
     *
     * Dipakai daftar RAB, yang perlu menyebut untung NYATA tiap trip pada
     * satu halaman berisi belasan baris. untuk() tidak bisa dipakai di sana:
     * ia merakit tautan bertanda tangan untuk setiap lembar bukti dan setiap
     * dokumen tagihan — pekerjaan yang di satu halaman daftar berarti ratusan
     * tanda tangan yang tidak satu pun dibuka.
     *
     * Angkanya tetap keluar dari total() yang sama dengan layar rekap. Kalau
     * daftar menghitung sendiri, "untung nyata" di daftar pada suatu hari
     * akan berbeda dari "untung nyata" di layar rekapnya, dan selisih itu
     * tidak akan pernah terbaca sebagai bug — cuma sebagai angka yang
     * membingungkan.
     *
     * @return array<string, mixed>
     */
    public static function angka(Rab $rab, ?array $hitung = null): array
    {
        $rab->loadMissing('biaya.realisasi.bayar', 'pemasukan');

        $baris = $rab->biaya->map(fn (RabBiaya $b) => self::angkaBaris($b, $rab))->values();

        return self::total($baris, $rab, (int) $rab->pemasukan->sum('nominal'), $hitung);
    }

    /**
     * Satu baris, hanya medan yang dibaca total().
     *
     * @return array<string, mixed>
     */
    private static function angkaBaris(RabBiaya $b, Rab $rab): array
    {
        $realisasi = $b->realisasi;

        return [
            'nama' => $b->nama,
            'rab' => HitungRab::subtotal($b, $rab),
            'tagihan' => $realisasi?->tagihan,
            'dibayar' => $realisasi ? $realisasi->dibayar : 0,
            'sudah_direkap' => (bool) $realisasi?->sudah_direkap,
            'tanpa_bukti' => $realisasi?->tanpa_bukti ?? 0,
        ];
    }

    /**
     * Arti kesembilan angkanya, diputuskan di SATU tempat.
     *
     * @param  Collection<int, array<string, mixed>>  $baris
     * @return array<string, mixed>
     */
    private static function total($baris, Rab $rab, int $pemasukanTotal, ?array $hitung = null): array
    {
        /*
         | Boleh dititipkan pemanggilnya.
         |
         | Daftar RAB sudah menghitung ringkasnya sendiri untuk kolom harga;
         | menghitungnya ulang di sini berarti dua kali kerja yang sama per
         | baris — dan HitungRab menyentuh hari libur, musim harga, serta
         | itinerary tiap kali dipanggil.
         */
        $hitung ??= HitungRab::ringkas($rab);

        $rabTotal = (int) $baris->sum('rab');
        $tagihan = (int) $baris->sum(fn ($r) => $r['tagihan'] ?? 0);
        $dibayar = (int) $baris->sum('dibayar');
        $belum = $baris->where('sudah_direkap', false);

        /*
         | Tagihan baris yang BELUM direkap dianggap sebesar RAB-nya.
         |
         | Nol akan membuat untung nyata melonjak seolah biaya itu gratis —
         | laporan setengah jadi yang terbaca seperti kabar baik, dan
         | dipercaya justru karena angkanya menyenangkan. Memakai RAB membuat
         | rekap yang baru separuh menampilkan untung yang mendekati rencana,
         | lalu bergerak begitu angka sebenarnya masuk.
         */
        $tagihanLengkap = $tagihan + (int) $belum->sum('rab');

        $hargaJual = (int) ($hitung['harga_total'] ?? 0);

        return [
            'rab_total' => $rabTotal,
            'tagihan_total' => $tagihan,
            /*
             | Tagihan DITAMBAH RAB baris yang belum direkap — dasar yang
             | dipakai untung_nyata dan kurang_bayar di bawah.
             |
             | Ikut dipulangkan supaya layar bisa menyebut "pengeluaran
             | nyata" tanpa menjumlahnya sendiri. Dijumlah di layar, ia akan
             | memakai tagihan_total saja dan jadi lebih kecil daripada
             | angka yang dipakai untung_nyata — dua angka yang tidak cocok
             | pada satu kartu, dan tidak ada yang bisa menebak mana yang
             | benar.
             */
            'tagihan_lengkap' => $tagihanLengkap,
            'dibayar_total' => $dibayar,
            /*
             | Selisih BERTANDA, dan ini angka yang dicari orang: positif
             | berarti vendor menagih lebih murah daripada RAB (diskon,
             | cashback) — uang yang tidak jadi keluar.
             */
            'hemat' => $rabTotal - $tagihanLengkap,
            // Masih harus dibayar ke vendor. Negatif = kelebihan bayar.
            'kurang_bayar' => $tagihanLengkap - $dibayar,
            'harga_jual' => $hargaJual,
            // Untung menurut RENCANA — angka yang dipakai saat menawar.
            'untung_rencana' => $hargaJual - $rabTotal,
            'pemasukan_total' => $pemasukanTotal,
            /*
             | Untung NYATA: harga jual DITAMBAH pemasukan lain, dikurangi
             | tagihan yang sebenarnya.
             |
             | Dihitung dari TAGIHAN, bukan dari yang sudah dibayar. Trip
             | yang belum melunasi hotelnya belum untung lebih banyak — ia
             | cuma belum mengeluarkan uangnya.
             |
             | Pemasukan lain ditambahkan DI SINI saja, tidak dikurangkan
             | dari tagihan. Menurunkan tagihan sebesar fee memang
             | menghasilkan untung yang sama, tetapi membuat angka di layar
             | berbeda dari angka di invoice vendor — dan selisih itulah
             | yang paling menyulitkan saat catatannya dipersoalkan. 'hemat'
             | pun sengaja tidak tersentuh: hemat berarti vendor menagih
             | lebih murah daripada rencana, bukan kita menerima uang.
             */
            'untung_nyata' => $hargaJual + $pemasukanTotal - $tagihanLengkap,
            'jumlah_baris' => $baris->count(),
            'belum_direkap' => $belum->pluck('nama')->values()->all(),
            // Pembayaran yang tidak punya bukti sama sekali — baris yang
            // tidak bisa dipertanggungjawabkan saat ditanya.
            'bayar_tanpa_bukti' => (int) $baris->sum('tanpa_bukti'),
            'lengkap' => $belum->isEmpty(),
            // Rekap yang sudah ditutup. Disebut di muatan, bukan ditebak
            // lemon dari status: status trip tidak tahu apa-apa tentang ini.
            'terkunci' => $rab->rekap_terkunci,
            'dikunci_oleh' => $rab->rekap_dikunci_oleh,
            'dikunci_pada_teks' => $rab->rekap_dikunci_pada?->locale('id')->translatedFormat('j M Y, H:i'),
        ];
    }

    /**
     * Nama berkas yang dilihat admin di folder unduhannya.
     *
     * Nama tersimpannya UUID, yang sebulan kemudian tidak memberi tahu apa
     * pun — dan folder unduhan yang berisi lima UUID.webp adalah folder yang
     * isinya harus dibuka satu per satu untuk tahu mana yang mana.
     */
    private static function namaUnduhan(RabRealisasiBayar $p, int $lembar, ?string $jalur = null): string
    {
        /*
         | Akhiran diambil dari lembar ITU, bukan dari lembar utama. Sejak
         | kwitansi boleh berupa PDF, satu pembayaran bisa memuat .webp dan
         | .pdf sekaligus — dan PDF yang terunduh bernama ".webp" tidak mau
         | dibuka aplikasi mana pun.
         */
        $akhiran = pathinfo((string) ($jalur ?? $p->bukti), PATHINFO_EXTENSION) ?: 'webp';

        return implode('-', array_filter([
            'bukti',
            $p->jenis,
            $p->tanggal?->toDateString(),
            'lembar',
            $lembar,
        ])).'.'.$akhiran;
    }

    /**
     * Satu baris pemasukan lain.
     *
     * @return array<string, mixed>
     */
    private static function pemasukan(RabPemasukan $p): array
    {
        return [
            'id' => $p->id,
            'nama' => $p->nama,
            'vendor_id' => $p->vendor_id,
            'vendor' => $p->vendor?->nama,
            'nominal' => (int) $p->nominal,
            'nominal_teks' => RincianBiaya::rupiah($p->nominal),
            'tanggal' => $p->tanggal?->toDateString(),
            'tanggal_teks' => $p->tanggal_teks,
            'catatan' => $p->catatan,
            'oleh' => $p->oleh,
            'bukti' => BerkasRahasia::tautan($p->bukti),
            'bukti_unduh' => BerkasRahasia::unduhan($p->bukti, self::namaBuktiPemasukan($p, 1)),
            'bukti_jenis' => self::jenisBerkas($p->bukti),
            'bukti_lain' => collect($p->bukti_lain ?? [])
                ->values()
                ->map(fn ($jalur, $i) => [
                    'jalur' => $jalur,
                    'tautan' => BerkasRahasia::tautan($jalur),
                    'unduh' => BerkasRahasia::unduhan($jalur, self::namaBuktiPemasukan($p, $i + 2, $jalur)),
                    'jenis' => self::jenisBerkas($jalur),
                    'urutan' => $i + 2,
                ])->all(),
            'bukti_jumlah' => count($p->semua_bukti),
        ];
    }

    /** Nama berkas yang dilihat admin di folder unduhannya. */
    private static function namaBuktiPemasukan(RabPemasukan $p, int $lembar, ?string $jalur = null): string
    {
        $akhiran = pathinfo((string) ($jalur ?? $p->bukti), PATHINFO_EXTENSION) ?: 'webp';

        return implode('-', array_filter([
            'pemasukan', Str::slug($p->nama), $p->tanggal?->toDateString(), 'lembar', $lembar,
        ])).'.'.$akhiran;
    }

    /** Nama berkas dokumen tagihan di folder unduhan admin. */
    private static function namaDokumen(RabBiaya $b, int $lembar, string $jalur): string
    {
        $akhiran = pathinfo($jalur, PATHINFO_EXTENSION) ?: 'webp';

        return implode('-', array_filter(['tagihan', Str::slug($b->nama), 'lembar', $lembar])).'.'.$akhiran;
    }

    /** 'pdf' atau 'gambar' — dipakai lemon untuk memilih rupa ubinnya. */
    private static function jenisBerkas(?string $jalur): ?string
    {
        if (blank($jalur)) {
            return null;
        }

        return strtolower(pathinfo($jalur, PATHINFO_EXTENSION)) === 'pdf' ? 'pdf' : 'gambar';
    }

    /**
     * Satu baris rekap.
     *
     * @return array<string, mixed>
     */
    private static function baris(RabBiaya $b, Rab $rab): array
    {
        $realisasi = $b->realisasi;
        $rabNilai = HitungRab::subtotal($b, $rab);
        $tagihan = $realisasi?->tagihan;
        $dibayar = $realisasi ? $realisasi->dibayar : 0;

        return [
            'biaya_id' => $b->id,
            'realisasi_id' => $realisasi?->id,
            /*
             | Pengeluaran tak terduga: tidak pernah ada di RAB, jadi
             | kolom RAB-nya BUKAN "Rp 0" melainkan tidak berlaku. Nol
             | terbaca sebagai "direncanakan gratis", dan itu arti yang
             | berbeda — yang satu kelalaian mengisi harga, yang satu
             | memang di luar rencana.
             */
            'di_luar_rab' => (bool) $b->di_luar_rab,
            'kategori' => $b->kategori,
            'kategori_label' => config("orcha.rab.kategori.{$b->kategori}") ?? ucfirst($b->kategori),
            'nama' => $b->nama,
            'vendor' => $b->vendor?->nama,
            'vendor_kontak' => $b->vendor?->kontak,
            /*
             | Pengeluaran tak terduga tidak punya hitungan satuan: harga
             | satuannya nol, jadi penjelasan biasa berbunyi "Rp 0 × 1
             | rombongan" — kalimat yang terbaca sebagai baris yang lupa
             | diisi harganya, tepat di sebelah tagihan 350 ribu.
             */
            'penjelasan' => $b->di_luar_rab
                ? 'dicatat setelah trip jalan'
                : HitungRab::penjelasan($b, $rab),
            'rab' => $rabNilai,
            'rab_teks' => RincianBiaya::rupiah($rabNilai),
            'tagihan' => $tagihan,
            'tagihan_teks' => $tagihan === null ? null : RincianBiaya::rupiah($tagihan),
            'dibayar' => $dibayar,
            'dibayar_teks' => RincianBiaya::rupiah($dibayar),
            /*
             | Dua selisih yang BERBEDA, dan memisahkannya adalah seluruh
             | gunanya rekap ini:
             |   hemat        = RAB − tagihan   (vendor menagih lebih murah)
             |   kurang_bayar = tagihan − dibayar (kita belum melunasi)
             | Digabung jadi satu angka, keduanya tidak bisa dibedakan.
             */
            /*
             | Pengeluaran tak terduga tidak punya "hemat": RAB-nya nol, jadi
             | selisihnya selalu sebesar tagihannya sendiri dan akan terbaca
             | sebagai pemborosan sebesar itu di tiap barisnya. Yang benar
             | menyebutnya sekali saja, di total — dan di sana ia memang
             | menurunkan hemat serta untung nyata, karena uangnya nyata
             | keluar.
             */
            'hemat' => $tagihan === null || $b->di_luar_rab ? null : $rabNilai - (int) $tagihan,
            'kurang_bayar' => $realisasi?->kurang_bayar,
            'lunas' => $tagihan !== null && $realisasi->kurang_bayar === 0,
            'sudah_direkap' => (bool) $realisasi?->sudah_direkap,
            'pic' => $realisasi?->pic,
            'catatan' => $realisasi?->catatan,
            /*
             | SIAPA yang mengisi tagihannya, dan kapan.
             |
             | Pembayaran sudah punya 'oleh' sejak awal; angka tagihan —
             | yang justru menentukan untung nyata — tidak pernah
             | menyebutkan siapa pun. Saat angkanya dipersoalkan berminggu
             | kemudian, tidak ada yang bisa ditanya.
             */
            'oleh' => $realisasi?->oleh,
            'diperbarui_teks' => $realisasi?->updated_at?->locale('id')->translatedFormat('j M Y'),
            /*
             | DOKUMEN tagihannya — invoice atau penawaran vendor. Bukti
             | pembayaran membuktikan uangnya keluar; dokumen inilah yang
             | membuktikan KENAPA segitu. Tanpa ia, yang tersisa cuma angka
             | yang diketik orang.
             */
            'dokumen' => BerkasRahasia::tautan($realisasi?->bukti),
            // Jalur mentahnya ikut dikirim: itu yang dipakai lemon saat
            // melepas lembar UTAMA. Alamat bertanda tangan tidak bisa
            // dipakai menunjuk berkas — ia berubah tiap kali dibuat.
            'dokumen_jalur' => $realisasi?->bukti,
            'dokumen_unduh' => $realisasi?->bukti
                ? BerkasRahasia::unduhan($realisasi->bukti, self::namaDokumen($b, 1, $realisasi->bukti))
                : null,
            'dokumen_jenis' => self::jenisBerkas($realisasi?->bukti),
            'dokumen_lain' => collect($realisasi?->bukti_lain ?? [])
                ->values()
                ->map(fn ($jalur, $i) => [
                    'jalur' => $jalur,
                    'tautan' => BerkasRahasia::tautan($jalur),
                    'unduh' => BerkasRahasia::unduhan($jalur, self::namaDokumen($b, $i + 2, $jalur)),
                    'jenis' => self::jenisBerkas($jalur),
                    'urutan' => $i + 2,
                ])->all(),
            'dokumen_jumlah' => count($realisasi?->semua_bukti ?? []),
            /*
             | Jatuh tempo, dan SISA HARINYA. Tanggal sendirian harus
             | dihitung dulu di kepala sebelum artinya terasa; sisa hari
             | menuntut tindakan. Negatif berarti sudah lewat.
             */
            'jatuh_tempo' => $realisasi?->jatuh_tempo?->toDateString(),
            'jatuh_tempo_teks' => $realisasi?->jatuh_tempo?->locale('id')->translatedFormat('j M Y'),
            'sisa_tempo' => $realisasi?->sisa_tempo,
            'tanpa_bukti' => $realisasi?->tanpa_bukti ?? 0,
            'bayar' => $realisasi
                ? $realisasi->bayar->map(fn ($p) => [
                    'id' => $p->id,
                    'jenis' => $p->jenis,
                    'jenis_label' => $p->jenis_label,
                    'nominal' => (int) $p->nominal,
                    'nominal_teks' => RincianBiaya::rupiah($p->nominal),
                    'arah' => $p->arah,
                    'tanggal' => $p->tanggal?->toDateString(),
                    'tanggal_teks' => $p->tanggal_teks,
                    /*
                     | Alamat BERTANDA TANGAN, bukan jalurnya apa adanya.
                     |
                     | Bukti transfer disimpan di cakram `rahasia` — di luar
                     | public, jadi "/storage/bukti-bayar/x.webp" tidak
                     | menunjuk apa pun yang bisa dibuka peramban. Tautannya
                     | di layar rekap karena itu MATI sejak hari pertama:
                     | tidak ada galat, tidak ada 404 yang kelihatan dari
                     | lemon, cuma tab baru yang tidak menampilkan apa-apa.
                     |
                     | Jalur pelanggan (PembayaranResource, PembatalanResource)
                     | dan jaminan sewa sudah lewat sini sejak awal; rekap
                     | vendor satu-satunya yang terlewat.
                     */
                    'bukti' => BerkasRahasia::tautan($p->bukti),
                    'bukti_unduh' => BerkasRahasia::unduhan($p->bukti, self::namaUnduhan($p, 1)),
                    /*
                     | Jenisnya ikut dikirim, bukan ditebak lemon dari
                     | alamatnya: alamat bertanda tangan tidak berakhiran
                     | nama berkas, jadi tebakan apa pun di sana salah.
                     | Lembar PDF digambar sebagai ubin dokumen — <img>
                     | yang menunjuk PDF cuma menghasilkan ikon gambar
                     | rusak.
                     */
                    'bukti_jenis' => self::jenisBerkas($p->bukti),
                    /*
                     | Lembar TAMBAHAN: kwitansi + nota + bukti transfer untuk
                     | satu kali uang keluar. Jalurnya ikut dikirim karena itu
                     | yang dipakai lemon saat melepas satu lembar; tanpa
                     | tautan bertanda tangan jalur itu sendiri tidak membuka
                     | apa pun (cakram rahasia, di luar public).
                     */
                    'bukti_lain' => collect($p->bukti_lain ?? [])
                        ->values()
                        ->map(fn ($jalur, $i) => [
                            'jalur' => $jalur,
                            'tautan' => BerkasRahasia::tautan($jalur),
                            'unduh' => BerkasRahasia::unduhan($jalur, self::namaUnduhan($p, $i + 2, $jalur)),
                            'jenis' => self::jenisBerkas($jalur),
                            // Lembar utama sudah nomor 1.
                            'urutan' => $i + 2,
                        ])->all(),
                    'bukti_jumlah' => count($p->semua_bukti),
                    /*
                     | Berapa kali buktinya pernah DIGANTI — pertanyaan yang
                     | selalu muncul saat catatan uang dipersoalkan. Lembar
                     | yang cuma dilepas tidak dihitung di sini; entri lama
                     | belum bertanda aksi, dan itu memang penggantian.
                     */
                    'bukti_diganti' => collect($p->bukti_riwayat ?? [])
                        ->filter(fn ($e) => ($e['aksi'] ?? 'ganti') === 'ganti')
                        ->count(),
                    'oleh' => $p->oleh,
                    'catatan' => $p->catatan,
                ])->all()
                : [],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $baris
     * @return array<int, array<string, mixed>>
     */
    private static function perKategori($baris): array
    {
        return $baris
            ->groupBy('kategori')
            ->map(fn ($grup, $kategori) => [
                'kategori' => $kategori,
                'label' => $grup->first()['kategori_label'],
                'rab' => (int) $grup->sum('rab'),
                'rab_teks' => RincianBiaya::rupiah((int) $grup->sum('rab')),
                'tagihan' => (int) $grup->sum(fn ($r) => $r['tagihan'] ?? $r['rab']),
                'tagihan_teks' => RincianBiaya::rupiah((int) $grup->sum(fn ($r) => $r['tagihan'] ?? $r['rab'])),
                'dibayar' => (int) $grup->sum('dibayar'),
                'dibayar_teks' => RincianBiaya::rupiah((int) $grup->sum('dibayar')),
                'hemat' => (int) $grup->sum('rab') - (int) $grup->sum(fn ($r) => $r['tagihan'] ?? $r['rab']),
                'belum_direkap' => $grup->where('sudah_direkap', false)->count(),
                /*
                 | Berapa barisnya yang di luar RAB.
                 |
                 | Tanpa angka ini, kategori Lain-lain tampil "RAB Rp 0,
                 | tagihan Rp 350.000, selisih MERAH Rp 350.000" — yang
                 | terbaca sebagai vendor menagih di atas kesepakatan. Yang
                 | sebenarnya terjadi: ban bocor di jalan, dan RAB-nya nol
                 | karena memang tidak pernah direncanakan.
                 */
                'di_luar_rab' => $grup->where('di_luar_rab', true)->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * Rekap menurut VENDOR — siapa yang masih harus dibayar.
     *
     * Per kategori menjawab "uangnya habis ke mana"; itu pertanyaan laporan.
     * Pertanyaan hariannya lain sama sekali: "siapa yang belum dilunasi, dan
     * berapa". Vendor yang sama bisa muncul di dua kategori (bus dan
     * tambahan armada), dan selama rekapnya hanya per kategori, utang ke
     * satu orang tidak pernah berdiri sebagai satu angka.
     *
     * Baris tanpa vendor TIDAK dibuang, melainkan dikumpulkan jadi satu
     * kelompok bernama sendiri: uang yang keluar tanpa nama penerima justru
     * yang paling perlu kelihatan.
     *
     * @param  Collection<int, array<string, mixed>>  $baris
     * @return array<int, array<string, mixed>>
     */
    private static function perVendor($baris): array
    {
        return $baris
            ->groupBy(fn ($r) => $r['vendor'] ?: '')
            ->map(function ($grup, $vendor) {
                // Baris yang belum direkap dihitung sebesar RAB-nya, sama
                // seperti di total — kalau tidak, vendor yang tagihannya
                // belum diisi tampil "lunas Rp 0".
                $tagihan = (int) $grup->sum(fn ($r) => $r['tagihan'] ?? $r['rab']);
                $dibayar = (int) $grup->sum('dibayar');

                return [
                    'vendor' => $vendor !== '' ? $vendor : null,
                    'label' => $vendor !== '' ? $vendor : 'Tanpa vendor',
                    'jumlah_baris' => $grup->count(),
                    'tagihan' => $tagihan,
                    'tagihan_teks' => RincianBiaya::rupiah($tagihan),
                    'dibayar' => $dibayar,
                    'dibayar_teks' => RincianBiaya::rupiah($dibayar),
                    'kurang_bayar' => $tagihan - $dibayar,
                    'kurang_bayar_teks' => RincianBiaya::rupiah(abs($tagihan - $dibayar)),
                    'lunas' => $tagihan - $dibayar === 0,
                    'belum_direkap' => $grup->where('sudah_direkap', false)->count(),
                    'kontak' => $grup->pluck('vendor_kontak')->filter()->first(),
                ];
            })
            /*
             | Yang paling besar utangnya berdiri paling atas.
             |
             | Diurutkan abjad, daftar ini cuma indeks; yang dicari saat
             | membukanya adalah "siapa dulu yang harus dibayar".
             */
            ->sortByDesc('kurang_bayar')
            ->values()
            ->all();
    }

    /**
     * RAB yang sudah selesai tetapi rekapnya belum beres.
     *
     * Pertanyaan operasionalnya bukan "trip ini untung berapa" melainkan
     * "trip mana yang uangnya masih menggantung" — dan yang terlupa selalu
     * yang paling lama menggantung, karena tidak ada yang mengingatkannya.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function tunggakan()
    {
        return Rab::query()
            ->where('status', 'selesai')
            ->with('biaya.realisasi.bayar')
            ->orderBy('tanggal_mulai')
            ->get()
            ->map(function (Rab $rab) {
                $total = $rab->biaya->count();
                $sudah = $rab->biaya->filter(fn (RabBiaya $b) => $b->realisasi?->sudah_direkap)->count();

                /*
                 | Uang yang masih menggantung ikut dihitung, bukan cuma
                 | "berapa baris yang belum diisi".
                 |
                 | Daftar yang hanya menghitung baris menyamakan trip yang
                 | kurang satu tiket parkir dengan trip yang belum melunasi
                 | hotel delapan juta — dan yang dikerjakan lebih dulu selalu
                 | yang kebetulan berdiri paling atas.
                 */
                $kurang = (int) $rab->biaya->sum(fn (RabBiaya $b) => (int) ($b->realisasi?->kurang_bayar ?? 0));
                $tanpaBukti = (int) $rab->biaya->sum(fn (RabBiaya $b) => (int) ($b->realisasi?->tanpa_bukti ?? 0));
                // Tagihan yang jatuh temponya SUDAH lewat dan belum lunas.
                // Yang paling mendesak di daftar ini, dan satu-satunya yang
                // punya tenggat dari luar.
                $lewatTempo = $rab->biaya->filter(
                    fn (RabBiaya $b) => ($b->realisasi?->sisa_tempo ?? 1) < 0,
                )->count();
                $hari = $rab->tanggal_mulai ? (int) $rab->tanggal_mulai->diffInDays(now()) : null;

                return [
                    'id' => $rab->id,
                    'kode' => $rab->kode,
                    'judul' => $rab->judul,
                    'nama_pelanggan' => $rab->nama_pelanggan,
                    'tanggal_mulai' => $rab->tanggal_mulai?->toDateString(),
                    'tanggal_teks' => $rab->tanggal_mulai?->locale('id')->translatedFormat('j M Y'),
                    // Berapa lama uangnya sudah menggantung. Angka inilah yang
                    // membuat daftar ini mendesak, bukan sekadar daftar.
                    'umur_hari' => $hari,
                    'jumlah_baris' => $total,
                    'sudah_direkap' => $sudah,
                    'belum_direkap' => max($total - $sudah, 0),
                    'kurang_bayar' => $kurang,
                    'kurang_bayar_teks' => RincianBiaya::rupiah(abs($kurang)),
                    'tanpa_bukti' => $tanpaBukti,
                    'lewat_tempo' => $lewatTempo,
                    'lengkap' => $total > 0 && $sudah === $total,
                ];
            })
            /*
             | Yang masuk daftar BUKAN cuma yang barisnya belum diisi.
             |
             | Trip yang semua tagihannya sudah dicatat tetapi hotelnya belum
             | dilunasi adalah trip yang uangnya paling nyata menggantung —
             | dan dengan saringan lama ia justru hilang dari daftar, persis
             | pada saat ia paling perlu dilihat.
             */
            ->filter(fn ($r) => ! $r['lengkap'] || $r['kurang_bayar'] !== 0 || $r['tanpa_bukti'] > 0)
            ->values();
    }
}
