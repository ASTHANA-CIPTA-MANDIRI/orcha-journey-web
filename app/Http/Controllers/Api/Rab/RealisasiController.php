<?php

namespace App\Http\Controllers\Api\Rab;

use App\Http\Controllers\Api\ApiController;
use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabRealisasi;
use App\Models\Rab\RabRealisasiBayar;
use App\Support\GambarWebp;
use App\Support\Rab\RekapRab;
use App\Support\RincianBiaya;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     * Mencatat satu pembayaran ke vendor, beserta buktinya.
     *
     * Buktinya opsional di sini — pembayaran yang sudah terjadi tetap harus
     * bisa dicatat walau fotonya masih di ponsel orang lain. Yang belum
     * punya bukti DISEBUT di layar, jadi ia tidak hilang diam-diam.
     */
    public function tambahBayar(Rab $rab, RabBiaya $biaya, Request $request): JsonResponse
    {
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
            'bukti' => ['sometimes', 'nullable', 'image', 'max:4096'],
        ], [], ['bukti' => 'bukti transfer']);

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

        if ($request->hasFile('bukti')) {
            // Jalur yang sama dengan bukti pelanggan: cakram rahasia, di luar
            // disk publik. Bukti transfer memuat nomor rekening dan nama.
            $bayar->update(['bukti' => GambarWebp::simpan($request->file('bukti'), 'bukti-bayar')]);
        }

        $this->catat($request, 'bayar vendor rab', [
            'kode' => $rab->kode, 'biaya' => $biaya->nama,
            'jenis' => $bayar->jenis, 'nominal' => $bayar->nominal,
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => $bayar->jenis_label.' '.RincianBiaya::rupiah($bayar->nominal)
                .' dicatat'.($bayar->bukti ? ' beserta buktinya.' : ' — buktinya belum diunggah.'),
        ], 201);
    }

    /** Mengganti bukti sebuah pembayaran; yang lama diarsipkan. */
    public function gantiBukti(Rab $rab, RabRealisasiBayar $bayar, Request $request): JsonResponse
    {
        abort_unless((int) $bayar->realisasi->biaya->rab_id === (int) $rab->id, 404);

        $request->validate([
            // Wajib: jalur ini tidak punya guna lain selain melampirkan
            // berkasnya.
            'bukti' => ['required', 'image', 'max:4096'],
        ], [], ['bukti' => 'bukti transfer']);

        $bayar->gantiBukti(
            GambarWebp::simpan($request->file('bukti'), 'bukti-bayar'),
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
        ], [], [
            'nama' => 'nama pengeluaran',
            'nominal' => 'nominal',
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

        RabRealisasi::create([
            'rab_biaya_id' => $biaya->id,
            'tagihan' => $data['nominal'],
            'pic' => $data['pic'] ?? null,
            'catatan' => $data['catatan'] ?? null,
            'oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        $this->catat($request, 'tambah pengeluaran luar rab', [
            'kode' => $rab->kode, 'nama' => $biaya->nama, 'nominal' => $data['nominal'],
        ]);

        return response()->json([
            'data' => RekapRab::untuk($rab->fresh()),
            'pesan' => 'Pengeluaran di luar RAB dicatat. Ia menurunkan untung nyata, bukan mengubah penawaran.',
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
