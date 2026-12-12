<?php

namespace App\Http\Controllers\Api\PaketWisata;

use App\Http\Controllers\Api\ApiController;
use App\Models\OpenTrip\AbsensiPeserta;
use App\Models\PaketWisata\Keberangkatan;
use App\Support\KunciPeserta;
use App\Support\RincianBiaya;
use App\Support\TagihanPesanan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Satu rombongan dari sudut KEBERANGKATANNYA, bukan dari sudut pesanan.
 *
 * Seluruh layar yang sudah ada menyusun data menurut pendaftaran: satu baris
 * satu pemesanan. Yang tidak terjawab di mana pun adalah pertanyaan tour
 * leader di hari H — "rombongan 4–6 Desember itu siapa saja, dari belasan
 * pemesanan, dan siapa yang sudah naik". Pembagian kursi dan kamar sudah punya
 * layarnya sendiri, tetapi keduanya menjawab penempatan, bukan kehadiran.
 *
 * Absensinya SATU BARIS = SATU ORANG HADIR. Ketiadaan baris berarti belum
 * naik; tidak ada baris "tidak hadir". Keadaan ketiga — ditandai tidak hadir
 * padahal belum diperiksa siapa pun — membuat angka "40 dari 44" berhenti bisa
 * dipercaya, dan angka itulah satu-satunya alasan layar ini ada.
 */
class RombonganController extends ApiController
{
    public function index(Keberangkatan $keberangkatan): JsonResponse
    {
        $pendaftaran = $keberangkatan->pendaftaran()
            ->where('status', '!=', 'batal')
            ->orderBy('id')
            ->get();

        $hadir = AbsensiPeserta::where('keberangkatan_id', $keberangkatan->id)
            ->get()
            ->keyBy('kunci');

        $peserta = [];
        $pesanan = [];

        foreach ($pendaftaran as $satu) {
            $tagihan = TagihanPesanan::untuk($satu, hanyaDiterima: true);
            $hadirPesanan = 0;

            foreach ($satu->peserta as $urutan => $orang) {
                $kunci = KunciPeserta::buat($satu->id, $urutan);
                $absen = $hadir->get($kunci);

                if ($absen) {
                    $hadirPesanan++;
                }

                $peserta[] = [
                    'kunci' => $kunci,
                    'kode' => $satu->kode,
                    'pemesan' => $satu->nama,
                    'nama' => $orang['nama'],
                    'titik_jemput' => $orang['titik_jemput'],
                    'bus' => $orang['bus'],
                    'kursi' => $orang['kursi'] ?? null,
                    'kamar' => $orang['kamar'],
                    'hadir' => $absen !== null,
                    'hadir_pada' => $absen?->hadir_pada?->toIso8601String(),
                    'catatan_absen' => $absen?->catatan,
                ];
            }

            $pesanan[] = [
                'id' => $satu->id,
                'kode' => $satu->kode,
                'pemesan' => $satu->nama,
                'whatsapp' => $satu->whatsapp,
                'status' => $satu->status,
                'status_label' => config('orcha.status_pendaftaran')[$satu->status] ?? $satu->status,
                'jumlah_peserta' => (int) $satu->jumlah_peserta,
                'nama_terdata' => count($satu->peserta),
                'hadir' => $hadirPesanan,

                /*
                 | Sisa tagihan ikut, dan itu bukan tempelan.
                 |
                 | Yang memegang daftar ini di parkiran adalah orang yang juga
                 | ditanya "boleh naik?" oleh peserta yang belum melunasi.
                 | Tanpa angkanya di sini, ia membuka layar pesanan satu per
                 | satu — belasan pemesanan, sambil bus menunggu.
                 */
                'sisa' => (int) ($tagihan['sisa'] ?? 0),
                'sisa_teks' => $tagihan['sisa_teks'] ?? RincianBiaya::rupiah(0),
                'lunas' => (bool) ($tagihan['lunas'] ?? false),
            ];
        }

        $jumlah = count($peserta);
        $sudahHadir = collect($peserta)->where('hadir', true)->count();

        return response()->json([
            'data' => [
                'keberangkatan' => [
                    'id' => $keberangkatan->id,
                    'rentang_tanggal' => $keberangkatan->rentang_tanggal,
                    'tanggal_berangkat' => $keberangkatan->tanggal_berangkat?->toDateString(),
                    'kuota' => $keberangkatan->kuota,
                    'kuota_dipakai' => $keberangkatan->kuota_dipakai,
                    'paket' => [
                        'id' => $keberangkatan->travel_package_id,
                        'nama' => $keberangkatan->paket?->name,
                    ],
                ],
                'pesanan' => $pesanan,
                'peserta' => $peserta,
                'ringkasan' => [
                    'pesanan' => count($pesanan),
                    'peserta' => $jumlah,
                    // Kursi yang belum bernama: rombongan 44 orang dengan 12
                    // nama terbaca sebagai rombongan 12 orang yang lengkap, dan
                    // yang menanggungnya tour leader dengan absen kurang 32
                    // baris yang tidak bisa dilengkapi siapa pun di parkiran.
                    'kursi_tanpa_nama' => max(0, collect($pesanan)->sum('jumlah_peserta') - $jumlah),
                    'hadir' => $sudahHadir,
                    'belum_hadir' => max(0, $jumlah - $sudahHadir),
                    'sudah_kursi' => collect($peserta)->filter(fn ($p) => filled($p['kursi']))->count(),
                    'sudah_kamar' => collect($peserta)->filter(fn ($p) => filled($p['kamar']))->count(),
                    'pesanan_belum_lunas' => collect($pesanan)->where('lunas', false)->count(),
                    'sisa_tagihan' => (int) collect($pesanan)->sum('sisa'),
                    'sisa_tagihan_teks' => RincianBiaya::rupiah((int) collect($pesanan)->sum('sisa')),
                ],
            ],
        ]);
    }

    /**
     * Mencentang atau mencabut kehadiran satu peserta.
     *
     * Satu panggilan satu orang, dan sengaja TIDAK berupa penyimpanan seluruh
     * daftar sekaligus: yang memakai ini berdiri di parkiran dengan satu
     * tangan, bergerak, dan jaringannya buruk. Kiriman yang memuat seluruh
     * rombongan berarti satu kali gagal mengirim membatalkan sepuluh centang
     * yang sudah ia kerjakan — dan ia tidak akan tahu yang mana.
     */
    public function absen(Keberangkatan $keberangkatan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'kunci' => ['required', 'string', 'max:32'],
            'hadir' => ['required', 'boolean'],
            'catatan' => ['nullable', 'string', 'max:191'],
        ], [], ['kunci' => 'peserta']);

        $urai = KunciPeserta::urai($data['kunci']);

        /*
         | Kuncinya WAJIB menunjuk peserta yang benar-benar ada di rombongan
         | ini. Tanpa pemeriksaan ini, kunci karangan menghasilkan baris
         | kehadiran untuk orang yang tidak terdaftar — dan hitungan "sudah
         | naik" melampaui jumlah pesertanya tanpa ada yang bisa menjelaskan
         | dari mana orangnya datang.
         */
        $pendaftaran = $keberangkatan->pendaftaran()
            ->where('status', '!=', 'batal')
            ->find($urai['pendaftaran']);

        $orang = $pendaftaran?->peserta[$urai['urutan']] ?? null;

        abort_if($orang === null, 404, 'Peserta itu tidak ada di rombongan ini.');

        if (! $data['hadir']) {
            AbsensiPeserta::where('keberangkatan_id', $keberangkatan->id)
                ->where('kunci', $data['kunci'])
                ->delete();

            $this->catat($request, 'cabut kehadiran peserta', [
                'kode' => $pendaftaran->kode,
                'peserta' => $orang['nama'],
            ]);
        } else {
            /*
             | updateOrCreate, bukan create: dua tour leader yang mencentang
             | orang yang sama menghasilkan galat kunci ganda di tangan yang
             | kedua — dan galat untuk pekerjaan yang SUDAH selesai membuatnya
             | mengira centangnya tidak tersimpan, lalu mencoba lagi.
             */
            AbsensiPeserta::updateOrCreate(
                ['keberangkatan_id' => $keberangkatan->id, 'kunci' => $data['kunci']],
                [
                    'kode_pendaftaran' => $pendaftaran->kode,
                    'nama_peserta' => $orang['nama'],
                    'hadir_pada' => now(),
                    'catatan' => $data['catatan'] ?? null,
                    'dicatat_oleh' => $request->attributes->get('admin_pemanggil'),
                ],
            );

            $this->catat($request, 'tandai peserta hadir', [
                'kode' => $pendaftaran->kode,
                'peserta' => $orang['nama'],
            ]);
        }

        $jumlahHadir = AbsensiPeserta::where('keberangkatan_id', $keberangkatan->id)->count();

        return response()->json([
            'pesan' => $data['hadir']
                ? $orang['nama'].' ditandai sudah naik.'
                : 'Kehadiran '.$orang['nama'].' dicabut.',
            'data' => [
                'kunci' => $data['kunci'],
                'hadir' => (bool) $data['hadir'],
                'hadir_jumlah' => $jumlahHadir,
            ],
        ]);
    }
}
