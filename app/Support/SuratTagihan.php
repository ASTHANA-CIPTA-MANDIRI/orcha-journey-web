<?php

namespace App\Support;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Merakit isi SURAT TAGIHAN sebuah pesanan: pendaftaran open trip atau
 * penyewaan kendaraan.
 *
 * Bukan kwitansi, dan bedanya bukan tata kata. Kwitansi menjawab "berapa yang
 * sudah dibayar", dan nominalnya selalu ditentukan keadaan pesanan. Surat
 * tagihan menjawab "berapa yang harus saya cairkan sekarang" — dan angka itu
 * DIPILIH admin, karena bendahara sekolah tidak bisa mengajukan pencairan
 * untuk "seluruh sisanya" bila yang disepakati lewat telepon cuma dua juta
 * dulu.
 *
 * Pasangan Bantu Bayar, bukan penggantinya: yang satu untuk pelanggan yang
 * membayar dari ponselnya, yang satu untuk bendahara yang butuh lembar
 * bertanda tangan sebelum uang keluar dari kas. Dua pembaca, dua berkas, satu
 * angka — sumbernya tetap tagihan Orcha.
 *
 * Dipisahkan dari controller-nya supaya kalimat yang dibaca bendahara bisa
 * diuji apa adanya. Kalau ia cuma hidup di dalam PDF, yang bisa diperiksa uji
 * hanyalah "berkasnya terbit" — dan berkas yang terbit dengan angka salah
 * tetap terbit.
 *
 * MELAYANI DUA JENIS PESANAN, dan itu bukan penghematan baris.
 *
 * Sewa kendaraan sudah punya kwitansi sejak lama tetapi tidak punya surat
 * tagihan, jadi admin yang perlu menagih sewa mengirimkan kwitansi yang
 * nominalnya "Estimasi biaya sewa" — berkas yang judulnya mengaku bukti
 * pembayaran untuk uang yang belum masuk. Dilaporkan pemilik proyek
 * 25 Des 2026: "untuk sewa kendaraan untuk pdf tagihan belum ada".
 *
 * Yang dipakai bersama bukan cuma bentuknya melainkan ANGKANYA:
 * TagihanPesanan dan RencanaAngsuran sudah melayani kedua jenis pesanan.
 * Menyalin kelas ini untuk sewa berarti dua tempat yang harus diubah setiap
 * kali aturan tagihan bergeser, dan yang kedua selalu tertinggal.
 *
 * Yang BERBEDA antara keduanya dipisah ke tiga metode privat — rincian yang
 * dicetak, tenggatnya, dan sebutan pesanannya — karena memang berbeda, bukan
 * karena belum sempat diseragamkan: sewa dilunasi SAAT UNIT DISERAHKAN,
 * bukan H-5 sebelum berangkat, dan "paling lambat H-5" pada sewa menyesatkan
 * karena tidak ada H-5 di sana.
 */
class SuratTagihan
{
    /**
     * @return array{
     *     jenis: string,
     *     label: string,
     *     nominal: int,
     *     nominal_teks: string,
     *     tenggat: ?string,
     *     jumlah_label: string,
     *     rincian: array<string, ?string>,
     *     keadaan: array{nada: string, kalimat: string},
     * }
     *
     * @throws \RuntimeException untuk keadaan yang bisa dijelaskan ke admin:
     *                           sudah lunas, dibatalkan, tidak punya rencana
     *                           angsuran, nominal di luar batas
     */
    public static function rakit(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        ?string $jenis = null,
        ?int $nominal = null,
    ): array {
        $sewa = $pesanan instanceof PenyewaanKendaraan;
        $sebutan = $sewa ? 'Sewa' : 'Pendaftaran';
        $posisi = TagihanPesanan::untuk($pesanan);

        if ($posisi === []) {
            throw new \RuntimeException(
                mb_strtolower($sebutan).' ini belum punya angka tagihan, jadi suratnya belum bisa dibuat.'
            );
        }

        /*
         | Dua penolakan yang paling penting, dan keduanya bukan soal teknis.
         |
         | Berkas yang menagih uang yang tidak perlu dibayar bukan salah tulis;
         | ia membuat orang mentransfer. Pesanan yang sudah lunas dan pesanan
         | yang sudah dibatalkan sama-sama berada di keadaan itu.
         */
        if ($pesanan->status === 'batal') {
            throw new \RuntimeException($sebutan.' ini dibatalkan — tidak ada yang bisa ditagih.');
        }

        if ($posisi['lunas']) {
            throw new \RuntimeException($sebutan.' ini sudah lunas — tidak ada yang bisa ditagih.');
        }

        // Tanpa jenis: yang ditagih adalah yang Orcha sendiri sarankan — sama
        // dengan yang dipakai Bantu Bayar dan halaman bayar pelanggan. Dua
        // jawaban untuk "apa yang ditagih berikutnya" adalah asal perselisihan
        // yang tidak bisa diselesaikan siapa pun.
        $jenis = $jenis ?: (string) $posisi['jenis_disarankan'];
        $angsuran = RencanaAngsuran::ringkasUntukPelanggan($pesanan->kode);

        if ($jenis === 'angsuran' && ! $angsuran) {
            throw new \RuntimeException(
                $sebutan.' ini tidak punya rencana angsuran, jadi tidak ada termin yang bisa ditagih.'
            );
        }

        $nominal = match ($jenis) {
            'sebagian' => (int) $nominal,
            'angsuran' => (int) $angsuran['kurang'],
            default => (int) (TagihanPesanan::nominalUntukJenis($posisi, $jenis) ?? 0),
        };

        if ($nominal < 1000) {
            throw new \RuntimeException('Sebutkan dulu berapa yang mau ditagih, minimal Rp 1.000.');
        }

        if ($nominal > (int) $posisi['sisa']) {
            throw new \RuntimeException(
                'Nominalnya lebih besar daripada sisa tagihan ('.$posisi['sisa_teks'].'). '
                .'Kalau memang mau menagih seluruhnya, pilih pelunasan.'
            );
        }

        $tenggat = self::tenggat($pesanan, $jenis, $angsuran);
        $label = config('orcha.jenis_pembayaran')[$jenis] ?? 'Pembayaran';
        $sisaSesudah = (int) $posisi['sisa'] - $nominal;

        return [
            'jenis' => $jenis,
            'label' => $label,
            'nominal' => $nominal,
            'nominal_teks' => RincianBiaya::rupiah($nominal),
            'tenggat' => $tenggat,
            'jumlah_label' => 'Yang harus dibayar sekarang'.($tenggat ? ' · paling lambat '.$tenggat : ''),
            'rincian' => self::rincian($pesanan, $label, $posisi),
            'keadaan' => [
                'nada' => 'netral',
                'kalimat' => 'Mohon dibayarkan <strong>'.RincianBiaya::rupiah($nominal).'</strong> sebagai '
                    .'<strong>'.mb_strtolower($label).'</strong> untuk '.mb_strtolower($sebutan).' '
                    .'<strong>'.$pesanan->kode.'</strong>'
                    .($tenggat ? ', paling lambat <strong>'.$tenggat.'</strong>' : '').'. '
                    /*
                     | Disebutkan bahwa ini BUKAN bukti pembayaran.
                     |
                     | Dua berkas kami berbentuk mirip dan sama-sama bercap di
                     | sudutnya. Surat tagihan yang diarsipkan panitia sebagai
                     | bukti setor akan membuat pembayaran yang tidak pernah
                     | terjadi tampak sudah terjadi — dan yang menemukannya
                     | adalah kami, saat menagih pelunasan.
                     */
                    .'Surat ini adalah <strong>tagihan</strong>, bukan bukti pembayaran — '
                    .'kwitansinya kami kirimkan setelah uangnya kami terima.'
                    .($sisaSesudah > 0
                        ? ' Sesudah pembayaran ini, sisa tagihannya menjadi <strong>'
                            .RincianBiaya::rupiah($sisaSesudah).'</strong>.'
                        : ' Pembayaran ini melunasi seluruh sisa tagihan.'),
            ],
        ];
    }

    /**
     * Baris yang dicetak di suratnya — berbeda isi, sama urutannya.
     *
     * Enam baris pertama menjawab "tagihan apa ini", empat terakhir
     * menjawab "berapa". Urutan itu sengaja sama untuk kedua jenis pesanan:
     * bendahara yang sudah hafal letak "Sisa seluruhnya" pada surat trip
     * tidak perlu mencarinya lagi di surat sewa.
     *
     * @param  array<string, mixed>  $posisi
     * @return array<string, ?string>
     */
    private static function rincian(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        string $label,
        array $posisi,
    ): array {
        $uang = [
            'Yang ditagih' => $label,
            'Total biaya' => $posisi['total_teks'],
            /*
             | Disebut walau nol, bukan disembunyikan.
             |
             | Bendahara yang membandingkan surat ini dengan catatannya
             | sendiri perlu melihat bahwa kami memang belum menerima apa
             | pun — baris yang hilang terbaca sebagai data yang tidak
             | sempat dicetak, dan yang ia lakukan berikutnya menelepon
             | untuk menanyakan hal yang sudah terjawab.
             */
            'Sudah kami terima' => $posisi['sudah_teks'],
            'Sisa seluruhnya' => $posisi['sisa_teks'],
        ];

        if ($pesanan instanceof PenyewaanKendaraan) {
            return [
                'Ditagihkan kepada' => $pesanan->nama,
                'WhatsApp' => $pesanan->whatsapp,
                'Email' => $pesanan->email,
                'Kendaraan' => trim($pesanan->nama_kendaraan.' ('.$pesanan->transmisi.')'),
                /*
                 | Dengan sopir atau lepas kunci DISEBUT, karena itu yang
                 | paling sering dipersoalkan saat tagihannya dibandingkan
                 | dengan penawaran: ongkos sopir membuat angkanya berbeda
                 | jauh untuk unit dan durasi yang sama persis.
                 */
                'Layanan' => $pesanan->dengan_sopir ? 'Dengan sopir' : 'Lepas kunci',
                'Mulai' => $pesanan->jadwal_mulai?->locale('id')->translatedFormat('j F Y, H:i') ?: '—',
                'Ditunggu kembali' => $pesanan->jadwal_selesai?->locale('id')->translatedFormat('j F Y, H:i') ?: '—',
                'Durasi' => $pesanan->durasi_label,
                ...$uang,
            ];
        }

        return [
            'Ditagihkan kepada' => $pesanan->nama,
            'WhatsApp' => $pesanan->whatsapp,
            'Email' => $pesanan->email,
            'Paket' => $pesanan->nama_paket,
            'Keberangkatan' => $pesanan->tanggal_berangkat?->locale('id')->translatedFormat('j F Y') ?: '—',
            'Jumlah peserta' => $pesanan->jumlah_peserta.' orang',
            ...$uang,
        ];
    }

    /**
     * Jatuh tempo mengikuti JENISNYA, bukan satu tanggal untuk semua.
     *
     * Tagihan tanpa tanggal cair kapan saja — dan "kapan saja" di kas sekolah
     * berarti sesudah rombongan berangkat. Tenggat yang salah lebih buruk
     * lagi: surat yang menagih termin angsuran pada tanggal pelunasan membuat
     * panitia mengajukan pencairan dua kali untuk uang yang sama.
     *
     * @param  array<string, mixed>|null  $angsuran
     */
    private static function tenggat(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        string $jenis,
        ?array $angsuran,
    ): ?string {
        if ($jenis === 'angsuran') {
            return (string) $angsuran['jatuh_tempo_teks'];
        }

        if ($pesanan instanceof PenyewaanKendaraan) {
            return self::tenggatSewa($pesanan, $jenis);
        }

        if ($jenis === 'dp') {
            return now()->addHours((int) config('orcha.pembayaran.dp_batas_jam'))
                ->locale('id')->translatedFormat('j F Y');
        }

        return $pesanan->tanggal_berangkat
            ? $pesanan->tanggal_berangkat->copy()
                ->subDays((int) config('orcha.pembayaran.pelunasan_hari_sebelum'))
                ->locale('id')->translatedFormat('j F Y')
            : null;
    }

    /**
     * Tenggat sewa, dan DUA-DUANYA berbeda dari trip.
     *
     * Pelunasan: sewa dilunasi SAAT UNIT DISERAHKAN, bukan H-5 sebelum
     * berangkat — aturannya sudah tertulis di config sejak lama
     * (orcha.pembayaran.pelunasan_sewa_kendaraan) dan dipakai halaman
     * ketentuan pembayaran, FAQ, serta kabar WhatsApp. Surat yang menyebut
     * "paling lambat H-5" untuk sewa menagih tanggal yang tidak ada.
     *
     * Uang muka: 24 jam seperti trip, TETAPI tidak boleh melewati jam unit
     * diserahkan. Sewa untuk besok pagi yang suratnya menagih "paling lambat
     * lusa" membuat penyewa menjadwalkan transfernya sesudah ia seharusnya
     * mengambil kunci — dan yang berdiri di loket menanggungnya.
     */
    private static function tenggatSewa(PenyewaanKendaraan $penyewaan, string $jenis): ?string
    {
        if ($jenis !== 'dp') {
            return (string) config('orcha.pembayaran.pelunasan_sewa_kendaraan');
        }

        $batas = now()->addHours((int) config('orcha.pembayaran.dp_batas_jam'));
        $mulai = $penyewaan->jadwal_mulai;

        if ($mulai && $mulai->lessThan($batas)) {
            // Sudah lewat: tidak ada tanggal yang masuk akal untuk dicetak,
            // dan tanggal kemarin di surat tagihan membuat orang menelepon
            // untuk menanyakan apakah suratnya salah.
            return $mulai->isPast()
                ? 'segera'
                : $mulai->locale('id')->translatedFormat('j F Y, H:i');
        }

        return $batas->locale('id')->translatedFormat('j F Y');
    }
}
