<?php

namespace App\Support;

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Posisi tagihan sebuah pesanan: berapa totalnya, berapa yang sudah
 * masuk, dan berapa sisanya.
 *
 * Yang TIDAK ada di sini: kode unik. Ia dulu tinggal di kelas ini karena
 * pelanggan mentransfer sendiri, sehingga angka yang harus ia ketik memang
 * bagian dari "posisi tagihan". Sejak pembayaran lewat gerbang, kode unik
 * lahir per PERCOBAAN BAYAR, diacak, dan disimpan di barisnya sendiri —
 * lihat App\Models\OpenTrip\PembayaranDoku::kodeUnikAcak(). Tagihan yang
 * sama bisa punya dua percobaan berkode unik berbeda, dan keduanya sah.
 *
 * Dipakai formulir konfirmasi pembayaran untuk mengisikan nominalnya
 * sendiri. Sebelumnya pelanggan mengetik angkanya dari ingatan, dan
 * salah ketik satu digit membuat pembayaran tidak cocok dengan mutasi
 * rekening — pekerjaan yang berakhir di WhatsApp admin.
 *
 * Yang dihitung "sudah dilaporkan" adalah bukti yang belum ditolak,
 * termasuk yang masih menunggu dicek. Alasannya sederhana: pelanggan
 * yang baru mengirim bukti DP satu jam lalu memang sedang menunggu, dan
 * kalau ia kembali untuk melunasi, yang ditawarkan seharusnya sisanya —
 * bukan DP yang sama untuk kedua kalinya.
 */
class TagihanPesanan
{
    /**
     * @return array<string, mixed> kosong bila pesanannya tidak dikenal
     *                              atau harganya memang belum ada
     */
    public static function untuk(PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan, bool $hanyaDiterima = false): array
    {
        if (! $pesanan) {
            return [];
        }

        $total = self::total($pesanan);

        if ($total <= 0) {
            return [];
        }

        // Dua pertanyaan berbeda, dua hitungan berbeda.
        //
        // Untuk MENAWARKAN angka ke pelanggan, bukti yang masih menunggu dicek
        // ikut dihitung — orang yang buktinya baru dicatatkan admin satu jam
        // lalu memang sedang menunggu, dan menagihnya lagi sebesar penuh
        // membuatnya membayar dua kali.
        //
        // Untuk memajukan STATUS pesanan, hanya yang sudah diterima yang boleh
        // dihitung. Status "DP Masuk" berarti uangnya sudah ada, bukan sudah
        // diklaim; kalau tidak, siapa pun bisa memajukan statusnya sendiri
        // hanya dengan mengunggah gambar.
        $sudah = (int) KonfirmasiPembayaran::where('kode', $pesanan->kode)
            ->when($hanyaDiterima,
                fn ($q) => $q->where('status', 'diterima'),
                fn ($q) => $q->where('status', '!=', 'ditolak'),
            )
            ->sum('nominal');

        $sisa = max(0, $total - $sudah);
        $persenDp = self::persenDp($pesanan);
        $dp = (int) round($total * $persenDp / 100);

        /*
         | Uang muka BELUM TERTUTUP → yang ditagih kekurangannya. Sudah →
         | yang ditagih sisa seluruh tagihan.
         |
         | Bentuk lamanya "$sudah <= 0 ? 'dp' : 'pelunasan'", dan selama uang
         | yang masuk hanya datang dari pelanggan sendiri itu benar: orang
         | yang sudah mentransfer DP memang tinggal melunasi.
         |
         | Yang mematahkannya TITIPAN SALDO. Titipan dibayarkan lewat kanal
         | 'saldo', jadi ia menaikkan $sudah tanpa pelanggan menekan apa pun —
         | dan sejak saat itu pesanan dengan DP Rp 500.000 yang terbantu
         | titipan Rp 300.000 ditagih PELUNASAN Rp 700.000, bukan sisa uang
         | mukanya Rp 200.000. Terukur 30 Des 2026, lihat
         | TagihanDibantuTitipanTest.
         |
         | Akibatnya bukan cuma angka yang salah baca: menagih Rp 700.000
         | untuk pesanan yang baru butuh Rp 200.000 melahirkan kelebihan bayar
         | baru — yaitu titipan baru. Lingkaran yang PakaiSaldo justru dibuat
         | untuk menutupnya.
         |
         | Cicilan sudah benar sejak awal karena RencanaAngsuran::posisi()
         | menghitung kekurangan termin dari uang yang sudah masuk; yang
         | tertinggal hanya dp/pelunasan di sini.
         */
        $jenis = $sudah < $dp ? 'dp' : 'pelunasan';

        return [
            'total' => $total,
            'total_teks' => RincianBiaya::rupiah($total),
            'sudah' => $sudah,
            'sudah_teks' => RincianBiaya::rupiah($sudah),
            'sisa' => $sisa,
            'sisa_teks' => RincianBiaya::rupiah($sisa),
            'dp' => $dp,
            'dp_teks' => RincianBiaya::rupiah($dp),
            'dp_persen' => $persenDp,
            'lunas' => $sisa <= 0,
            'jenis_disarankan' => $jenis,
        ];
    }

    /**
     * Bukti yang sudah dikirim penyewa tetapi belum dicek admin.
     *
     * Dipisah dari posisi tagihan karena artinya berbeda, dan perbedaan itu
     * yang sering salah dibaca: uangnya mungkin memang sudah masuk rekening,
     * tetapi selama buktinya belum diterima, sistem tidak boleh menganggapnya
     * ada. Kalau boleh, siapa pun bisa memajukan status pesanannya sendiri
     * hanya dengan mengunggah gambar.
     *
     * Yang perlu tahu justru admin di loket: unit hendak diserahkan, statusnya
     * masih "Baru", dan sebabnya bukan karena penyewa belum membayar melainkan
     * karena buktinya belum sempat dibuka.
     *
     * @return array{nominal: int, berkas: int}
     */
    public static function menungguDicek(PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan): array
    {
        if (! $pesanan) {
            return ['nominal' => 0, 'berkas' => 0];
        }

        $bukti = KonfirmasiPembayaran::where('kode', $pesanan->kode)->menunggu();

        return [
            'nominal' => (int) (clone $bukti)->sum('nominal'),
            'berkas' => (int) $bukti->count(),
        ];
    }

    /**
     * Uang yang sudah DITERIMA, dipecah menurut jenis pembayarannya.
     *
     * Satu baris "sudah dibayar" menjawab berapa, tetapi tidak menjawab yang
     * ditanyakan berikutnya: itu uang mukanya atau pelunasannya. Pertanyaan itu
     * muncul persis saat menagih sisa, dan jawabannya menentukan kalimat yang
     * dipakai admin.
     *
     * Hanya yang berstatus diterima. Yang masih menunggu dicek belum uang, dan
     * memasukkannya ke daftar pengurang berarti mengurangi tagihan berdasarkan
     * gambar yang belum diperiksa siapa pun.
     *
     * @return array<int, array{jenis: string, label: string, nominal: int, berkas: int}>
     */
    public static function diterimaPerJenis(PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan): array
    {
        if (! $pesanan) {
            return [];
        }

        $label = (array) config('orcha.jenis_pembayaran', []);

        return KonfirmasiPembayaran::where('kode', $pesanan->kode)
            ->where('status', 'diterima')
            ->get()
            ->groupBy('jenis')
            ->map(fn ($bukti, $jenis) => [
                'jenis' => (string) $jenis,
                'label' => $label[$jenis] ?? 'Pembayaran',
                'nominal' => (int) $bukti->sum('nominal'),
                'berkas' => $bukti->count(),
            ])
            ->values()
            ->all();
    }

    /** Nominal yang pantas ditawarkan untuk satu jenis pembayaran. */
    public static function nominalUntukJenis(array $tagihan, string $jenis): ?int
    {
        if ($tagihan === [] || $tagihan['lunas']) {
            return null;
        }

        return match ($jenis) {
            /*
             | Uang muka yang sudah sebagian tertutup ditagih KEKURANGANNYA,
             | bukan seluruh sisa tagihan.
             |
             | Bentuk lamanya "sudah > 0 ? sisa : dp" dengan alasan "DP yang
             | sudah pernah dilaporkan tidak ditawarkan dua kali" — benar
             | selama satu-satunya cara $sudah naik adalah pelanggan membayar
             | DP penuh. Titipan saldo dan transfer bulat yang kurang sedikit
             | keduanya menaikkan $sudah tanpa menutup uang mukanya, dan di
             | situ yang lama melompat ke seluruh sisa.
             |
             | min() menjaga satu hal: kalau karena denda atau pembulatan
             | kekurangan DP sampai melebihi sisa tagihan, yang ditagih tetap
             | tidak boleh lebih besar daripada sisanya — MulaiPembayaranDoku
             | dan SuratTagihan sama-sama menolak nominal di atas sisa, dan
             | penolakan itu akan terbaca sebagai "tidak bisa bayar".
             */
            'dp' => min(max(0, $tagihan['dp'] - $tagihan['sudah']), $tagihan['sisa']) ?: $tagihan['sisa'],
            'pelunasan', 'sewa' => $tagihan['sisa'],
            default => null,
        };
    }

    /**
     * Total tagihan SATU pesanan, tanpa menyentuh basis data.
     *
     * Dibuat publik 29 Des 2026 untuk KelebihanBayar::perPesanan(), yang
     * menghitung kelebihan bayar seluruh halaman daftar. Memanggil untuk()
     * per baris akan melahirkan satu kueri per baris — persis yang dilarang
     * penjaga "satu kueri untuk seluruh halaman" di daftar pesanan.
     */
    public static function total(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        if ($pesanan instanceof PenyewaanKendaraan) {
            /*
             | Termasuk dendanya, bukan biaya sewanya saja.
             |
             | Denda keterlambatan dan kerusakan sama-sama ditagihkan ke penyewa
             | dan sama-sama harus ia bayar. Selama yang dihitung hanya biaya
             | sewa, halaman serah terima menyebut "Total tagihan Rp 2.150.000"
             | sementara "Sisa tagihan" di kartu pembayaran menyebut Rp 210.000 —
             | dua angka untuk satu tagihan yang sama, di layar yang sama.
             |
             | Yang dibaca penyewa saat menagih adalah yang lebih besar, jadi
             | itulah yang harus dipakai menghitung sisanya.
             */
            return (int) $pesanan->total_tagihan;
        }

        /*
         | TAGIHANNYA SAMA PERSIS DENGAN OMZET, dan itu bukan kebetulan.
         |
         | Keduanya menjawab satu pertanyaan yang sama — berapa uang yang
         | masuk dari pendaftaran ini — dan dua angka untuk satu hal yang sama
         | adalah asal perselisihan yang paling sulit diselesaikan: yang satu
         | ditagihkan ke pelanggan, yang satu masuk laporan, dan tidak ada
         | yang bisa menjelaskan kenapa berbeda.
         |
         | Dihitung dari harga yang DIBEKUKAN di pendaftarannya, bukan dari
         | harga paket hari ini. Dua sebab, dan keduanya nyata:
         |
         |   Private trip dan study tour sering memakai harga rundingan yang
         |   tidak ada di paketnya sama sekali — paketnya memang tidak
         |   berharga. Menghitung dari paket menghasilkan tagihan NOL, dan
         |   pendaftaran yang tidak bisa ditagih sama sekali.
         |
         |   Harga paket berubah sepanjang tahun. Menghitung ulang dari sana
         |   menggeser tagihan orang yang mendaftar bulan lalu — dan
         |   pergeserannya baru ketahuan saat ia sudah mentransfer angka yang
         |   dulu.
         |
         | jual_satuan sendiri sudah jatuh ke harga paket bila pendaftarannya
         | tidak membekukan apa pun, jadi pendaftaran lama tetap terhitung
         | seperti sebelumnya.
         */
        return $pesanan->omzet;
    }

    private static function persenDp(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        if ($pesanan instanceof PendaftaranOpenTrip && $pesanan->paket?->category === 'study_tour') {
            return (int) config('orcha.pembayaran.dp_persen_study_tour');
        }

        return (int) config('orcha.pembayaran.dp_persen');
    }
}
