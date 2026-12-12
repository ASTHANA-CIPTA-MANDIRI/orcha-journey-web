<?php

namespace App\Support;

use App\Models\OpenTrip\PendaftaranOpenTrip;

/**
 * Merakit isi SURAT TAGIHAN sebuah pendaftaran.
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
    public static function rakit(PendaftaranOpenTrip $pendaftaran, ?string $jenis = null, ?int $nominal = null): array
    {
        $posisi = TagihanPesanan::untuk($pendaftaran);

        if ($posisi === []) {
            throw new \RuntimeException('Tagihan pendaftaran ini belum bisa dihitung, jadi suratnya belum bisa dibuat.');
        }

        /*
         | Dua penolakan yang paling penting, dan keduanya bukan soal teknis.
         |
         | Berkas yang menagih uang yang tidak perlu dibayar bukan salah tulis;
         | ia membuat orang mentransfer. Pesanan yang sudah lunas dan pesanan
         | yang sudah dibatalkan sama-sama berada di keadaan itu.
         */
        if ($pendaftaran->status === 'batal') {
            throw new \RuntimeException('Pendaftaran ini dibatalkan — tidak ada yang bisa ditagih.');
        }

        if ($posisi['lunas']) {
            throw new \RuntimeException('Pendaftaran ini sudah lunas — tidak ada yang bisa ditagih.');
        }

        // Tanpa jenis: yang ditagih adalah yang Orcha sendiri sarankan — sama
        // dengan yang dipakai Bantu Bayar dan halaman bayar pelanggan. Dua
        // jawaban untuk "apa yang ditagih berikutnya" adalah asal perselisihan
        // yang tidak bisa diselesaikan siapa pun.
        $jenis = $jenis ?: (string) $posisi['jenis_disarankan'];
        $angsuran = RencanaAngsuran::ringkasUntukPelanggan($pendaftaran->kode);

        if ($jenis === 'angsuran' && ! $angsuran) {
            throw new \RuntimeException(
                'Pendaftaran ini tidak punya rencana angsuran, jadi tidak ada termin yang bisa ditagih.'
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

        $tenggat = self::tenggat($pendaftaran, $jenis, $angsuran);
        $label = config('orcha.jenis_pembayaran')[$jenis] ?? 'Pembayaran';
        $sisaSesudah = (int) $posisi['sisa'] - $nominal;

        return [
            'jenis' => $jenis,
            'label' => $label,
            'nominal' => $nominal,
            'nominal_teks' => RincianBiaya::rupiah($nominal),
            'tenggat' => $tenggat,
            'jumlah_label' => 'Yang harus dibayar sekarang'.($tenggat ? ' · paling lambat '.$tenggat : ''),
            'rincian' => [
                'Ditagihkan kepada' => $pendaftaran->nama,
                'WhatsApp' => $pendaftaran->whatsapp,
                'Email' => $pendaftaran->email,
                'Paket' => $pendaftaran->nama_paket,
                'Keberangkatan' => $pendaftaran->tanggal_berangkat?->locale('id')->translatedFormat('j F Y') ?: '—',
                'Jumlah peserta' => $pendaftaran->jumlah_peserta.' orang',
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
            ],
            'keadaan' => [
                'nada' => 'netral',
                'kalimat' => 'Mohon dibayarkan <strong>'.RincianBiaya::rupiah($nominal).'</strong> sebagai '
                    .'<strong>'.mb_strtolower($label).'</strong> untuk pendaftaran '
                    .'<strong>'.$pendaftaran->kode.'</strong>'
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
     * Jatuh tempo mengikuti JENISNYA, bukan satu tanggal untuk semua.
     *
     * Tagihan tanpa tanggal cair kapan saja — dan "kapan saja" di kas sekolah
     * berarti sesudah rombongan berangkat. Tenggat yang salah lebih buruk
     * lagi: surat yang menagih termin angsuran pada tanggal pelunasan membuat
     * panitia mengajukan pencairan dua kali untuk uang yang sama.
     *
     * @param  array<string, mixed>|null  $angsuran
     */
    private static function tenggat(PendaftaranOpenTrip $pendaftaran, string $jenis, ?array $angsuran): ?string
    {
        if ($jenis === 'angsuran') {
            return (string) $angsuran['jatuh_tempo_teks'];
        }

        if ($jenis === 'dp') {
            return now()->addHours((int) config('orcha.pembayaran.dp_batas_jam'))
                ->locale('id')->translatedFormat('j F Y');
        }

        return $pendaftaran->tanggal_berangkat
            ? $pendaftaran->tanggal_berangkat->copy()
                ->subDays((int) config('orcha.pembayaran.pelunasan_hari_sebelum'))
                ->locale('id')->translatedFormat('j F Y')
            : null;
    }
}
