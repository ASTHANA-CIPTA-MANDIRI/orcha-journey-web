<?php

namespace App\Http\Controllers\Api\Pelanggan;

use App\Http\Controllers\Api\ApiController;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\GambarWebp;
use App\Support\KabarTitipan;
use App\Support\LimpahkanSaldo;
use App\Support\NomorTelepon;
use App\Support\RincianBiaya;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Titipan uang pelanggan: daftarnya, dan cara mencatat yang baru.
 *
 * Tabelnya berdiri lebih dulu daripada layarnya — ditulis hanya oleh
 * perpindahan paket yang kelebihan bayar, lalu tidak pernah dibaca lagi.
 * Uang pelanggan tercatat di basis data tanpa satu pun orang yang bisa
 * melihatnya, dan titipan yang tidak bisa dilihat sama saja dengan tidak
 * dicatat: yang menagihnya kembali adalah pelanggan, dan yang harus
 * menjawabnya admin yang tidak punya tempat untuk memeriksa.
 *
 * Mencatat titipan BARU secara manual ikut disediakan di sini, dan itu
 * bukan tambahan yang dipaksakan. Kelebihan bayar lahir dari banyak hal yang
 * tidak lewat jalur pindah-paket — peserta berkurang setelah DP masuk,
 * pembatalan yang dananya dipilih disimpan, transfer yang nominalnya
 * dilebihkan sendiri oleh pelanggan. Tanpa jalur manual, semua keadaan itu
 * kembali jadi catatan di buku atau ingatan admin.
 */
class SaldoController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $cari = trim($request->string('cari')->toString());
        $keadaan = $request->string('keadaan')->toString() ?: 'tersedia';

        // Satu baris per ORANG, bukan per titipan. Jalurnya terpisah karena
        // yang dikembalikan bentuknya memang lain — lihat docblock-nya.
        if ($request->string('kelompok')->toString() === 'orang') {
            return $this->perOrang($request, $cari);
        }

        $daftar = SaldoPelanggan::query()
            ->when($cari !== '', function ($q) use ($cari) {
                /*
                 | Nomor dicari dalam bentuk yang SUDAH dinormalkan.
                 |
                 | Nomornya tersimpan sebagai angka saja, jadi admin yang
                 | mengetik "0812-3456-7890" tidak akan menemukan apa pun
                 | dengan pencarian apa adanya — padahal itulah bentuk yang
                 | tersalin dari WhatsApp.
                 */
                $angka = NomorTelepon::angka($cari);

                $q->where(fn ($w) => $w
                    ->where('nama', 'like', '%'.$cari.'%')
                    ->orWhere('asal_kode', 'like', '%'.$cari.'%')
                    ->orWhere('terpakai_kode', 'like', '%'.$cari.'%')
                    ->when($angka !== '', fn ($n) => $n->orWhere('whatsapp', 'like', '%'.$angka.'%'))
                );
            })
            ->when($keadaan === 'tersedia', fn ($q) => $q->tersedia())
            ->when($keadaan === 'terpakai', fn ($q) => $q->whereNotNull('terpakai_pada'))
            // Keadaan KETIGA, dan ia tidak bisa diturunkan dari dua yang lain:
            // titipan yang dikembalikan jadi uang bukan "terpakai" (tidak ada
            // pesanan yang memakainya) dan bukan "tersedia" (uangnya sudah
            // keluar). Tanpa saringan ini barisnya tidak bisa ditemukan sama
            // sekali kecuali dengan mengosongkan saringan.
            ->when($keadaan === 'dikembalikan', fn ($q) => $q->whereNotNull('dikembalikan_pada'))
            /*
             | Keadaan KEEMPAT, dan seperti yang ketiga ia tidak bisa
             | diturunkan dari yang lain: titipan yang dilimpahkan ke orang
             | lain bukan "terpakai" (tidak ada pesanan yang memakainya),
             | bukan "dikembalikan" (tidak ada uang yang keluar rekening),
             | dan jelas bukan "tersedia". Tanpa saringan ini barisnya tidak
             | bisa ditemukan sama sekali kecuali dengan mengosongkan
             | saringan — dan justru baris inilah yang dicari admin ketika
             | pemiliknya bertanya "titipan saya ke mana".
             */
            ->when($keadaan === 'dilimpahkan', fn ($q) => $q->whereNotNull('dilimpahkan_pada'))
            /*
             | 'mengendap' adalah IRISAN dari 'tersedia', bukan keadaan
             | keempat: barisnya tetap bisa dipakai. Yang membedakannya cuma
             | sudah berapa lama ia diam — dan itu yang membuatnya pantas
             | ditanyakan ke pemiliknya, bukan dihapus.
             */
            ->when($keadaan === 'mengendap', fn ($q) => $q->mengendap())
            /*
             | 'minta_kembali' juga IRISAN dari 'tersedia', bukan keadaan
             | tersendiri: uangnya masih di kas kami, dan selama belum
             | ditransfer ia memang masih bisa dipakai kalau pelanggannya
             | berubah pikiran. Yang membedakan cuma bahwa ia sudah PUNYA
             | janji — dan janji yang tidak ada daftarnya adalah janji yang
             | ditagih pelanggan, bukan ditepati kami.
             */
            ->when($keadaan === 'minta_kembali', fn ($q) => $q->mintaKembali())
            ->latest('id')
            ->paginate($this->perHalaman($request));

        /*
         | Ringkasan dihitung di luar paginasi, dan di luar penyaring keadaan.
         |
         | Yang ditanyakan saat layar ini dibuka adalah "berapa uang pelanggan
         | yang masih kami pegang" — satu angka untuk seluruh tabel, bukan
         | untuk sepuluh baris yang kebetulan tampil. Ringkasan yang ikut
         | halaman terbaca sebagai total, dan halaman kedua membantahnya.
         */
        $tersedia = SaldoPelanggan::query()->tersedia();
        $nominalTersedia = (int) (clone $tersedia)->sum('nominal');

        /*
         | Yang MENGENDAP dihitung dan dikirim walau nol.
         |
         | Sampai 28 Desember 2026 tidak ada satu pun tempat yang menengok
         | titipan yang sudah lama diam. Titipan tidak pernah hangus, jadi
         | ia juga tidak pernah mengganggu siapa pun — ia cuma duduk di
         | sana, dan satu-satunya yang akhirnya menanyakannya adalah
         | pelanggan, setengah tahun kemudian, kepada admin yang tidak tahu
         | apa-apa. Angka ini yang membalik urutannya: KAMI yang menanyakan
         | lebih dulu.
         |
         | Dikirim walau nol supaya layar bisa membedakan "tidak ada yang
         | mengendap" dari "layarnya belum tahu" — null memaksanya menerka.
         */
        $hariMengendap = (int) config('orcha.titipan.mengendap_hari', 90);
        $mengendap = SaldoPelanggan::query()->mengendap($hariMengendap);
        $nominalMengendap = (int) (clone $mengendap)->sum('nominal');

        /*
         | Yang MENUNGGU DIKEMBALIKAN dihitung terpisah, dan alasannya beda
         | dari yang mengendap.
         |
         | Titipan yang mengendap tidak mendesak — tidak ada yang rusak kalau
         | ia didiamkan seminggu lagi. Yang ini mendesak: pelanggannya sudah
         | diberi tahu uangnya akan dikembalikan, dan tiap hari yang lewat
         | adalah hari ia menunggu sesuatu yang sudah dijanjikan. Dua hal
         | yang berbeda tenggatnya tidak boleh jadi satu angka.
         */
        $mintaKembali = SaldoPelanggan::query()->mintaKembali();
        $nominalMintaKembali = (int) (clone $mintaKembali)->sum('nominal');

        return $this->halamanDipeta(
            $daftar,
            fn () => $daftar->getCollection()->map(fn ($satu) => $this->baris($satu))->all(),
            [
                'ringkasan' => [
                    'tersedia_nominal' => $nominalTersedia,
                    'tersedia_teks' => RincianBiaya::rupiah($nominalTersedia),
                    'tersedia_jumlah' => (int) $tersedia->count(),
                    'orang' => (int) SaldoPelanggan::query()->tersedia()->distinct('whatsapp')->count('whatsapp'),
                    'mengendap_nominal' => $nominalMengendap,
                    'mengendap_teks' => RincianBiaya::rupiah($nominalMengendap),
                    'mengendap_jumlah' => (int) $mengendap->count(),
                    'mengendap_hari' => $hariMengendap,
                    'minta_kembali_nominal' => $nominalMintaKembali,
                    'minta_kembali_teks' => RincianBiaya::rupiah($nominalMintaKembali),
                    'minta_kembali_jumlah' => (int) $mintaKembali->count(),
                ],
                'keadaan' => $keadaan,
            ],
        );
    }

    /**
     * Daftar titipan yang dikelompokkan PER ORANG.
     *
     * Daftar per-baris menjawab "titipan mana ini", dan itu pertanyaan yang
     * muncul saat satu baris sedang dipersoalkan. Tetapi pertanyaan yang
     * muncul saat layarnya DIBUKA selalu yang lain: "siapa saja yang punya
     * titipan di kami, dan berapa". Dengan daftar per-baris, satu orang yang
     * titipannya terpecah empat kali — tiap pemakaian sebagian melahirkan
     * baris sisa — memakan empat baris dari sepuluh, dan admin yang
     * menghitung "berapa orang" dari layar itu SELALU salah hitung ke atas.
     *
     * Yang dibacakan per orang: total yang masih kami pegang, berapa
     * barisnya, dan UMUR TITIPAN TERTUANYA. Yang terakhir itu yang menentukan
     * siapa yang perlu dihubungi lebih dulu — bukan yang nominalnya paling
     * besar, melainkan yang paling lama menunggu tanpa tahu.
     *
     * Hanya yang TERSEDIA. Mengelompokkan yang sudah terpakai dan yang sudah
     * dikembalikan per orang menghasilkan angka yang terbaca sebagai "uang
     * yang kami pegang" padahal uangnya sudah tidak ada.
     */
    private function perOrang(Request $request, string $cari): JsonResponse
    {
        /*
         | Saringannya dipisah supaya bisa dipakai DUA KALI dengan isi yang
         | sama persis: sekali untuk yang masih tersedia, sekali untuk
         | riwayatnya. Kalau keduanya disaring berbeda, "pernah dititipkan"
         | tidak akan sama dengan sisa + terpakai + dikembalikan — dan angka
         | yang tidak bisa dijumlahkan sendiri lebih buruk daripada tidak ada
         | angka sama sekali: admin menghitung ulang, gagal, lalu berhenti
         | memercayai ketiganya.
         */
        $saring = function ($q) use ($cari) {
            if ($cari === '') {
                return;
            }

            $angka = NomorTelepon::angka($cari);

            $q->where(fn ($w) => $w
                ->where('nama', 'like', '%'.$cari.'%')
                ->orWhere('asal_kode', 'like', '%'.$cari.'%')
                ->when($angka !== '', fn ($n) => $n->orWhere('whatsapp', 'like', '%'.$angka.'%'))
            );
        };

        $dasar = SaldoPelanggan::query()->tersedia()->tap($saring);

        $halaman = (clone $dasar)
            ->selectRaw('whatsapp, SUM(nominal) as nominal, COUNT(*) as baris,'
                .' MIN(created_at) as tertua, MAX(created_at) as terbaru')
            ->groupBy('whatsapp')
            // Yang paling banyak lebih dulu. Yang paling LAMA ada di
            // kolomnya sendiri dan bisa diurutkan mata; yang paling banyak
            // tidak bisa, karena nominalnya tersebar di beberapa baris.
            ->orderByDesc('nominal')
            ->paginate($this->perHalaman($request));

        /*
         | Namanya diambil dari baris TERBARU tiap orang, lewat satu kueri
         | tambahan — bukan MAX(nama) di dalam pengelompokan.
         |
         | MAX(nama) memilih yang terakhir menurut abjad, yang tidak berarti
         | apa-apa: orang yang sama ditulis "Eva", "eva", dan "Bu Eva" oleh
         | tiga admin berbeda, dan yang terpilih jadi "eva" hanya karena
         | huruf kecil berada di belakang. Yang paling mungkin benar adalah
         | yang DITULIS TERAKHIR — admin yang mencatat paling baru adalah
         | yang paling baru bicara dengan orangnya.
         */
        $nomor = collect($halaman->items())->pluck('whatsapp')->all();

        $nama = $nomor === [] ? collect() : SaldoPelanggan::query()
            ->whereIn('whatsapp', $nomor)
            ->orderBy('id')
            ->get(['whatsapp', 'nama'])
            ->filter(fn ($b) => filled($b->nama))
            ->keyBy('whatsapp')
            ->map(fn ($b) => $b->nama);

        /*
         | Riwayat uangnya — PERNAH dititipkan, sudah terpakai, sudah
         | dikembalikan. Satu kueri untuk seluruh halaman.
         |
         | Diminta pemilik proyek 29 Des 2026, dan sebabnya nyata: angka di
         | layar ini hanya menyebut yang MASIH ADA, dan hitungan tangan di
         | atas tabel titipan tidak pernah ketemu dengannya. Pada satu nomor
         | yang benar-benar diperiksa: tiga baris berjumlah Rp 6.800.000,
         | sementara layarnya menyebut Rp 3.575.000. Selisihnya Rp 3.225.000
         | yang sudah dipakai membayar pesanan lain sebulan sebelumnya — dan
         | tidak ada satu pun tempat di layar ini yang menyebutkannya.
         |
         | TANPA tersedia(): justru yang sudah TIDAK tersedia yang dicari di
         | sini. Saringan pencariannya tetap yang sama, supaya ketiganya
         | menjumlah persis.
         */
        $riwayat = $nomor === [] ? collect() : SaldoPelanggan::query()
            ->tap($saring)
            ->whereIn('whatsapp', $nomor)
            /*
             | CASE WHEN, bukan fungsi kondisional milik salah satu mesin.
             | Bentuk ini dimengerti MySQL (pengembangan) maupun SQLite
             | (uji); yang lain akan membuat layar ini merah di tempat yang
             | satunya, dan baru ketahuan jauh belakangan.
             */
            /*
             | Alias berawalan `jml_`, dan itu BUKAN selera penamaan: model
             | punya accessor `getTerpakaiAttribute()` dan
             | `getDikembalikanAttribute()` yang mengembalikan BOOLEAN. Alias
             | bernama `terpakai` akan dibaca lewat accessor itu, bukan dari
             | hasil kueri — dan `(int) false` adalah 0. Gejalanya persis
             | seperti kueri yang benar tapi datanya kosong; sudah menggigit
             | sekali di putaran ini.
             */
            ->selectRaw('whatsapp, SUM(nominal) as jml_pernah,'
                .' SUM(CASE WHEN terpakai_pada IS NOT NULL THEN nominal ELSE 0 END) as jml_terpakai,'
                .' SUM(CASE WHEN dikembalikan_pada IS NOT NULL THEN nominal ELSE 0 END) as jml_dikembalikan,'
                /*
                 | Akhir KEEMPAT ikut dihitung, dan ini bukan kelengkapan
                 | demi kelengkapan.
                 |
                 | Seluruh guna blok ini adalah membuat hitungan tangan di
                 | atas tabel titipan KETEMU dengan angka di layar — itu
                 | yang diminta pemilik proyek 29 Des 2026, sesudah satu
                 | nomor yang berjumlah Rp 6.800.000 ditampilkan sebagai
                 | Rp 3.575.000 tanpa penjelasan. Begitu pelimpahan ada dan
                 | tidak disebut di sini, selisih yang sama lahir lagi: uang
                 | yang pindah ke orang lain hilang dari "masih ada" dan
                 | tidak muncul di satu pun kolom riwayat — persis bentuk
                 | yang sudah membuat orang berhenti memercayai angkanya.
                 */
                .' SUM(CASE WHEN dilimpahkan_pada IS NOT NULL THEN nominal ELSE 0 END) as jml_dilimpahkan')
            ->groupBy('whatsapp')
            ->get()
            ->keyBy('whatsapp');

        $hariMengendap = (int) config('orcha.titipan.mengendap_hari', 90);

        return $this->halamanDipeta(
            $halaman,
            fn () => collect($halaman->items())->map(function ($baris) use ($nama, $hariMengendap, $riwayat) {
                $tertua = $baris->tertua ? Carbon::parse($baris->tertua) : null;
                $umur = $tertua?->startOfDay()->diffInDays(now()->startOfDay());

                return [
                    'whatsapp' => $baris->whatsapp,
                    'nama' => $nama[$baris->whatsapp] ?? null,
                    'nominal' => (int) $baris->nominal,
                    'nominal_teks' => RincianBiaya::rupiah((int) $baris->nominal),
                    'baris' => (int) $baris->baris,
                    'tertua' => $tertua?->toIso8601String(),
                    'terbaru' => $baris->terbaru
                        ? Carbon::parse($baris->terbaru)->toIso8601String()
                        : null,
                    'umur_hari' => $umur === null ? null : (int) $umur,
                    'mengendap' => $umur !== null && $umur >= $hariMengendap,

                    /*
                     | Riwayatnya. Dikirim SELALU, termasuk saat terpakai dan
                     | dikembalikan nol: layar yang menerima kunci kosong
                     | tidak bisa membedakan "belum pernah terpakai" dari
                     | "angkanya belum sempat dihitung", dan ia akan menerka
                     | ke arah nol — tebakan yang persis ingin dihindari.
                     |
                     | Yang boleh disembunyikan layar cuma BARISNYA saat nol.
                     | Itu keputusan tampilan, bukan keputusan data.
                     */
                    'pernah' => (int) ($riwayat[$baris->whatsapp]->jml_pernah ?? $baris->nominal),
                    'pernah_teks' => RincianBiaya::rupiah(
                        (int) ($riwayat[$baris->whatsapp]->jml_pernah ?? $baris->nominal)
                    ),
                    'terpakai' => (int) ($riwayat[$baris->whatsapp]->jml_terpakai ?? 0),
                    'terpakai_teks' => RincianBiaya::rupiah(
                        (int) ($riwayat[$baris->whatsapp]->jml_terpakai ?? 0)
                    ),
                    'dikembalikan' => (int) ($riwayat[$baris->whatsapp]->jml_dikembalikan ?? 0),
                    'dikembalikan_teks' => RincianBiaya::rupiah(
                        (int) ($riwayat[$baris->whatsapp]->jml_dikembalikan ?? 0)
                    ),
                    'dilimpahkan' => (int) ($riwayat[$baris->whatsapp]->jml_dilimpahkan ?? 0),
                    'dilimpahkan_teks' => RincianBiaya::rupiah(
                        (int) ($riwayat[$baris->whatsapp]->jml_dilimpahkan ?? 0)
                    ),
                ];
            })->all(),
            ['kelompok' => 'orang', 'keadaan' => 'tersedia'],
        );
    }

    /**
     * Mencatat titipan baru.
     *
     * Nominalnya WAJIB dan tidak boleh nol: baris titipan senilai nol tidak
     * menitipkan apa pun, tetapi tetap muncul di daftar sebagai janji kepada
     * pelanggan — dan janji itu yang dibaca saat ia menagih.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'whatsapp' => ['required', 'string', 'max:32'],
            'nama' => ['nullable', 'string', 'max:120'],
            'nominal' => ['required', 'integer', 'min:1000', 'max:10000000000'],
            // Dari pesanan mana uangnya datang. Wajib: titipan tanpa asal
            // tidak bisa dibuktikan kepada siapa pun, termasuk kepada
            // pelanggan yang menanyakannya.
            'asal_kode' => ['required', 'string', 'max:32'],
            'alasan' => ['nullable', 'string', 'max:191'],
            /*
             | Jalur manual pun bisa melahirkan janji pengembalian. Sebagian
             | kelebihan bayar justru lahir di luar kedua pintu otomatis —
             | pelanggan yang melebihkan nominal transfernya sendiri, lalu
             | menelepon minta selisihnya dikirim balik. Tanpa penanda ini,
             | admin mencatatnya sebagai titipan biasa dan janjinya cuma ada
             | di ingatannya.
             */
            'minta_kembali' => ['sometimes', 'boolean'],
        ], [], [
            'whatsapp' => 'nomor WhatsApp',
            'nominal' => 'nominal',
            'asal_kode' => 'kode pesanan asal',
        ]);

        $saldo = SaldoPelanggan::create($data + [
            'dicatat_oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        $this->catat($request, 'catat titipan saldo', [
            'kode' => $data['asal_kode'],
            'nominal' => $saldo->nominal,
            'untuk' => $saldo->whatsapp,
            'minta_kembali' => $saldo->minta_kembali ? 'ya' : 'tidak',
        ]);

        /*
         | Pemiliknya DIKABARI. Sebelum ini titipan adalah catatan sepihak:
         | tercatat rapi di tabel, terlihat admin, dan sama sekali tidak ada
         | dalam ingatan orang yang uangnya — lalu ia menyetor ULANG penuh
         | untuk perjalanan berikutnya sementara titipannya menggantung.
         |
         | Sesudah dicatat, bukan sebelum: surat yang terkirim untuk baris
         | yang gagal disimpan menjanjikan uang yang tidak ada di mana pun.
         */
        KabarTitipan::dicatat($saldo);

        return response()->json([
            'pesan' => 'Titipan '.RincianBiaya::rupiah((int) $saldo->nominal).' dicatat.',
            'data' => $this->baris($saldo),
        ], 201);
    }

    /**
     * Membetulkan titipan yang salah catat — TANPA menyentuh nominalnya.
     *
     * Yang paling sering salah dan paling mahal: NOMOR WHATSAPP-nya. Nomor
     * itu kunci pemiliknya; satu digit meleset berarti titipannya menempel
     * pada orang yang tidak pernah menitipkan apa-apa, dan pemilik yang
     * benar dianggap tidak punya titipan selamanya. Tidak ada satu pun jalur
     * yang bisa menemukannya kembali, karena pencariannya juga lewat nomor.
     *
     * NOMINALNYA SENGAJA TIDAK BISA DIUBAH, dan itu bukan kelalaian:
     *
     *   - Doktrin tabel ini sejak awal adalah angka yang semula dititipkan
     *     tidak pernah berubah — justru angka itu yang dipersoalkan
     *     pelanggan setengah tahun kemudian.
     *   - Nominal yang bisa disunting membuat "Rp 7.500.000 jadi Rp 750.000"
     *     tidak bisa dibedakan dari pengurangan diam-diam. Yang salah ketik
     *     DIHAPUS lalu dicatat ulang: penghapusannya tercatat di jejak audit
     *     berikut nominal lamanya, dan itu yang membuatnya bisa diperiksa.
     *
     * Hanya untuk baris yang masih tersedia. Mengubah pemilik titipan yang
     * sudah dipakai atau sudah dikembalikan berarti menulis ulang riwayat
     * uang yang sudah berpindah.
     */
    public function update(Request $request, SaldoPelanggan $saldo): JsonResponse
    {
        $data = $request->validate([
            'whatsapp' => ['required', 'string', 'max:32'],
            'nama' => ['nullable', 'string', 'max:120'],
            'asal_kode' => ['required', 'string', 'max:32'],
            'alasan' => ['nullable', 'string', 'max:191'],
            /*
             | Janjinya boleh dicabut dan boleh dibuat belakangan, dan
             | keduanya terjadi sungguhan: pelanggan yang minta uangnya
             | kembali lalu berubah pikiran karena mau ikut trip berikutnya,
             | dan pelanggan yang titipannya dicatat biasa lalu seminggu
             | kemudian menelepon minta dikembalikan. Tanpa jalur ini
             | satu-satunya cara adalah menghapus lalu mencatat ulang —
             | yang membuat titipan berumur enam bulan terbaca sebagai baru.
             */
            'minta_kembali' => ['sometimes', 'boolean'],
        ], [], [
            'whatsapp' => 'nomor WhatsApp',
            'asal_kode' => 'kode pesanan asal',
        ]);

        if ($saldo->terpakai) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dipakai di '.$saldo->terpakai_kode
                    .', jadi tidak bisa diubah lagi. Yang perlu dibetulkan adalah pembayaran di pesanan itu.',
            ], 422);
        }

        if ($saldo->dikembalikan) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dikembalikan, jadi tidak bisa diubah lagi. '
                    .'Barisnya yang menjelaskan uang keluar itu di mutasi bank.',
            ], 422);
        }

        /*
         | Nilai LAMA dicatat, bukan cuma yang baru.
         |
         | "Nomor diubah" tanpa menyebut dari apa tidak menjawab satu pun
         | pertanyaan yang akan muncul: pelanggan yang titipannya hilang
         | menanyakan nomor LAMANYA, dan itulah yang harus bisa dicari di
         | jejak audit.
         */
        $sebelum = [
            'whatsapp' => $saldo->whatsapp,
            'nama' => $saldo->nama,
            'asal_kode' => $saldo->asal_kode,
            'alasan' => $saldo->alasan,
            // Dibandingkan sebagai '0'/'1', sama seperti yang lain: nilai
            // barunya datang sudah dicasting boolean, nilai lamanya juga.
            'minta_kembali' => $saldo->minta_kembali ? '1' : '0',
        ];

        $saldo->update($data);
        $saldo->refresh();

        $berubah = array_keys(array_filter(
            $sebelum,
            fn ($lama, $kolom) => (string) $lama !== (string) (
                $kolom === 'minta_kembali' ? ($saldo->minta_kembali ? '1' : '0') : $saldo->{$kolom}
            ),
            ARRAY_FILTER_USE_BOTH,
        ));

        $this->catat($request, 'ubah titipan saldo', [
            'kode' => $saldo->asal_kode,
            'nominal' => $saldo->nominal,
            'untuk' => $saldo->whatsapp,
            'berubah' => implode(', ', $berubah) ?: '-',
            'whatsapp_lama' => $sebelum['whatsapp'],
            'asal_lama' => $sebelum['asal_kode'],
        ]);

        return response()->json([
            'pesan' => $berubah === []
                ? 'Tidak ada yang berubah.'
                : 'Titipan dibetulkan.',
            'data' => $this->baris($saldo),
            'berubah' => $berubah,
        ]);
    }

    /**
     * Mengembalikan titipan jadi uang.
     *
     * Akhir ketiga sebuah titipan, dan satu-satunya yang sampai hari ini
     * tidak punya jalur: pelanggan yang tidak jadi jalan dan minta uangnya
     * balik. Yang terjadi tanpa jalur ini adalah admin mentransfernya lalu
     * MENGHAPUS barisnya supaya tidak terhitung lagi — dan hilanglah
     * satu-satunya baris yang menjelaskan kenapa ada uang keluar sebesar itu
     * di mutasi bank.
     *
     * Yang dicatat di sini uang yang SUDAH berpindah, bukan perintah untuk
     * memindahkannya. Orcha tidak mentransfer apa pun; admin yang melakukannya
     * lewat m-banking, lalu mencatatnya di sini. Karena itu tanggalnya boleh
     * kemarin, dan tujuannya wajib diisi apa adanya.
     */
    public function kembalikan(Request $request, SaldoPelanggan $saldo): JsonResponse
    {
        $data = $request->validate([
            'nominal' => ['nullable', 'integer', 'min:1000'],
            'cara' => ['required', 'in:transfer,tunai'],
            // Wajib HANYA untuk transfer. Pengembalian tunai di loket tidak
            // punya rekening, dan memaksa admin mengarang nomor rekening
            // untuk uang yang diserahkan langsung membuat kolomnya berhenti
            // bisa dipercaya pada baris yang benar-benar transfer.
            'bank' => ['required_if:cara,transfer', 'nullable', 'string', 'max:60'],
            'nomor_rekening' => ['required_if:cara,transfer', 'nullable', 'string', 'max:40'],
            'atas_nama' => ['required_if:cara,transfer', 'nullable', 'string', 'max:120'],
            'catatan' => ['nullable', 'string', 'max:191'],
        ], [], [
            'nominal' => 'nominal',
            'cara' => 'cara pengembalian',
            'bank' => 'nama bank',
            'nomor_rekening' => 'nomor rekening',
            'atas_nama' => 'atas nama',
        ]);

        if ($saldo->terpakai) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dipakai di '.$saldo->terpakai_kode
                    .' — uangnya sudah jadi pembayaran, jadi tidak ada yang bisa dikembalikan. '
                    .'Yang perlu dibatalkan adalah pembayaran di pesanan itu.',
            ], 422);
        }

        /*
         | SEKALI SAJA, dan ini dipagari di server, bukan cuma di layar.
         |
         | Dua tab yang sama-sama terbuka, atau satu klik ganda, akan
         | mengirim permintaan yang sama dua kali — dan tanpa pagar ini yang
         | kedua akan MENIMPA catatan yang pertama dengan nominal yang sama,
         | sehingga dua transfer sungguhan terbaca sebagai satu. Yang
         | menanggungnya penutupan kas bulan itu.
         */
        if ($saldo->dikembalikan) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dikembalikan '
                    .RincianBiaya::rupiah((int) $saldo->dikembalikan_nominal)
                    .' pada '.$saldo->dikembalikan_pada?->locale('id')->translatedFormat('j F Y')
                    .' ke '.$saldo->dikembalikan_ke.'.',
            ], 422);
        }

        /*
         | Dan yang sudah DILIMPAHKAN tidak bisa dikembalikan jadi uang.
         |
         | Ini pagar yang paling mahal kalau hilang: uangnya sudah berdiri
         | sebagai titipan orang lain, jadi mentransfernya kembali ke pemilik
         | lama berarti UANG SUNGGUHAN keluar dari rekening untuk uang yang
         | sudah bukan miliknya — sementara penerimanya tetap bisa
         | memakainya. Kas berkurang dua kali, tanpa satu pun galat yang
         | melempar.
         */
        if ($saldo->dilimpahkan) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dilimpahkan '
                    .RincianBiaya::rupiah((int) $saldo->dilimpahkan_nominal)
                    .' ke '.($saldo->dilimpahkan_ke_nama ?: $saldo->dilimpahkan_ke)
                    .' — uangnya kini titipan orang itu, jadi tidak bisa dikembalikan dari sini. '
                    .'Batalkan dulu pelimpahannya dari baris penerimanya.',
            ], 422);
        }

        $kembali = (int) ($data['nominal'] ?? $saldo->nominal);

        if ($kembali > (int) $saldo->nominal) {
            return response()->json([
                'pesan' => 'Titipan ini cuma '.RincianBiaya::rupiah((int) $saldo->nominal)
                    .' — yang dikembalikan jangan lebih dari itu.',
            ], 422);
        }

        $tujuan = $data['cara'] === 'transfer'
            ? trim($data['bank'].' '.$data['nomor_rekening'].' a.n. '.$data['atas_nama'])
            : 'Tunai, diserahkan langsung';

        if (($data['catatan'] ?? '') !== '') {
            $tujuan .= ' — '.$data['catatan'];
        }

        $hasil = DB::transaction(function () use ($saldo, $kembali, $data, $tujuan, $request) {
            /*
             | Dikunci dan DIBACA ULANG di dalam kunci.
             |
             | Pagar di atas membaca keadaan sebelum kunci dipegang. Dua
             | permintaan yang tiba dalam milidetik yang sama sama-sama lolos
             | pagar itu, dan tanpa pembacaan ulang di sini keduanya mencatat
             | pengembalian atas uang yang cuma ada sekali.
             */
            $baris = SaldoPelanggan::query()->whereKey($saldo->getKey())->lockForUpdate()->first();

            /*
             | KETIGA akhirnya diperiksa, bukan dua.
             |
             | Yang ketinggalan di sini paling mahal dari semua salinan
             | aturan "masih bisa dipakai": kalau barisnya sudah DILIMPAHKAN
             | ke orang lain, uangnya berdiri sebagai titipan Biwi — dan
             | mengembalikannya ke Joko berarti UANG SUNGGUHAN KELUAR DARI
             | REKENING untuk uang yang sudah bukan miliknya. Yang tersisa
             | sesudah itu: Biwi memakai titipannya seperti biasa, dan kas
             | kurang sebesar yang ditransfer, tanpa satu pun galat yang
             | pernah melempar.
             |
             | Dibaca dari SaldoPelanggan::KOLOM_AKHIR supaya akhir kelima
             | nanti ikut sendiri.
             |
             | TIDAK TERJAGA UJI, dan itu disebut di sini supaya tidak
             | disangka terjaga: pagar di luar kunci sudah menolak ketiga
             | akhir lebih dulu, jadi tidak ada muatan HTTP yang bisa
             | mencapai baris ini — mutasinya tetap hijau waktu dicoba
             | 30 Des 2026. Yang dijaganya memang bukan muatan melainkan
             | BALAPAN: dua permintaan yang tiba dalam milidetik yang sama
             | sama-sama lolos pagar luar. Menghapusnya karena "tidak ada uji
             | yang merah" berarti menghapus satu-satunya hal yang berdiri di
             | antara dua transfer dan satu uang.
             */
            $masihTerbuka = $baris !== null && collect(SaldoPelanggan::KOLOM_AKHIR)
                ->every(fn (string $kolom) => $baris->{$kolom} === null);

            if (! $masihTerbuka) {
                throw new \RuntimeException('Titipan ini baru saja ditutup dari tempat lain. Buka ulang halamannya.');
            }

            $sisa = (int) $baris->nominal - $kembali;

            $baris->update([
                'dikembalikan_pada' => now(),
                'dikembalikan_nominal' => $kembali,
                'dikembalikan_cara' => $data['cara'],
                'dikembalikan_ke' => mb_substr($tujuan, 0, 191),
                'dikembalikan_oleh' => $request->attributes->get('admin_pemanggil'),
            ]);

            /*
             | Sisanya berdiri sebagai baris BARU, bukan nominal baris lama
             | yang dikurangi. Doktrin tabel ini sejak awal: angka yang semula
             | dititipkan tidak pernah diubah, karena justru angka itu yang
             | dipersoalkan pelanggan setengah tahun kemudian.
             */
            $sisaBaris = null;

            if ($sisa > 0) {
                $sisaBaris = SaldoPelanggan::create([
                    'whatsapp' => $baris->whatsapp,
                    'nama' => $baris->nama,
                    'nominal' => $sisa,
                    'asal_kode' => $baris->asal_kode,
                    'alasan' => mb_substr(
                        'Sisa titipan setelah '.RincianBiaya::rupiah($kembali).' dikembalikan',
                        0,
                        191,
                    ),
                    'dicatat_oleh' => $request->attributes->get('admin_pemanggil'),
                ]);
            }

            return [$baris->fresh(), $sisaBaris];
        });

        [$baris, $sisaBaris] = $hasil;

        $this->catat($request, 'kembalikan titipan saldo', [
            'kode' => $baris->asal_kode,
            'nominal' => $kembali,
            'untuk' => $baris->whatsapp,
            'cara' => $data['cara'],
        ]);

        // Surat inilah yang membuat pengembalian bisa DITAGIH kalau tidak
        // sampai: tanpanya pelanggan tidak tahu kapan, ke rekening mana, dan
        // berapa — jadi ia tidak punya dasar untuk bilang "belum masuk".
        KabarTitipan::dikembalikan($baris);

        return response()->json([
            'pesan' => 'Pengembalian '.RincianBiaya::rupiah($kembali).' dicatat.'
                .($sisaBaris !== null
                    ? ' Sisanya '.RincianBiaya::rupiah((int) $sisaBaris->nominal).' tetap jadi titipan.'
                    : ''),
            'data' => $this->baris($baris),
            'sisa' => $sisaBaris !== null ? $this->baris($sisaBaris) : null,
        ]);
    }

    /**
     * Melimpahkan titipan ke orang lain, atas izin pemiliknya.
     *
     * Akhir KEEMPAT sebuah titipan. Keadaannya: Joko punya titipan,
     * saudaranya Biwi punya pesanan SENDIRI, dan Joko memperbolehkan
     * titipannya dipakai Biwi. Sampai hari ini tidak ada jalurnya — titipan
     * terikat ke nomor WhatsApp — jadi admin memilih salah satu dari dua
     * jalan pintas yang merusak: menulis nomor Joko sebagai kontak Biwi
     * (semua kabar salah alamat, data kontak rusak permanen), atau mencatat
     * titipan baru atas nama Biwi tanpa menutup punya Joko (uang yang cuma
     * ada sekali tercatat dua kali).
     *
     * BUKTI IZINNYA WAJIB, dan di sinilah pagarnya — bukan di dialog
     * konfirmasi, dan bukan pada kode klaim yang sempat diusulkan. Kode
     * adalah surat bawa: siapa pun yang membacanya membelanjakan uang Joko,
     * ia hidup di screenshot dan di grup keluarga, dan ia tidak bisa dicabut
     * setelah terlihat. Pertanyaan yang benar-benar datang setengah tahun
     * kemudian juga bukan "kodenya benar atau tidak" melainkan "SIAPA yang
     * mengizinkan" — dan satu-satunya yang menjawabnya berkas percakapan
     * yang menyebut nama, nominal, dan kepada siapa.
     *
     * Pemiliknya tetap DIKABARI lewat surat sesudah ini, supaya ia bisa
     * membantah selagi uangnya masih bisa dipulangkan.
     */
    public function limpahkan(Request $request, SaldoPelanggan $saldo): JsonResponse
    {
        $data = $request->validate([
            'ke_whatsapp' => ['required', 'string', 'max:32'],
            // Nama penerimanya WAJIB, walau nomornya sudah cukup sebagai
            // kunci. Daftar titipan dibaca manusia, dan baris bernomor tanpa
            // nama memaksa admin membuka pesanan untuk tahu uang siapa itu —
            // padahal penerimanya belum tentu PUNYA pesanan saat ini.
            'ke_nama' => ['required', 'string', 'max:120'],
            'nominal' => ['nullable', 'integer', 'min:1000'],
            /*
             | PDF ikut diterima, bukan cuma gambar. Yang dikirim admin
             | hampir selalu tangkapan layar percakapan WhatsApp, tetapi
             | izin tertulis di atas kertas bermaterai juga datang — dan
             | aturan 'image' menolaknya mentah-mentah tanpa menyebut
             | kenapa.
             */
            'bukti' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'catatan' => ['nullable', 'string', 'max:120'],
        ], [], [
            'ke_whatsapp' => 'nomor WhatsApp penerima',
            'ke_nama' => 'nama penerima',
            'nominal' => 'nominal',
            'bukti' => 'bukti izin',
        ]);

        /*
         | Berkasnya disimpan SEBELUM transaksi, dan itu disengaja.
         |
         | Menyimpannya di dalam transaksi berarti berkas tertulis ke disk
         | ikut tertinggal kalau transaksinya digulung — rollback tidak
         | menyentuh disk. Kebalikannya (berkas yatim saat validasi di
         | dalam gagal) cuma menyisakan satu berkas yang tidak dirujuk
         | siapa-siapa; itu sampah, bukan cacat uang.
         */
        $bukti = self::simpanBuktiIzin($request->file('bukti'));

        try {
            $hasil = LimpahkanSaldo::jalankan(
                sumber: $saldo,
                keWhatsapp: $data['ke_whatsapp'],
                keNama: $data['ke_nama'],
                diminta: $data['nominal'] ?? null,
                bukti: $bukti,
                oleh: $request->attributes->get('admin_pemanggil'),
                catatan: $data['catatan'] ?? null,
            );
        } catch (\RuntimeException $e) {
            return response()->json(['pesan' => $e->getMessage()], 422);
        }

        $this->catat($request, 'limpahkan titipan saldo', [
            'kode' => $hasil['sumber']->asal_kode,
            'nominal' => $hasil['nominal'],
            'untuk' => $hasil['sumber']->whatsapp,
            'ke' => $hasil['penerima']->whatsapp,
            'ke_nama' => (string) $hasil['penerima']->nama,
        ]);

        // Surat ke PEMBERINYA — lihat docblock KabarTitipan::dilimpahkan.
        // Ini satu-satunya kesempatan ia membantah selagi uangnya masih
        // bisa dipulangkan.
        KabarTitipan::dilimpahkan($hasil['sumber'], $hasil['penerima']);

        return response()->json([
            'pesan' => RincianBiaya::rupiah($hasil['nominal']).' dilimpahkan ke '
                .$hasil['penerima']->nama.'.'
                .($hasil['sisa'] !== null
                    ? ' Sisanya '.RincianBiaya::rupiah((int) $hasil['sisa']->nominal)
                        .' tetap jadi titipan '.($hasil['sumber']->nama ?: 'pemiliknya').'.'
                    : ''),
            'data' => $this->baris($hasil['sumber']),
            'penerima' => $this->baris($hasil['penerima']),
            'sisa' => $hasil['sisa'] !== null ? $this->baris($hasil['sisa']) : null,
        ]);
    }

    /**
     * Membatalkan pelimpahan: uangnya dipulangkan ke pemberinya.
     *
     * Yang dikirim ke sini baris PENERIMA — baris yang lahir dari
     * pelimpahan — bukan baris pemberinya. Itu bentuk yang sama dengan apa
     * yang dilihat admin: ia menatap titipan Biwi dan memutuskan bahwa
     * titipan ini tidak seharusnya ada di sana.
     *
     * Barisnya BUKAN dibuka kembali. Pembatalannya pelimpahan BALIK lewat
     * jalur yang sama persis, jadi semua pagar dan kuncinya berlaku tanpa
     * satu pun pengecualian baru — dan tidak ada keadaan di mana sebuah
     * kolom penutup kembali jadi null. Sekali ada keadaan seperti itu, tidak
     * satu pun kolom di tabel ini bisa dipercaya sebagai final.
     *
     * Buktinya tidak diminta: yang perlu dibuktikan adalah uang orang
     * BERPINDAH, dan ini justru mengembalikannya ke tempat semula.
     */
    public function batalLimpahan(Request $request, SaldoPelanggan $saldo): JsonResponse
    {
        try {
            $hasil = LimpahkanSaldo::batalkan(
                $saldo,
                $request->attributes->get('admin_pemanggil'),
            );
        } catch (\RuntimeException $e) {
            return response()->json(['pesan' => $e->getMessage()], 422);
        }

        $this->catat($request, 'batalkan limpahan titipan saldo', [
            'kode' => $hasil['sumber']->asal_kode,
            'nominal' => $hasil['nominal'],
            'untuk' => $hasil['sumber']->whatsapp,
            'ke' => $hasil['penerima']->whatsapp,
        ]);

        return response()->json([
            'pesan' => 'Pelimpahan dibatalkan — '.RincianBiaya::rupiah($hasil['nominal'])
                .' kembali jadi titipan '.($hasil['penerima']->nama ?: 'pemiliknya').'.',
            'data' => $this->baris($hasil['sumber']),
            'penerima' => $this->baris($hasil['penerima']),
        ]);
    }

    /**
     * PDF disimpan apa adanya; gambar dijadikan webp.
     *
     * Sama persis dengan bukti pengembalian pembatalan, dan alasannya sama:
     * GambarWebp menamai berkas yang tidak terbaca sebagai gambar dengan
     * ".webp" lebih dulu, dan izin tertulis berbentuk PDF bernama .webp
     * tidak mau dibuka aplikasi mana pun.
     */
    private static function simpanBuktiIzin(UploadedFile $berkas): string
    {
        if (strtolower((string) $berkas->getClientOriginalExtension()) === 'pdf') {
            return '/storage/'.$berkas->store('limpahan', 'rahasia');
        }

        return GambarWebp::simpan($berkas, 'limpahan');
    }

    /**
     * Menghapus titipan yang salah catat.
     *
     * HANYA yang belum terpakai. Titipan yang sudah jadi pembayaran punya
     * baris pembayaran yang mengacu kepadanya; menghapusnya meninggalkan
     * pembayaran yang asalnya tidak bisa ditelusuri, dan itu lebih buruk
     * daripada salah catat yang masih terlihat.
     */
    public function destroy(Request $request, SaldoPelanggan $saldo): JsonResponse
    {
        if ($saldo->terpakai) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dipakai di '.$saldo->terpakai_kode
                    .', jadi tidak bisa dihapus. Yang perlu dibetulkan adalah pembayaran di pesanan itu.',
            ], 422);
        }

        /*
         | Yang sudah dikembalikan juga tidak boleh dihapus, dan alasannya
         | justru kebalikan dari yang di atas: uangnya BENAR-BENAR keluar dari
         | rekening kantor. Barisnya satu-satunya yang menjelaskan kenapa ada
         | transfer keluar sebesar itu di mutasi bank. Menghapusnya
         | meninggalkan pengeluaran tanpa sebab — persis keadaan yang membuat
         | jalur pengembalian ini dibangun.
         */
        if ($saldo->dikembalikan) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dikembalikan '
                    .RincianBiaya::rupiah((int) $saldo->dikembalikan_nominal)
                    .' ke '.$saldo->dikembalikan_ke.', jadi tidak bisa dihapus. '
                    .'Barisnya yang menjelaskan uang keluar itu di mutasi bank.',
            ], 422);
        }

        /*
         | Yang sudah DILIMPAHKAN juga tidak boleh dihapus, dan alasannya
         | mirip yang di atas tetapi akibatnya lebih sunyi: uangnya kini
         | berdiri sebagai titipan ORANG LAIN, dan baris penerimanya menunjuk
         | balik ke baris ini lewat limpahan_dari_id. Menghapusnya
         | meninggalkan titipan atas nama orang yang tidak pernah memesan
         | apa pun, tanpa satu pun jalan menjawab "uang ini dari siapa" —
         | dan pembatalan pelimpahannya ikut mati karena baris asalnya
         | hilang.
         */
        if ($saldo->dilimpahkan) {
            return response()->json([
                'pesan' => 'Titipan ini sudah dilimpahkan '
                    .RincianBiaya::rupiah((int) $saldo->dilimpahkan_nominal)
                    .' ke '.($saldo->dilimpahkan_ke_nama ?: $saldo->dilimpahkan_ke)
                    .', jadi tidak bisa dihapus. Batalkan dulu pelimpahannya '
                    .'dari baris penerimanya.',
            ], 422);
        }

        $this->catat($request, 'hapus titipan saldo', [
            'kode' => $saldo->asal_kode,
            'nominal' => $saldo->nominal,
            'untuk' => $saldo->whatsapp,
        ]);

        $saldo->delete();

        return response()->json(['pesan' => 'Titipan dihapus.']);
    }

    /** @return array<string, mixed> */
    private function baris(SaldoPelanggan $satu): array
    {
        return [
            'id' => (int) $satu->id,
            'whatsapp' => $satu->whatsapp,
            'nama' => $satu->nama,
            'nominal' => (int) $satu->nominal,
            'nominal_teks' => RincianBiaya::rupiah((int) $satu->nominal),
            'asal_kode' => $satu->asal_kode,
            'alasan' => $satu->alasan,
            'minta_kembali' => (bool) $satu->minta_kembali,
            'terpakai' => $satu->terpakai,
            'terpakai_kode' => $satu->terpakai_kode,
            'terpakai_pada' => $satu->terpakai_pada?->toIso8601String(),
            'dikembalikan' => $satu->dikembalikan,
            'dikembalikan_pada' => $satu->dikembalikan_pada?->toIso8601String(),
            'dikembalikan_nominal' => $satu->dikembalikan_nominal === null
                ? null
                : (int) $satu->dikembalikan_nominal,
            'dikembalikan_nominal_teks' => $satu->dikembalikan_nominal === null
                ? null
                : RincianBiaya::rupiah((int) $satu->dikembalikan_nominal),
            'dikembalikan_cara' => $satu->dikembalikan_cara,
            'dikembalikan_ke' => $satu->dikembalikan_ke,
            'dikembalikan_oleh' => $satu->dikembalikan_oleh,
            'dilimpahkan' => $satu->dilimpahkan,
            'dilimpahkan_pada' => $satu->dilimpahkan_pada?->toIso8601String(),
            'dilimpahkan_nominal' => $satu->dilimpahkan_nominal === null
                ? null
                : (int) $satu->dilimpahkan_nominal,
            'dilimpahkan_nominal_teks' => $satu->dilimpahkan_nominal === null
                ? null
                : RincianBiaya::rupiah((int) $satu->dilimpahkan_nominal),
            'dilimpahkan_ke' => $satu->dilimpahkan_ke,
            'dilimpahkan_ke_nama' => $satu->dilimpahkan_ke_nama,
            'dilimpahkan_bukti' => $satu->dilimpahkan_bukti,
            'dilimpahkan_oleh' => $satu->dilimpahkan_oleh,

            /*
             | Sisi PENERIMA, dikirim pada baris yang LAHIR dari pelimpahan.
             |
             | Tanpa ini layar cuma bisa bilang "Biwi punya titipan
             | Rp 1.750.000" dan tidak bisa menjawab "dari mana" — padahal
             | itu pertanyaan pertama yang diajukan siapa pun yang melihat
             | titipan atas nama orang yang tidak pernah memesan apa pun.
             */
            'dari_limpahan' => $satu->dari_limpahan,
            'limpahan_dari' => $satu->limpahan_dari,
            'limpahan_dari_nama' => $satu->limpahan_dari_nama,
            'limpahan_dari_id' => $satu->limpahan_dari_id === null ? null : (int) $satu->limpahan_dari_id,

            // Satu kata untuk layar, supaya tiap layar tidak menyimpulkan
            // sendiri dari empat kolom lalu menyimpulkannya berbeda-beda.
            'keadaan' => match (true) {
                $satu->terpakai => 'terpakai',
                $satu->dikembalikan => 'dikembalikan',
                $satu->dilimpahkan => 'dilimpahkan',
                default => 'tersedia',
            },
            'umur_hari' => $satu->umur_hari,
            'mengendap' => $satu->umur_hari !== null
                && $satu->umur_hari >= (int) config('orcha.titipan.mengendap_hari', 90),
            'dicatat_oleh' => $satu->dicatat_oleh,
            'dibuat_pada' => $satu->created_at?->toIso8601String(),
        ];
    }
}
