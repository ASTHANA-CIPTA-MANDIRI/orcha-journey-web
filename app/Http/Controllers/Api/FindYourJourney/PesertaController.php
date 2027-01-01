<?php

namespace App\Http\Controllers\Api\FindYourJourney;

use App\Http\Controllers\Api\ApiController;
use App\Models\FindYourJourney\Peserta;
use App\Models\FindYourJourney\TindakLanjutFyj;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Support\FindYourJourney\HasilTelepon;
use App\Support\FindYourJourney\KirimVoucherFyj;
use App\Support\FindYourJourney\KuisFindYourJourney;
use App\Support\FindYourJourney\PaketUntukProspek;
use App\Support\FindYourJourney\VoucherFyj;
use App\Support\NomorTelepon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Peserta kuis "Find Your Journey".
 *
 * `simpan()` adalah SATU-SATUNYA jalur yang terbuka untuk umum di API ini —
 * halamannya statis, tanpa sesi dan tanpa token CSRF, jadi tidak bisa lewat
 * jalur berkunci seperti jalur admin lainnya. Karena itu ia dijaga sendiri:
 * dibatasi laju per IP di berkas rute, divalidasi ketat di sini, dan yang
 * disimpan HANYA kolom yang dikenal.
 */
class PesertaController extends ApiController
{
    /** Terbuka untuk umum — dipanggil halaman statis Find Your Journey. */
    public function simpan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'voucher' => ['required', 'string', 'max:24', 'regex:/^ORCHA-[A-Z0-9]{3,16}$/'],
            'nama' => ['required', 'string', 'max:120'],
            'wa' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'instansi' => ['nullable', 'string', 'max:150'],
            'jabatan' => ['nullable', 'string', 'max:120'],
            'minat' => ['nullable', 'array', 'max:12'],
            'minat.*' => ['string', 'max:60'],
            'rencana' => ['nullable', 'string', 'max:40'],
            'gathering' => ['nullable', 'string', 'max:40'],
            'tipe' => ['nullable', 'string', 'max:40'],
            'jawaban' => ['nullable', 'string', 'max:20'],

            /*
             | Destinasi akhir dan tempat pilihannya. Panjangnya mengikuti
             | kolomnya (80/120) supaya kiriman yang kepanjangan ditolak di
             | sini dengan pesan yang jelas, bukan terpotong diam-diam oleh
             | basis data — nama tempat yang terpotong lebih menyesatkan
             | daripada kolom kosong saat staf menelepon.
             */
            'wilayah' => ['nullable', 'string', 'max:80'],
            'tempat' => ['nullable', 'string', 'max:120'],

            /*
             | Singgahan di peta dan dua alternatif destinasinya.
             |
             | Batas jumlahnya longgar DENGAN SENGAJA (8 dan 4, sementara
             | kuisnya mengirim 5 dan 2): halaman kuis boleh menambah satu
             | singgahan tanpa menunggu server ikut diperbarui, dan selama
             | itu data tetap masuk utuh. Yang ketat panjang tiap namanya,
             | karena di situlah kiriman yang asal bisa membengkakkan baris.
             */
            'rute' => ['nullable', 'array', 'max:8'],
            'rute.*' => ['string', 'max:80'],
            'alternatif' => ['nullable', 'array', 'max:4'],
            'alternatif.*' => ['string', 'max:80'],
            'diisi_pada' => ['nullable', 'date'],
        ]);

        /*
         | updateOrCreate, bukan create.
         |
         | Halaman menyimpan kiriman yang gagal ke antrean di peramban dan
         | mencobanya lagi nanti. Tanpa ini, satu peserta yang jaringannya
         | sempat putus akan masuk dua kali — dan jumlah peserta di laporan
         | menggelembung tanpa ada yang menyadarinya.
         |
         | Kode voucher dibuat di peramban dan sudah dipakai sebagai
         | identitas peserta di layar hasil, jadi ia kunci alaminya.
         */
        $ada = Peserta::where('voucher', $data['voucher'])->first();

        /*
         | VOUCHER YANG SUDAH ADA HANYA BOLEH DITIMPA OLEH ORANG YANG SAMA.
         |
         | Cacat nyata, dibuktikan dengan transaksi yang di-rollback: endpoint
         | ini TERBUKA UNTUK UMUM — halamannya statis, tanpa sesi dan tanpa
         | token CSRF — dan updateOrCreate berkunci voucher saja berarti siapa
         | pun yang menebak satu kode bisa menulis ulang nama, nomor, dan
         | surel pemiliknya. Balasannya pun memberi tahu kapan tebakannya
         | kena: 201 untuk baris baru, 200 untuk yang ditimpa.
         |
         | Kodenya 5 huruf dari abjad 32 = ±33,5 juta kemungkinan, dan
         | pembatas lajunya 30 per menit per IP = 43.200 tebakan sehari.
         | Dengan puluhan peserta peluangnya kecil; dengan beberapa ribu
         | sesudah beberapa pameran, satu tebakan kena tiap beberapa hari —
         | dan tiap tebakan yang kena MENGHAPUS satu prospek tanpa jejak.
         |
         | Yang dibandingkan nomor WhatsApp-nya, karena kiriman ulang yang sah
         | selalu membawa data yang sama: halaman menyimpan kiriman gagal ke
         | antrean di peramban dan mencobanya lagi apa adanya. Jadi
         | idempotensinya utuh, dan yang tertutup cuma penimpaan oleh orang
         | lain.
         |
         | 409, bukan 422: ini bukan kiriman yang bentuknya salah melainkan
         | kode yang sudah dimiliki orang lain.
         */
        if ($ada && NomorTelepon::angka($ada->wa) !== NomorTelepon::angka($data['wa'])) {
            return response()->json([
                'ok' => false,
                'pesan' => 'Kode voucher ini sudah terpakai peserta lain. Muat ulang halaman untuk mendapat kode baru.',
            ], 409);
        }

        $peserta = Peserta::updateOrCreate(
            ['voucher' => $data['voucher']],
            $data + ['ip' => $request->ip()]
        );

        /*
         | Vouchernya dikirimkan ke surel peserta, sekali, saat barisnya baru
         | dibuat.
         |
         | Selama ini surelnya dikumpulkan lalu didiamkan: satu-satunya
         | pegangan peserta atas kodenya adalah FOTO LAYAR yang diambilnya di
         | booth — dan foto itu hilang bersama ratusan foto lain di galerinya.
         | Yang datang menagih potongan tanpa bisa menyebut kodenya tidak bisa
         | dilayani siapa pun.
         |
         | Hanya saat `wasRecentlyCreated`: kiriman ulang dari antrean peramban
         | tidak boleh mengirim surat kedua.
         */
        if ($peserta->wasRecentlyCreated) {
            KirimVoucherFyj::kirim($peserta);
        }

        return response()->json([
            'ok' => true,
            'voucher' => $peserta->voucher,
        ], $peserta->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Satu peserta, lengkap dengan jawaban kuisnya yang sudah bisa dibaca.
     *
     * Dikunci VOUCHER, bukan id. Voucher itulah yang ada di tangan peserta dan
     * di layar hasil yang difotonya, jadi ia satu-satunya penanda yang bisa
     * dibacakan lewat telepon — dan ia sudah unik di basis data karena
     * simpan() memakainya sebagai kunci alami. Id baris tidak pernah terlihat
     * siapa pun di luar sini.
     *
     * Yang membedakan jawaban dari daftar: `jawaban_rinci`. Daftar mengirim
     * "EFKTE" karena itu yang tersimpan; layar rinci menerjemahkannya jadi
     * pertanyaan dan jawaban yang sungguh dipilih, dibaca dari halaman kuisnya
     * sendiri supaya tidak pernah ada dua versi pertanyaan yang berbeda.
     *
     * `ip` TIDAK ikut. Ia dicatat untuk menelusuri penyalahgunaan pembatas
     * laju, bukan untuk dibaca staf penjualan, dan tidak ada satu pun
     * pekerjaan di layar admin yang membutuhkannya.
     */
    public function tampil(string $voucher, KuisFindYourJourney $kuis): JsonResponse
    {
        $peserta = Peserta::where('voucher', $voucher)->firstOrFail();

        return response()->json([
            'data' => $this->baris($peserta) + [
                'jawaban_rinci' => $kuis->rinci($peserta->jawaban),

                /*
                 | Paket yang cocok dengan destinasi pilihannya, lengkap
                 | dengan keberangkatan terdekat. Alasannya di
                 | PaketUntukProspek: tanpa ini staf yang menelepon memegang
                 | destinasi impian prospeknya dan tidak punya satu pun
                 | tawaran di tangan.
                 */
                'paket_cocok' => PaketUntukProspek::untuk($peserta),

                /*
                 | Orang yang sama mengisi lebih dari sekali — di pameran
                 | berikutnya, atau karena mengulang kuisnya di booth yang
                 | sama. Tiap kali menghasilkan voucher baru, jadi tanpa ini
                 | satu orang terbaca sebagai beberapa prospek dan ditelepon
                 | beberapa kali oleh orang yang berbeda.
                 */
                'pengisian_lain' => $this->pengisianLain($peserta),

                // Pesanan yang pernah dibuat nomor ini — jawaban atas
                // "orang ini sudah pernah berangkat dengan kami atau belum",
                // yang mengubah seluruh nada teleponnya.
                'pesanan' => $this->pesanan($peserta),

                /*
                 | NILAI DAN TENGGAT VOUCHERNYA.
                 |
                 | Selama ini layar rinci cuma tahu vouchernya "masih bisa
                 | dipakai" — tanpa berapa rupiah dan tanpa sampai kapan,
                 | padahal keduanya sudah dihitung di sini dan sudah dikirim
                 | ke dua tempat lain (daftar peserta dan pemeriksa voucher
                 | di borang pendaftaran).
                 |
                 | Akibatnya dua, keduanya soal uang: staf menjanjikan
                 | "ada potongan untuk Bapak" padahal nominalnya belum
                 | ditetapkan pemilik (masih Rp 0, dan nol di sini berarti
                 | BELUM DISETEL, bukan nol rupiah), dan ia tidak bisa
                 | menyebut tenggatnya kepada orang yang vouchernya tinggal
                 | tiga hari.
                 */
                'voucher_potongan' => VoucherFyj::potongan(),
                'voucher_bernilai' => VoucherFyj::bernilai(),
                'voucher_aktif' => (bool) config('orcha.voucher_fyj.aktif', true),
                'voucher_berlaku_sampai' => $peserta->voucher_berlaku_sampai,
                'voucher_sisa_hari' => $peserta->voucher_sisa_hari,

                /*
                 | Riwayat panggilan, terbaru dulu.
                 |
                 | Dikirim PENUH, tidak dipotong: satu prospek pameran
                 | ditelepon paling banyak beberapa kali, dan memotongnya
                 | berarti menyembunyikan panggilan pertama — justru yang
                 | menjelaskan kenapa nadanya begitu pada panggilan terakhir.
                 */
                'tindak_lanjut' => $peserta->tindakLanjut()->get()->map(fn (TindakLanjutFyj $t) => [
                    'id' => $t->id,
                    'hasil' => $t->hasil,
                    'hasil_label' => $t->hasil_label,
                    'catatan' => $t->catatan,
                    'hubungi_lagi_pada' => optional($t->hubungi_lagi_pada)->toDateString(),
                    'oleh' => $t->oleh,
                    'pada' => $t->created_at?->toIso8601String(),
                ])->all(),

                // Daftar hasil yang boleh dipilih — supaya lemon tidak
                // mengetik ulang daftarnya dan tidak bercabang darinya.
                'hasil_pilihan' => collect(HasilTelepon::daftar())
                    ->map(fn (array $r, string $k) => [
                        'kunci' => $k,
                        'label' => $r['label'],
                        'warna' => $r['warna'],
                        'ikon' => $r['ikon'],
                        'butuh_tanggal' => HasilTelepon::butuhTanggal($k),
                    ])
                    ->values()
                    ->all(),
            ],
        ]);
    }

    /** Daftar peserta untuk dashboard admin di lemon (jalur berkunci). */
    public function index(Request $request): JsonResponse
    {
        $daftar = Peserta::query()
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('nama', 'like', "%{$cari}%")
                    ->orWhere('wa', 'like', "%{$cari}%")
                    ->orWhere('email', 'like', "%{$cari}%")
                    ->orWhere('instansi', 'like', "%{$cari}%")
                    ->orWhere('voucher', 'like', "%{$cari}%")
            ))
            ->when($request->string('gathering')->toString(), fn ($q, $g) => $q->where('gathering', $g))
            ->when($request->string('tipe')->toString(), fn ($q, $t) => $q->where('tipe', $t))
            /*
             | SARINGAN RENCANA — hilang sejak awal, dan hilangnya DIAM.
             |
             | Layar lemon sudah lama punya pemilih "Rencana trip" dan sudah
             | lama mengirimkan `rencana=…`; di sini parameter itu tidak
             | pernah dibaca, jadi daftarnya kembali utuh. Terukur: 78 baris
             | dengan saringan, 78 baris tanpa saringan, sementara
             | `gathering=Tidak` benar memotongnya jadi 0.
             |
             | Yang rugi bukan kerapian. Orang memilih "< 3 bulan", melihat
             | SELURUH daftar, dan tidak ada apa pun di layar yang memberi
             | tahu saringannya tidak berlaku — lalu ia menelepon menurut
             | urutan daftar yang dikiranya sudah diprioritaskan.
             */
            ->when($request->string('rencana')->toString(), fn ($q, $r) => $q->where('rencana', $r))

            // Satu pameran = satu rentang tanggal. Tanpa ini "peserta pameran
            // 12–14 Des" tidak bisa dijawab, padahal itulah satuan kerjanya.
            ->diisiAntara($request->string('dari')->toString() ?: null, $request->string('sampai')->toString() ?: null)

            ->when($request->boolean('belum_dihubungi'), fn ($q) => $q->belumDihubungi())
            ->when($request->boolean('jadi_pesanan'), fn ($q) => $q->jadiPesanan())

            /*
             | Hasil telepon terakhir.
             |
             | Disaring apa adanya, TANPA memeriksa dulu kuncinya dikenal atau
             | tidak — dan itu disengaja. Memeriksanya lebih dulu berarti
             | kunci asing melewati saringan sepenuhnya lalu memulangkan
             | daftar PENUH: persis cacat `rencana` yang diperbaiki putaran
             | lalu, di mana staf menelepon menurut urutan yang dikiranya
             | sudah diprioritaskan. Kunci yang tidak ada tidak cocok dengan
             | baris mana pun, jadi daftarnya kosong — dan daftar kosong
             | terbaca sebagai "saringannya salah", bukan sebagai "tidak ada
             | saringan".
             */
            ->when($request->string('hasil')->toString(), fn ($q, $h) => $q->where('hasil', $h))

            // "Yang sudah bilang tidak berminat JANGAN ditelepon lagi."
            ->when($request->boolean('belum_selesai'), fn ($q) => $q->where(
                fn ($sub) => $sub->whereNull('hasil')->orWhereNotIn('hasil', HasilTelepon::selesai())
            ))

            // Janji menelepon lagi yang jatuh tempo hari ini atau terlewat.
            ->when($request->boolean('perlu_dihubungi_lagi'), fn ($q) => $q->perluDihubungiLagi())
            ->latest('id')
            ->paginate($this->perHalaman($request));

        /*
         | Memakai halamanDipeta(), BUKAN $daftar->toArray().
         |
         | Bentuk meta paginasi ditulis sekali di ApiController dan dibaca
         | penomoran halaman di lemon apa adanya. Bentuk bawaan Laravel
         | memakai nama lain (current_page, last_page), jadi tombol halamannya
         | diam-diam berhenti bekerja — tanpa galat apa pun, dan admin hanya
         | melihat halaman pertama selamanya.
         |
         | Dua angka tambahan di bawah adalah yang paling dicari staf sesudah
         | pameran, dan keduanya TIDAK ikut tersaring: yang dipakai menilai
         | hasil pameran keseluruhannya, bukan halaman yang sedang dilihat.
         */
        return $this->halamanDipeta(
            $daftar,
            fn () => $daftar->getCollection()->map(fn (Peserta $p) => $this->baris($p))->all(),
            [
                'total_peserta' => Peserta::count(),
                'prospek_gathering' => Peserta::where('gathering', 'Ya, sedang direncanakan')->count(),
                'trip_dekat' => Peserta::where('rencana', '< 3 bulan')->count(),

                /*
                 | Dua angka yang menjawab pertanyaan paling mahal: berapa
                 | yang belum disentuh siapa pun, dan berapa yang akhirnya
                 | memesan. Yang kedua satu-satunya angka yang menilai apakah
                 | boothnya layak diulang — dan sampai hari ini tidak ada
                 | satu pun cara menghitungnya.
                 */
                'belum_dihubungi' => Peserta::belumDihubungi()->count(),
                'jadi_pesanan' => Peserta::jadiPesanan()->count(),

                // Keadaan voucher: dipakai berapa, dan nilainya sudah
                // ditetapkan atau belum. Nol yang berarti "belum ditetapkan"
                // harus bisa dibedakan dari nol rupiah.
                'voucher_dipakai' => Peserta::whereNotNull('voucher_dipakai_pada')->count(),
                'voucher_potongan' => VoucherFyj::potongan(),
                'voucher_aktif' => (bool) config('orcha.voucher_fyj.aktif', true),

                // Yang dijanjikan ditelepon lagi dan harinya sudah tiba.
                // Angka ini yang menentukan pekerjaan HARI INI; dua angka di
                // atas menilai pamerannya secara keseluruhan.
                'perlu_dihubungi_lagi' => Peserta::perluDihubungiLagi()->count(),
                'sudah_selesai' => Peserta::sudahSelesai()->count(),
            ],
        );
    }

    /**
     * Bentuk satu peserta, dipakai daftar MAUPUN layar rinci.
     *
     * Satu tempat, karena dua salinan akan bercabang: kolom yang ditambahkan
     * ke daftar tidak ikut ke layar rinci, dan admin melihat data yang lebih
     * sedikit justru di layar yang namanya "rinci".
     *
     * @return array<string, mixed>
     */
    private function baris(Peserta $p): array
    {
        return [
            'id' => $p->id,
            'voucher' => $p->voucher,
            'nama' => $p->nama,
            'wa' => $p->wa,
            'email' => $p->email,
            'instansi' => $p->instansi,
            'jabatan' => $p->jabatan,
            'minat' => $p->minat ?? [],
            'minat_teks' => $p->minat_teks,
            'rencana' => $p->rencana,
            'gathering' => $p->gathering,
            'tipe' => $p->tipe,
            'jawaban' => $p->jawaban,
            'wilayah' => $p->wilayah,
            'tempat' => $p->tempat,
            'rute' => $p->rute ?? [],
            'alternatif' => $p->alternatif ?? [],
            'diisi_pada' => optional($p->diisi_pada)->toIso8601String(),
            'dibuat_pada' => $p->created_at?->toIso8601String(),

            // ===== Tindak lanjut =====
            'dihubungi_pada' => optional($p->dihubungi_pada)->toIso8601String(),
            'dihubungi_oleh' => $p->dihubungi_oleh,
            'catatan' => $p->catatan,

            /*
             | Hasil telepon TERAKHIR, plus labelnya.
             |
             | Labelnya ikut dikirim, bukan diterjemahkan di lemon: kunci
             | mentahnya ('tidak_berminat') pernah bocor ke layar di fitur
             | lain di repo ini, dan yang membacanya menyangka datanya rusak.
             | Satu daftar, satu terjemahan, di sisi yang memiliki datanya.
             */
            'hasil' => $p->hasil,
            'hasil_label' => $p->hasil_label,
            'hubungi_lagi_pada' => optional($p->hubungi_lagi_pada)->toDateString(),

            // Berapa kali orang ini sudah ditelepon. Satu angka, dan ia
            // mengubah keputusan: yang sudah tiga kali tidak diangkat tidak
            // pantas ditelepon keempat kalinya tanpa ganti cara.
            'tindak_lanjut_jumlah' => $p->tindakLanjut()->count(),

            // ===== Voucher =====
            'voucher_dipakai_pada' => optional($p->voucher_dipakai_pada)->toIso8601String(),
            'voucher_kode_pendaftaran' => $p->voucher_kode_pendaftaran,
            'voucher_berlaku' => $p->voucher_berlaku,
            'voucher_sebab' => $p->voucher_sebab,

            // ===== Jadi pesanan =====
            'pesanan_pada' => optional($p->pesanan_pada)->toIso8601String(),
            'pesanan_kode' => $p->pesanan_kode,
        ];
    }

    /**
     * Mencatat bahwa orangnya sudah ditelepon — atau membatalkannya.
     *
     * Bentuknya SAKLAR, bukan tombol sekali jalan: yang paling sering
     * terjadi sesudah salah tekan adalah ingin membatalkannya, dan tanpa
     * jalan pulang orang itu akan meninggalkan tanda yang salah daripada
     * memanggil admin basis data.
     *
     * Namanya diambil dari kepala X-Orcha-Admin yang sudah dikirim lemon di
     * setiap permintaan berkunci — bukan dari badan permintaan. Nama yang
     * dikirim pemanggil adalah nama yang bisa dikarang pemanggil, dan kolom
     * "siapa yang menelepon" yang bisa dikarang tidak menjawab apa pun.
     */
    public function dihubungi(string $voucher, Request $request): JsonResponse
    {
        $peserta = Peserta::where('voucher', $voucher)->firstOrFail();

        $nyala = $request->boolean('nyala', true);

        $peserta->forceFill([
            'dihubungi_pada' => $nyala ? now() : null,
            'dihubungi_oleh' => $nyala ? ($request->header('X-Orcha-Admin') ?: null) : null,
        ])->save();

        return response()->json(['data' => $this->baris($peserta->fresh())]);
    }

    /**
     * Catatan bebas tentang prospek ini.
     *
     * Kosong BOLEH, dan itu bukan kelalaian: menghapus catatan yang sudah
     * tidak berlaku adalah pekerjaan yang sah, dan memaksa isinya terisi
     * membuat orang mengetik titik.
     */
    public function catatan(string $voucher, Request $request): JsonResponse
    {
        $peserta = Peserta::where('voucher', $voucher)->firstOrFail();

        $data = $request->validate([
            'catatan' => ['nullable', 'string', 'max:2000'],
        ]);

        $peserta->update(['catatan' => blank($data['catatan'] ?? null) ? null : $data['catatan']]);

        return response()->json(['data' => $this->baris($peserta->fresh())]);
    }

    /**
     * Mencatat SATU panggilan ke prospek ini.
     *
     * Menambah baris riwayat, lalu mencerminkannya ke kolom lama supaya
     * daftar peserta dan saringan "belum dihubungi" tetap menjawab hal yang
     * sama. Kolom lama TIDAK dipensiunkan di putaran ini — lihat catatan di
     * kepala migrasi 2027_01_02_090000.
     *
     * Tanggal "hubungi lagi" WAJIB ketika hasilnya "minta dihubungi lagi",
     * dan itu bukan kerewelan borang: hasil itu tanpa tanggalnya adalah
     * janji yang tidak pernah muncul lagi di mana pun. Sebaliknya ia DIABAIKAN
     * untuk hasil yang menutup urusan — tanggal menelepon ulang pada orang
     * yang sudah bilang tidak berminat akan memanggilnya kembali ke daftar
     * telepon, tepat yang dihindari dengan mencatat hasilnya.
     */
    public function tindakLanjut(string $voucher, Request $request): JsonResponse
    {
        $peserta = Peserta::where('voucher', $voucher)->firstOrFail();

        $data = $request->validate([
            'hasil' => ['required', 'string', Rule::in(HasilTelepon::kunci())],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'hubungi_lagi_pada' => [
                Rule::requiredIf(fn () => HasilTelepon::butuhTanggal($request->string('hasil')->toString())),
                'nullable',
                'date',
            ],
        ], [], [
            'hasil' => 'hasil telepon',
            'hubungi_lagi_pada' => 'tanggal hubungi lagi',
        ]);

        $hasil = $data['hasil'];
        $lagi = in_array($hasil, HasilTelepon::selesai(), true)
            ? null
            : ($data['hubungi_lagi_pada'] ?? null);

        $oleh = $request->header('X-Orcha-Admin') ?: null;

        $baris = new TindakLanjutFyj([
            'hasil' => $hasil,
            'catatan' => blank($data['catatan'] ?? null) ? null : $data['catatan'],
            'hubungi_lagi_pada' => $lagi,
            'oleh' => $oleh,
        ]);

        $peserta->tindakLanjut()->save($baris);

        /*
         | Cerminnya ditulis dengan forceFill: `hasil` dan `hubungi_lagi_pada`
         | sengaja TIDAK fillable, dengan alasan yang sama seperti kolom
         | voucher — yang mengisinya mesin, bukan kiriman.
         |
         | `dihubungi_pada` hanya diisi kalau MASIH KOSONG: ia menjawab "kapan
         | pertama kali orang ini dihubungi", dan menimpanya tiap panggilan
         | menghapus jawaban itu — persis cacat yang fitur ini dibuat untuk
         | menghentikan. Panggilan terakhir sudah tercatat di riwayatnya.
         */
        $peserta->forceFill([
            'dihubungi_pada' => $peserta->dihubungi_pada ?? now(),
            'dihubungi_oleh' => $peserta->dihubungi_oleh ?: $oleh,
            'hasil' => $hasil,
            'hubungi_lagi_pada' => $lagi,
        ])->save();

        return response()->json(['data' => $this->baris($peserta->fresh())], 201);
    }

    /**
     * Memeriksa satu kode voucher, tanpa memakainya.
     *
     * Dipakai layar pendaftaran di lemon supaya staf bisa menjawab "kodenya
     * berlaku atau tidak" SEBELUM mengisi borang sampai habis. Kode yang
     * baru ditolak di langkah terakhir berarti borang yang sudah diisi penuh
     * harus diulang — dan yang mengulang di depan pelanggan yang menunggu
     * biasanya memilih melewatkan potongannya saja.
     */
    public function voucher(string $kode): JsonResponse
    {
        $periksa = VoucherFyj::periksa($kode);

        return response()->json(['data' => [
            'sah' => $periksa['sah'],
            'sebab' => $periksa['sebab'],
            'potongan' => VoucherFyj::potongan(),
            'bernilai' => VoucherFyj::bernilai(),
            'peserta' => $periksa['peserta'] ? [
                'voucher' => $periksa['peserta']->voucher,
                'nama' => $periksa['peserta']->nama,
                'wa' => $periksa['peserta']->wa,
                'email' => $periksa['peserta']->email,
            ] : null,
        ]]);
    }

    /**
     * Pengisian LAIN oleh nomor yang sama, terbaru lebih dulu.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pengisianLain(Peserta $peserta): array
    {
        if (blank($peserta->wa)) {
            return [];
        }

        return Peserta::where('wa', $peserta->wa)
            ->whereKeyNot($peserta->getKey())
            ->latest('id')
            ->limit(10)
            ->get(['voucher', 'tipe', 'wilayah', 'diisi_pada', 'created_at'])
            ->map(fn (Peserta $p) => [
                'voucher' => $p->voucher,
                'tipe' => $p->tipe,
                'wilayah' => $p->wilayah,
                'diisi_pada' => optional($p->diisi_pada ?? $p->created_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Pesanan yang pernah dibuat nomor ini.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pesanan(Peserta $peserta): array
    {
        if (blank($peserta->wa)) {
            return [];
        }

        return PendaftaranOpenTrip::where('whatsapp', NomorTelepon::angka($peserta->wa))
            ->latest('id')
            ->limit(10)
            ->get(['kode', 'nama_paket', 'tanggal_berangkat', 'status', 'created_at'])
            ->map(fn (PendaftaranOpenTrip $d) => [
                'kode' => $d->kode,
                'paket' => $d->nama_paket,
                'berangkat' => optional($d->tanggal_berangkat)->toDateString(),
                'status' => $d->status,
                'dibuat_pada' => $d->created_at?->toIso8601String(),
            ])
            ->all();
    }
}
