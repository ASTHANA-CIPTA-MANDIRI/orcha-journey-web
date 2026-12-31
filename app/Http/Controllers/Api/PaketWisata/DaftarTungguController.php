<?php

namespace App\Http\Controllers\Api\PaketWisata;

use App\Http\Controllers\Api\ApiController;
use App\Models\PaketWisata\DaftarTunggu;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Support\NomorTelepon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Peminat yang menunggu kursi terbuka.
 *
 * Sistem mengabari mereka sendiri saat kursi dilepas, tetapi admin tetap perlu
 * melihat daftarnya: untuk tahu seberapa besar permintaan yang tertahan pada
 * satu trip, dan untuk menghubungi yang tidak mencantumkan surel — nomor
 * WhatsApp yang wajib di formulir, bukan surelnya.
 */
class DaftarTungguController extends ApiController
{
    /**
     * Mencatat bahwa kursi satu rombongan DITAWARKAN kepada orang ini.
     *
     * Dipanggil sesaat sebelum admin membuka WhatsApp, bukan sesudahnya:
     * yang dicatat niatnya, dan niat itulah yang menahan admin kedua
     * menawarkan kursi yang sama ke orang lain. Kalau menunggu balasan dulu,
     * jendela bentroknya justru selebar waktu menunggu.
     *
     * Penahanannya TIDAK mengurangi kuota. Penahanan sungguhan menuntut kursi
     * dikurangi lalu dikembalikan, dan rantai itu putus setiap kali ada yang
     * lupa — kursi hilang tanpa ada yang memesannya. Yang disimpan di sini
     * janjinya, dan layar menandai yang sudah lewat.
     */
    public function tawarkan(DaftarTunggu $tunggu, Request $request): JsonResponse
    {
        $data = $request->validate([
            'keberangkatan_id' => 'required|integer|exists:tbl_paket_keberangkatan,id',
            'tahan_jam' => 'sometimes|integer|min:1|max:168',
        ], [], [
            'keberangkatan_id' => 'rombongan',
            'tahan_jam' => 'lama penahanan',
        ]);

        $tujuan = Keberangkatan::find($data['keberangkatan_id']);

        if (! $tujuan || (int) $tujuan->travel_package_id !== (int) $tunggu->travel_package_id) {
            return response()->json([
                'pesan' => 'Rombongan itu bukan milik paket yang ditunggu orang ini.',
            ], 422);
        }

        /*
         | Rombongan yang SUDAH BERANGKAT atau sudah ditutup ditolak.
         |
         | Penyaringnya selama ini cuma ada di sisi lemon
         | (OrchaDaftarTungguList::rombonganPaket menyaring aktif + tanggal
         | belum lewat), dan penyaring yang hanya hidup di layar bukan
         | penjaga: halaman yang dibiarkan terbuka semalam memuat daftar
         | tanggal kemarin, dan muatan Livewire bisa dikirim tanpa pernah
         | melewati layar mana pun. Hasilnya kursi ditahan pada bus yang sudah
         | jalan — kursi hantu yang menahan kursi hidup.
         */
        if (! $tujuan->aktif) {
            return response()->json([
                'pesan' => 'Rombongan itu sudah ditutup, jadi kursinya tidak bisa ditahan.',
            ], 422);
        }

        if ($tujuan->tanggal_berangkat && $tujuan->tanggal_berangkat->isBefore(today())) {
            return response()->json([
                'pesan' => 'Rombongan '.$tujuan->rentang_tanggal.' sudah berangkat.',
            ], 422);
        }

        /*
         | Kursinya harus CUKUP untuk rombongan orang ini.
         |
         | Pelepas kursi otomatis sudah membandingkannya sejak awal
         | (LepaskanKursiTertahan: "rombongan yang lebih besar daripada kursi
         | yang terbuka dilewati, bukan dikabari setengah") — jalur manual
         | tidak pernah. Jadi admin bisa menjanjikan enam kursi pada rombongan
         | yang sisanya dua, dan lembar pemilih di lemon bahkan MENULIS "sisa
         | 2" di sebelahnya tanpa seorang pun membandingkannya.
         |
         | Cacat yang ditahan di sini persis cacat yang membuat seluruh
         | pencatatan tawaran ini dibuat: orang datang ke titik jemput tanpa
         | kursi.
         */
        $sisa = $tujuan->sisa_kursi;

        if ($sisa !== null && $sisa < (int) $tunggu->jumlah_peserta) {
            return response()->json([
                'pesan' => 'Rombongan '.$tujuan->rentang_tanggal.' sisanya '.$sisa.' kursi, '
                    .'sedangkan '.$tunggu->nama.' butuh '.$tunggu->jumlah_peserta.'. '
                    .'Tawarkan tanggal lain, atau kurangi dulu jumlah pesertanya.',
            ], 422);
        }

        /*
         | Kursi yang SEDANG ditahan orang lain ditolak, dan nama penahannya
         | disebut.
         |
         | Inilah sebab seluruh pencatatan ini ada. Tanpa penjaga ini, dua
         | admin yang bekerja di jam yang sama menjanjikan kursi yang sama
         | kepada dua orang, dan yang kedua datang ke titik jemput tanpa
         | kursi.
         */
        $ditahanOrangLain = DaftarTunggu::where('keberangkatan_id', $tujuan->id)
            ->where('id', '!=', $tunggu->id)
            ->whereNotNull('ditawarkan_pada')
            ->where(fn ($q) => $q->whereNull('ditahan_sampai')->orWhere('ditahan_sampai', '>', now()))
            ->first();

        if ($ditahanOrangLain) {
            return response()->json([
                'pesan' => 'Kursi rombongan ini sedang ditahan untuk '.$ditahanOrangLain->nama
                    .($ditahanOrangLain->ditahan_sampai
                        ? ' sampai '.$ditahanOrangLain->ditahan_sampai->locale('id')->translatedFormat('d M, H:i').' WIB'
                        : '')
                    .'. Tunggu sampai lewat, atau batalkan tawaran itu dulu.',
            ], 422);
        }

        /*
         | Menahan kursi TIDAK lagi menandai "sudah dihubungi".
         |
         | Sampai 31 Des 2026 keduanya dipasang sekaligus di sini, dengan
         | alasan admin toh akan langsung membuka WhatsApp. Tetapi menahan
         | kursi dan menghubungi orangnya dua perbuatan terpisah dengan dua
         | tombol terpisah, dan yang menahan lalu belum sempat menelepon
         | melihat barisnya sudah hijau "Sudah dihubungi" — sementara penanda
         | di menu ikut turun. Orang yang benar-benar menunggu telepon hilang
         | dari hitungan, yang persis kebalikan dari gunanya penanda itu.
         |
         | Penandanya sekarang hanya dipasang dihubungi(), yang dipanggil
         | tombol WhatsApp — satu perbuatan, satu penanda.
         */
        $tunggu->update([
            'keberangkatan_id' => $tujuan->id,
            'ditawarkan_pada' => now(),
            'ditahan_sampai' => now()->addHours((int) ($data['tahan_jam'] ?? 6)),
        ]);

        $this->catat($request, 'tawarkan kursi ke daftar tunggu', [
            'kode' => $tujuan->rentang_tanggal,
            'nama' => $tunggu->nama,
            'ditahan_sampai' => $tunggu->ditahan_sampai?->toDateTimeString(),
        ]);

        return response()->json([
            'pesan' => 'Kursi '.$tujuan->rentang_tanggal.' ditahan untuk '.$tunggu->nama
                .' sampai '.$tunggu->ditahan_sampai->locale('id')->translatedFormat('d M, H:i').' WIB.',
        ]);
    }

    /** Melepas tawaran supaya kursinya boleh ditawarkan ke orang berikutnya. */
    public function lepasTawaran(DaftarTunggu $tunggu, Request $request): JsonResponse
    {
        $tunggu->update([
            'keberangkatan_id' => null,
            'ditawarkan_pada' => null,
            'ditahan_sampai' => null,
        ]);

        $this->catat($request, 'lepas tawaran kursi', ['nama' => $tunggu->nama]);

        return response()->json(['pesan' => 'Tawaran dilepas. Kursinya boleh ditawarkan ke yang lain.']);
    }

    public function index(Request $request): JsonResponse
    {
        $daftar = DaftarTunggu::query()
            ->with(['paket:id,name,uuid', 'keberangkatan', 'diminati'])
            ->when($request->integer('paket_id'), fn ($q, $id) => $q->where('travel_package_id', $id))
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($w) => $w->where('nama', 'like', "%{$cari}%")
                    ->orWhere('whatsapp', 'like', "%{$cari}%")
                    // Catatannya ikut tercari. Yang ditulis di sana justru
                    // kata yang diingat admin ("minta Februari"), bukan nama
                    // yang sudah ia lupa ejaannya.
                    ->orWhere('catatan', 'like', "%{$cari}%")
            ))
            /*
             | Penyaring "yang menuntut telepon".
             |
             | Angkanya sudah lama tampil di layar admin, tetapi tidak bisa
             | ditekan — angka yang menyebut pekerjaan tanpa mengantar ke
             | pekerjaannya. Menyaringnya di sisi lemon tidak bisa: daftarnya
             | berhalaman, dan menyaring satu halaman membuat jumlahnya
             | berbohong.
             */
            ->when($request->boolean('perlu_dihubungi'), fn ($q) => $q->perluDihubungi())
            /*
             | Yang BELUM dikabari didahulukan, lalu yang paling lama menunggu.
             |
             | Urutan ini yang dipakai admin bekerja: yang di atas adalah orang
             | yang masih menunggu jawaban, bukan yang sudah selesai diurus.
             */
            ->orderByRaw('dikabari_pada IS NOT NULL')
            ->orderBy('created_at')
            ->paginate($this->perHalaman($request));

        /*
         | Metanya dirakit pembungkus bersama, bukan ditulis ulang di sini.
         |
         | Sebelumnya keempat kuncinya disalin tangan — persis yang dilarang
         | komentar di halamanDipeta(). Penomoran halaman di lemon membaca meta
         | itu apa adanya, jadi selisih sekecil apa pun antara dua bentuk
         | langsung terasa di layar admin, dan tidak ada galat yang
         | menunjukkannya.
         */
        /*
         | Nomor antrean per TRIP: "ke-3 dari 12 yang menunggu Bromo".
         |
         | Tidak bisa dihitung di lemon. Daftarnya berhalaman dan bisa
         | disaring, jadi nomor urut baris di layar menjawab "yang keberapa di
         | halaman ini" — pertanyaan yang tidak pernah ditanyakan siapa pun.
         | Yang ditanyakan orang yang menelepon justru "saya nomor berapa", dan
         | jawabannya harus sama berapa pun halaman yang sedang dibuka.
         |
         | Satu kueri untuk seluruh paket yang muncul di halaman ini, bukan
         | satu kueri per baris.
         */
        $paketDiHalaman = collect($daftar->items())->pluck('travel_package_id')->filter()->unique();

        $urutan = DaftarTunggu::query()
            ->whereIn('travel_package_id', $paketDiHalaman)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'travel_package_id'])
            ->groupBy('travel_package_id')
            ->map(fn ($baris) => $baris->pluck('id')->values()->all());

        return $this->halamanDipeta(
            $daftar,
            fn () => collect($daftar->items())->map(fn (DaftarTunggu $a) => [
                'id' => $a->id,
                'nama' => $a->nama,
                'whatsapp' => $a->whatsapp,
                'email' => $a->email,
                'jumlah_peserta' => $a->jumlah_peserta,
                'paket' => $a->paket?->name,
                'paket_id' => $a->travel_package_id,
                // Dipakai lemon untuk menautkan ke borang pendaftaran trip
                // ini — tanpa uuid-nya, "daftarkan orang ini" cuma bisa
                // mengantar ke daftar paket dan admin mencarinya lagi.
                'paket_uuid' => $a->paket?->uuid,
                'antrean_ke' => ($urutan[$a->travel_package_id] ?? null)
                    ? (array_search($a->id, $urutan[$a->travel_package_id], true) + 1)
                    : null,
                'antrean_dari' => count($urutan[$a->travel_package_id] ?? []) ?: null,
                'menunggu_sejak' => $a->created_at?->toIso8601String(),
                'dikabari_pada' => $a->dikabari_pada?->toIso8601String(),
                'dihubungi_pada' => $a->dihubungi_pada?->toIso8601String(),
                'dihubungi_oleh' => $a->dihubungi_oleh,
                'catatan' => $a->catatan,

                // Tanggal yang DIMINTA orangnya — bukan tawaran admin di
                // bawah. Kosong berarti "tanggal mana saja".
                'keberangkatan_diminati_id' => $a->keberangkatan_diminati_id,
                'diminati' => $a->diminati?->rentang_tanggal,

                /*
                 | Tawaran kursi: untuk rombongan mana, kapan, dan sampai
                 | kapan ditahan.
                 |
                 | keadaan_tawaran berisi satu dari tiga kata — belum,
                 | ditahan, lewat. Dihitung di sini, bukan di lemon: "sudah
                 | lewat atau belum" bergantung jam server, dan jam peramban
                 | admin tidak selalu sama.
                 */
                'keberangkatan_id' => $a->keberangkatan_id,
                'rombongan' => $a->keberangkatan?->rentang_tanggal,
                'ditawarkan_pada' => $a->ditawarkan_pada?->toIso8601String(),
                'ditahan_sampai' => $a->ditahan_sampai?->toIso8601String(),
                'keadaan_tawaran' => $a->keadaan_tawaran,
            ])->all(),
            [
                // Dipakai penyaring di layar admin.
                'paket' => TravelPackage::query()
                    ->whereIn('id', DaftarTunggu::select('travel_package_id'))
                    ->pluck('name', 'id'),

                /*
                 | Angka yang SAMA dengan penanda di bilah samping.
                 |
                 | Dikirim bersama daftarnya supaya layar bisa menyebut keduanya
                 | berdampingan. Tanpa itu admin melihat "1 menunggu kursi" di
                 | layar sementara penanda di menu kosong, dan menyimpulkan
                 | keduanya tidak sinkron — padahal keduanya menjawab pertanyaan
                 | yang berbeda.
                 |
                 | Dihitung dari SELURUH antrean, bukan dari baris yang sedang
                 | tampil: penomoran halaman dan saringan trip tidak boleh
                 | mengubah angka yang dibandingkan dengan penanda di menu.
                 */
                'perlu_dihubungi' => $this->perluDihubungi(),
            ],
        );
    }

    /**
     * Hitungan untuk penanda di bilah samping lemon.
     *
     * Yang dijadikan ANGKA penandanya adalah 'perlu_dihubungi': kursinya sudah
     * terbuka, orangnya tanpa surel, dan belum ada yang menghubunginya.
     *
     * Versi pertama menghitung yang BELUM dikabari dan tanpa surel — dan itu
     * salah orang. Selama kursinya belum terbuka tidak ada apa pun yang bisa
     * dikabarkan, jadi orang itu tidak menuntut perbuatan siapa pun. Yang
     * benar-benar menunggu telepon justru kebalikannya: kursinya SUDAH
     * terbuka, dan sistem tidak bisa menjangkaunya.
     *
     * Antrean yang panjang sendiri bukan pekerjaan — sistem mengabari mereka
     * sendiri begitu ada kursi. Penanda yang menghitung seluruhnya menyala
     * terus tanpa pernah bisa dinolkan, dan penanda yang tidak pernah padam
     * berhenti dibaca orang.
     */
    public function perhatian(): JsonResponse
    {
        return response()->json(['data' => [
            'perlu_dihubungi' => $this->perluDihubungi(),

            // Dua sisanya untuk judul tempel di menu: angka kecil tanpa
            // keterangan terbaca sebagai "cuma segini yang menunggu".
            'menunggu' => DaftarTunggu::query()->whereNull('dikabari_pada')->count(),
            'dikabari' => DaftarTunggu::query()->whereNotNull('dikabari_pada')->count(),
        ]]);
    }

    /**
     * Berapa yang menunggu ditelepon; nol bila kolomnya belum ada.
     *
     * Hitungan ini cuma mengisi sebuah lencana — tetapi karena ia dirakit di
     * dalam meta yang sama dengan daftarnya, kegagalannya menjatuhkan SELURUH
     * jawaban. Layar Daftar Tunggu mati total dengan kode 500 padahal daftar
     * pesertanya sendiri baik-baik saja; yang gagal cuma angka di pojok.
     *
     * Itu terjadi sungguhan: migrasi dihubungi_pada belum jalan di sebuah
     * lingkungan, dan admin melihat halaman galat alih-alih antreannya.
     *
     * Yang dijaga di sini bukan migrasinya — itu tetap harus dijalankan supaya
     * fiturnya berguna. Yang dijaga: hiasan tidak boleh menjatuhkan isi.
     */
    private function perluDihubungi(): int
    {
        try {
            return DaftarTunggu::query()->perluDihubungi()->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Menandai bahwa seseorang sudah dihubungi lewat WhatsApp.
     *
     * Dipanggil saat admin menekan tombol WhatsApp di barisnya, bukan lewat
     * tombol tersendiri. Langkah tambahan yang harus diingat adalah langkah
     * yang akhirnya terlewat — dan penanda yang tidak pernah dipasang membuat
     * antrean tampak belum diurus padahal seluruhnya sudah ditelepon.
     *
     * Menekan tombolnya memang tidak membuktikan percakapannya terjadi.
     * Tetapi ia membuktikan seseorang sudah MENCOBA, dan itu yang membedakan
     * antrean yang sudah diurus dari yang belum disentuh sama sekali.
     *
     * Orangnya TIDAK dikeluarkan dari antrean: ia bisa saja menjawab "nanti
     * saya kabari lagi", dan mengeluarkannya berarti kehilangan jejaknya.
     */
    public function dihubungi(DaftarTunggu $tunggu, Request $request): JsonResponse
    {
        $tunggu->update([
            'dihubungi_pada' => now(),
            'dihubungi_oleh' => $request->attributes->get('admin_pemanggil') ?: 'admin',
        ]);

        $this->catat($request, 'hubungi daftar tunggu', [
            'nama' => $tunggu->nama,
            'whatsapp' => $tunggu->whatsapp,
        ]);

        return response()->json(['data' => [
            'dihubungi_pada' => $tunggu->dihubungi_pada?->toIso8601String(),
            'dihubungi_oleh' => $tunggu->dihubungi_oleh,
        ]]);
    }

    /**
     * Catatan tindak lanjut: apa yang dikatakan orangnya.
     *
     * "Minta dikabari Februari saja", "rombongannya berubah jadi enam".
     * Tanpa tempatnya, keterangan itu hidup di kepala satu orang dan ikut
     * hilang saat ia libur — dan admin berikutnya menelepon ulang orang yang
     * kemarin sudah menjawab.
     *
     * Kosong berarti HAPUS, bukan ditolak: satu-satunya cara membatalkan
     * catatan yang salah ketik adalah mengosongkannya.
     */
    public function catatan(DaftarTunggu $tunggu, Request $request): JsonResponse
    {
        $data = $request->validate(['catatan' => 'nullable|string|max:2000']);

        $tunggu->update(['catatan' => trim((string) ($data['catatan'] ?? '')) ?: null]);

        $this->catat($request, 'catatan daftar tunggu', ['nama' => $tunggu->nama]);

        return response()->json(['data' => ['catatan' => $tunggu->catatan]]);
    }

    /**
     * Menambah orang ke antrean dari sisi admin.
     *
     * Borang publik hanya terbuka pada paket yang kuotanya habis, dan hanya
     * bisa dipakai orang yang membuka halamannya sendiri. Yang menelepon
     * kantor — dan itu sebagian besar peminat di sini — tidak punya jalan
     * masuk sama sekali, jadi admin mencatatnya di buku atau tidak mencatat
     * sama sekali.
     *
     * updateOrCreate, sama dengan borang publiknya: orang yang menelepon dua
     * kali tidak boleh menempati dua tempat di antrean.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'travel_package_id' => 'required|integer|exists:tbl_travel_package,id',
            'nama' => 'required|string|min:3|max:120',
            'whatsapp' => 'required|string|max:25',
            'email' => 'nullable|email|max:150',
            'jumlah_peserta' => 'required|integer|min:1|max:60',
            'catatan' => 'nullable|string|max:2000',
            'keberangkatan_diminati_id' => 'nullable|integer|exists:tbl_paket_keberangkatan,id',
        ], [], [
            'travel_package_id' => 'trip',
            'jumlah_peserta' => 'jumlah peserta',
            'keberangkatan_diminati_id' => 'tanggal',
        ]);

        /*
         | Tanggalnya harus milik paket yang sama.
         |
         | exists saja tidak cukup: ia hanya menuntut tanggalnya ADA di suatu
         | tempat, dan antrean yang menunggu rombongan paket lain tidak akan
         | pernah dikabari oleh siapa pun — tanpa satu pun galat yang
         | menunjukkannya.
         */
        if (! empty($data['keberangkatan_diminati_id'])) {
            $tanggal = Keberangkatan::find($data['keberangkatan_diminati_id']);

            if (! $tanggal || (int) $tanggal->travel_package_id !== (int) $data['travel_package_id']) {
                return response()->json([
                    'pesan' => 'Tanggal itu bukan milik trip yang dipilih.',
                ], 422);
            }
        }

        $nomor = NomorTelepon::angka($data['whatsapp']);

        $antre = DaftarTunggu::updateOrCreate(
            ['travel_package_id' => $data['travel_package_id'], 'whatsapp' => $nomor],
            [
                'nama' => $data['nama'],
                'email' => $data['email'] ?? null,
                'jumlah_peserta' => $data['jumlah_peserta'],
                'catatan' => $data['catatan'] ?? null,
                'keberangkatan_diminati_id' => $data['keberangkatan_diminati_id'] ?? null,
                // Antrean baru belum pernah dikabari, dan yang dicatat ulang
                // berarti masih menunggu — jadi ia berhak dikabari lagi.
                'dikabari_pada' => null,
            ],
        );

        $this->catat($request, 'tambah ke daftar tunggu', [
            'nama' => $antre->nama,
            'jumlah' => $antre->jumlah_peserta.' orang',
            'trip' => $antre->paket?->name ?? '—',
        ]);

        return response()->json(['pesan' => $antre->nama.' masuk daftar tunggu.'], 201);
    }

    /**
     * Mengeluarkan satu orang dari antrean.
     *
     * Dipakai saat orangnya sudah jadi mendaftar, atau menyatakan batal lewat
     * WhatsApp. Tanpa ini antreannya cuma menumpuk, dan kabar kursi terbuka
     * dikirim ke orang yang sudah tidak menunggu.
     */
    public function destroy(DaftarTunggu $tunggu, Request $request): JsonResponse
    {
        // Lewat catat() milik ApiController, bukan JejakAudit langsung —
        // supaya bentuk jejaknya seragam dengan pemanggilan lain di API ini.
        $this->catat($request, 'keluarkan dari daftar tunggu', [
            'nama' => $tunggu->nama,
            'jumlah' => $tunggu->jumlah_peserta.' orang',
            'trip' => $tunggu->paket?->name ?? '—',
        ]);

        $tunggu->delete();

        return response()->json(['pesan' => 'Dikeluarkan dari daftar tunggu.']);
    }
}
