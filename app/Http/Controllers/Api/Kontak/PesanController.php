<?php

namespace App\Http\Controllers\Api\Kontak;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\Kontak\PesanResource;
use App\Models\Kontak\PesanKontak;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PesanController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $daftar = PesanKontak::query()
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('nama', 'like', "%{$cari}%")
                    ->orWhere('whatsapp', 'like', "%{$cari}%")
                    ->orWhere('email', 'like', "%{$cari}%")
                    ->orWhere('pesan', 'like', "%{$cari}%")
                    ->orWhere('catatan', 'like', "%{$cari}%")
            ))
            ->when($request->string('keperluan')->toString(), fn ($q, $keperluan) => $q->where('keperluan', $keperluan))
            ->when($request->boolean('belum_dibaca'), fn ($q) => $q->belumDibaca())
            ->when($request->boolean('belum_dibalas'), fn ($q) => $q->belumDibalas())

            /*
             | Yang MENGANGGUR: belum dibaca dan sudah lewat sehari. Batasnya
             | sama persis dengan perhatian(), supaya angka di lonceng dan
             | jumlah baris yang keluar dari saringan ini tidak pernah
             | berbeda — dua angka untuk hal yang sama membuat keduanya
             | berhenti dipercaya.
             */
            ->when($request->boolean('menganggur'), fn ($q) => $q->belumDibaca()
                ->where('created_at', '<', now()->subDay()))

            ->when($request->date('dari'), fn ($q, $dari) => $q->whereDate('created_at', '>=', $dari))
            ->when($request->date('sampai'), fn ($q, $sampai) => $q->whereDate('created_at', '<=', $sampai))

            /*
             | Arsip disingkirkan KECUALI diminta.
             |
             | Spam yang lolos honeypot dulu menginap di kotak masuk selamanya
             | dan ikut menggelembungkan angka "belum dibaca" di lonceng.
             | Karena itu bawaannya menyembunyikan arsip — dan ?arsip=1
             | menampilkan HANYA arsipnya, bukan menambahkannya ke daftar:
             | laci yang isinya campur bukan laci.
             */
            ->when($request->boolean('arsip'),
                fn ($q) => $q->terarsip(),
                fn ($q) => $q->aktif())

            ->latest('id')
            ->paginate($this->perHalaman($request));

        $balasan = $this->halaman($daftar, PesanResource::class);

        // Jumlah yang belum dibaca ikut dikirim, terlepas dari saringan yang
        // sedang dipakai. Penyaring "belum dibaca" tanpa angka tidak memberi
        // tahu apa pun sebelum ditekan — dan yang ingin diketahui admin justru
        // sebelum menekannya: masih ada berapa yang menunggu.
        $isi = $balasan->getData(true);
        $isi['meta'] += $this->ringkasan();

        return response()->json($isi);
    }

    /**
     * Angka untuk penanda di bilah samping dan lonceng lemon.
     *
     * Dihitung dari yang BELUM DIBACA dan belum diarsip.
     *
     * Dipecah menurut umur, meniru penanda sewa: yang baru masuk hari ini
     * wajar masih menunggu, yang menganggur lewat sehari itulah yang menyakiti
     * — dan keduanya perlu dibedakan supaya admin tahu mana yang didahulukan.
     *
     * Sejak 31 Des 2026 "belum dibalas" ikut dikirim. Ia TIDAK menggantikan
     * belum_dibaca sebagai angka lonceng: membaca adalah langkah pertama yang
     * selalu dikerjakan di aplikasi ini, sedangkan membalas bisa terjadi di
     * ponsel tanpa lewat lemon sama sekali. Angka yang bisa salah karena
     * admin lupa menekan tombol tidak layak jadi pengganggu di lonceng.
     */
    public function perhatian(): JsonResponse
    {
        return response()->json(['data' => $this->ringkasan()]);
    }

    public function show(PesanKontak $pesan): JsonResponse
    {
        // Versi rinci: ikut membawa pesanan milik pengirim dan pesan-pesan
        // sebelumnya. Query tambahannya hanya sepadan untuk satu pesan yang
        // sedang dibuka, bukan untuk sepuluh baris daftar.
        return response()->json([
            'data' => PesanResource::rinci($pesan)->resolve(),
        ]);
    }

    /**
     * Menandai dibaca — dan sejak 31 Des 2026 bisa DIBATALKAN.
     *
     * Sebelumnya `dibaca_pada ?? now()` searah: satu salah tekan permanen,
     * dan pesan yang sebenarnya belum dikerjakan hilang dari saringan "belum
     * dibaca" tanpa cara mengembalikannya. Penandaan yang tidak bisa
     * dibatalkan membuat orang ragu menekannya sama sekali.
     */
    public function tandaiDibaca(PesanKontak $pesan, Request $request): JsonResponse
    {
        $batal = $request->boolean('batal');

        $pesan->update(['dibaca_pada' => $batal ? null : ($pesan->dibaca_pada ?? now())]);

        $this->catat($request, $batal ? 'tandai pesan belum dibaca' : 'tandai pesan dibaca',
            ['id' => $pesan->id]);

        return $this->satu($pesan, $batal ? 'Pesan ditandai belum dibaca.' : 'Pesan ditandai sudah dibaca.');
    }

    /**
     * Menandai sudah dibalas.
     *
     * Membalas tetap terjadi di WhatsApp, di luar sistem ini — yang dicatat
     * di sini adalah PENGAKUAN admin bahwa ia sudah membalas, bukan bukti
     * terkirimnya. Itu sudah cukup untuk yang dibutuhkan: pesan yang sudah
     * dijawab berhenti ikut antre.
     *
     * Ikut menandai dibaca. Membalas sesuatu yang belum dibaca mustahil, dan
     * dua tombol untuk satu perbuatan meninggalkan pesan "belum dibaca" yang
     * jelas-jelas sudah dijawab.
     */
    public function tandaiDibalas(PesanKontak $pesan, Request $request): JsonResponse
    {
        $batal = $request->boolean('batal');

        $pesan->update($batal
            ? ['dibalas_pada' => null, 'dibalas_oleh' => null]
            : [
                'dibaca_pada' => $pesan->dibaca_pada ?? now(),
                'dibalas_pada' => $pesan->dibalas_pada ?? now(),
                'dibalas_oleh' => $request->attributes->get('admin_pemanggil'),
            ]);

        $this->catat($request, $batal ? 'batalkan tanda pesan dibalas' : 'tandai pesan dibalas',
            ['id' => $pesan->id]);

        return $this->satu($pesan, $batal ? 'Tanda sudah dibalas dilepas.' : 'Pesan ditandai sudah dibalas.');
    }

    /**
     * Catatan admin.
     *
     * "Sudah ditelepon, minta ditawari Januari" selama ini tidak punya tempat
     * selain ingatan orang yang meneleponnya — dan admin berikutnya yang
     * membuka pesan yang sama mengulang telepon itu.
     */
    public function catatan(PesanKontak $pesan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'catatan' => ['nullable', 'string', 'max:2000'],
        ]);

        $pesan->update(['catatan' => filled($data['catatan'] ?? null) ? $data['catatan'] : null]);

        $this->catat($request, 'ubah catatan pesan', ['id' => $pesan->id]);

        return $this->satu($pesan, 'Catatan disimpan.');
    }

    /**
     * Penanggung jawab.
     *
     * Dua admin yang membalas pesan yang sama mengirim dua jawaban berbeda ke
     * satu pelanggan, dan pelanggan menyimpulkan tidak ada yang tahu
     * keadaannya. Namanya diambil dari pemanggil, bukan dikirim lemon:
     * nama yang bisa diketik sendiri bisa diketik nama orang lain.
     */
    public function tangani(PesanKontak $pesan, Request $request): JsonResponse
    {
        $lepas = $request->boolean('lepas');

        $pesan->update([
            'ditangani_oleh' => $lepas ? null : $request->attributes->get('admin_pemanggil'),
        ]);

        $this->catat($request, $lepas ? 'lepas penanganan pesan' : 'ambil penanganan pesan',
            ['id' => $pesan->id]);

        return $this->satu($pesan, $lepas ? 'Penanganan dilepas.' : 'Pesan ini sekarang atas nama Anda.');
    }

    /**
     * Mengarsip — bukan menghapus.
     *
     * Yang sudah masuk adalah kiriman orang. Menghapusnya menghilangkan
     * jejaknya kalau ternyata keliru diarsip, dan "spam" kadang cuma
     * pertanyaan yang ditulis dengan buruk. Yang terarsip hilang dari kotak
     * masuk dan dari angka lonceng, tetapi tetap bisa dibuka lewat ?arsip=1
     * dan dipulihkan.
     */
    public function arsip(PesanKontak $pesan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'alasan' => ['nullable', 'string', 'max:160'],
        ]);

        $pesan->update([
            'diarsip_pada' => $pesan->diarsip_pada ?? now(),
            'arsip_alasan' => $data['alasan'] ?? null,
            // Yang diarsip tidak boleh terus terhitung "belum dibaca".
            'dibaca_pada' => $pesan->dibaca_pada ?? now(),
        ]);

        $this->catat($request, 'arsipkan pesan', ['id' => $pesan->id, 'alasan' => $data['alasan'] ?? '-']);

        return $this->satu($pesan, 'Pesan dipindahkan ke arsip.');
    }

    public function pulihkan(PesanKontak $pesan, Request $request): JsonResponse
    {
        $pesan->update(['diarsip_pada' => null, 'arsip_alasan' => null]);

        $this->catat($request, 'pulihkan pesan dari arsip', ['id' => $pesan->id]);

        return $this->satu($pesan, 'Pesan dikembalikan ke kotak masuk.');
    }

    /**
     * Menandai banyak pesan sekaligus.
     *
     * Dua puluh spam berarti dua puluh klik, dan yang kedua puluh tidak
     * pernah dikerjakan. Idnya DISEBUTKAN satu per satu, bukan "semua yang
     * sedang tersaring": saringan yang ikut berubah di antara permintaan
     * membuat tindakan massal mengenai baris yang tidak pernah dilihat
     * siapa pun.
     */
    public function massal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'array', 'min:1', 'max:200'],
            'id.*' => ['integer'],
            'tindakan' => ['required', Rule::in(['dibaca', 'belum_dibaca', 'arsip', 'pulihkan'])],
        ]);

        $nilai = match ($data['tindakan']) {
            'dibaca' => ['dibaca_pada' => now()],
            'belum_dibaca' => ['dibaca_pada' => null],
            'arsip' => ['diarsip_pada' => now(), 'dibaca_pada' => now()],
            'pulihkan' => ['diarsip_pada' => null, 'arsip_alasan' => null],
        };

        /*
         | Yang SUDAH bernilai tidak disentuh, supaya "dibaca_pada" tidak
         | mundur-maju tiap kali tombolnya ditekan: jam dibaca yang berubah
         | sendiri membuat "sudah didiamkan berapa lama" berbohong.
         */
        $kueri = PesanKontak::whereIn('id', $data['id']);
        if ($data['tindakan'] === 'dibaca') {
            $kueri->whereNull('dibaca_pada');
        } elseif ($data['tindakan'] === 'arsip') {
            $kueri->whereNull('diarsip_pada');
        }

        $jumlah = $kueri->update($nilai);

        $this->catat($request, 'tindakan massal pesan', [
            'tindakan' => $data['tindakan'], 'jumlah' => $jumlah,
        ]);

        return response()->json([
            'data' => ['jumlah' => $jumlah] + $this->ringkasan(),
            'pesan' => $jumlah === 0
                ? 'Tidak ada yang perlu diubah.'
                : "{$jumlah} pesan diperbarui.",
        ]);
    }

    /** Satu pesan beserta ringkasan terkini — lemon memakai keduanya sekaligus. */
    private function satu(PesanKontak $pesan, string $pesanTeks): JsonResponse
    {
        return response()->json([
            'data' => (new PesanResource($pesan->fresh()))->resolve(),
            'meta' => $this->ringkasan(),
            'pesan' => $pesanTeks,
        ]);
    }

    /**
     * Angka-angka kotak masuk, dihitung SEKALI dan dipakai di mana-mana.
     *
     * @return array{belum_dibaca:int, baru:int, lama:int, belum_dibalas:int, arsip:int}
     */
    private function ringkasan(): array
    {
        $batas = now()->subDay();

        $hitung = PesanKontak::aktif()->belumDibaca()
            ->selectRaw('sum(case when created_at < ? then 1 else 0 end) as lama, count(*) as semua', [$batas])
            ->first();

        $semua = (int) ($hitung->semua ?? 0);
        $lama = (int) ($hitung->lama ?? 0);

        return [
            'belum_dibaca' => $semua,
            // Sisanya, supaya lemon tidak perlu mengurangi sendiri.
            'baru' => $semua - $lama,
            'lama' => $lama,
            'belum_dibalas' => PesanKontak::aktif()->belumDibalas()->count(),
            'arsip' => PesanKontak::terarsip()->count(),

            /*
             | Berapa yang menumpuk per keperluan.
             |
             | Saringan keperluan di lemon berupa daftar pilihan, dan daftar
             | pilihan tidak pernah memberi tahu MANA yang sedang menumpuk:
             | admin membukanya satu per satu untuk menemukan bahwa enam dari
             | tujuh kosong. Angkanya menjawab itu sebelum satu pun dipilih.
             |
             | Dihitung dari yang BELUM DIBALAS dan belum diarsip — yang
             | ditanyakan "mana yang masih harus dikerjakan", bukan "berapa
             | pesan yang pernah masuk". Satu query bergrup, bukan tujuh.
             */
            'per_keperluan' => PesanKontak::aktif()->belumDibalas()
                ->selectRaw('keperluan, count(*) as jumlah')
                ->groupBy('keperluan')
                ->pluck('jumlah', 'keperluan')
                ->map(fn ($jumlah) => (int) $jumlah)
                ->all(),
        ];
    }
}
