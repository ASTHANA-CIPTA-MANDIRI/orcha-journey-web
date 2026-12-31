<?php

namespace App\Http\Controllers\Api\OpenTrip;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\OpenTrip\PembatalanResource;
use App\Models\OpenTrip\Pembatalan;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\GambarWebp;
use App\Support\KabarPembatalan;
use App\Support\PerkiraanPotongan;
use App\Support\SelaraskanPembatalan;
use App\Support\TagihanPesanan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class PembatalanController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        // Kedua jenis pesanan dimuat di muka. Perkiraan potongan pada tiap
        // baris butuh pesanannya, dan tanpa ini satu halaman daftar akan
        // menembak dua query per baris.
        $daftar = Pembatalan::query()
            ->with(['pendaftaran.paket', 'penyewaan'])
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('nama_pemohon', 'like', "%{$cari}%")
                    ->orWhere('kode_pendaftaran', 'like', "%{$cari}%")
                    ->orWhere('whatsapp', 'like', "%{$cari}%")
            ))
            ->when($request->string('status')->toString(), fn ($q, $status) => $q->where('status', $status))

            /*
             | Saringan JENIS.
             |
             | Tiap baris sudah membawa jenisnya sejak lama, tetapi tidak ada
             | cara menyaringnya — padahal keempat jenis itu beda kebijakan
             | potongannya, dan admin yang mengerjakan pembatalan sewa harus
             | membaca seluruh daftar untuk menemukannya.
             |
             | Jenisnya tidak tersimpan sebagai kolom: ia diturunkan dari kode
             | ("SK-" berarti sewa) dan dari kategori paketnya. Saringannya
             | karena itu dua jalur, dan open_trip ikut menampung yang
             | kategorinya kosong atau tidak dikenal — sama persis dengan
             | aturan jatuh-bawaan di PembatalanResource. Kalau keduanya
             | berbeda, ada baris yang tidak pernah muncul di saringan mana pun.
             */
            ->when($request->string('jenis')->toString(), function ($q, $jenis) {
                if ($jenis === 'sewa_kendaraan') {
                    return $q->where('kode_pendaftaran', 'like', 'SK-%');
                }

                $dikenal = array_keys(config('orcha.kategori_paket', []));

                return $q->where('kode_pendaftaran', 'not like', 'SK-%')
                    ->whereHas('pendaftaran', fn ($sub) => $sub->where(
                        fn ($paket) => $paket
                            ->whereHas('paket', fn ($k) => $k->where('category', $jenis))
                            ->when($jenis === 'open_trip', fn ($k) => $k
                                ->orWhereDoesntHave('paket')
                                ->orWhereHas('paket', fn ($x) => $x->whereNotIn('category', $dikenal)))
                    ));
            })

            // Rentang tanggal PENGAJUANNYA. Pertanyaan yang tidak bisa dijawab
            // tanpa ini: "berapa pembatalan bulan lalu" — dan itu pertanyaan
            // yang menentukan apakah kebijakannya perlu diubah.
            ->when($request->date('dari'), fn ($q, $dari) => $q->whereDate('created_at', '>=', $dari))
            ->when($request->date('sampai'), fn ($q, $sampai) => $q->whereDate('created_at', '<=', $sampai))

            ->latest('id')
            ->paginate($this->perHalaman($request));

        return $this->halaman($daftar, PembatalanResource::class);
    }

    /**
     * Pengajuan pembatalan yang menuntut tindakan admin.
     *
     * Dihitung PER STATUS, bukan digabung jadi satu angka. Tiap status menuntut
     * perbuatan yang berbeda, dan admin yang membaca penandanya perlu tahu
     * langsung mana yang harus dikerjakan lebih dulu:
     *
     *   diajukan  — belum disentuh siapa pun; pemohon menunggu dijawab.
     *   diproses  — sudah dipegang, keputusannya belum selesai.
     *   disetujui — sudah diputuskan tetapi dananya BELUM dikirim. Ini yang
     *               paling mahal dibiarkan: uang pelanggan sudah dinyatakan
     *               kembali tetapi belum berangkat ke mana-mana. Yang menunggu
     *               bukan lagi jawaban, melainkan uangnya sendiri.
     *
     * dana_dikirim dan ditolak tidak dihitung: keduanya sudah selesai.
     *
     * Jalur tersendiri dan semurah mungkin: dipanggil bilah samping lemon di
     * setiap halaman admin. Satu query untuk ketiganya, bukan tiga.
     */
    public function perhatian(): JsonResponse
    {
        $hitung = Pembatalan::selectRaw('status, count(*) as jumlah')
            ->whereIn('status', ['diajukan', 'diproses', 'disetujui'])
            ->groupBy('status')
            ->pluck('jumlah', 'status');

        return response()->json(['data' => [
            'diajukan' => (int) $hitung->get('diajukan', 0),
            'diproses' => (int) $hitung->get('diproses', 0),
            'disetujui' => (int) $hitung->get('disetujui', 0),
        ]]);
    }

    /**
     * Angka uang di balik daftar pembatalan.
     *
     * Bilah tab sudah menghitung berapa PENGAJUAN yang menunggu, tetapi tidak
     * ada satu tempat pun yang menjawab "berapa rupiah yang sudah dijanjikan
     * kembali tetapi belum berangkat". Itu angka yang paling pantas dilihat
     * tiap pagi: pengajuan yang menumpuk cuma bikin repot, uang yang
     * menggantung bikin pelanggan menagih.
     *
     * Dihitung hanya atas yang berstatus 'disetujui' — yang sudah diputuskan
     * tetapi dananya belum dikirim. Jumlahnya sedikit menurut sifatnya; kalau
     * suatu hari tidak lagi sedikit, itu sendiri kabar yang perlu didengar,
     * jadi jalur ini sengaja tidak memotongnya diam-diam. Batas 200 baris
     * dipasang supaya halaman admin tidak pernah menggantung karenanya.
     */
    public function ringkasan(): JsonResponse
    {
        $menungguDiputuskan = Pembatalan::whereIn('status', ['diajukan', 'diproses'])->count();

        $disetujui = Pembatalan::with(['pendaftaran.paket', 'penyewaan'])
            ->where('status', 'disetujui')
            ->latest('id')
            ->limit(200)
            ->get();

        $menungguDikirim = $disetujui->sum(function (Pembatalan $pembatalan) {
            $perkiraan = PerkiraanPotongan::untuk(
                $pembatalan->pesanan(),
                $pembatalan->potongan_ditetapkan,
                $pembatalan->jumlah_dibatalkan,
            );

            // Yang sudah tercatat dikirim tidak dihitung lagi: statusnya
            // memang belum dinaikkan, tetapi uangnya sudah berangkat.
            if ($pembatalan->pengembalianTercatat()) {
                return 0;
            }

            return (int) ($perkiraan['kembali'] ?? 0);
        });

        /*
         | whereDate, bukan whereBetween dengan toDateString(). Kolomnya
         | bertipe waktu, jadi nilai tersimpan "2026-12-31 00:00:00"
         | dibandingkan sebagai teks dengan batas atas "2026-12-31" dan
         | terbaca LEBIH BESAR — pengembalian yang dikirim pada hari
         | TERAKHIR tiap bulan tidak pernah ikut terhitung. Ketahuan tanggal
         | 31: angka "dikirim bulan ini" nol padahal uangnya sudah berangkat.
         */
        $bulanIni = Pembatalan::whereNotNull('dikembalikan_pada')
            ->whereDate('dikembalikan_pada', '>=', now()->startOfMonth()->toDateString())
            ->whereDate('dikembalikan_pada', '<=', now()->endOfMonth()->toDateString())
            ->get(['nominal_dikembalikan']);

        return response()->json(['data' => [
            'menunggu_diputuskan' => $menungguDiputuskan,
            'menunggu_dikirim_jumlah' => $disetujui->count(),
            'menunggu_dikirim_nominal' => (int) $menungguDikirim,
            'dikirim_bulan_ini_jumlah' => $bulanIni->count(),
            'dikirim_bulan_ini_nominal' => (int) $bulanIni->sum('nominal_dikembalikan'),
        ]]);
    }

    public function show(Pembatalan $pembatalan): JsonResponse
    {
        return response()->json([
            'data' => (new PembatalanResource($pembatalan->load(['pendaftaran.paket', 'penyewaan'])))->resolve(),
        ]);
    }

    public function ubahStatus(Pembatalan $pembatalan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', array_keys(config('orcha.status_pembatalan'))),
            'catatan_admin' => 'nullable|string|max:1000',
            // Potongan yang ditetapkan admin. Boleh berbeda dari usulan
            // sistem: ada biaya yang sudah terlanjur dibayarkan ke pihak
            // ketiga, dan ada kelonggaran yang memang layak diberikan.
            'potongan_ditetapkan' => 'nullable|integer|min:0',
        ]);

        /*
         | 'dana_dikirim' adalah PERNYATAAN bahwa uang sudah berangkat, jadi ia
         | tidak boleh bisa dipasang tanpa jejaknya.
         |
         | Sebelum ini statusnya bisa dimajukan dengan satu klik dan tidak
         | tersisa satu angka pun di belakangnya: berapa yang benar-benar
         | ditransfer, hari apa, dan buktinya. Saat pelanggan menagih kedua
         | kali, tidak ada yang bisa membantahnya — dan yang menandatangani
         | kerugiannya adalah orang yang tidak pernah melihat transfer itu.
         |
         | Dipagari di sini, bukan di lemon: muatan bisa dikirim langsung ke
         | endpoint ini tanpa pernah melewati layar mana pun.
         */
        if (($data['status'] ?? null) === 'dana_dikirim' && ! $pembatalan->pengembalianTercatat()) {
            return response()->json([
                'pesan' => 'Catat dulu pengembalian dananya — nominal, tanggal transfer, '
                    .'dan buktinya — sebelum menandainya sebagai Dana Dikirim.',
                'errors' => ['status' => ['Pengembalian dananya belum dicatat.']],
            ], 422);
        }

        /*
         | Langkah MUNDUR dari 'dana_dikirim' ditutup.
         |
         | Terbukti bisa: pembatalan yang dananya sudah dikirim — lengkap
         | dengan nominal, tanggal, dan buktinya — diubah jadi 'ditolak',
         | dan pesanannya dihidupkan kembali jadi 'baru'. Hasilnya pesanan
         | aktif yang uangnya sudah berada di rekening pelanggan: ia berangkat
         | tanpa membayar, dan catatan transfernya tetap tersimpan sebagai
         | bukti bahwa kami yang mengirimnya.
         |
         | Yang dilarang cuma mundurnya. Membetulkan catatan transfer yang
         | salah tetap bisa lewat /pengembalian, dan sesudah nominalnya
         | dikosongkan statusnya boleh turun lagi.
         */
        if ($pembatalan->status === 'dana_dikirim'
            && ($data['status'] ?? null) !== 'dana_dikirim'
            && $pembatalan->pengembalianTercatat()) {
            return response()->json([
                'pesan' => 'Dananya sudah tercatat dikirim '
                    .'(Rp '.number_format((int) $pembatalan->nominal_dikembalikan, 0, ',', '.')
                    .' pada '.$pembatalan->dikembalikan_pada?->format('d/m/Y').'). '
                    .'Betulkan dulu catatan pengembaliannya sebelum menurunkan statusnya.',
                'errors' => ['status' => ['Status tidak bisa mundur dari Dana Dikirim.']],
            ], 422);
        }

        $sebelum = $pembatalan->status;
        $pembatalan->update($data);

        // Keputusannya dijalarkan ke pesanan dan bukti bayarnya. Tanpa ini
        // admin mengubah tiga tempat sendiri, dan yang paling sering
        // tertinggal adalah status pesanannya.
        SelaraskanPembatalan::jalankan($pembatalan->fresh());

        // Kabar ke pemohon. Tambahan, bukan pengganti WhatsApp — dan
        // kegagalannya tidak pernah menggagalkan keputusan yang sudah
        // tersimpan; KirimPemberitahuan mencatatnya di log.
        KabarPembatalan::keputusan($pembatalan->fresh(), $sebelum);

        /*
         | Kuncinya 'kode', BUKAN 'kode_pendaftaran'.
         |
         | catat() membaca 'kode' untuk mengisi kolom yang dicari
         | /jejak-audit?kode=... Dengan nama yang lain, kodenya cuma ikut
         | sebagai teks di dalam ringkasan dan kolomnya tertinggal NULL —
         | terbukti: pencarian jejak lewat kode pesanan memulangkan NOL baris
         | untuk keputusan pembatalan, dan pertanyaan "siapa yang menyetujui
         | pembatalan ini, kapan" tidak bisa dijawab sama sekali. Ini satu-
         | satunya pemanggilan catat() di seluruh Orcha yang salah kunci.
         */
        $this->catat($request, 'ubah status pembatalan', [
            'kode' => $pembatalan->kode_pendaftaran,
            'dari' => $sebelum,
            'ke' => $data['status'],
        ]);

        return response()->json([
            'data' => (new PembatalanResource($pembatalan->fresh()->load(['pendaftaran.paket', 'penyewaan'])))->resolve(),
            'pesan' => 'Status pembatalan diperbarui.',
        ]);
    }

    /**
     * Mencatat transfer pengembalian dana: berapa, kapan, dan buktinya.
     *
     * Dipisahkan dari ubahStatus dengan sengaja. Keduanya peristiwa yang
     * berbeda: status adalah keputusan, ini adalah uang yang benar-benar
     * berpindah. Menyatukannya berarti satu permintaan bisa memajukan status
     * sambil menuliskan angka transfernya dalam satu tarikan — dan kalau
     * angkanya salah ketik, keduanya terlanjur tercatat bersama.
     */
    public function catatPengembalian(Pembatalan $pembatalan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'nominal_dikembalikan' => 'required|integer|min:0',
            'dikembalikan_pada' => 'required|date',
            'bukti' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
            /*
             | Caranya: ditransfer balik, atau DISIMPAN jadi titipan.
             |
             | Bawaannya transfer, supaya pemanggil lama yang tidak mengirim
             | apa-apa berjalan persis seperti sebelumnya. Jalur kedua ini
             | sudah disebut-sebut di docblock SaldoController dan PakaiSaldo
             | jauh sebelum ada — yang kurang selama ini memang jalurnya,
             | bukan kalimatnya.
             */
            'cara' => ['nullable', 'in:transfer,saldo'],

            /*
             | Alasan bila nominalnya MELAMPAUI tangga di
             | /kebijakan-pengembalian. Tidak wajib di sini karena sebagian
             | besar pengembalian memang di dalam kebijakan; yang menuntutnya
             | pagar di bawah, dan hanya saat benar-benar dilampaui.
             */
            'alasan_di_luar_kebijakan' => ['nullable', 'string', 'max:1000'],
        ]);

        $cara = $data['cara'] ?? 'transfer';

        /*
         | Tidak boleh melebihi yang pernah MASUK.
         |
         | Pengembalian yang lebih besar daripada uang yang pernah diterima
         | selalu salah ketik — satu nol kelebihan mengubah 500.000 jadi
         | 5.000.000, dan uangnya sudah berangkat sebelum ada yang membaca
         | ulang angkanya. Dipagari di server karena inilah satu-satunya
         | tempat yang tahu berapa yang pernah dibayar.
         */
        $dibayar = (int) (TagihanPesanan::untuk($pembatalan->pesanan(), hanyaDiterima: true)['sudah'] ?? 0);

        /*
         | Pada pembatalan SEBAGIAN batasnya bukan seluruh yang pernah dibayar,
         | melainkan yang tersisa sesudah bagian peserta yang TETAP BERANGKAT
         | ditinggalkan di kami. Tanpa ini pagarnya mengizinkan seluruh uang
         | rombongan dikirim balik hanya karena dua orang batal.
         */
        $perkiraan = PerkiraanPotongan::untuk(
            $pembatalan->pesanan(),
            $pembatalan->potongan_ditetapkan,
            $pembatalan->jumlah_dibatalkan,
        );

        $batas = $perkiraan === null ? $dibayar : (int) $perkiraan['dapat_dikembalikan'];

        if ($data['nominal_dikembalikan'] > $batas) {
            return response()->json([
                'pesan' => $batas < $dibayar
                    ? 'Nominalnya melebihi yang boleh dikembalikan untuk pembatalan sebagian ini '
                        .'(Rp '.number_format($batas, 0, ',', '.').'). Sisanya bagian peserta '
                        .'yang tetap berangkat. Periksa lagi angkanya.'
                    : 'Nominalnya melebihi yang pernah dibayar pelanggan '
                        .'(Rp '.number_format($batas, 0, ',', '.').'). Periksa lagi angkanya.',
                'errors' => ['nominal_dikembalikan' => ['Melebihi yang boleh dikembalikan.']],
            ], 422);
        }

        /*
         | PAGAR KEBIJAKAN — tangga potongan di /kebijakan-pengembalian.
         |
         | Pagar di atas cuma menahan nominal yang melebihi uang yang pernah
         | masuk. Tangga potongannya sendiri — 25%, 50%, 100% tergantung kapan
         | pembatalan diajukan — dihitung, dikirim ke layar, dan sesudah itu
         | tidak mengikat apa pun: pembatalan H-2 yang menurut kebijakan tidak
         | mendapat pengembalian sama sekali tetap bisa dikembalikan penuh,
         | sekali klik, tanpa satu baris keterangan.
         |
         | Yang dibandingkan `kembali_kebijakan`, BUKAN `kembali`. Yang kedua
         | sudah memperhitungkan potongan yang ditetapkan tim, jadi menurunkan
         | potongan jadi nol akan menaikkan pagarnya bersamaan — dan pagar
         | yang bergeser mengikuti yang dipagari bukan pagar.
         |
         | TIDAK ditutup, cuma dituntut keterangannya. Kebijakannya sendiri
         | menyebut tiga pengecualian: pembatalan yang datang dari pihak kami,
         | unit rusak tanpa pengganti, dan kesepakatan menjadwal ulang. Yang
         | dibedakan di sini pengecualian dari kelalaian — enam bulan kemudian
         | keduanya terlihat sama persis di dalam tabel.
         |
         | Dipagari di sini, bukan di lemon: muatan bisa dikirim langsung ke
         | endpoint ini tanpa pernah melewati borang mana pun.
         */
        $alasanLebih = trim((string) ($data['alasan_di_luar_kebijakan'] ?? ''));
        $batasKebijakan = $perkiraan === null ? null : (int) $perkiraan['kembali_kebijakan'];

        if ($batasKebijakan !== null
            && $data['nominal_dikembalikan'] > $batasKebijakan
            && mb_strlen($alasanLebih) < 10) {
            return response()->json([
                'pesan' => 'Menurut kebijakan pengembalian ('.$perkiraan['batas'].', potongan '
                    .$perkiraan['persen'].'% dari total biaya), yang kembali paling banyak '
                    .'Rp '.number_format($batasKebijakan, 0, ',', '.').'. '
                    .'Boleh dilebihkan — pembatalan dari pihak kami, unit rusak tanpa pengganti, '
                    .'atau kesepakatan menjadwal ulang — tetapi tuliskan dulu alasannya '
                    .'supaya bisa dibaca kembali nanti.',
                'errors' => ['alasan_di_luar_kebijakan' => [
                    'Tuliskan alasannya, minimal 10 huruf.',
                ]],
            ], 422);
        }

        // Bukti wajib begitu ada uang yang benar-benar berangkat. Rp 0 tidak
        // punya transfer untuk dibuktikan — lihat Pembatalan::pengembalianTercatat().
        $bukti = $request->file('bukti');

        /*
         | Bukti wajib HANYA kalau uangnya benar-benar berangkat.
         |
         | Dana yang disimpan jadi titipan tidak punya transfer untuk
         | dibuktikan, dan tidak akan pernah punya. Yang membuktikannya baris
         | titipan yang lahir di bawah — dan itu dituntut sama kerasnya.
         */
        if ($cara === 'transfer'
            && $data['nominal_dikembalikan'] > 0
            && ! $bukti
            && blank($pembatalan->bukti_transfer)) {
            return response()->json([
                'pesan' => 'Lampirkan bukti transfernya. Pengembalian tanpa bukti '
                    .'tidak bisa dibantahkan saat ditagih kedua kali.',
                'errors' => ['bukti' => ['Bukti transfer belum dilampirkan.']],
            ], 422);
        }

        /*
         | Titipan senilai nol tidak menitipkan apa pun, tetapi tetap muncul di
         | daftar titipan sebagai janji kepada pelanggan — dan janji itulah
         | yang dibaca saat ia menagih. Dipagari di sini, bukan di layar:
         | muatan bisa dikirim tanpa pernah melewati borang mana pun.
         */
        if ($cara === 'saldo' && $data['nominal_dikembalikan'] < 1000) {
            return response()->json([
                'pesan' => 'Tidak ada yang bisa disimpan sebagai titipan. '
                    .'Sebutkan nominalnya, minimal Rp 1.000.',
                'errors' => ['nominal_dikembalikan' => ['Terlalu kecil untuk dititipkan.']],
            ], 422);
        }

        /*
         | Sekali saja. Tombolnya ditekan dua kali — karena lambat, karena
         | ragu, karena dua admin membuka layar yang sama — dan tanpa pagar
         | ini lahir DUA baris titipan bernilai penuh untuk satu pembatalan.
         | Uang yang tidak pernah ada, tercatat sebagai janji kepada
         | pelanggan, dan janji itulah yang dibaca saat ia menagih.
         |
         | Ditolak, bukan diam-diam dilewati: admin harus tahu titipannya
         | memang sudah ada, bukan mengira tekanannya gagal lalu mencari
         | cara lain.
         */
        if ($cara === 'saldo' && $pembatalan->saldo_id !== null) {
            return response()->json([
                'pesan' => 'Dana pembatalan ini sudah disimpan sebagai titipan. '
                    .'Buka layar Titipan Saldo untuk melihatnya.',
                'errors' => ['cara' => ['Titipannya sudah pernah dibuat.']],
            ], 422);
        }

        $oleh = $request->attributes->get('admin_pemanggil') ?: 'tidak diketahui';
        $saldo = null;

        /*
         | Satu transaksi. Pembatalan yang sudah bertanda "dikembalikan"
         | sementara titipannya gagal ditulis adalah uang pelanggan yang
         | hilang dari dua tempat sekaligus: tidak di rekeningnya, dan tidak
         | di daftar titipan.
         */
        $lebihDariKebijakan = $batasKebijakan !== null
            && $data['nominal_dikembalikan'] > $batasKebijakan;

        DB::transaction(function () use ($pembatalan, $data, $bukti, $cara, $oleh, $alasanLebih, $lebihDariKebijakan, &$saldo) {
            if ($cara === 'saldo') {
                $pesanan = $pembatalan->pesanan();

                $saldo = SaldoPelanggan::create([
                    // Nomor pemohon, bukan nomor pesanan: yang akan memakai
                    // titipannya adalah orang yang mengajukan pembatalan.
                    'whatsapp' => $pembatalan->whatsapp ?: $pesanan?->whatsapp,
                    'nama' => $pembatalan->nama_pemohon ?: $pesanan?->nama,
                    'nominal' => $data['nominal_dikembalikan'],
                    'asal_kode' => $pembatalan->kode_pendaftaran,
                    'alasan' => mb_substr(
                        'Dana pembatalan yang dipilih disimpan, bukan ditransfer balik',
                        0,
                        191,
                    ),
                    'dicatat_oleh' => $oleh,
                ]);
            }

            $pembatalan->update([
                'nominal_dikembalikan' => $data['nominal_dikembalikan'],
                'dikembalikan_pada' => $data['dikembalikan_pada'],
                'bukti_transfer' => $bukti ? self::simpanBukti($bukti) : $pembatalan->bukti_transfer,
                'cara_pengembalian' => $cara,
                'saldo_id' => $saldo?->id ?? $pembatalan->saldo_id,

                /*
                 | Disimpan HANYA saat kebijakannya benar-benar dilampaui.
                 |
                 | Alasan yang tertinggal pada pengembalian yang kemudian
                 | dibetulkan ke dalam kebijakan akan terbaca sebagai
                 | pengecualian yang tidak pernah ada — dan yang membacanya
                 | nanti tidak punya cara mengetahui bahwa angkanya sudah
                 | berubah.
                 */
                'alasan_di_luar_kebijakan' => $lebihDariKebijakan ? $alasanLebih : null,
                'dicatat_oleh' => $oleh,
            ]);
        });

        // Kabarnya berbeda: "sudah kami transfer" untuk uang yang berangkat,
        // "kami simpan sebagai titipan" untuk yang tidak. Mengirim kabar
        // transfer atas uang yang tidak pernah dikirim membuat pelanggan
        // menunggu mutasi yang tidak akan pernah muncul.
        $cara === 'saldo'
            ? KabarPembatalan::danaDisimpan($pembatalan->fresh())
            : KabarPembatalan::danaDikirim($pembatalan->fresh());

        $this->catat($request, 'catat pengembalian dana pembatalan', [
            'kode' => $pembatalan->kode_pendaftaran,
            'nominal' => $data['nominal_dikembalikan'],
            'tanggal' => $data['dikembalikan_pada'],
            'cara' => $cara,
            'titipan_id' => $saldo?->id,

            // Dicatat di jejak audit juga, bukan cuma di kolomnya: kolom bisa
            // ditimpa pembetulan berikutnya, jejak tidak.
            'di_luar_kebijakan' => $lebihDariKebijakan,
            'batas_kebijakan' => $batasKebijakan,
            'alasan_di_luar_kebijakan' => $lebihDariKebijakan ? $alasanLebih : null,
        ]);

        return response()->json([
            'data' => (new PembatalanResource($pembatalan->fresh()->load(['pendaftaran.paket', 'penyewaan'])))->resolve(),
            'pesan' => $cara === 'saldo'
                ? 'Dananya disimpan sebagai titipan atas nama pemohon.'
                : 'Pengembalian dana tercatat.',
        ]);
    }

    /**
     * PDF disimpan apa adanya; gambar dijadikan webp.
     *
     * Sama persis dengan bukti bayar RAB, dan alasannya sama: GambarWebp
     * menamai berkas yang tidak terbaca sebagai gambar dengan ".webp" lebih
     * dulu, dan kwitansi PDF bernama .webp tidak mau dibuka aplikasi mana pun.
     */
    private static function simpanBukti(UploadedFile $berkas): string
    {
        if (strtolower((string) $berkas->getClientOriginalExtension()) === 'pdf') {
            return '/storage/'.$berkas->store('pengembalian', 'rahasia');
        }

        return GambarWebp::simpan($berkas, 'pengembalian');
    }
}
