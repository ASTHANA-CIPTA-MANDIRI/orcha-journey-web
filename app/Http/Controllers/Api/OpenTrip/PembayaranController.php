<?php

namespace App\Http\Controllers\Api\OpenTrip;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\OpenTrip\PembayaranResource;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\GambarWebp;
use App\Support\KabarPembayaran;
use App\Support\KabarTitipan;
use App\Support\KelebihanBayar;
use App\Support\MulaiPembayaranDoku;
use App\Support\PakaiSaldo;
use App\Support\RincianBiaya;
use App\Support\StatusPendaftaran;
use App\Support\TagihanDokuHidup;
use App\Support\TagihanPesanan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PembayaranController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $daftar = $this->dasar($request)
            ->when($request->string('status')->toString(), fn ($q, $status) => $q->where('status', $status))

            /*
             | Saringan "kode tak dikenal": bukti yang kodenya tidak cocok
             | dengan pendaftaran maupun penyewaan mana pun.
             |
             | Bukan status, melainkan pertanyaan tersendiri — dan satu-satunya
             | perkara di layar ini yang uangnya sudah berpindah sementara
             | catatannya belum menempel ke pesanan siapa pun. Pelanggan salah
             | ketik kode, buktinya tetap diterima (lihat KonfirmasiPembayaran),
             | lalu duduk di daftar tanpa pernah menagih siapa pun.
             |
             | Selama ini satu-satunya cara menemukannya adalah membaca daftar
             | baris demi baris sampai terlihat tulisan merah.
             */
            ->when($request->boolean('tak_dikenal'), fn ($q) => $this->tanpaPesanan($q))

            ->latest('id')
            ->paginate($this->perHalaman($request));

        return $this->halamanDipeta(
            $daftar,
            fn () => PembayaranResource::collection($daftar->getCollection())->resolve(),
            ['jumlah_tab' => $this->jumlahTab($request)],
        );
    }

    /**
     * Kueri dasar daftar: pencarian saja, tanpa saringan apa pun.
     *
     * Dipakai dua kali — sekali untuk barisnya, sekali untuk angka tabnya —
     * dan disalin ke dua tempat berarti pencarian yang suatu saat berlaku di
     * daftarnya tetapi tidak di angkanya. Tabnya lalu menjanjikan isi yang
     * tidak akan ditemukan admin saat ia pindah ke sana.
     */
    private function dasar(Request $request): Builder
    {
        return KonfirmasiPembayaran::query()
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('kode', 'like', "%{$cari}%")
                    ->orWhere('atas_nama_pengirim', 'like', "%{$cari}%")
                    ->orWhere('bank_pengirim', 'like', "%{$cari}%")
            ))

            /*
             | Trip saja atau sewa saja.
             |
             | Di DASAR, bukan di sebelah saringan status — dan itu yang
             | membuat angka tabnya ikut menyesuaikan. Saringan yang berlaku
             | di daftarnya tetapi tidak di angkanya membuat tab berjanji
             | "12 menunggu" lalu memperlihatkan empat.
             |
             | Relasinya yang dipakai, bukan awalan kodenya. "SK-" memang
             | awalan sewa hari ini, tetapi kode yang salah ketik pelanggan
             | juga berawalan apa saja — dan baris yang tidak menunjuk
             | pesanan mana pun punya tabnya sendiri, tidak boleh ikut
             | tersapu ke salah satu sisi.
             */
            ->when($request->string('pesanan')->toString(), fn ($q, $jenis) => match ($jenis) {
                'sewa' => $q->whereHas('penyewaan'),
                'trip' => $q->whereHas('pendaftaran'),
                default => $q,
            });
    }

    /**
     * Bukti yang kodenya tidak menunjuk pesanan mana pun.
     *
     * Dua-duanya harus kosong. Memeriksa pendaftaran saja akan menyapu SELURUH
     * pembayaran sewa kendaraan ke dalam tab ini — kode "SK-…" memang tidak
     * pernah ada di tabel pendaftaran, dan itu bukan kesalahan siapa-siapa.
     */
    private function tanpaPesanan(Builder $kueri): Builder
    {
        return $kueri
            ->whereDoesntHave('pendaftaran')
            ->whereDoesntHave('penyewaan');
    }

    /**
     * Berapa bukti di tiap tab — dihitung dari SELURUH data, bukan dari halaman
     * yang sedang tampil.
     *
     * Angka di atas tab itulah yang membuatnya berguna. Tanpa angkanya, tiap
     * tab adalah tombol yang harus ditekan dulu untuk tahu apakah ada pekerjaan
     * di baliknya — dan tombol semacam itu berhenti ditekan setelah dua kali
     * kosong, termasuk pada hari ia berisi.
     *
     * Pencarian IKUT diperhitungkan, saringan status TIDAK: angka di tab harus
     * menjawab "kalau saya pindah ke sana, ada berapa", bukan memantulkan
     * pilihan yang sedang aktif.
     *
     * @return array<string, int>
     */
    private function jumlahTab(Request $request): array
    {
        $perStatus = $this->dasar($request)
            ->selectRaw('status, COUNT(*) as jumlah')
            ->groupBy('status')
            ->pluck('jumlah', 'status');

        /*
         | Kuncinya diambil dari config, bukan ditulis tangan. Status yang
         | ditambahkan di config lalu terlupa di sini menghasilkan tab tanpa
         | angka — dan tab yang angkanya selalu nol terbaca sebagai "tidak ada
         | pekerjaan di sana", persis kebalikan dari yang sebenarnya.
         */
        $hasil = ['semua' => (int) $perStatus->sum()];

        foreach (array_keys(config('orcha.status_pembayaran', [])) as $status) {
            $hasil[$status] = (int) ($perStatus[$status] ?? 0);
        }

        $hasil['tak_dikenal'] = (int) $this->tanpaPesanan($this->dasar($request))->count();

        return $hasil;
    }

    /**
     * Berapa bukti yang masih menunggu dicek.
     *
     * Jalur tersendiri, bukan menghitung dari daftar: yang dibutuhkan cuma satu
     * bilangan, dan mengambil sehalaman penuh bukti berikut pesanan tiap
     * barisnya hanya untuk membaca meta.total adalah pekerjaan yang jauh lebih
     * berat daripada jawabannya.
     *
     * Dipanggil bilah samping lemon di SETIAP halaman admin, jadi murahnya
     * bukan kemewahan.
     */
    public function menunggu(): JsonResponse
    {
        $menunggu = KonfirmasiPembayaran::menunggu();

        return response()->json(['data' => [
            'jumlah' => (int) (clone $menunggu)->count(),
            'nominal' => (int) $menunggu->sum('nominal'),
        ]]);
    }

    public function show(KonfirmasiPembayaran $pembayaran): JsonResponse
    {
        return response()->json([
            'data' => (new PembayaranResource($pembayaran))->resolve(),
        ]);
    }

    /**
     * Mencatat pembayaran yang diterima admin sendiri.
     *
     * Private trip dan study tour tidak lewat formulir konfirmasi publik.
     * Panitia mentransfer lalu mengabari lewat WhatsApp, kadang cuma dengan
     * kalimat "sudah ditransfer ya" tanpa tangkapan layar. Yang memastikan
     * uangnya benar-benar masuk adalah admin yang membuka mutasi rekening —
     * dan sampai sekarang tidak ada satu pun tempat mencatat pemeriksaan itu.
     *
     * Akibatnya uang yang sudah diterima tidak pernah tercatat: statusnya
     * tertahan di "Baru", formulir riwayat kesehatannya tetap tertutup, dan
     * laporan keuangan menyebut nol untuk rombongan yang sudah membayar penuh.
     *
     * LANGSUNG BERSTATUS DITERIMA, dan itu disengaja. Bukti dari pelanggan
     * menunggu diperiksa karena siapa pun bisa mengunggah gambar; yang
     * dicatat di sini adalah HASIL pemeriksaan itu sendiri. Menaruhnya di
     * antrean menunggu berarti admin harus menyetujui catatannya sendiri —
     * langkah yang tidak memeriksa apa pun dan hanya menunda uangnya tercatat.
     *
     * Karena itu ia dicatat di jejak audit dengan nama admin yang memasukkannya.
     */
    /**
     * Badan bersama untuk pencatatan manual, dipakai pendaftaran MAUPUN
     * penyewaan kendaraan.
     *
     * Dijadikan satu, bukan disalin. Yang dikerjakan keduanya sama persis
     * sampai ke kalimat jejak auditnya; yang berbeda cuma bentuk balasannya.
     * Dua salinan berarti aturan "bukti boleh kosong di jalur admin" dan
     * "langsung berstatus diterima" harus diingat dua kali — dan yang
     * terlupakan satu akan jadi jalur yang diam-diam menuntut gambar, atau
     * yang diam-diam menaruh catatan admin di antrean menunggu.
     *
     * @return array{0: KonfirmasiPembayaran, 1: string}
     */
    private function catatPembayaranManual(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        Request $request
    ): array {
        $data = $request->validate([
            'nominal' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'tanggal_transfer' => ['required', 'date', 'before_or_equal:today'],
            'bank_pengirim' => ['required', 'string', 'max:60'],
            'atas_nama_pengirim' => ['required', 'string', 'max:120'],
            'jenis' => ['required', 'in:'.implode(',', array_keys(config('orcha.jenis_pembayaran')))],
            'catatan' => ['nullable', 'string', 'max:1000'],

            /*
             | Bukti transfer BOLEH kosong di jalur ini, dan itu bedanya dengan
             | formulir publik.
             |
             | Di sana bukti wajib karena tanpa gambar tidak ada yang bisa
             | dicek. Di sini yang mencatat justru orang yang SUDAH mengecek —
             | ia menatap mutasi rekening, bukan menunggu dikirimi gambar. Dan
             | sebagian panitia memang cuma menulis "sudah ditransfer ya" tanpa
             | tangkapan layar apa pun.
             |
             | Mewajibkannya berarti pembayaran yang nyata tidak bisa dicatat
             | karena kurang sebuah gambar — dan yang terjadi berikutnya bukan
             | admin mengejar gambarnya, melainkan pembayarannya tidak dicatat
             | sama sekali.
             */
            'bukti' => ['nullable', 'image', 'max:4096'],
        ], [], [
            'nominal' => 'nominal',
            'tanggal_transfer' => 'tanggal transfer',
            'bank_pengirim' => 'bank pengirim',
            'atas_nama_pengirim' => 'atas nama pengirim',
        ]);

        $pembayaran = KonfirmasiPembayaran::create([
            'kode' => $pesanan->kode,
            'jenis' => $data['jenis'],
            'nominal' => $data['nominal'],
            'tanggal_transfer' => $data['tanggal_transfer'],
            'bank_pengirim' => $data['bank_pengirim'],
            'atas_nama_pengirim' => $data['atas_nama_pengirim'],
            'catatan' => $data['catatan'] ?? null,
            // Disimpan lewat jalur yang sama dengan bukti dari pelanggan:
            // folder rahasia, di luar disk publik. Bukti transfer memuat nomor
            // rekening dan nama orang.
            'bukti' => $request->hasFile('bukti')
                ? GambarWebp::simpan($request->file('bukti'), 'bukti-bayar')
                : null,
            'status' => 'diterima',

            /*
             | Ditandai sebagai catatan admin, bukan bukti pelanggan.
             |
             | Yang membaca daftar pembayaran setahun kemudian perlu bisa
             | membedakan keduanya: yang satu datang dari pelanggan dan
             | diperiksa, yang satu dicatat orang dalam. Tanpa penanda,
             | keduanya terlihat sama persis dan pertanyaan "ini dari mana?"
             | tidak bisa dijawab.
             */
            'catatan_admin' => 'Dicatat manual oleh '
                .($request->attributes->get('admin_pemanggil') ?: 'admin')
                .' — dicocokkan dengan mutasi rekening.',
        ]);

        $this->catat($request, 'catat pembayaran manual', [
            'kode' => $pesanan->kode,
            'nominal' => $pembayaran->nominal,
            'jenis' => $pembayaran->jenis,
            'bank' => $pembayaran->bank_pengirim,
            // Ada tidaknya bukti ikut dicatat: yang menelusuri setahun kemudian
            // perlu tahu apakah masih ada gambar yang bisa dibuka, atau
            // catatan ini bersandar sepenuhnya pada seseorang yang membuka
            // mutasi rekening pada hari itu.
            'berbukti' => $pembayaran->bukti !== null,
        ]);

        // Satu kejadian, satu langkah — sama seperti menyetujui bukti
        // pelanggan: statusnya ikut maju tanpa perlu diingat admin.
        $pesan = 'Pembayaran dicatat.';
        $statusBaru = StatusPendaftaran::selaraskan($pesanan->fresh());

        if ($statusBaru) {
            /*
             | Label diambil dari daftar status MILIK jenis pesanannya.
             |
             | Sewa kendaraan punya daftar sendiri (config orcha.status_penyewaan)
             | dan isinya memang berbeda: ia tidak mengenal "Lunas" — sesudah
             | dibayar, yang berikutnya terjadi unitnya diserahkan. Memakai
             | daftar pendaftaran untuk sewa akan memunculkan kata yang tidak
             | pernah bisa dicapai pesanan itu.
             */
            $daftar = $pesanan instanceof PenyewaanKendaraan
                ? (array) config('orcha.status_penyewaan')
                : (array) config('orcha.status_pendaftaran');

            $label = $daftar[$statusBaru] ?? $statusBaru;
            $pesan .= " Status pesanan ikut menjadi {$label}.";

            $this->catat($request, 'status pesanan menyesuaikan pembayaran', [
                'kode' => $pesanan->kode,
                'ke' => $statusBaru,
            ]);
        }

        return [$pembayaran, $pesan];
    }

    public function catatManual(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        [$pembayaran, $pesan] = $this->catatPembayaranManual($pendaftaran, $request);

        return response()->json([
            'pesan' => $pesan,
            'data' => [
                'id' => $pembayaran->id,
                'nominal' => $pembayaran->nominal,
                'status_pendaftaran' => $pendaftaran->fresh()->status,
                'tagihan' => TagihanPesanan::untuk($pendaftaran->fresh(), hanyaDiterima: true),
            ],
        ], 201);
    }

    /**
     * Pembayaran sewa kendaraan yang diterima admin sendiri.
     *
     * Sampai sekarang TIDAK ADA tempat mencatatnya, dan akibatnya terbaca di
     * layar: status "DP Masuk" sudah lama berdiri di daftar status sewa, dan
     * halaman detailnya sudah lama punya baris "Sudah dibayar / Sisa yang
     * harus dibayar" — tetapi nominalnya tidak pernah bisa terisi kecuali
     * penyewa kebetulan mengunggah buktinya sendiri lewat borang publik.
     * Penyewa yang membayar tunai di tempat, atau yang cuma mengabari lewat
     * WhatsApp, tidak tercatat sama sekali.
     *
     * Yang menghubungkannya KODE pesanan, bukan relasi keras — sama seperti
     * bukti dari pelanggan. Karena itu baris yang dibuat di sini otomatis
     * ikut terhitung oleh TagihanPesanan::diterimaPerJenis().
     */
    public function catatManualSewa(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        [$pembayaran, $pesan] = $this->catatPembayaranManual($penyewaan, $request);

        return response()->json([
            'pesan' => $pesan,
            'data' => [
                'id' => $pembayaran->id,
                'nominal' => $pembayaran->nominal,
                'status_penyewaan' => $penyewaan->fresh()->status,
                'tagihan' => TagihanPesanan::untuk($penyewaan->fresh(), hanyaDiterima: true),
            ],
        ], 201);
    }

    /**
     * Membayar sebuah pendaftaran dari titipan saldo pemesannya.
     *
     * Jalur tersendiri, BUKAN lewat catatManual. Keduanya memang melahirkan
     * baris pembayaran, tetapi yang dikerjakan berbeda di satu hal yang
     * menentukan: ini juga MENUTUP baris titipan. Membiarkannya lewat jalur
     * manual berarti admin mencatat pembayarannya di satu layar lalu diminta
     * mengingat untuk menutup titipannya di layar lain — dan langkah kedua
     * itulah yang akan terlewat, sehingga titipan yang sudah terpakai tetap
     * tampil sebagai uang yang masih bisa dipakai.
     *
     * Nominal opsional: kosong berarti sebanyak yang muat. Aturannya ditulis
     * di PakaiSaldo, bukan di sini — ia yang dipanggil uji, dan controller ini
     * hanya menerjemahkan penolakannya jadi 422 yang bisa dibaca admin.
     */
    public function pakaiSaldo(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        $data = $request->validate([
            'nominal' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
        ], [], ['nominal' => 'nominal']);

        try {
            $hasil = PakaiSaldo::untuk(
                $pendaftaran,
                isset($data['nominal']) ? (int) $data['nominal'] : null,
                $request->attributes->get('admin_pemanggil'),
            );
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        $this->catat($request, 'pakai titipan saldo', [
            'kode' => $pendaftaran->kode,
            'nominal' => $hasil['terpakai'],
            'baris_titipan' => collect($hasil['baris'])->pluck('id')->implode(', '),
        ]);

        // Statusnya ikut maju, sama seperti pembayaran lain yang diterima:
        // uang dari titipan bukan uang setengah: ia sudah ada di kas kantor
        // sejak pesanan sebelumnya.
        $pesan = 'Titipan '.$hasil['terpakai_teks'].' dipakai.';
        $statusBaru = StatusPendaftaran::selaraskan($pendaftaran->fresh());

        if ($statusBaru) {
            $label = config('orcha.status_pendaftaran')[$statusBaru] ?? $statusBaru;
            $pesan .= " Status pesanan ikut menjadi {$label}.";

            $this->catat($request, 'status pesanan menyesuaikan pembayaran', [
                'kode' => $pendaftaran->kode,
                'ke' => $statusBaru,
            ]);
        }

        return response()->json([
            'pesan' => $pesan,
            'data' => $hasil + ['status_pendaftaran' => $pendaftaran->fresh()->status],
        ], 201);
    }

    /**
     * Sama persis, untuk SEWA KENDARAAN.
     *
     * Titipan tidak mengenal jenis pesanan — ia uang pelanggan yang sudah ada
     * di kas kami, dikenali lewat nomor WhatsApp-nya saja. Tetapi sampai 28
     * Desember 2026 ia hanya bisa dipakai untuk trip: PakaiSaldo::untuk()
     * cuma menerima PendaftaranOpenTrip, padahal pembayaran sewa sudah punya
     * jalurnya sendiri (catatManualSewa, bayarDokuSewa).
     *
     * Akibatnya pelanggan yang titipannya Rp 2 juta lalu menyewa mobil tetap
     * harus membayar penuh, sementara uangnya sendiri menganggur di kas kami
     * — dan satu-satunya jalan keluar yang tersedia bagi admin adalah
     * mentransfernya balik dulu, lalu menerima transfer yang sama kembali.
     *
     * Aturannya TIDAK diduplikat di sini; PakaiSaldo yang memegangnya, dan ia
     * sekarang melayani kedua jenis pesanan lewat TagihanPesanan yang memang
     * sudah polimorfik sejak awal.
     */
    public function pakaiSaldoSewa(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'nominal' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
        ], [], ['nominal' => 'nominal']);

        try {
            $hasil = PakaiSaldo::untuk(
                $penyewaan,
                isset($data['nominal']) ? (int) $data['nominal'] : null,
                $request->attributes->get('admin_pemanggil'),
            );
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        $this->catat($request, 'pakai titipan saldo', [
            'kode' => $penyewaan->kode,
            'nominal' => $hasil['terpakai'],
            'baris_titipan' => collect($hasil['baris'])->pluck('id')->implode(', '),
        ]);

        $pesan = 'Titipan '.$hasil['terpakai_teks'].' dipakai.';
        $statusBaru = StatusPendaftaran::selaraskan($penyewaan->fresh());

        if ($statusBaru) {
            $label = config('orcha.status_penyewaan')[$statusBaru] ?? $statusBaru;
            $pesan .= " Status pesanan ikut menjadi {$label}.";

            $this->catat($request, 'status pesanan menyesuaikan pembayaran', [
                'kode' => $penyewaan->kode,
                'ke' => $statusBaru,
            ]);
        }

        return response()->json([
            'pesan' => $pesan,
            'data' => $hasil + ['status_penyewaan' => $penyewaan->fresh()->status],
        ], 201);
    }

    /**
     * Membuatkan halaman bayar DOKU ATAS NAMA pelanggan, dari sisi admin.
     *
     * Alurnya nyata dan sudah berjalan tanpa alat: pelanggan bertanya lewat
     * WhatsApp, admin menjawab "mau bayar lewat apa?", lalu menyuruhnya
     * membuka situs dan menekan tombol bayar sendiri. Dua langkah terakhir
     * itulah yang paling sering gagal — orang yang sudah siap membayar
     * diminta mencari halaman, mengetik kode pesanan, dan memilih channel
     * yang baru saja ia sebutkan di WhatsApp.
     *
     * Di sini admin yang menekannya, dan yang dikirim ke pelanggan tinggal
     * satu tautan yang halamannya langsung menampilkan nomor VA atau QR-nya
     * saja — karena channel-nya SUDAH dikunci sesuai jawabannya tadi.
     *
     * Bukan pembayaran baru yang dicatat: tidak ada uang yang berpindah di
     * sini. Yang tercatat sebagai pembayaran tetap notifikasi dari DOKU,
     * lewat jalur yang sama persis dengan pembayaran dari halaman publik.
     */
    public function bayarDoku(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        return $this->mulaiTagihanDoku($pendaftaran, $request);
    }

    /**
     * Membuatkan halaman bayar untuk pesanan SEWA.
     *
     * MulaiPembayaranDoku::untuk() sudah menerima PenyewaanKendaraan sejak
     * lama — mesinnya lengkap, yang belum ada cuma pintunya. Jadi penyewa
     * yang sudah siap membayar tetap harus transfer manual lalu mengirim
     * tangkapan layarnya, dan admin mencocokkannya sendiri dengan mutasi
     * rekening: pekerjaan yang justru hendak dihapus Bantu Bayar.
     */
    public function bayarDokuSewa(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        return $this->mulaiTagihanDoku($penyewaan, $request);
    }

    /**
     * Jalur bersama kedua jenis pesanan.
     *
     * Disatukan, bukan disalin: aturan nominal, daftar channel, dan
     * penerjemahan RuntimeException jadi 422 adalah hal yang kalau
     * bercabang akan bercabang DIAM-DIAM — dua layar yang menolak dengan
     * kalimat berbeda untuk sebab yang sama.
     */
    private function mulaiTagihanDoku(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        Request $request,
    ): JsonResponse {
        if (! config('doku.aktif')) {
            return response()->json([
                'pesan' => 'Pembayaran lewat DOKU sedang tidak aktif di server ini.',
            ], 422);
        }

        $kodeMetode = array_column(config('doku.pilihan_metode'), 'kode');

        $data = $request->validate([
            /*
             | Jenis yang sama dengan yang dipakai halaman bayar publik.
             | Daftarnya tidak ditulis ulang: MulaiPembayaranDoku yang tahu
             | mana yang punya nominal, dan ia menolak sendiri yang tidak.
             */
            'jenis' => ['required', 'string', 'in:dp,pelunasan,angsuran,sebagian'],

            /*
             | Nominal HANYA untuk 'sebagian', dan di situ wajib.
             |
             | Panitia yang menyetor "dua juta dulu" tidak punya tempat di
             | dp/pelunasan/angsuran: ketiganya nominalnya dihitung Orcha, dan
             | memang harus begitu. Sebelum ini jalan satu-satunya adalah
             | transfer manual yang harus dicocokkan sendiri dengan mutasi
             | rekening — pekerjaan yang justru hendak dihapus Bantu Bayar.
             |
             | Batas atasnya (tidak melebihi sisa tagihan) ditegakkan
             | MulaiPembayaranDoku, bukan di sini: ia yang tahu sisanya, dan
             | aturan yang sama harus berlaku untuk pemanggil mana pun.
             */
            'nominal' => ['nullable', 'integer', 'min:1000', 'required_if:jenis,sebagian'],

            /*
             | Boleh kosong, dan itu BUKAN kelalaian.
             |
             | Pelanggan yang menjawab "terserah" atau belum memutuskan tetap
             | harus bisa dibuatkan tagihan; yang ia terima adalah halaman
             | DOKU biasa dengan seluruh channel yang aktif — persis yang ia
             | dapat bila membuka situs sendiri.
             */
            'metode' => ['nullable', 'string', 'in:'.implode(',', $kodeMetode)],
        ], [], [
            'jenis' => 'jenis pembayaran',
            'metode' => 'cara bayar',
            'nominal' => 'nominal yang ditagih',
        ]);

        try {
            $bayar = MulaiPembayaranDoku::untuk(
                $pesanan,
                $data['jenis'],
                array_filter([$data['metode'] ?? null]),
                isset($data['nominal']) ? (int) $data['nominal'] : null,
            );
        } catch (\RuntimeException $galat) {
            /*
             | 422, bukan 500: semua yang dilempar MulaiPembayaranDoku adalah
             | keadaan yang bisa dijelaskan kepada admin — sudah lunas, tidak
             | ada yang bisa ditagih, DOKU menolak. Lima ratus membuat lemon
             | menampilkan "ada masalah di server" untuk kalimat yang
             | sebenarnya sudah siap dibacakan ke pelanggan.
             */
            return response()->json(['pesan' => $galat->getMessage()], 422);
        }

        $this->catat($request, 'buatkan halaman bayar DOKU', [
            'kode' => $pesanan->kode,
            'invoice' => $bayar->invoice,
            'jenis' => $bayar->jenis,
            'nominal' => $bayar->nominal,
            'metode' => $bayar->metode,
        ]);

        /*
         | Bentuknya disusun TagihanDokuHidup, bukan di sini.
         |
         | Panel hasil di lemon digambar dari dua sumber: jawaban ini, dan
         | kunci tagihan_doku di GET /pendaftaran/{id} yang memulangkan tagihan
         | yang sudah ada saat halamannya dibuka lagi. Dua penyusun bentuk
         | berarti panel yang berbeda antara "baru dibuat" dan "dibuka lagi",
         | dan perbedaannya tidak akan ketahuan sampai satu petak di layar
         | berubah jadi tanda pisah.
         */
        return response()->json([
            'pesan' => 'Halaman pembayaran dibuatkan.',
            'data' => TagihanDokuHidup::ringkas($bayar),
        ], 201);
    }

    /**
     * Melampirkan bukti pada catatan pembayaran yang SUDAH ada.
     *
     * Bukti susulan dan bukti pengganti sama-sama lewat sini.
     *
     * Sebelum ini satu-satunya jalur yang menerima berkas adalah pencatatan
     * pembayaran BARU. Admin yang lupa melampirkan buktinya tinggal punya dua
     * pilihan, dan dua-duanya buruk: mencatat ulang — yang menghitung uangnya
     * dua kali sehingga tagihannya salah — atau membiarkannya tanpa gambar,
     * sehingga tidak ada yang bisa ditelusuri kalau suatu saat dipersoalkan.
     *
     * BUKTI LAMA DIARSIPKAN, TIDAK DIHAPUS. Mengganti bukti pada catatan uang
     * adalah tindakan yang paling mungkin dipersoalkan belakangan, dan yang
     * mempersoalkannya akan bertanya "yang lama mana?". Pertanyaan itu tidak
     * bisa dijawab kalau jawabannya sudah ditimpa.
     */
    public function unggahBukti(KonfirmasiPembayaran $pembayaran, Request $request): JsonResponse
    {
        $request->validate([
            // Wajib di sini, berbeda dengan pencatatan manual: jalur ini TIDAK
            // punya guna lain selain melampirkan berkasnya.
            'bukti' => ['required', 'image', 'max:4096'],
        ], [], ['bukti' => 'bukti transfer']);

        $lama = $pembayaran->bukti;

        // Disimpan lewat jalur yang sama dengan bukti dari pelanggan: folder
        // rahasia, di luar disk publik. Bukti transfer memuat nomor rekening
        // dan nama orang.
        $baru = GambarWebp::simpan($request->file('bukti'), 'bukti-bayar');

        $riwayat = $pembayaran->bukti_riwayat ?? [];

        if ($lama !== null) {
            $riwayat[] = [
                'jalur' => $lama,
                'diganti_pada' => now()->toIso8601String(),
                'oleh' => $request->attributes->get('admin_pemanggil') ?: 'admin',
            ];
        }

        $pembayaran->update([
            'bukti' => $baru,
            'bukti_riwayat' => $riwayat,
        ]);

        $this->catat($request, $lama === null ? 'lampirkan bukti susulan' : 'ganti bukti pembayaran', [
            'kode' => $pembayaran->kode,
            'nominal' => $pembayaran->nominal,
            // Bukti yang DIGANTI disebut jalurnya: yang menelusuri perlu bisa
            // menemukan gambar lamanya, bukan sekadar tahu bahwa ada.
            'bukti_lama' => $lama,
        ]);

        return response()->json([
            'pesan' => $lama === null
                ? 'Bukti transfer dilampirkan.'
                : 'Bukti transfer diganti. Yang lama tetap tersimpan.',
            'data' => (new PembayaranResource($pembayaran->fresh()))->resolve(),
        ]);
    }

    /**
     * Menyimpan kelebihan bayar sebuah pesanan jadi titipan — satu tekan.
     *
     * Pintu KETIGA untuk persoalan yang sama, dan ia ada karena dua pintu
     * sebelumnya punya lubang yang sama bentuknya: keduanya menumpang pada
     * sebuah KEPUTUSAN admin (menerima bukti, menyelesaikan pembatalan).
     * Kelebihan yang lahir tanpa keputusan apa pun tidak pernah lewat
     * keduanya.
     *
     * Jalan yang paling sering: admin membuka mutasi rekening dan mencatat
     * transfernya sendiri lewat catatPembayaranManual(). Baris itu lahir
     * langsung berstatus 'diterima' — tidak ada tombol "Terima" yang ditekan,
     * jadi ubahStatus() dan penjaganya tidak pernah dijalankan. Dua transfer
     * Rp 500.000 untuk tagihan Rp 675.000 berakhir sebagai pesanan LUNAS,
     * sisa Rp 0, dan Rp 325.000 milik orang lain yang tidak tercatat di mana
     * pun. Layar detailnya SUDAH memperlihatkan angka itu sejak lama; yang
     * tidak ada cuma cara mengerjakannya.
     *
     * Angkanya dihitung DI SINI, bukan dikirim pemanggil. Nominal titipan
     * yang datang dari badan permintaan berarti siapa pun yang bisa memanggil
     * API ini bisa menuliskan utang sebesar apa pun atas nama pelanggan mana
     * pun — dan angka itu tidak akan pernah berselisih dengan layarnya,
     * karena layarnya yang mengirimkannya.
     */
    public function titipkanKelebihan(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        return $this->simpanKelebihanJadiTitipan($pendaftaran, $request);
    }

    /**
     * Pasangannya untuk sewa kendaraan.
     *
     * Badannya satu — sewa dan trip dihitung TagihanPesanan yang sama dan
     * keduanya punya nomor WhatsApp pemesan. Yang berbeda cuma model yang
     * diikat routernya, dan itu harus berbeda: satu rute yang menerima
     * "kode" apa adanya akan menerima kode milik pesanan yang tidak ada.
     */
    public function titipkanKelebihanSewa(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        return $this->simpanKelebihanJadiTitipan($penyewaan, $request);
    }

    private function simpanKelebihanJadiTitipan(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        Request $request,
    ): JsonResponse {
        $data = $request->validate([
            /*
             | Janji pengembalian, kalau pelanggan memintanya.
             |
             | Kosakatanya SAMA PERSIS dengan ubahStatus dan pindah paket
             | ('refund'/'saldo'). Tiga pintu untuk satu persoalan yang
             | memakai tiga kata berbeda adalah tiga tempat yang harus
             | diingat sekaligus pada hari salah satunya diubah.
             |
             | Bawaannya 'saldo': yang diminta layar ini satu tombol, dan
             | tombol satu-satunya harus mengerjakan hal yang benar untuk
             | sembilan dari sepuluh kali. Yang kesepuluh diselesaikan lewat
             | "Kembalikan jadi uang" yang sudah berdiri di layar Titipan
             | Saldo — uangnya sudah tercatat, dan itu bagian yang tidak
             | bisa diperbaiki belakangan.
             */
            'perlakuan' => ['nullable', 'in:refund,saldo'],
        ]);

        $posisi = KelebihanBayar::untuk($pesanan);

        /*
         | Dihitung ULANG di sini, dan penolakannya menyebut sebabnya.
         |
         | Layar yang dibuka dua admin menampilkan tombol yang sama; yang
         | kedua menekannya sesudah yang pertama selesai, dan layarnya belum
         | tahu. Tanpa pemeriksaan ini lahir baris kedua bernilai penuh.
         | Pembatalan memakai pagar yang sama lewat kolom saldo_id.
         */
        if ($posisi['belum_dicatat'] <= 0) {
            return response()->json([
                'pesan' => $posisi['nominal'] > 0
                    ? 'Kelebihan bayar pesanan ini sudah tercatat sebagai titipan '
                        .$posisi['sudah_dicatat_teks'].'. Buka layar Titipan Saldo untuk melihatnya.'
                    : 'Pesanan ini tidak punya kelebihan bayar yang perlu dicatat.',
                'errors' => ['kelebihan' => ['Tidak ada kelebihan yang belum dicatat.']],
            ], 422);
        }

        $mintaKembali = ($data['perlakuan'] ?? 'saldo') === 'refund';
        $total = (int) (TagihanPesanan::untuk($pesanan, hanyaDiterima: true)['total'] ?? 0);

        $saldo = SaldoPelanggan::create([
            'whatsapp' => $pesanan->whatsapp,
            'nama' => $pesanan->nama,
            'nominal' => $posisi['belum_dicatat'],
            'asal_kode' => $pesanan->kode,
            'minta_kembali' => $mintaKembali,
            'alasan' => mb_substr(
                ($mintaKembali ? 'Minta dikembalikan — k' : 'K')
                .'elebihan bayar pesanan '.$pesanan->kode.': '
                .$posisi['nominal_teks'].' lebih daripada tagihan '
                .RincianBiaya::rupiah($total)
                .', dicatat '.now()->translatedFormat('j F Y'),
                0,
                191,
            ),
            'dicatat_oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        $this->catat($request, 'titipkan kelebihan bayar', [
            'kode' => $pesanan->kode,
            'nominal' => $saldo->nominal,
            'untuk' => $saldo->whatsapp,
            'minta_kembali' => $saldo->minta_kembali ? 'ya' : 'tidak',
            'titipan_id' => $saldo->id,
        ]);

        /*
         | Pemiliknya DIKABARI, dan di sini suratnya paling perlu: ia tidak
         | pernah meminta titipan. Ia transfer kelebihan, mendapat balasan
         | "lunas", dan selesai. Tanpa surat ini satu-satunya yang tahu
         | uangnya masih di kami adalah admin yang menekan tombolnya.
         */
        KabarTitipan::dicatat($saldo);

        return response()->json([
            'pesan' => 'Kelebihan '.RincianBiaya::rupiah((int) $saldo->nominal)
                .' disimpan sebagai titipan '.($pesanan->nama ?: 'pemesan').'.',
            'data' => [
                'titipan_id' => $saldo->id,
                'nominal' => (int) $saldo->nominal,
                'kelebihan_bayar' => KelebihanBayar::untuk($pesanan->fresh()),
            ],
        ], 201);
    }

    /**
     * Berapa yang akan LEBIH kalau nominal ini jadi diterima.
     *
     * Nol kalau tidak bisa dihitung — pesanan tanpa tagihan yang berdiri
     * (TagihanPesanan membalas larik kosong) tidak boleh dianggap kelebihan
     * seluruhnya. Itu bukan kehati-hatian berlebih: pada data lama
     * `total_tagihan` sebagian masih null, dan membandingkannya apa adanya
     * melaporkan SETIAP pembayaran sebagai kelebihan penuh. Saya sempat
     * tertipu oleh angka itu sendiri saat menelusuri cacat ini.
     */
    private function kelebihanBila(
        PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan,
        int $nominal,
    ): int {
        $posisi = TagihanPesanan::untuk($pesanan, hanyaDiterima: true);

        if ($posisi === []) {
            return 0;
        }

        return max(0, ((int) $posisi['sudah'] + $nominal) - (int) $posisi['total']);
    }

    /**
     * Menerima atau menolak sebuah bukti pembayaran.
     *
     * DI SINILAH kelebihan bayar paling sering lahir, dan sampai 27 Desember
     * 2026 ia lenyap tanpa jejak. Dibuktikan dengan transaksi yang dibatalkan:
     * pelanggan transfer Rp 1.000.000 untuk sisa Rp 675.000, admin menekan
     * "Terima", dan hasilnya sisa dilaporkan Rp 0, pesanan LUNAS, baris
     * titipan bertambah NOL. Tidak ada satu pun tempat yang mencatat bahwa
     * kami masih berutang Rp 325.000 kepadanya — yang mengingatnya cuma
     * pelanggan, dan ia yang menagih.
     *
     * Penjaganya meniru perpindahan paket, yang sudah memakai bentuk ini
     * sejak awal: begitu ada kelebihan, permintaannya DITOLAK dengan angkanya
     * disebutkan, dan admin memilih nasib uangnya. Bukan karena menolak itu
     * bagus, melainkan karena pesanan yang sudah berstatus lunas sementara
     * selisihnya menggantung tanpa keputusan adalah keadaan yang paling mudah
     * terlupakan: tripnya jalan, dan tidak ada yang kembali memeriksanya.
     *
     * Berlaku untuk trip DAN sewa — keduanya dihitung TagihanPesanan yang
     * sama, dan keduanya punya nomor WhatsApp pemesan.
     */
    public function ubahStatus(KonfirmasiPembayaran $pembayaran, Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', array_keys(config('orcha.status_pembayaran'))),
            'catatan_admin' => 'nullable|string|max:1000',
            /*
             | Nasib kelebihannya, kalau ada.
             |
             | Kosakatanya SAMA PERSIS dengan pindah-paket ('refund'/'saldo'),
             | dan itu disengaja walau 'refund' satu-satunya kata Inggris di
             | sekitarnya. Saya sempat menulis 'kembalikan' di sini karena lebih
             | sepadan dengan bahasa repo — lalu pintu lamanya akan mengirim
             | 'refund' dan pintu baru menolaknya. Dua kosakata untuk satu
             | persoalan lebih mahal daripada satu kata yang kurang seragam.
             */
            'kelebihan' => ['nullable', 'in:refund,saldo'],
        ]);

        $sebelum = $pembayaran->status;
        $pesanan = $pembayaran->pesanan();

        /*
         | Dihitung HANYA saat bukti ini baru akan diterima.
         |
         | Kalau statusnya sudah 'diterima' sejak tadi, nominalnya sudah ikut
         | terhitung di TagihanPesanan — menambahkannya lagi akan melaporkan
         | kelebihan yang tidak ada, dan admin yang menekan "Terima" dua kali
         | pada baris yang sama akan diminta memutuskan uang khayalan.
         */
        $kelebihan = $sebelum !== 'diterima' && $data['status'] === 'diterima'
            ? $this->kelebihanBila($pesanan, (int) $pembayaran->nominal)
            : 0;

        if ($kelebihan > 0 && empty($data['kelebihan'])) {
            return response()->json([
                'pesan' => 'Transfer ini Rp '.number_format((int) $pembayaran->nominal, 0, ',', '.')
                    .', sedangkan sisa tagihannya cuma '
                    .RincianBiaya::rupiah(max(0, (int) $pembayaran->nominal - $kelebihan))
                    .'. Kelebihan Rp '.number_format($kelebihan, 0, ',', '.')
                    .' mau dikembalikan atau disimpan sebagai titipan untuk pesanan berikutnya?',
                'butuh_keputusan_kelebihan' => true,
                'kelebihan' => $kelebihan,
            ], 422);
        }

        $saldo = null;

        /*
         | Satu transaksi: status dan titipannya berdiri bersama atau tidak
         | sama sekali. Status yang sudah 'diterima' sementara titipannya
         | gagal ditulis adalah persis cacat yang sedang ditambal di sini,
         | cuma dengan jalan yang berbeda.
         */
        DB::transaction(function () use ($pembayaran, $data, $pesanan, $kelebihan, $request, &$saldo) {
            $pembayaran->update([
                'status' => $data['status'],
                'catatan_admin' => $data['catatan_admin'] ?? $pembayaran->catatan_admin,
            ]);

            /*
             | KEDUA pilihan melahirkan baris, bukan cuma 'saldo'.
             |
             | Sampai 28 Desember 2026, 'refund' melahirkan NOL baris: cuma
             | satu catatan di jejak audit, yang tidak pernah dibuka sampai
             | ada yang mencarinya. Akibatnya persis cacat yang ditambal
             | sehari sebelumnya lewat jalan yang berbeda — kami berutang
             | sejumlah uang kepada seseorang, pesanannya lunas, tripnya
             | jalan, dan satu-satunya yang mengingat utang itu pelanggan.
             |
             | Yang membedakan keduanya cuma penanda `minta_kembali`: uangnya
             | sama-sama ada di kas kami, sama-sama bukan pendapatan kami,
             | dan sama-sama diselesaikan lewat tombol "Kembalikan jadi uang"
             | yang sudah berdiri. Yang dipilih admin bukan "dicatat atau
             | tidak", melainkan "diselesaikan bagaimana".
             */
            if ($kelebihan > 0 && in_array($data['kelebihan'] ?? null, ['saldo', 'refund'], true)) {
                $mintaKembali = $data['kelebihan'] === 'refund';

                $saldo = SaldoPelanggan::create([
                    'whatsapp' => $pesanan->whatsapp,
                    'nama' => $pesanan->nama,
                    'nominal' => $kelebihan,
                    'asal_kode' => $pesanan->kode,
                    'minta_kembali' => $mintaKembali,
                    'alasan' => mb_substr(
                        ($mintaKembali ? 'Minta dikembalikan — k' : 'K')
                        .'elebihan bayar dari transfer '
                        .RincianBiaya::rupiah((int) $pembayaran->nominal)
                        .' yang diterima '.now()->translatedFormat('j F Y'),
                        0,
                        191,
                    ),
                    'dicatat_oleh' => $request->attributes->get('admin_pemanggil'),
                ]);
            }
        });

        /*
         | Pelanggan dikabari titipannya, dan dikirim DI LUAR transaksi.
         |
         | Titipan yang lahir di sini adalah yang PALING tidak diketahui
         | pemiliknya: ia tidak memintanya, ia cuma transfer kelebihan dan
         | mendapat balasan "lunas". Tanpa surat ini satu-satunya yang tahu
         | uangnya masih di kami adalah admin yang menekan tombolnya.
         */
        if ($saldo !== null) {
            KabarTitipan::dicatat($saldo);
        }

        $this->catat($request, 'ubah status pembayaran', [
            'kode' => $pembayaran->kode,
            'nominal' => $pembayaran->nominal,
            'dari' => $sebelum,
            'ke' => $data['status'],
            'kelebihan' => $kelebihan ?: null,
            'perlakuan_kelebihan' => $kelebihan > 0 ? ($data['kelebihan'] ?? null) : null,
            'titipan_id' => $saldo?->id,
        ]);

        // Satu kejadian, satu langkah: menyetujui bukti transfer sekaligus
        // memajukan status pendaftarannya. Dijalankan di sini, bukan di lemon,
        // supaya berlaku dari mana pun statusnya diubah.
        $pesan = 'Status pembayaran diperbarui.';
        // Sudah diambil di atas untuk penjaga kelebihan bayar; yang perlu di
        // sini cuma keadaannya yang terbaru, sesudah statusnya berubah.
        $pesanan?->refresh();
        $statusBaru = StatusPendaftaran::selaraskan($pesanan);

        if ($statusBaru) {
            $rujukan = $pesanan instanceof PendaftaranOpenTrip
                ? config('orcha.status_pendaftaran')
                : config('orcha.status_penyewaan');

            $label = $rujukan[$statusBaru] ?? $statusBaru;
            $pesan .= " Status pesanan {$pesanan->kode} ikut menjadi {$label}.";

            $this->catat($request, 'status pesanan menyesuaikan pembayaran', [
                'kode' => $pesanan->kode,
                'ke' => $statusBaru,
            ]);
        }

        // Pelanggan diberi tahu begitu pembayarannya diperiksa. Sebelumnya ia
        // hanya diberi tahu saat MENGIRIM bukti, lalu menunggu tanpa kabar —
        // dan yang paling sering ditanyakan lewat WhatsApp justru ini.
        if ($sebelum !== $data['status']) {
            KabarPembayaran::kirim($pembayaran->fresh(), $pesanan);
        }

        return response()->json([
            'data' => (new PembayaranResource($pembayaran->fresh()))->resolve(),
            'pesan' => $pesan,
        ]);
    }
}
