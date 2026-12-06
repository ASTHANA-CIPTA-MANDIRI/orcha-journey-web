<?php

namespace App\Http\Controllers\Api\Rab;

use App\Http\Controllers\Api\ApiController;
use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabPemasukan;
use App\Models\Rab\RabRealisasi;
use App\Models\Rab\RabRealisasiBayar;
use App\Support\GambarWebp;
use App\Support\Rab\RekapRab;
use App\Support\RincianBiaya;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Rekap pengeluaran sesudah trip jalan.
 *
 * Menjawab dua hal yang tidak bisa dijawab RAB sendirian: trip ini
 * sebenarnya untung berapa, dan uang mana yang masih menggantung.
 *
 * Yang dicatat per baris biaya ada TIGA angka — RAB, tagihan vendor, dan
 * yang dibayar. Alasan angka ketiga ada di RekapRab; ringkasnya, tanpa
 * tagihan yang dicatat terpisah, hotel yang lupa dilunasi terlihat persis
 * seperti hotel yang memberi cashback.
 */
class RealisasiController extends ApiController
{
    /**
     * Banyaknya lembar bukti yang boleh menempel pada SATU pembayaran.
     *
     * Bukan batas yang dicari-cari: satu kali uang keluar realistisnya
     * kwitansi vendor, nota, bukti transfer, dan satu-dua halaman lanjutan.
     * Yang dijaga batas ini bukan kerapian melainkan unggahannya — lima
     * gambar 4 MB sudah 20 MB dalam satu permintaan, dan hosting memutusnya
     * tanpa pesan yang bisa dibaca admin.
     */
    private const BATAS_BUKTI = 5;

    /**
     * Aturan satu lembar bukti.
     *
     * BUKAN 'image'. Vendor besar — hotel berjaringan, bus PO — mengirim
     * invoice dan kwitansi sebagai PDF, dan 'image' menolaknya mentah
     * mentah dengan kalimat "harus berupa gambar". Yang terjadi kemudian:
     * admin memotret layar laptopnya sendiri, dan yang tersimpan sebagai
     * bukti adalah foto miring sebuah monitor.
     *
     * @return array<int, string>
     */
    private static function aturanBukti(): array
    {
        return ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:4096'];
    }

    /**
     * Menolak perubahan pada rekap yang sudah ditutup.
     *
     * 423 Locked, bukan 403: yang menolak bukan izin orangnya melainkan
     * keadaan datanya, dan pesan "tidak punya akses" akan membuat admin
     * mencari siapa yang harus memberi izin alih-alih membuka kuncinya.
     */
    private function tolakKalauTerkunci(Rab $rab): void
    {
        /*
         | Pesannya dirakit DI DALAM cabang, bukan sebagai argumen abort_if.
         | Argumen dihitung lebih dulu apa pun syaratnya — dan pada rekap
         | yang tidak terkunci, tanggalnya null: setiap penyimpanan jadi 500.
         */
        if (! $rab->rekap_terkunci) {
            return;
        }

        abort(423, 'Rekap trip ini sudah ditutup pada '
            .$rab->rekap_dikunci_pada->locale('id')->translatedFormat('j M Y')
            .'. Buka kuncinya dulu kalau angkanya memang harus diperbaiki.');
    }

    /** Menutup buku rekap: angkanya tidak boleh berubah lagi. */
    public function kunciRekap(Rab $rab, Request $request): JsonResponse
    {
        /*
         | Disetel langsung, bukan lewat update() bermuatan larik: kedua
         | kolom ini sengaja TIDAK fillable — sama seperti `versi` — supaya
         | kunci rekap tidak pernah bisa ikut terbawa muatan borang mana
         | pun. update() dengan kunci yang tidak fillable tidak menolak
         | apa-apa, ia cuma membuangnya diam-diam dan berkata berhasil.
         */
        $rab->rekap_dikunci_pada = now();
        $rab->rekap_dikunci_oleh = $request->attributes->get('admin_pemanggil');
        $rab->save();

        $this->catat($request, 'kunci rekap rab', ['kode' => $rab->kode]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Rekap ditutup. Angkanya tidak bisa diubah sampai kuncinya dibuka.',
        ]);
    }

    /**
     * Membuka kunci — DIIZINKAN, tetapi selalu berjejak.
     *
     * Larangan yang tidak bisa ditembus pada akhirnya ditembus lewat basis
     * data, dan di sana tidak ada jejak sama sekali.
     */
    public function bukaKunciRekap(Rab $rab, Request $request): JsonResponse
    {
        $sebelum = $rab->rekap_dikunci_oleh;

        $rab->rekap_dikunci_pada = null;
        $rab->rekap_dikunci_oleh = null;
        $rab->save();

        $this->catat($request, 'buka kunci rekap rab', [
            'kode' => $rab->kode, 'dari' => 'dikunci oleh '.($sebelum ?: 'tidak tercatat'), 'ke' => 'terbuka',
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Kunci dibuka. Perubahan sesudah ini tercatat di jejak audit.',
        ]);
    }

    /** Rekap lengkap sebuah RAB. */
    public function index(Rab $rab): JsonResponse
    {
        return response()->json([
            'data' => RekapRab::untuk($rab) + [
                'rab' => [
                    'id' => $rab->id,
                    'kode' => $rab->kode,
                    'judul' => $rab->judul,
                    'status' => $rab->status,
                    'status_label' => $rab->status_label,
                    'tanggal_mulai' => $rab->tanggal_mulai?->toDateString(),
                    'jumlah_peserta' => $rab->jumlah_peserta,
                ],
                'jenis_bayar' => config('orcha.rab.realisasi_jenis'),
                /*
                 | Daftar kategori ikut dikirim dari sini.
                 |
                 | Dipakai borang "pengeluaran di luar RAB" di lemon. Tanpa
                 | ini lemon harus memanggil /rab/katalog hanya untuk sepuluh
                 | label — panggilan kedua yang membawa seluruh master harga,
                 | vendor, dan destinasi demi satu pilihan.
                 */
                'kategori' => config('orcha.rab.kategori'),
            ],
        ]);
    }

    /**
     * Mengisi atau memperbarui tagihan sebuah baris biaya.
     *
     * Dibuat saat pertama diisi, bukan disiapkan kosong untuk seluruh baris:
     * baris yang PUNYA rekap berarti sudah diperiksa orang, dan itu yang
     * membedakannya dari yang terlupa.
     */
    public function simpan(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $biaya->rab_id === (int) $rab->id, 404);

        $data = $request->validate([
            /*
             | present, bukan required: null mengembalikannya ke "belum
             | direkap". Nol adalah tagihan yang SAH — destinasi yang
             | ternyata gratis — jadi keduanya tidak boleh ditumpuk.
             */
            'tagihan' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'pic' => ['sometimes', 'nullable', 'string', 'max:120'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Boleh kosong: sebagian vendor memang dibayar di tempat.
            'jatuh_tempo' => ['sometimes', 'nullable', 'date'],
        ]);

        $realisasi = RabRealisasi::updateOrCreate(
            ['rab_biaya_id' => $biaya->id],
            $data + ['oleh' => $request->attributes->get('admin_pemanggil')],
        );

        $this->catat($request, 'rekap biaya rab', [
            'kode' => $rab->kode, 'biaya' => $biaya->nama, 'tagihan' => $realisasi->tagihan,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => $realisasi->tagihan === null
                ? 'Tagihan dikosongkan — baris ini kembali dihitung belum direkap.'
                : 'Tagihan "'.$biaya->nama.'" disimpan.',
        ]);
    }

    /**
     * Menyimpan tagihan, PIC, dan catatan BANYAK baris sekaligus.
     *
     * Bukan kenyamanan: mengisi dua puluh baris lalu menekan Simpan dua
     * puluh kali berarti dua puluh perjalanan jaringan, dan yang gagal di
     * tengah meninggalkan separuh terisi tanpa ada yang tahu separuh mana.
     *
     * Barisnya diperiksa SELURUHNYA sebelum satu pun disimpan. Melewati
     * diam-diam baris yang bukan milik RAB ini akan membuat "tersimpan"
     * berkata benar untuk pekerjaan yang separuhnya hilang.
     */
    public function simpanMassal(Rab $rab, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        $data = $request->validate([
            'baris' => ['required', 'array', 'min:1', 'max:200'],
            'baris.*.biaya_id' => ['required', 'integer'],
            // present, bukan required: null mengembalikan baris itu ke
            // "belum direkap", dan nol adalah tagihan yang sah.
            'baris.*.tagihan' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'baris.*.pic' => ['sometimes', 'nullable', 'string', 'max:120'],
            'baris.*.catatan' => ['sometimes', 'nullable', 'string', 'max:500'],
            'baris.*.jatuh_tempo' => ['sometimes', 'nullable', 'date'],
        ], [], ['baris' => 'daftar baris']);

        $milik = $rab->biaya()->pluck('id')->map(fn ($i) => (int) $i)->all();

        foreach ($data['baris'] as $b) {
            abort_unless(in_array((int) $b['biaya_id'], $milik, true), 404);
        }

        $oleh = $request->attributes->get('admin_pemanggil');

        foreach ($data['baris'] as $b) {
            RabRealisasi::updateOrCreate(
                ['rab_biaya_id' => (int) $b['biaya_id']],
                array_intersect_key($b, array_flip(['tagihan', 'pic', 'catatan', 'jatuh_tempo']))
                    + ['oleh' => $oleh],
            );
        }

        $this->catat($request, 'rekap biaya rab massal', [
            'kode' => $rab->kode, 'jumlah' => count($data['baris']),
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => count($data['baris']).' baris disimpan.',
        ]);
    }

    /**
     * Melampirkan dokumen TAGIHAN vendor — invoice, penawaran, revisinya.
     *
     * Berbeda arti dari bukti pembayaran, dan karena itu jalurnya sendiri:
     * bukti pembayaran membuktikan uangnya keluar, dokumen ini membuktikan
     * kenapa segitu. Selama hanya ada yang pertama, angka tagihan di rekap
     * tidak punya apa pun di belakangnya selain ingatan orang yang
     * mengetiknya.
     */
    public function tambahDokumen(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $biaya->rab_id === (int) $rab->id, 404);

        $realisasi = RabRealisasi::firstOrCreate(
            ['rab_biaya_id' => $biaya->id],
            ['oleh' => $request->attributes->get('admin_pemanggil')],
        );

        $sisa = self::BATAS_BUKTI - count($realisasi->semua_bukti);

        $request->validate([
            'bukti_lain' => ['required', 'array', 'min:1', 'max:'.max($sisa, 0)],
            'bukti_lain.*' => self::aturanBukti(),
        ], [
            'bukti_lain.required' => 'Pilih berkas dokumennya dulu.',
            'bukti_lain.max' => $sisa < 1
                ? 'Tagihan ini sudah memuat '.self::BATAS_BUKTI.' lembar dokumen — '
                    .'lepas salah satu dulu.'
                : 'Sisa tempatnya '.$sisa.' lembar lagi.',
        ], ['bukti_lain' => 'dokumen tagihan']);

        $realisasi->tambahBukti($this->simpanLembar($request));

        $this->catat($request, 'tambah dokumen tagihan rab', [
            'kode' => $rab->kode, 'biaya' => $biaya->nama,
            'jumlah' => count($realisasi->fresh()->semua_bukti),
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Dokumen tagihan ditambahkan. Sekarang '
                .count($realisasi->fresh()->semua_bukti).' lembar.',
        ], 201);
    }

    /** Melepas satu lembar dokumen tagihan; berkasnya tetap di arsip. */
    public function hapusDokumen(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $biaya->rab_id === (int) $rab->id, 404);
        abort_unless($biaya->realisasi !== null, 404);

        $data = $request->validate(['jalur' => ['required', 'string', 'max:255']], [],
            ['jalur' => 'lembar dokumen']);

        abort_unless(
            $biaya->realisasi->buangBukti($data['jalur'], $request->attributes->get('admin_pemanggil')),
            404,
        );

        $this->catat($request, 'lepas dokumen tagihan rab', [
            'kode' => $rab->kode, 'biaya' => $biaya->nama,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Lembar dilepas. Berkasnya tetap tersimpan di arsip.',
        ]);
    }

    /**
     * Mencatat satu pembayaran ke vendor, beserta buktinya.
     *
     * Buktinya opsional di sini — pembayaran yang sudah terjadi tetap harus
     * bisa dicatat walau fotonya masih di ponsel orang lain. Yang belum
     * punya bukti DISEBUT di layar, jadi ia tidak hilang diam-diam.
     */
    public function tambahBayar(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $biaya->rab_id === (int) $rab->id, 404);

        $data = $request->validate([
            'jenis' => ['required', Rule::in(array_keys(config('orcha.rab.realisasi_jenis')))],
            /*
             | SELALU positif. Refund adalah jenis tersendiri, bukan nominal
             | negatif: sekali angka boleh negatif, setiap penjumlahan di
             | seluruh laporan harus ingat memeriksa tandanya.
             */
            'nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'tanggal' => ['sometimes', 'nullable', 'date'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:300'],
            'bukti' => array_merge(['sometimes', 'nullable'], self::aturanBukti()),
            'bukti_lain' => ['sometimes', 'nullable', 'array', 'max:'.(self::BATAS_BUKTI - 1)],
            'bukti_lain.*' => self::aturanBukti(),
        ], [
            'bukti_lain.max' => 'Satu pembayaran paling banyak '.self::BATAS_BUKTI.' lembar bukti.',
        ], ['bukti' => 'bukti transfer', 'bukti_lain' => 'lembar bukti tambahan']);

        /*
         | Baris rekapnya dibuat kalau belum ada, dengan tagihan KOSONG.
         |
         | Mengisinya otomatis sebesar nominal yang baru dibayar akan membuat
         | DP Rp 500.000 terbaca sebagai tagihan Rp 500.000 — lalu hotel
         | delapan juta tampil hemat tujuh setengah juta.
         */
        $realisasi = RabRealisasi::firstOrCreate(
            ['rab_biaya_id' => $biaya->id],
            ['oleh' => $request->attributes->get('admin_pemanggil')],
        );

        $bayar = RabRealisasiBayar::create([
            'realisasi_id' => $realisasi->id,
            'jenis' => $data['jenis'],
            'nominal' => (int) $data['nominal'],
            'tanggal' => $data['tanggal'] ?? now()->toDateString(),
            'catatan' => $data['catatan'] ?? null,
            'oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        // Jalur yang sama dengan bukti pelanggan: cakram rahasia, di luar
        // disk publik. Bukti transfer memuat nomor rekening dan nama.
        $bayar->tambahBukti($this->simpanLembar($request));

        $this->catat($request, 'bayar vendor rab', [
            'kode' => $rab->kode, 'biaya' => $biaya->nama,
            'jenis' => $bayar->jenis, 'nominal' => $bayar->nominal,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => $bayar->jenis_label.' '.RincianBiaya::rupiah($bayar->nominal)
                .' dicatat'.$this->sebutBukti($bayar),
        ], 201);
    }

    /**
     * Mengubah pembayaran yang sudah tercatat.
     *
     * Sebelum jalur ini ada, satu digit yang salah ketik hanya bisa
     * diperbaiki dengan MENGHAPUS pembayarannya lalu mengetik ulang — dan
     * karena berkas buktinya ikut lepas dari baris yang dihapus, seluruh
     * kwitansinya harus diunggah ulang. Yang terjadi di lapangan: angkanya
     * dibiarkan salah.
     *
     * Buktinya sengaja TIDAK disentuh di sini. Mengganti lembar punya
     * jalurnya sendiri yang mengarsipkan yang lama; menumpangkannya di sini
     * membuat "perbaiki nominal" diam-diam juga berarti "arsipkan bukti".
     */
    public function ubahBayar(Rab $rab, RabRealisasiBayar $bayar, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $bayar->realisasi->biaya->rab_id === (int) $rab->id, 404);

        $data = $request->validate([
            'jenis' => ['required', Rule::in(array_keys(config('orcha.rab.realisasi_jenis')))],
            // SELALU positif; refund adalah jenis tersendiri, bukan nominal
            // negatif. Alasannya di tambahBayar().
            'nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'tanggal' => ['sometimes', 'nullable', 'date'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:300'],
        ], [], ['nominal' => 'nominal']);

        $sebelum = $bayar->jenis_label.' '.RincianBiaya::rupiah($bayar->nominal);

        $bayar->update([
            'jenis' => $data['jenis'],
            'nominal' => (int) $data['nominal'],
            'tanggal' => $data['tanggal'] ?? $bayar->tanggal?->toDateString(),
            'catatan' => array_key_exists('catatan', $data) ? $data['catatan'] : $bayar->catatan,
        ]);

        /*
         | Nilai LAMA ikut dicatat, bukan cuma yang baru.
         |
         | Pertanyaan yang muncul saat uangnya dipersoalkan selalu "dulu
         | tertulis berapa", dan jejak yang hanya memuat keadaan akhir tidak
         | bisa menjawabnya.
         */
        $this->catat($request, 'ubah bayar vendor rab', [
            'kode' => $rab->kode, 'bayar_id' => $bayar->id,
            'dari' => $sebelum,
            'ke' => $bayar->jenis_label.' '.RincianBiaya::rupiah($bayar->nominal),
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Pembayaran diperbarui jadi '.$bayar->jenis_label.' '
                .RincianBiaya::rupiah($bayar->nominal).'.',
        ]);
    }

    /**
     * Mengubah pengeluaran tak terduga yang sudah tercatat.
     *
     * Nominalnya hidup di `tagihan` realisasi, bukan di harga satuan biaya —
     * harga satuan baris di luar RAB SELALU nol, dan itu yang menjaga modal
     * rencana tidak bergeser sedikit pun. Mengubahnya di sini berarti
     * mengubah tagihan, bukan rencana.
     */
    public function ubahLuar(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $biaya->rab_id === (int) $rab->id, 404);
        // Baris RAB yang sebenarnya diubah di layar penyusun: mengubahnya
        // dari rekap berarti menggeser penawaran dari tempat yang tidak
        // memperlihatkan akibatnya.
        abort_unless((bool) $biaya->di_luar_rab, 404);

        $data = $request->validate([
            'nama' => ['required', 'string', 'max:150'],
            'kategori' => ['required', Rule::in(array_keys(config('orcha.rab.kategori', [])))],
            'nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pic' => ['sometimes', 'nullable', 'string', 'max:120'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], [], ['nama' => 'nama pengeluaran', 'nominal' => 'nominal']);

        $biaya->update(['nama' => trim($data['nama']), 'kategori' => $data['kategori']]);

        RabRealisasi::updateOrCreate(
            ['rab_biaya_id' => $biaya->id],
            [
                'tagihan' => (int) $data['nominal'],
                'pic' => $data['pic'] ?? null,
                'catatan' => $data['catatan'] ?? null,
                'oleh' => $request->attributes->get('admin_pemanggil'),
            ],
        );

        $this->catat($request, 'ubah pengeluaran luar rab', [
            'kode' => $rab->kode, 'nama' => $biaya->nama, 'nominal' => (int) $data['nominal'],
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Pengeluaran "'.$biaya->nama.'" diperbarui.',
        ]);
    }

    /**
     * SATU transfer yang melunasi beberapa tagihan sekaligus.
     *
     * Membayar hotel dan bus dalam satu transfer adalah kejadian biasa, dan
     * tanpa jalur ini ia harus dicatat sebagai dua pembayaran dengan bukti
     * yang SAMA diunggah dua kali. Yang terjadi kemudian: buktinya hanya
     * ditempel di salah satu, dan yang satunya tercatat tanpa bukti.
     *
     * Berkasnya disimpan SEKALI lalu jalurnya ditempelkan ke setiap
     * pembayaran. Menyimpannya berulang membuat satu bukti transfer berdiri
     * sebagai tiga berkas berbeda di cakram, dan melepas salah satunya
     * terasa seperti melepas bukti yang lain.
     */
    public function bayarMassal(Rab $rab, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);

        $data = $request->validate([
            'jenis' => ['required', Rule::in(array_keys(config('orcha.rab.realisasi_jenis')))],
            'tanggal' => ['sometimes', 'nullable', 'date'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:300'],
            'baris' => ['required', 'array', 'min:1', 'max:50'],
            'baris.*.biaya_id' => ['required', 'integer'],
            'baris.*.nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'bukti' => array_merge(['sometimes', 'nullable'], self::aturanBukti()),
            'bukti_lain' => ['sometimes', 'nullable', 'array', 'max:'.(self::BATAS_BUKTI - 1)],
            'bukti_lain.*' => self::aturanBukti(),
        ], [], ['baris' => 'daftar tagihan']);

        $milik = $rab->biaya()->pluck('id')->map(fn ($i) => (int) $i)->all();

        // Diperiksa SELURUHNYA dulu: satu baris asing tidak boleh membuat
        // separuh pembayaran tercatat dan separuhnya hilang.
        foreach ($data['baris'] as $b) {
            abort_unless(in_array((int) $b['biaya_id'], $milik, true), 404);
        }

        $oleh = $request->attributes->get('admin_pemanggil');
        $lembar = $this->simpanLembar($request);
        $tanggal = $data['tanggal'] ?? now()->toDateString();
        $dibuat = 0;

        foreach ($data['baris'] as $b) {
            $realisasi = RabRealisasi::firstOrCreate(
                ['rab_biaya_id' => (int) $b['biaya_id']],
                ['oleh' => $oleh],
            );

            $bayar = RabRealisasiBayar::create([
                'realisasi_id' => $realisasi->id,
                'jenis' => $data['jenis'],
                'nominal' => (int) $b['nominal'],
                'tanggal' => $tanggal,
                'catatan' => $data['catatan'] ?? null,
                'oleh' => $oleh,
            ]);

            $bayar->tambahBukti($lembar);
            $dibuat++;
        }

        $total = (int) collect($data['baris'])->sum('nominal');

        $this->catat($request, 'bayar vendor rab sekaligus', [
            'kode' => $rab->kode, 'jumlah' => $dibuat, 'nominal' => $total,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => $dibuat.' tagihan dibayar '.RincianBiaya::rupiah($total)
                .($lembar === [] ? ' — buktinya belum diunggah.' : ' beserta buktinya.'),
        ], 201);
    }

    /** Mengganti bukti sebuah pembayaran; yang lama diarsipkan. */
    public function gantiBukti(Rab $rab, RabRealisasiBayar $bayar, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $bayar->realisasi->biaya->rab_id === (int) $rab->id, 404);

        $request->validate([
            // Wajib: jalur ini tidak punya guna lain selain melampirkan
            // berkasnya.
            'bukti' => array_merge(['required'], self::aturanBukti()),
        ], [], ['bukti' => 'bukti transfer']);

        $bayar->gantiBukti(
            self::simpanSatu($request->file('bukti')),
            $request->attributes->get('admin_pemanggil'),
        );

        $this->catat($request, 'ganti bukti bayar vendor', ['kode' => $rab->kode, 'bayar_id' => $bayar->id]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Bukti diperbarui. Yang lama tetap tersimpan di riwayat.',
        ]);
    }

    /**
     * Pengeluaran tak terduga yang TIDAK pernah ada di RAB.
     *
     * Ban bocor, parkir dadakan, denda, tip porter. Sebelum ini satu-satunya
     * cara mencatatnya adalah menambahkannya ke RAB — yang menaikkan modal
     * RENCANA, menggeser untung rencana, dan membuat penawaran yang sudah
     * disetujui pelanggan terbaca berbeda dari yang ditandatangani. Orang
     * lalu memilih tidak mencatatnya sama sekali, dan uangnya hilang dari
     * laporan.
     *
     * Barisnya tinggal di tabel biaya yang sama supaya ikut memakai seluruh
     * perkakas rekap yang sudah ada: tagihan, PIC, pembayaran bertahap,
     * bukti transfer, riwayat ganti bukti, hapus. Yang membedakannya cuma
     * penanda di_luar_rab — dan harga satuannya yang selalu NOL, sebab
     * uangnya hidup di realisasi, bukan di rencana.
     */
    public function tambahLuar(Rab $rab, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:150'],
            'kategori' => ['required', Rule::in(array_keys(config('orcha.rab.kategori', [])))],
            /*
             | Nominalnya WAJIB dan harus di atas nol.
             |
             | Berbeda dari tagihan baris RAB — yang boleh kosong, artinya
             | "belum diperiksa". Pengeluaran tak terduga tidak punya
             | keadaan itu: ia dicatat justru KARENA uangnya sudah keluar.
             | Baris nol tanpa arti cuma menambah daftar yang harus dibaca.
             */
            'nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pic' => ['sometimes', 'nullable', 'string', 'max:120'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:500'],

            /*
             | Pembayarannya BOLEH ikut dicatat sekalian, beserta kwitansinya.
             |
             | Uang tak terduga hampir selalu sudah keluar saat dicatat —
             | sering tunai, sering dari kantong orang. Memaksa dua langkah
             | (catat pengeluaran, lalu buka panel bayar) membuat langkah
             | kedua terlupa, dan barisnya menggantung sebagai "kurang bayar"
             | pada uang yang sebenarnya sudah lunas di tempat.
             |
             | Refund TIDAK termasuk pilihan: uang yang baru saja keluar tidak
             | bisa sekaligus kembali. Kalau vendornya mengembalikan sebagian,
             | itu peristiwa kedua — dicatat lewat panel bayar barisnya.
             */
            /*
             | TANPA 'sometimes', dan itu bukan kelalaian.
             |
             | 'sometimes' berarti "lewati seluruh aturan medan ini kalau
             | kuncinya tidak dikirim" — termasuk required_with-nya. Medan
             | yang hilang justru keadaan yang hendak ditangkap di sini, jadi
             | 'sometimes' membuat penjaganya tidak pernah berbunyi.
             | 'nullable' sendirian sudah membolehkan kosong.
             */
            'bayar_jenis' => ['nullable', 'required_with:bayar_nominal',
                Rule::in(array_diff(array_keys(config('orcha.rab.realisasi_jenis', [])), ['refund']))],
            /*
             | Nominalnya wajib begitu ADA jenis pembayaran ATAU ada kwitansi.
             |
             | Kebalikannya tidak berlaku: buktinya sendiri tetap boleh
             | kosong. Pembayaran yang sudah terjadi harus bisa dicatat walau
             | fotonya masih di ponsel orang lain — prinsip yang sama dengan
             | panel bayar, dan yang belum berbukti sudah DISEBUT di layar
             | jadi ia tidak hilang diam-diam.
             |
             | Tetapi kwitansi TANPA pembayaran ditolak: selembar bukti tanpa
             | pembayaran yang dibuktikannya tidak punya tempat tinggal, dan
             | tidak akan pernah terlihat lagi di layar mana pun.
             */
            'bayar_nominal' => ['nullable', 'required_with:bayar_jenis,bukti,bukti_lain',
                'integer', 'min:1', 'max:100000000000'],
            'bayar_tanggal' => ['sometimes', 'nullable', 'date'],
            'bukti' => array_merge(['sometimes', 'nullable'], self::aturanBukti()),
            // Satu kali uang keluar sering punya beberapa lembar: kwitansi
            // vendor, nota, bukti transfer.
            'bukti_lain' => ['sometimes', 'nullable', 'array', 'max:'.(self::BATAS_BUKTI - 1)],
            'bukti_lain.*' => self::aturanBukti(),
        ], [
            'bayar_nominal.required_with' => 'Sebutkan berapa yang dibayar — kwitansi '
                .'menempel pada pembayaran, bukan pada pengeluarannya.',
            'bukti_lain.max' => 'Satu pembayaran paling banyak '.self::BATAS_BUKTI.' lembar bukti.',
        ], [
            'nama' => 'nama pengeluaran',
            'nominal' => 'nominal',
            'bayar_jenis' => 'jenis pembayaran',
            'bayar_nominal' => 'nominal yang dibayar',
            'bukti' => 'kwitansi',
            'bukti_lain' => 'lembar kwitansi tambahan',
        ]);

        $biaya = RabBiaya::create([
            'rab_id' => $rab->id,
            'kategori' => $data['kategori'],
            'nama' => trim($data['nama']),
            // Satuan rombongan + jumlah 1: subtotalnya harga_satuan × 1 = 0.
            'satuan' => 'rombongan',
            'harga_satuan' => 0,
            'jumlah' => 1,
            'urutan' => ((int) $rab->biaya()->max('urutan')) + 1,
            'di_luar_rab' => true,
        ]);

        $realisasi = RabRealisasi::create([
            'rab_biaya_id' => $biaya->id,
            'tagihan' => $data['nominal'],
            'pic' => $data['pic'] ?? null,
            'catatan' => $data['catatan'] ?? null,
            'oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        $bayar = null;

        if (! empty($data['bayar_nominal'])) {
            $bayar = RabRealisasiBayar::create([
                'realisasi_id' => $realisasi->id,
                'jenis' => $data['bayar_jenis'],
                'nominal' => (int) $data['bayar_nominal'],
                'tanggal' => $data['bayar_tanggal'] ?? now()->toDateString(),
                'oleh' => $request->attributes->get('admin_pemanggil'),
            ]);

            // Jalur yang sama dengan bukti pelanggan: cakram rahasia, di
            // luar disk publik. Kwitansi memuat nama dan sering nominal.
            $bayar->tambahBukti($this->simpanLembar($request));
        }

        $this->catat($request, 'tambah pengeluaran luar rab', [
            'kode' => $rab->kode, 'nama' => $biaya->nama, 'nominal' => $data['nominal'],
            'dibayar' => $bayar?->nominal,
        ]);

        /*
         | Pesannya menyebut apa yang BELUM beres, bukan cuma "tersimpan".
         |
         | Pengeluaran yang tercatat tanpa pembayaran menggantung sebagai
         | kurang bayar pada uang yang mungkin sudah lunas di tempat — dan
         | yang mengetiknya adalah satu-satunya orang yang masih tahu
         | jawabannya pada detik itu.
         */
        $pesan = 'Pengeluaran di luar RAB dicatat. Ia menurunkan untung nyata, bukan mengubah penawaran.';

        if ($bayar && ! $bayar->bukti) {
            $pesan = 'Pengeluaran & pembayarannya dicatat — kwitansinya belum diunggah.';
        } elseif ($bayar) {
            $pesan = 'Pengeluaran & pembayarannya dicatat beserta kwitansinya.';
        }

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => $pesan,
        ], 201);
    }

    /**
     * Membuang satu pengeluaran tak terduga.
     *
     * Hanya yang berpenanda di_luar_rab. Baris RAB yang sebenarnya dihapus
     * lewat layar penyusun — menghapusnya dari rekap berarti mengubah
     * penawaran dari tempat yang tidak memperlihatkan akibatnya.
     */
    public function hapusLuar(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $biaya->rab_id === (int) $rab->id, 404);
        abort_unless((bool) $biaya->di_luar_rab, 404);

        $this->catat($request, 'hapus pengeluaran luar rab', [
            'kode' => $rab->kode, 'nama' => $biaya->nama,
        ]);

        // Realisasi & pembayarannya ikut terbawa lewat kunci asing berantai;
        // berkas buktinya tetap tinggal di arsip, sama seperti hapusBayar().
        $biaya->delete();

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Pengeluaran dihapus. Berkas buktinya tetap tersimpan di arsip.',
        ]);
    }

    public function hapusBayar(Rab $rab, RabRealisasiBayar $bayar, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $bayar->realisasi->biaya->rab_id === (int) $rab->id, 404);

        $this->catat($request, 'hapus bayar vendor rab', [
            'kode' => $rab->kode, 'jenis' => $bayar->jenis, 'nominal' => $bayar->nominal,
        ]);

        $bayar->delete();

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            // Berkasnya TIDAK ikut dihapus dari cakram: bukti sebuah
            // transaksi yang pernah dicatat tidak boleh hilang karena satu
            // baris salah ketik. orcha:berkas-yatim memang tidak menyentuh
            // folder bukti-bayar.
            'pesan' => 'Pembayaran dihapus. Berkas buktinya tetap tersimpan di arsip.',
        ]);
    }

    /**
     * Menambahkan lembar bukti pada pembayaran yang SUDAH ada.
     *
     * Dipisahkan dari gantiBukti(): mengganti berarti "yang tadi salah",
     * menambahkan berarti "ada lembar lain untuk uang keluar yang sama".
     * Dulu cuma ada yang pertama, jadi lembar kedua hanya bisa masuk dengan
     * cara mengarsipkan lembar pertama — yang terbaca seperti bukti hilang.
     */
    public function tambahLampiran(Rab $rab, RabRealisasiBayar $bayar, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $bayar->realisasi->biaya->rab_id === (int) $rab->id, 404);

        $sisa = self::BATAS_BUKTI - count($bayar->semua_bukti);

        $request->validate([
            // Wajib: jalur ini tidak punya guna lain selain melampirkan
            // berkasnya.
            'bukti_lain' => ['required', 'array', 'min:1', 'max:'.max($sisa, 0)],
            'bukti_lain.*' => self::aturanBukti(),
        ], [
            'bukti_lain.required' => 'Pilih berkas lembarnya dulu.',
            'bukti_lain.max' => $sisa < 1
                ? 'Pembayaran ini sudah memuat '.self::BATAS_BUKTI.' lembar bukti — '
                    .'lepas salah satu dulu kalau mau menggantinya.'
                : 'Sisa tempatnya '.$sisa.' lembar lagi.',
        ], ['bukti_lain' => 'lembar bukti']);

        $bayar->tambahBukti($this->simpanLembar($request));

        $this->catat($request, 'tambah lembar bukti bayar vendor', [
            'kode' => $rab->kode, 'bayar_id' => $bayar->id,
            'jumlah' => count($bayar->fresh()->semua_bukti),
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Lembar bukti ditambahkan. Sekarang '
                .count($bayar->fresh()->semua_bukti).' lembar.',
        ], 201);
    }

    /**
     * Melepas satu lembar bukti.
     *
     * Berkasnya TIDAK dihapus dari cakram — ia pindah ke bukti_riwayat.
     * Bukti uang keluar yang pernah dicatat tidak pernah benar-benar
     * dibuang; yang berubah cuma lembar mana yang masih diakui.
     */
    public function hapusLampiran(Rab $rab, RabRealisasiBayar $bayar, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $bayar->realisasi->biaya->rab_id === (int) $rab->id, 404);

        $data = $request->validate([
            /*
             | Dilepas berdasarkan JALUR, bukan nomor urut.
             |
             | Nomor urut pada daftar yang baru saja digambar lemon bisa sudah
             | bergeser kalau ada lembar lain yang dilepas di sela-selanya, dan
             | yang terlepas bukan yang ditunjuk — tanpa satu pun galat.
             | Jalurnya dicocokkan ke daftar yang tersimpan, jadi jalur asing
             | tidak pernah menyentuh cakram.
             */
            'jalur' => ['required', 'string', 'max:255'],
        ], [], ['jalur' => 'lembar bukti']);

        abort_unless(
            $bayar->buangBukti($data['jalur'], $request->attributes->get('admin_pemanggil')),
            404,
        );

        $this->catat($request, 'lepas lembar bukti bayar vendor', [
            'kode' => $rab->kode, 'bayar_id' => $bayar->id,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Lembar dilepas. Berkasnya tetap tersimpan di arsip.',
        ]);
    }

    /*
     |--------------------------------------------------------------------------
     | Pemasukan lain: fee, komisi, cashback
     |--------------------------------------------------------------------------
     |
     | Uang yang MASUK karena trip ini berjalan — fee booking dari kolam
     | renang, komisi resto. Sebelum jalur ini ada, satu-satunya cara
     | mencatatnya adalah menurunkan tagihan vendor sebesar fee-nya: angkanya
     | memang jadi benar, tetapi tagihan di layar lalu tidak sama lagi dengan
     | angka di invoice vendor. Dan untuk fee dari pihak yang TIDAK punya
     | baris di RAB sama sekali, cara itu pun tidak ada — uangnya hilang dari
     | laporan.
     |
     */

    /**
     * Aturan satu baris pemasukan.
     *
     * @return array<string, mixed>
     */
    private function aturanPemasukan(): array
    {
        return [
            'nama' => ['required', 'string', 'max:150'],
            // Vendor BOLEH kosong: fee sering datang dari pihak yang tidak
            // punya baris di RAB — justru itu sebabnya jalur ini ada.
            'vendor_id' => ['sometimes', 'nullable', 'integer', 'exists:tbl_vendor,id'],
            // SELALU positif. Arahnya ditentukan tabelnya, bukan tanda
            // angkanya — alasan yang sama dengan nominal pembayaran.
            'nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'tanggal' => ['sometimes', 'nullable', 'date'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:500'],
            'bukti' => array_merge(['sometimes', 'nullable'], self::aturanBukti()),
            'bukti_lain' => ['sometimes', 'nullable', 'array', 'max:'.(self::BATAS_BUKTI - 1)],
            'bukti_lain.*' => self::aturanBukti(),
        ];
    }

    public function tambahPemasukan(Rab $rab, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        $data = $request->validate($this->aturanPemasukan(), [
            'bukti_lain.max' => 'Satu pemasukan paling banyak '.self::BATAS_BUKTI.' lembar bukti.',
        ], ['nama' => 'nama pemasukan', 'nominal' => 'nominal', 'bukti' => 'bukti terima']);

        $pemasukan = RabPemasukan::create([
            'rab_id' => $rab->id,
            'nama' => trim($data['nama']),
            'vendor_id' => $data['vendor_id'] ?? null,
            'nominal' => (int) $data['nominal'],
            'tanggal' => $data['tanggal'] ?? now()->toDateString(),
            'catatan' => $data['catatan'] ?? null,
            'oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        $pemasukan->tambahBukti($this->simpanLembar($request));

        $this->catat($request, 'tambah pemasukan lain rab', [
            'kode' => $rab->kode, 'nama' => $pemasukan->nama, 'nominal' => $pemasukan->nominal,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Pemasukan "'.$pemasukan->nama.'" dicatat. Ia menaikkan untung nyata, '
                .'bukan mengubah tagihan vendor.',
        ], 201);
    }

    /**
     * Mengubah pemasukan yang sudah tercatat.
     *
     * Berkas yang ikut terkirim DITAMBAHKAN, bukan mengganti yang lama —
     * sama seperti di pembayaran, "perbaiki nominal" tidak boleh diam-diam
     * juga berarti "buang bukti".
     */
    public function ubahPemasukan(Rab $rab, RabPemasukan $pemasukan, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $pemasukan->rab_id === (int) $rab->id, 404);

        $data = $request->validate($this->aturanPemasukan(), [], [
            'nama' => 'nama pemasukan', 'nominal' => 'nominal',
        ]);

        $sebelum = $pemasukan->nama.' '.RincianBiaya::rupiah($pemasukan->nominal);

        $pemasukan->update([
            'nama' => trim($data['nama']),
            'vendor_id' => $data['vendor_id'] ?? null,
            'nominal' => (int) $data['nominal'],
            'tanggal' => $data['tanggal'] ?? $pemasukan->tanggal?->toDateString(),
            'catatan' => array_key_exists('catatan', $data) ? $data['catatan'] : $pemasukan->catatan,
        ]);

        $pemasukan->tambahBukti($this->simpanLembar($request));

        $this->catat($request, 'ubah pemasukan lain rab', [
            'kode' => $rab->kode, 'dari' => $sebelum,
            'ke' => $pemasukan->nama.' '.RincianBiaya::rupiah($pemasukan->nominal),
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Pemasukan "'.$pemasukan->nama.'" diperbarui.',
        ]);
    }

    public function hapusPemasukan(Rab $rab, RabPemasukan $pemasukan, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $pemasukan->rab_id === (int) $rab->id, 404);

        $this->catat($request, 'hapus pemasukan lain rab', [
            'kode' => $rab->kode, 'nama' => $pemasukan->nama, 'nominal' => $pemasukan->nominal,
        ]);

        $pemasukan->delete();

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            // Berkasnya TIDAK ikut dihapus dari cakram, sama seperti
            // hapusBayar: bukti uang yang pernah dicatat tidak boleh hilang
            // karena satu baris salah ketik.
            'pesan' => 'Pemasukan dihapus. Berkas buktinya tetap tersimpan di arsip.',
        ]);
    }

    public function lepasLembarPemasukan(Rab $rab, RabPemasukan $pemasukan, Request $request): JsonResponse
    {
        $this->tolakKalauTerkunci($rab);
        abort_unless((int) $pemasukan->rab_id === (int) $rab->id, 404);

        $data = $request->validate(['jalur' => ['required', 'string', 'max:255']], [],
            ['jalur' => 'lembar bukti']);

        abort_unless(
            $pemasukan->buangBukti($data['jalur'], $request->attributes->get('admin_pemanggil')),
            404,
        );

        $this->catat($request, 'lepas lembar bukti pemasukan rab', [
            'kode' => $rab->kode, 'pemasukan_id' => $pemasukan->id,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Lembar dilepas. Berkasnya tetap tersimpan di arsip.',
        ]);
    }

    /**
     * Menyimpan lembar bukti dari permintaan — yang utama dan yang tambahan.
     *
     * Urutannya dijaga: `bukti` lebih dulu, lalu `bukti_lain` sesuai urutan
     * kirimnya, supaya lembar yang dipilih admin pertama tetap jadi lembar
     * utama dan tautan yang sudah dibagikan tidak berpindah arti.
     *
     * @return list<string>
     */
    private function simpanLembar(Request $request): array
    {
        $lembar = [];

        if ($request->hasFile('bukti')) {
            $lembar[] = $request->file('bukti');
        }

        foreach ((array) $request->file('bukti_lain', []) as $berkas) {
            $lembar[] = $berkas;
        }

        return array_map(fn ($b) => self::simpanSatu($b), $lembar);
    }

    /**
     * Menyimpan satu lembar ke cakram rahasia.
     *
     * PDF disimpan APA ADANYA. GambarWebp memang punya jalur cadangan untuk
     * berkas yang tidak terbaca sebagai gambar, tetapi ia menamainya
     * ".webp" lebih dulu — dan kwitansi PDF bernama .webp adalah berkas
     * yang tidak mau dibuka aplikasi mana pun di komputer admin.
     */
    private static function simpanSatu(UploadedFile $berkas): string
    {
        if (strtolower((string) $berkas->getClientOriginalExtension()) === 'pdf') {
            return '/storage/'.$berkas->store('bukti-bayar', 'rahasia');
        }

        return GambarWebp::simpan($berkas, 'bukti-bayar');
    }

    /** Potongan pesan tentang buktinya, tunggal atau jamak. */
    private function sebutBukti(RabRealisasiBayar $bayar): string
    {
        $jumlah = count($bayar->fresh()->semua_bukti);

        return match (true) {
            $jumlah === 0 => ' — buktinya belum diunggah.',
            $jumlah === 1 => ' beserta buktinya.',
            default => ' beserta '.$jumlah.' lembar buktinya.',
        };
    }

    /**
     * RAB selesai yang rekapnya belum beres — daftar tunggakan.
     *
     * Pertanyaan operasionalnya bukan "trip ini untung berapa" melainkan
     * "trip mana yang uangnya masih menggantung".
     */
    public function tunggakan(): JsonResponse
    {
        $daftar = RekapRab::tunggakan();

        return response()->json([
            'data' => $daftar->all(),
            'meta' => ['jumlah' => $daftar->count()],
        ]);
    }
}
