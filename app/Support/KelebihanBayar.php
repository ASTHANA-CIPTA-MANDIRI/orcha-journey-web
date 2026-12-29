<?php

namespace App\Support;

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Uang yang MASUK lebih banyak daripada yang ditagih — dan berapa darinya
 * yang belum tercatat di mana pun.
 *
 * Kelas ini ada karena penjaga kelebihan bayar di ubahStatus() tidak
 * menangkap semuanya, dan itu bukan dugaan: kelebihan paling sering lahir
 * justru di jalur yang TIDAK lewat sana. catatPembayaranManual() membuat
 * barisnya langsung berstatus 'diterima' — admin yang mencocokkan mutasi
 * rekening tidak pernah menekan "Terima", jadi tidak pernah ditanya. Dua
 * transfer Rp 500.000 untuk tagihan Rp 675.000 lolos persis begitu:
 * pesanannya dilaporkan LUNAS, sisanya Rp 0, dan Rp 325.000 yang masih kami
 * pegang tidak tercatat sebagai kewajiban kepada siapa pun.
 *
 * Yang dihitung di sini DUA angka, bukan satu, dan itu yang menentukan:
 *
 *   nominal       — selisihnya apa adanya. Tidak pernah hilang, walaupun
 *                   titipannya sudah dibuat: uangnya memang lebih, dan layar
 *                   yang berhenti menyebutnya membuat admin mengira angka
 *                   sebelumnya salah baca.
 *   belum_dicatat — selisih itu DIKURANGI titipan yang asalnya pesanan ini.
 *                   Inilah yang boleh ditawarkan sebagai tombol.
 *
 * Pemisahan itu yang menjadi pagar sekali-pakainya. Tombolnya ditekan dua
 * kali — karena lambat, karena ragu, karena dua admin membuka layar yang
 * sama — dan tanpa pagar lahir DUA baris titipan bernilai penuh untuk satu
 * kelebihan: uang yang tidak pernah ada, tercatat sebagai janji kepada
 * pelanggan, dan janji itulah yang dibaca saat ia menagih. Pembatalan sudah
 * memakai pagar yang sama lewat kolom `saldo_id`; pesanan tidak punya kolom
 * seperti itu, jadi pagarnya dihitung dari titipannya sendiri.
 *
 * Yang dikurangi SEMUA titipan berkode ini, bukan hanya yang lahir dari
 * kelebihan bayar, dan itu dipilih sadar. Tabel titipan tidak menyimpan dari
 * pintu mana sebuah baris lahir, jadi pilihannya cuma dua: mengurangi
 * terlalu banyak, atau terlalu sedikit. Terlalu banyak berarti tombolnya
 * tidak muncul padahal boleh — admin masih bisa mencatatnya lewat "Catat
 * titipan", dan pitanya tetap menyebut angkanya. Terlalu sedikit berarti
 * kewajiban yang sama tercatat dua kali. Yang kedua jauh lebih mahal.
 */
class KelebihanBayar
{
    /**
     * @return array{
     *     nominal: int, nominal_teks: string,
     *     sudah_dicatat: int, sudah_dicatat_teks: string,
     *     belum_dicatat: int, belum_dicatat_teks: string,
     *     sudah_teks: string, total_teks: string,
     * }
     */
    public static function untuk(PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan): array
    {
        $posisi = TagihanPesanan::untuk($pesanan, hanyaDiterima: true);

        /*
         | Pesanan tanpa tagihan yang berdiri TIDAK dianggap kelebihan
         | seluruhnya. TagihanPesanan membalas larik kosong saat totalnya nol
         | atau belum ada, dan membandingkan apa adanya akan melaporkan setiap
         | rupiah yang masuk sebagai kelebihan penuh — pada data lama
         | `total_tagihan` sebagian memang masih null. Penjaga yang sama sudah
         | dipakai kelebihanBila() di PembayaranController.
         */
        $lebih = $posisi === []
            ? 0
            : max(0, (int) $posisi['sudah'] - (int) $posisi['total']);

        $dicatat = $lebih > 0 && $pesanan
            ? (int) SaldoPelanggan::where('asal_kode', $pesanan->kode)->sum('nominal')
            : 0;

        return [
            /*
             | Kedua angka pembandingnya ikut dikirim, bukan dirakit ulang di
             | layar. Pita yang menyebut "Rp 1.000.000 masuk, Rp 675.000
             | ditagih" harus memakai angka yang SAMA dengan yang dipakai
             | menghitung selisihnya — kalau tidak, selisih di layar bisa
             | tidak sama dengan pengurangan dua angka di sebelahnya, dan
             | yang membacanya berhenti memercayai ketiganya.
             */
            'sudah_teks' => RincianBiaya::rupiah((int) ($posisi['sudah'] ?? 0)),
            'total_teks' => RincianBiaya::rupiah((int) ($posisi['total'] ?? 0)),
            'nominal' => $lebih,
            'nominal_teks' => RincianBiaya::rupiah($lebih),
            'sudah_dicatat' => $dicatat,
            'sudah_dicatat_teks' => RincianBiaya::rupiah($dicatat),
            'belum_dicatat' => max(0, $lebih - $dicatat),
            'belum_dicatat_teks' => RincianBiaya::rupiah(max(0, $lebih - $dicatat)),
        ];
    }

    /**
     * Kelebihan bayar SELURUH HALAMAN daftar, dalam dua kueri.
     *
     * untuk() menjawab satu pesanan dan menyentuh basis data dua kali. Di
     * daftar yang paling sering dibuka sepanjang hari, memanggilnya per baris
     * berarti lima puluh kueri untuk dua puluh lima baris — dan penanda
     * seperti itu dicabut orang dalam sebulan. Penjaga "satu kueri untuk
     * seluruh halaman" di titipan lahir dari alasan yang sama.
     *
     * Totalnya dihitung di PHP lewat TagihanPesanan::total(), yang tidak
     * menyentuh basis data: harga pendaftaran dibekukan di barisnya sendiri,
     * dan total sewa adalah accessor atas dua kolom.
     *
     * @param  iterable<int, PendaftaranOpenTrip|PenyewaanKendaraan>  $pesanan
     * @return array<string, array<string, mixed>> dikunci KODE pesanan
     */
    public static function perPesanan(iterable $pesanan): array
    {
        $total = [];

        foreach ($pesanan as $satu) {
            $kode = (string) ($satu->kode ?? '');
            $nilai = $kode === '' ? 0 : TagihanPesanan::total($satu);

            /*
             | Pesanan tanpa harga DILEWATI, sama seperti TagihanPesanan::untuk()
             | yang memulangkan larik kosong untuk total nol. Tidak ada tagihan
             | berarti tidak ada "lebih" maupun "kurang" yang bisa dihitung, dan
             | menyebut pesanan seperti itu LUNAS adalah pernyataan yang salah —
             | ia belum berharga, bukan sudah dibayar.
             |
             | Barisnya tetap mendapat bentuk nol di tempel(), jadi layar tidak
             | pernah menemui kunci yang hilang.
             */
            if ($nilai > 0) {
                $total[$kode] = $nilai;
            }
        }

        if ($total === []) {
            return [];
        }

        $kode = array_keys($total);

        // Hanya yang DITERIMA. Bukti yang masih menunggu dicek belum uang,
        // dan menghitungnya di sini akan menawarkan "simpan jadi titipan"
        // atas gambar yang belum dibuka siapa pun.
        $masuk = KonfirmasiPembayaran::query()
            ->whereIn('kode', $kode)
            ->where('status', 'diterima')
            ->groupBy('kode')
            ->selectRaw('kode, SUM(nominal) as jml_masuk')
            ->pluck('jml_masuk', 'kode');

        // Titipan yang asalnya pesanan ini — pagar sekali-pakainya. SEMUA
        // baris berkode itu, bukan hanya yang lahir dari kelebihan bayar;
        // alasannya ada di docblock kelas.
        $dicatat = SaldoPelanggan::query()
            ->whereIn('asal_kode', $kode)
            ->groupBy('asal_kode')
            ->selectRaw('asal_kode, SUM(nominal) as jml_dicatat')
            ->pluck('jml_dicatat', 'asal_kode');

        $peta = [];

        foreach ($total as $satu => $nilai) {
            $sudah = (int) ($masuk[$satu] ?? 0);
            $lebih = max(0, $sudah - (int) $nilai);
            $tercatat = $lebih > 0 ? (int) ($dicatat[$satu] ?? 0) : 0;
            $belum = max(0, $lebih - $tercatat);

            $peta[$satu] = [
                'nominal' => $lebih,
                'nominal_teks' => RincianBiaya::rupiah($lebih),
                'sudah_dicatat' => $tercatat,
                'sudah_dicatat_teks' => RincianBiaya::rupiah($tercatat),
                'belum_dicatat' => $belum,
                'belum_dicatat_teks' => RincianBiaya::rupiah($belum),

                /*
                 | Sisa tagihan ikut, dan bukan sebagai bonus: lencana titipan
                 | di daftar menawarkan "uangnya bisa dipakai untuk pesanan
                 | ini", dan pada pesanan yang sudah LUNAS tawaran itu tidak
                 | ada artinya — tidak ada yang bisa dibayar. Tanpa angka ini
                 | layar harus menerka, dan ia akan menerka dari status, yang
                 | bisa saja "lunas" karena ditandai tangan.
                 */
                'sisa_tagihan' => max(0, (int) $nilai - $sudah),
                'lunas' => $sudah >= (int) $nilai,
            ];
        }

        return $peta;
    }

    /**
     * Menempelkan kelebihan bayar ke baris-baris daftar yang sudah jadi larik.
     *
     * Ditempelkan SELALU, termasuk saat nol — sama alasannya dengan titipan
     * di PakaiSaldo::tempel(): baris tanpa kunci tidak bisa dibedakan layar
     * dari baris yang belum sempat dihitung, dan layar yang menerka akan
     * menerka ke arah "tidak ada".
     *
     * @param  array<int, array<string, mixed>>  $baris
     * @param  iterable<int, PendaftaranOpenTrip|PenyewaanKendaraan>  $pesanan
     * @return array<int, array<string, mixed>>
     */
    public static function tempel(array $baris, iterable $pesanan): array
    {
        $peta = self::perPesanan($pesanan);

        $nol = [
            'nominal' => 0, 'nominal_teks' => RincianBiaya::rupiah(0),
            'sudah_dicatat' => 0, 'sudah_dicatat_teks' => RincianBiaya::rupiah(0),
            'belum_dicatat' => 0, 'belum_dicatat_teks' => RincianBiaya::rupiah(0),
            'sisa_tagihan' => 0, 'lunas' => false,
        ];

        return array_map(
            fn (array $satu) => $satu + ['kelebihan' => $peta[(string) ($satu['kode'] ?? '')] ?? $nol],
            $baris,
        );
    }
}
