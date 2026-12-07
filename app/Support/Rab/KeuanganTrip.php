<?php

namespace App\Support\Rab;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Rab\Rab;
use App\Support\RincianBiaya;
use Illuminate\Support\Collection;

/**
 * Keuangan satu trip: RENCANA, KENYATAAN, dan sebab selisihnya.
 *
 * ================= KENAPA INI BUKAN LAYAR REKAP =================
 *
 * Layar rekap menjawab "vendor menagih berapa, sudah dibayar berapa". Ia
 * memakai HARGA JUAL DI PENAWARAN sebagai uang masuk — harga per orang
 * dikalikan jumlah peserta yang DIRENCANAKAN.
 *
 * Pada open trip, angka itu hampir tidak pernah jadi kenyataan. Banyuwangi
 * 3H2N dipasarkan dengan target 5 peserta, yang mendaftar 3, dan tripnya
 * tetap jalan. Carter bus, pemandu, dan kamar hotel tidak ikut menyusut
 * jadi tiga per lima — sementara uang yang masuk menyusut. Rekap vendor
 * akan mengatakan tripnya untung (tagihan di bawah RAB), dan laporan itu
 * benar menurut pertanyaan yang ditanyakannya. Ia cuma menjawab pertanyaan
 * yang salah.
 *
 * Kelas ini menghitung uang masuk dari PENDAFTARAN yang benar-benar ada,
 * lalu menyebut selisihnya terhadap rencana, beserta sebabnya satu per satu.
 *
 * ================= KENAPA SEBABNYA DIPECAH =================
 *
 * "Untung rencana 1,5jt, untung nyata -200rb" adalah kalimat yang membuat
 * orang bertanya, bukan kalimat yang menjawab. Yang dicari: KENAPA. Tiga
 * sebabnya berdiri sendiri-sendiri dan tindakannya berbeda:
 *
 *   peserta kurang  -> pemasaran, atau minimum yang tidak ditegakkan
 *   tagihan meleset -> negosiasi vendor, atau RAB yang ketinggalan harga
 *   pemasukan lain  -> fee yang memang didapat
 *
 * Sisanya (promo, nego harga, pembulatan) dikumpulkan jadi satu baris
 * "lain-lain" supaya penjumlahannya SELALU tutup. Rincian yang tidak
 * berjumlah pas akan dicurigai seluruhnya, termasuk bagian yang benar.
 */
class KeuanganTrip
{
    /**
     * Status pendaftaran yang uangnya dianggap BENAR-BENAR masuk.
     *
     * Sama dengan Keuntungan::laporan() memakai 'lunas': DP masuk berarti
     * uangnya baru sebagian dan pesanannya masih bisa batal.
     */
    private const LUNAS = 'lunas';

    /** Pendaftaran yang tidak dihitung sama sekali. */
    private const BATAL = ['batal'];

    /**
     * Satu trip, angkanya saja — dipakai daftar.
     *
     * @return array<string, mixed>
     */
    public static function ringkas(Rab $rab, ?array $hitung = null): array
    {
        $hitung ??= HitungRab::ringkas($rab);
        $rekap = RekapRab::angka($rab, $hitung);
        $daftar = self::pendaftaran($rab);

        $peserta = self::peserta($rab, $hitung, $daftar);
        $masuk = self::masuk($rab, $hitung, $rekap, $daftar, $peserta);
        $keluar = self::keluar($rekap);
        $untung = self::untung($masuk, $keluar, $hitung, $peserta);

        return [
            'rab_id' => $rab->id,
            'kode' => $rab->kode,
            'judul' => $rab->judul,
            'jenis' => $rab->jenis,
            'jenis_label' => $rab->jenis === 'open' ? 'Open Trip' : 'Private Trip',
            'nama_pelanggan' => $rab->nama_pelanggan,
            'status' => $rab->status,
            'status_label' => $rab->status_label,
            'provinsi' => $rab->provinsi,
            'daerah' => $rab->daerah,
            'tanggal_mulai' => $rab->tanggal_mulai?->toDateString(),
            'tanggal_teks' => $rab->tanggal_mulai?->locale('id')->translatedFormat('j M Y'),
            'jumlah_hari' => $rab->jumlah_hari,
            'jumlah_malam' => $rab->jumlah_malam,
            'kode_pendaftaran' => $rab->kode_pendaftaran,
            'peserta' => $peserta,
            'masuk' => $masuk,
            'keluar' => $keluar,
            'untung' => $untung,
            'rekap' => [
                'jumlah_baris' => $rekap['jumlah_baris'],
                'sudah_direkap' => $rekap['jumlah_baris'] - count($rekap['belum_direkap']),
                'lengkap' => $rekap['lengkap'],
                'terkunci' => $rekap['terkunci'],
                'bayar_tanpa_bukti' => $rekap['bayar_tanpa_bukti'],
            ],
        ];
    }

    /**
     * Satu trip, LENGKAP — dipakai layar rincian.
     *
     * @return array<string, mixed>
     */
    public static function rinci(Rab $rab): array
    {
        $hitung = HitungRab::ringkas($rab);
        $rekap = RekapRab::untuk($rab);
        $daftar = self::pendaftaran($rab);

        return self::ringkas($rab, $hitung) + [
            'per_kategori' => self::perKategori($rekap),
            'pemasukan' => $rekap['pemasukan'],
            'pendaftar' => self::barisPendaftar($daftar),
            'simulasi' => self::simulasi($hitung, $rab),
            'biaya_tetap' => (int) ($hitung['modal_tetap'] ?? 0),
            'biaya_tetap_teks' => RincianBiaya::rupiah((int) ($hitung['modal_tetap'] ?? 0)),
            'biaya_variabel' => (int) ($hitung['modal_variabel'] ?? 0),
            'biaya_variabel_teks' => RincianBiaya::rupiah((int) ($hitung['modal_variabel'] ?? 0)),
            'harga_per_orang' => (int) ($hitung['harga_per_orang'] ?? 0),
            'harga_per_orang_teks' => RincianBiaya::rupiah((int) ($hitung['harga_per_orang'] ?? 0)),
        ];
    }

    /**
     * Pendaftaran yang MEMANG milik trip ini.
     *
     * Satu paket bisa punya banyak keberangkatan — paket Banyuwangi yang
     * sama berangkat tiap bulan. Menghitung seluruh pendaftar paketnya
     * berarti menjumlahkan uang dari tanggal yang tripnya belum jalan, atau
     * sudah jalan setengah tahun lalu, ke dalam laporan satu trip.
     *
     * @return Collection<int, PendaftaranOpenTrip>
     */
    private static function pendaftaran(Rab $rab): Collection
    {
        if (! $rab->travel_package_id) {
            return collect();
        }

        $semua = PendaftaranOpenTrip::query()
            ->where('travel_package_id', $rab->travel_package_id)
            ->whereNotIn('status', self::BATAL)
            ->get();

        if (! $rab->tanggal_mulai) {
            return $semua;
        }

        $tanggal = $rab->tanggal_mulai->toDateString();
        $sehari = $semua->filter(fn (PendaftaranOpenTrip $p) => $p->tanggal_berangkat?->toDateString() === $tanggal);

        /*
         | Kalau tidak satu pun pendaftar berangkat pada tanggal RAB-nya,
         | yang dipakai SELURUHNYA — bukan nol.
         |
         | Paket lama yang tanggalnya pernah digeser akan memulangkan koleksi
         | kosong, dan trip yang jelas-jelas jalan akan tergambar "tidak ada
         | yang mendaftar, rugi penuh". Angka yang keliru besar lebih
         | berbahaya daripada angka yang keliru kecil: yang pertama dipercaya
         | sebagai temuan.
         */
        return $sehari->isEmpty() ? $semua : $sehari;
    }

    /**
     * @param  Collection<int, PendaftaranOpenTrip>  $daftar
     * @return array<string, mixed>
     */
    private static function peserta(Rab $rab, array $hitung, Collection $daftar): array
    {
        $target = $rab->pesertaDasar();
        $minimum = (int) ($rab->peserta_minimum ?? 0);
        $bep = $hitung['bep_peserta'] ?? null;

        $terdaftar = (int) $daftar->sum('jumlah_peserta');
        $ditagih = (int) $daftar->sum(fn (PendaftaranOpenTrip $p) => $p->peserta_dibayar);
        $lunas = (int) $daftar->where('status', self::LUNAS)->sum('jumlah_peserta');

        // Trip yang tidak pernah dijual lewat pendaftaran tidak punya
        // "peserta nyata" — dan nol di sana berarti "belum tahu", bukan
        // "tidak ada yang ikut".
        $adaPendaftaran = $daftar->isNotEmpty();

        return [
            'ada_pendaftaran' => $adaPendaftaran,
            'target' => $target,
            'minimum' => $minimum,
            'bep' => $bep,
            'terdaftar' => $terdaftar,
            'ditagih' => $ditagih,
            'lunas' => $lunas,
            'jumlah_pendaftaran' => $daftar->count(),
            'selisih_target' => $adaPendaftaran ? $terdaftar - $target : 0,
            'di_bawah_minimum' => $adaPendaftaran && $minimum > 0 && $terdaftar < $minimum,
            'di_bawah_bep' => $adaPendaftaran && $bep !== null && $terdaftar < $bep,
        ];
    }

    /**
     * @param  Collection<int, PendaftaranOpenTrip>  $daftar
     * @return array<string, mixed>
     */
    private static function masuk(Rab $rab, array $hitung, array $rekap, Collection $daftar, array $peserta): array
    {
        $rencana = (int) ($hitung['harga_total'] ?? 0);

        $ditagih = (int) $daftar->sum(fn (PendaftaranOpenTrip $p) => $p->omzet);
        $lunas = (int) $daftar->where('status', self::LUNAS)
            ->sum(fn (PendaftaranOpenTrip $p) => $p->omzet);

        /*
         | Dari mana uang masuknya dibaca, dan ini keputusan yang menentukan
         | seluruh laporan.
         |
         | Ada pendaftaran -> angkanya dari sana: itulah yang benar-benar
         | ditagihkan ke orang. Tidak ada -> harga di penawaran, dan layar
         | WAJIB menyebut bahwa itu rencana, bukan kenyataan. Private trip
         | yang ditagih lewat invoice sendiri tidak punya baris pendaftaran,
         | dan menyebut uang masuknya nol akan membuat setiap private trip
         | tampil rugi sebesar seluruh biayanya.
         */
        $pakaiPendaftaran = $peserta['ada_pendaftaran'];
        $nyata = $pakaiPendaftaran ? $ditagih : $rencana;
        $lain = (int) $rekap['pemasukan_total'];

        return [
            'sumber' => $pakaiPendaftaran ? 'pendaftaran' : 'penawaran',
            'rencana' => $rencana,
            'rencana_teks' => RincianBiaya::rupiah($rencana),
            'nyata' => $nyata,
            'nyata_teks' => RincianBiaya::rupiah($nyata),
            'lunas' => $pakaiPendaftaran ? $lunas : $rencana,
            'lunas_teks' => RincianBiaya::rupiah($pakaiPendaftaran ? $lunas : $rencana),
            // Sudah ditagihkan tetapi uangnya belum utuh. Bukan piutang
            // vendor — ini piutang dari peserta.
            'belum_lunas' => $pakaiPendaftaran ? $ditagih - $lunas : 0,
            'belum_lunas_teks' => RincianBiaya::rupiah($pakaiPendaftaran ? $ditagih - $lunas : 0),
            'lain' => $lain,
            'lain_teks' => RincianBiaya::rupiah($lain),
            'total' => $nyata + $lain,
            'total_teks' => RincianBiaya::rupiah($nyata + $lain),
        ];
    }

    /** @return array<string, mixed> */
    private static function keluar(array $rekap): array
    {
        return [
            'rab' => $rekap['rab_total'],
            'rab_teks' => RincianBiaya::rupiah($rekap['rab_total']),
            'tagihan' => $rekap['tagihan_lengkap'],
            'tagihan_teks' => RincianBiaya::rupiah($rekap['tagihan_lengkap']),
            'dibayar' => $rekap['dibayar_total'],
            'dibayar_teks' => RincianBiaya::rupiah($rekap['dibayar_total']),
            'kurang_bayar' => $rekap['kurang_bayar'],
            'kurang_bayar_teks' => RincianBiaya::rupiah(abs($rekap['kurang_bayar'])),
            'hemat' => $rekap['hemat'],
            'hemat_teks' => RincianBiaya::rupiah(abs($rekap['hemat'])),
        ];
    }

    /**
     * Untung rencana, untung nyata, dan SEBAB selisihnya.
     *
     * @return array<string, mixed>
     */
    private static function untung(array $masuk, array $keluar, array $hitung, array $peserta): array
    {
        $rencana = $masuk['rencana'] - $keluar['rab'];
        $nyata = $masuk['total'] - $keluar['tagihan'];
        $geser = $nyata - $rencana;

        /*
         | Sebab pertama: peserta yang kurang (atau lebih) dari rencana.
         |
         | Diukur dengan HARGA JUAL per orang, bukan dengan untung per orang.
         | Satu kursi yang tidak terjual menghilangkan seluruh harganya dari
         | kas; biayanya yang ikut hilang dihitung terpisah, di sisi tagihan
         | — dan pada biaya rombongan ia memang tidak ikut hilang sama
         | sekali. Itulah seluruh sebab trip bisa rugi meski "cuma kurang
         | dua orang".
         */
        $hargaOrang = (int) ($hitung['harga_per_orang'] ?? 0);
        $sebabPeserta = $peserta['ada_pendaftaran'] ? $peserta['selisih_target'] * $hargaOrang : 0;
        $sebabTagihan = $keluar['hemat'];
        $sebabLain = $masuk['lain'];

        return [
            'rencana' => $rencana,
            'rencana_teks' => RincianBiaya::rupiah($rencana),
            'nyata' => $nyata,
            'nyata_teks' => RincianBiaya::rupiah($nyata),
            'geser' => $geser,
            'geser_teks' => RincianBiaya::rupiah(abs($geser)),
            'rugi' => $nyata < 0,
            // Dasarnya PENGELUARAN, sama dengan persen_untung rencana
            // (HitungRab memakai modal). Dua persen berdampingan dengan dasar
            // berbeda membuat "22% jadi 19%" terbaca sebagai untung yang
            // turun, padahal cuma pembaginya yang berganti.
            'persen' => $keluar['tagihan'] > 0 ? round($nyata / $keluar['tagihan'] * 100, 1) : null,
            'sebab' => [
                'peserta' => $sebabPeserta,
                'peserta_teks' => RincianBiaya::rupiah(abs($sebabPeserta)),
                'tagihan' => $sebabTagihan,
                'tagihan_teks' => RincianBiaya::rupiah(abs($sebabTagihan)),
                'lain' => $sebabLain,
                'lain_teks' => RincianBiaya::rupiah(abs($sebabLain)),
                /*
                 | Yang tersisa: promo, potongan rujukan, harga nego, dan
                 | pembulatan. Dihitung sebagai SISA, bukan dijumlah sendiri
                 | — dengan begitu keempat barisnya selalu berjumlah persis
                 | sama dengan pergeserannya, apa pun yang ditambahkan ke
                 | sistem nanti.
                 */
                'sisa' => $geser - $sebabPeserta - $sebabTagihan - $sebabLain,
                'sisa_teks' => RincianBiaya::rupiah(abs($geser - $sebabPeserta - $sebabTagihan - $sebabLain)),
            ],
        ];
    }

    /**
     * Rencana vs tagihan PER KATEGORI biaya.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function perKategori(array $rekap): array
    {
        return collect($rekap['per_kategori'])->map(fn (array $k) => $k + [
            'selisih' => $k['rab'] - $k['tagihan'],
            'selisih_teks' => RincianBiaya::rupiah(abs($k['rab'] - $k['tagihan'])),
        ])->all();
    }

    /**
     * @param  Collection<int, PendaftaranOpenTrip>  $daftar
     * @return array<int, array<string, mixed>>
     */
    private static function barisPendaftar(Collection $daftar): array
    {
        return $daftar->map(fn (PendaftaranOpenTrip $p) => [
            'id' => $p->id,
            'kode' => $p->kode,
            'nama' => $p->nama,
            'jumlah_peserta' => (int) $p->jumlah_peserta,
            'peserta_dibayar' => $p->peserta_dibayar,
            'status' => $p->status,
            'status_label' => $p->status_label,
            'lunas' => $p->status === self::LUNAS,
            'omzet' => $p->omzet,
            'omzet_teks' => RincianBiaya::rupiah($p->omzet),
            'potongan_promo' => (int) ($p->potongan_promo ?? 0),
            'potongan_rujukan' => (int) ($p->potongan_rujukan ?? 0),
            'tanggal_berangkat' => $p->tanggal_berangkat?->toDateString(),
        ])->values()->all();
    }

    /**
     * Untung-rugi pada tiap jumlah peserta, dipotong di sekitar yang penting.
     *
     * Tabel satu sampai lima puluh baris adalah tabel yang tidak dibaca.
     * Yang menjawab pertanyaan "kenapa rugi" cuma rentang di sekitar titik
     * impas dan di sekitar jumlah yang benar-benar mendaftar.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function simulasi(array $hitung, Rab $rab): array
    {
        $semua = collect($hitung['simulasi'] ?? []);

        if ($semua->isEmpty()) {
            return [];
        }

        $bep = (int) ($hitung['bep_peserta'] ?? 0);
        $target = $rab->pesertaDasar();
        $pusat = max($bep, $target);

        return $semua
            ->filter(fn (array $b) => $b['peserta'] >= max(1, $pusat - 6) && $b['peserta'] <= $pusat + 4)
            ->values()
            ->all();
    }
}
