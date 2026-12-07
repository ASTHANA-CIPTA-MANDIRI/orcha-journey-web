<?php

namespace App\Http\Controllers\Api\Rab;

use App\Http\Controllers\Api\ApiController;
use App\Models\Rab\Rab;
use App\Support\Rab\KeuanganTrip;
use App\Support\RincianBiaya;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Laporan keuangan trip: rencana (RAB) lawan kenyataan (pendaftaran + tagihan).
 *
 * Terpisah dari /rab dengan sengaja. Daftar RAB dipakai siapa pun yang
 * menyusun penawaran; angka untung perusahaan tidak perlu ada di sana. Di
 * lemon, jalur ini dijaga izin tersendiri milik bagian keuangan.
 *
 * Dua jalur, dua pertanyaan:
 *   index -> "dari semua trip yang sudah jalan, kita untung berapa"
 *   show  -> "trip ini kenapa untungnya tidak seperti rencana"
 */
class KeuanganTripController extends ApiController
{
    /**
     * Trip yang uangnya memang sudah bergerak.
     *
     * Draf dan penawaran yang baru dikirim belum punya pengeluaran apa pun;
     * ikut dihitung, mereka menyumbang untung RENCANA ke dalam angka yang
     * mengaku NYATA.
     */
    private const STATUS = ['disetujui', 'selesai'];

    public function index(Request $request): JsonResponse
    {
        $saring = $request->validate([
            'cari' => 'nullable|string|max:120',
            'dari' => 'nullable|date',
            'sampai' => 'nullable|date|after_or_equal:dari',
            'jenis' => 'nullable|in:open,private',
            'keadaan' => 'nullable|in:rugi,di_bawah_minimum,rekap_belum,kurang_bayar',
            'urut' => 'nullable|in:tanggal,untung,rugi,kode',
        ]);

        $semua = $this->trip()->map(fn (Rab $rab) => KeuanganTrip::ringkas($rab));

        /*
         | Ringkasan SELURUH trip dihitung sebelum disaring.
         |
         | Ringkasan yang ikut mengecil saat orang mengetik di kotak cari
         | berhenti jadi angka perusahaan dan berubah jadi angka halaman —
         | dan sekali ia dibaca sebagai angka perusahaan, keputusannya
         | diambil dari potongan data yang kebetulan sedang tersaring.
         */
        $ringkas = $this->seluruhnya($semua);

        $disaring = $this->saring($semua, $saring);

        return response()->json([
            'data' => $disaring->values()->all(),
            'meta' => [
                'total' => $disaring->count(),
                'ringkas' => $ringkas,
            ],
        ]);
    }

    public function show(Rab $rab): JsonResponse
    {
        return response()->json(['data' => KeuanganTrip::rinci($rab)]);
    }

    /**
     * @return Collection<int, Rab>
     */
    private function trip()
    {
        /*
         | Dimuat sekaligus. KeuanganTrip menyentuh biaya, realisasi,
         | pembayaran, pemasukan, dan itinerary tiap trip — tanpa dimuat di
         | sini itu lima query per baris, dan laporan ini memang dibuka
         | justru saat tripnya sudah banyak.
         */
        return Rab::whereIn('status', self::STATUS)
            ->with('biaya.master', 'biaya.realisasi.bayar', 'pemasukan', 'itinerary')
            ->orderByDesc('tanggal_mulai')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $semua
     * @return Collection<int, array<string, mixed>>
     */
    private function saring($semua, array $saring)
    {
        $cari = mb_strtolower((string) ($saring['cari'] ?? ''));

        return $semua
            ->when($cari !== '', fn ($c) => $c->filter(fn (array $t) => str_contains(mb_strtolower(
                $t['kode'].' '.$t['judul'].' '.$t['nama_pelanggan'].' '.$t['daerah'].' '.$t['provinsi']
            ), $cari)))
            ->when(! empty($saring['jenis']), fn ($c) => $c->where('jenis', $saring['jenis']))
            ->when(! empty($saring['dari']), fn ($c) => $c->filter(
                fn (array $t) => $t['tanggal_mulai'] !== null && $t['tanggal_mulai'] >= $saring['dari']
            ))
            ->when(! empty($saring['sampai']), fn ($c) => $c->filter(
                fn (array $t) => $t['tanggal_mulai'] !== null && $t['tanggal_mulai'] <= $saring['sampai']
            ))
            ->when(! empty($saring['keadaan']), fn ($c) => $c->filter(fn (array $t) => match ($saring['keadaan']) {
                'rugi' => $t['untung']['rugi'],
                'di_bawah_minimum' => $t['peserta']['di_bawah_minimum'],
                'rekap_belum' => ! $t['rekap']['lengkap'],
                'kurang_bayar' => $t['keluar']['kurang_bayar'] > 0,
                default => true,
            }))
            ->when(! empty($saring['urut']), fn ($c) => match ($saring['urut']) {
                'untung' => $c->sortByDesc(fn (array $t) => $t['untung']['nyata']),
                'rugi' => $c->sortBy(fn (array $t) => $t['untung']['nyata']),
                'kode' => $c->sortBy('kode'),
                default => $c,
            });
    }

    /**
     * Angka SELURUH trip, bukan halaman yang terlihat.
     *
     * @param  Collection<int, array<string, mixed>>  $semua
     * @return array<string, mixed>
     */
    private function seluruhnya($semua): array
    {
        $rupiah = fn (int $n) => RincianBiaya::rupiah($n);
        $jumlah = fn (callable $ambil) => (int) $semua->sum($ambil);

        $masukNyata = $jumlah(fn (array $t) => $t['masuk']['nyata']);
        $masukLain = $jumlah(fn (array $t) => $t['masuk']['lain']);
        $tagihan = $jumlah(fn (array $t) => $t['keluar']['tagihan']);
        $untungNyata = $jumlah(fn (array $t) => $t['untung']['nyata']);
        $untungRencana = $jumlah(fn (array $t) => $t['untung']['rencana']);

        return [
            'jumlah_trip' => $semua->count(),
            'trip_rugi' => $semua->filter(fn (array $t) => $t['untung']['rugi'])->count(),
            'trip_di_bawah_minimum' => $semua->filter(fn (array $t) => $t['peserta']['di_bawah_minimum'])->count(),
            'trip_rekap_lengkap' => $semua->filter(fn (array $t) => $t['rekap']['lengkap'])->count(),

            'masuk_rencana' => $jumlah(fn (array $t) => $t['masuk']['rencana']),
            'masuk_rencana_teks' => $rupiah($jumlah(fn (array $t) => $t['masuk']['rencana'])),
            'masuk_nyata' => $masukNyata,
            'masuk_nyata_teks' => $rupiah($masukNyata),
            'masuk_lunas' => $jumlah(fn (array $t) => $t['masuk']['lunas']),
            'masuk_lunas_teks' => $rupiah($jumlah(fn (array $t) => $t['masuk']['lunas'])),
            'masuk_belum_lunas' => $jumlah(fn (array $t) => $t['masuk']['belum_lunas']),
            'masuk_belum_lunas_teks' => $rupiah($jumlah(fn (array $t) => $t['masuk']['belum_lunas'])),
            'masuk_lain' => $masukLain,
            'masuk_lain_teks' => $rupiah($masukLain),
            'masuk_total' => $masukNyata + $masukLain,
            'masuk_total_teks' => $rupiah($masukNyata + $masukLain),

            'keluar_rab' => $jumlah(fn (array $t) => $t['keluar']['rab']),
            'keluar_rab_teks' => $rupiah($jumlah(fn (array $t) => $t['keluar']['rab'])),
            'keluar_tagihan' => $tagihan,
            'keluar_tagihan_teks' => $rupiah($tagihan),
            'keluar_dibayar' => $jumlah(fn (array $t) => $t['keluar']['dibayar']),
            'keluar_dibayar_teks' => $rupiah($jumlah(fn (array $t) => $t['keluar']['dibayar'])),
            'kurang_bayar' => $jumlah(fn (array $t) => $t['keluar']['kurang_bayar']),
            'kurang_bayar_teks' => $rupiah(abs($jumlah(fn (array $t) => $t['keluar']['kurang_bayar']))),

            'untung_rencana' => $untungRencana,
            'untung_rencana_teks' => $rupiah($untungRencana),
            'untung_nyata' => $untungNyata,
            'untung_nyata_teks' => $rupiah($untungNyata),
            'geser' => $untungNyata - $untungRencana,
            'geser_teks' => $rupiah(abs($untungNyata - $untungRencana)),
            'persen' => $tagihan > 0 ? round($untungNyata / $tagihan * 100, 1) : null,

            // Sebab pergeseran, dijumlah dari sebab tiap trip — jadi
            // keempatnya tetap berjumlah persis sama dengan pergeserannya.
            'sebab' => [
                'peserta' => $jumlah(fn (array $t) => $t['untung']['sebab']['peserta']),
                'peserta_teks' => $rupiah(abs($jumlah(fn (array $t) => $t['untung']['sebab']['peserta']))),
                'tagihan' => $jumlah(fn (array $t) => $t['untung']['sebab']['tagihan']),
                'tagihan_teks' => $rupiah(abs($jumlah(fn (array $t) => $t['untung']['sebab']['tagihan']))),
                'lain' => $jumlah(fn (array $t) => $t['untung']['sebab']['lain']),
                'lain_teks' => $rupiah(abs($jumlah(fn (array $t) => $t['untung']['sebab']['lain']))),
                'sisa' => $jumlah(fn (array $t) => $t['untung']['sebab']['sisa']),
                'sisa_teks' => $rupiah(abs($jumlah(fn (array $t) => $t['untung']['sebab']['sisa']))),
            ],
        ];
    }
}
