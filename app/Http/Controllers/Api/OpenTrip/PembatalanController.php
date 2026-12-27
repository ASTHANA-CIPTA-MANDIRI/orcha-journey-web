<?php

namespace App\Http\Controllers\Api\OpenTrip;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\OpenTrip\PembatalanResource;
use App\Models\OpenTrip\Pembatalan;
use App\Support\GambarWebp;
use App\Support\PerkiraanPotongan;
use App\Support\SelaraskanPembatalan;
use App\Support\TagihanPesanan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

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
        ]);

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

        // Bukti wajib begitu ada uang yang benar-benar berangkat. Rp 0 tidak
        // punya transfer untuk dibuktikan — lihat Pembatalan::pengembalianTercatat().
        $bukti = $request->file('bukti');

        if ($data['nominal_dikembalikan'] > 0 && ! $bukti && blank($pembatalan->bukti_transfer)) {
            return response()->json([
                'pesan' => 'Lampirkan bukti transfernya. Pengembalian tanpa bukti '
                    .'tidak bisa dibantahkan saat ditagih kedua kali.',
                'errors' => ['bukti' => ['Bukti transfer belum dilampirkan.']],
            ], 422);
        }

        $pembatalan->update([
            'nominal_dikembalikan' => $data['nominal_dikembalikan'],
            'dikembalikan_pada' => $data['dikembalikan_pada'],
            'bukti_transfer' => $bukti ? self::simpanBukti($bukti) : $pembatalan->bukti_transfer,
            'dicatat_oleh' => $request->attributes->get('admin_pemanggil') ?: 'tidak diketahui',
        ]);

        $this->catat($request, 'catat pengembalian dana pembatalan', [
            'kode' => $pembatalan->kode_pendaftaran,
            'nominal' => $data['nominal_dikembalikan'],
            'tanggal' => $data['dikembalikan_pada'],
        ]);

        return response()->json([
            'data' => (new PembatalanResource($pembatalan->fresh()->load(['pendaftaran.paket', 'penyewaan'])))->resolve(),
            'pesan' => 'Pengembalian dana tercatat.',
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
