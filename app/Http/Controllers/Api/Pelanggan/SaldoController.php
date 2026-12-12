<?php

namespace App\Http\Controllers\Api\Pelanggan;

use App\Http\Controllers\Api\ApiController;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\NomorTelepon;
use App\Support\RincianBiaya;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        return $this->halamanDipeta(
            $daftar,
            fn () => $daftar->getCollection()->map(fn ($satu) => $this->baris($satu))->all(),
            [
                'ringkasan' => [
                    'tersedia_nominal' => $nominalTersedia,
                    'tersedia_teks' => RincianBiaya::rupiah($nominalTersedia),
                    'tersedia_jumlah' => (int) $tersedia->count(),
                    'orang' => (int) SaldoPelanggan::query()->tersedia()->distinct('whatsapp')->count('whatsapp'),
                ],
                'keadaan' => $keadaan,
            ],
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
        ]);

        return response()->json([
            'pesan' => 'Titipan '.RincianBiaya::rupiah((int) $saldo->nominal).' dicatat.',
            'data' => $this->baris($saldo),
        ], 201);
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
            'terpakai' => $satu->terpakai,
            'terpakai_kode' => $satu->terpakai_kode,
            'terpakai_pada' => $satu->terpakai_pada?->toIso8601String(),
            'dicatat_oleh' => $satu->dicatat_oleh,
            'dibuat_pada' => $satu->created_at?->toIso8601String(),
        ];
    }
}
