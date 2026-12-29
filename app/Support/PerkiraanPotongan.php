<?php

namespace App\Support;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use Carbon\Carbon;

/**
 * Memperkirakan potongan pembatalan dari tangga yang berlaku.
 *
 * PERKIRAAN, bukan penetapan. Yang menetapkan tetap tim, karena ada hal yang
 * tidak diketahui sistem: biaya yang sudah terlanjur dibayarkan ke pihak
 * ketiga, kesepakatan menjadwal ulang, atau pembatalan yang datang dari pihak
 * kami sendiri. Angka di sini menjawab pertanyaan pertama yang selalu muncul —
 * "kalau saya batal sekarang, kembali berapa?" — supaya pelanggan tidak
 * menunggu sehari hanya untuk mengetahuinya, dan admin tidak menghitungnya
 * ulang satu per satu.
 *
 * Dua hal yang membuat hitungan ini bisa dipercaya:
 *
 * 1. Potongan dihitung dari TOTAL biaya, bukan uang muka. Melunasi lebih awal
 *    tidak menghapus potongan.
 * 2. Potongan tidak pernah melebihi yang sudah dibayarkan. Pelanggan yang baru
 *    membayar uang muka tidak berutang saat membatalkan mendadak.
 */
class PerkiraanPotongan
{
    /**
     * @return array{
     *     jenis: string, batas: string, persen: int, jam_tersisa: int|null,
     *     total: int, dibayar: int, potongan: int, kembali: int,
     *     total_teks: string, dibayar_teks: string, potongan_teks: string,
     *     kembali_teks: string, lewat: bool, peserta: int, dibatalkan: int,
     *     sebagian: bool, bagian: int, bagian_teks: string,
     *     sisa_tagihan: int, sisa_tagihan_teks: string, dapat_dikembalikan: int,
     *     kembali_kebijakan: int, kembali_kebijakan_teks: string, di_luar_kebijakan: bool
     * }|null
     */
    public static function untuk(
        PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan,
        ?int $potonganDitetapkan = null,
        ?int $jumlahDibatalkan = null,
    ): ?array {
        if (! $pesanan) {
            return null;
        }

        $sewa = $pesanan instanceof PenyewaanKendaraan;
        $mulai = self::waktuMulai($pesanan, $sewa);

        // Tanpa tanggal mulai tidak ada jarak yang bisa dihitung, dan menebak
        // angka pengembalian lebih buruk daripada tidak menampilkannya.
        if (! $mulai) {
            return null;
        }

        $tagihan = TagihanPesanan::untuk($pesanan, hanyaDiterima: true);
        $total = (int) ($tagihan['total'] ?? 0);
        $dibayar = (int) ($tagihan['sudah'] ?? 0);

        if ($total <= 0) {
            return null;
        }

        // Jam, bukan hari: selisih tangga sewa yang terpenting justru ada di
        // bawah 24 jam, dan pembulatan hari akan meratakannya.
        $jamTersisa = (int) floor(now()->diffInMinutes($mulai, false) / 60);
        $baris = self::baris($sewa, $jamTersisa);

        $persen = (int) ($baris['persen'] ?? 100);

        /*
         | PEMBATALAN SEBAGIAN.
         |
         | Borang publik sudah lama menanyakan berapa ORANG yang dibatalkan,
         | dan jawabannya tersimpan — tetapi tidak satu pun hitungan memakainya.
         | Akibatnya pembatalan 2 dari 5 peserta diusulkan kembali sebesar
         | SELURUH uang yang pernah masuk, termasuk bagian tiga orang yang tetap
         | berangkat. Pada pesanan Rp 5.000.000 itu Rp 3.000.000 terlalu banyak,
         | sekali klik, dan uangnya tidak kembali dengan sendirinya.
         |
         | Yang dipakai: bagian yang dibatalkan (total x dibatalkan/peserta),
         | dan uang yang masih harus tinggal di kami untuk yang tetap berangkat
         | (sisa tagihan). Yang boleh kembali paling banyak sebesar selisihnya —
         | pemesan yang baru membayar uang muka lebih kecil daripada sisa
         | tagihan tidak menerima apa pun, dan itu benar: uangnya memang masih
         | kurang untuk yang tetap jalan.
         |
         | Pembatalan penuh jatuh ke angka yang sama persis seperti sebelumnya:
         | sisa tagihannya nol.
         */
        $peserta = $sewa ? 1 : max(1, (int) ($pesanan->jumlah_peserta ?? 1));
        $dibatalkan = $jumlahDibatalkan === null
            ? $peserta
            : max(1, min($jumlahDibatalkan, $peserta));
        $sebagian = $dibatalkan < $peserta;

        $bagian = $sebagian ? (int) round($total * $dibatalkan / $peserta) : $total;
        $sisaTagihan = max(0, $total - $bagian);

        // Uang yang mungkin kembali, sebelum potongan apa pun.
        $pool = max(0, $dibayar - $sisaTagihan);

        $usulan = min((int) round($bagian * $persen / 100), $pool);

        // Angka admin menang bila ada. Tetap dibatasi yang mungkin kembali:
        // salah ketik satu nol pada isian tidak boleh berubah menjadi tagihan
        // kepada orang yang sedang membatalkan.
        $ditetapkan = $potonganDitetapkan !== null;
        $potongan = $ditetapkan ? min(max(0, $potonganDitetapkan), $pool) : $usulan;
        $kembali = max(0, $pool - $potongan);

        /*
         | Angka KEBIJAKAN, dihitung tanpa melihat keputusan admin.
         |
         | `kembali` di atas sudah memperhitungkan potongan yang ditetapkan
         | tim, jadi ia tidak bisa dipakai sebagai pagar: menurunkan potongan
         | jadi nol menaikkan `kembali` sampai seluruh uang, dan pagarnya
         | ikut naik bersamanya — pagar yang bergeser mengikuti yang dipagari
         | bukan pagar.
         |
         | Angka inilah yang dibandingkan di PembatalanController sebelum uang
         | benar-benar dikirim. Melampauinya tetap boleh — kebijakannya sendiri
         | menyebut pengecualian (pembatalan dari pihak kami, unit rusak tanpa
         | pengganti, kesepakatan menjadwal ulang) — tetapi harus disertai
         | alasan tertulis yang tersimpan.
         */
        $kembaliKebijakan = max(0, $pool - $usulan);

        return [
            // Dua angka disimpan berdampingan supaya layar bisa menunjukkan
            // keduanya: yang diusulkan kebijakan, dan yang diputuskan manusia.
            'ditetapkan' => $ditetapkan,
            'usulan' => $usulan,
            'usulan_teks' => RincianBiaya::rupiah($usulan),
            'jenis' => $sewa ? 'sewa_kendaraan' : 'open_trip',
            'batas' => $baris['batas'] ?? '—',
            'persen' => $persen,
            'jam_tersisa' => $jamTersisa,
            'lewat' => $jamTersisa < 0,
            'total' => $total,
            'total_teks' => RincianBiaya::rupiah($total),
            'dibayar' => $dibayar,
            'dibayar_teks' => RincianBiaya::rupiah($dibayar),
            'potongan' => $potongan,
            'potongan_teks' => RincianBiaya::rupiah($potongan),
            'kembali' => $kembali,
            'kembali_teks' => RincianBiaya::rupiah($kembali),

            // Dikirim apa adanya supaya layar bisa MENUNJUKKAN dasarnya, bukan
            // cuma hasilnya: angka pengembalian yang berbeda dari tebakan admin
            // tanpa keterangan akan ditimpa tangan, dan pagar ini hilang.
            'peserta' => $peserta,
            'dibatalkan' => $dibatalkan,
            'sebagian' => $sebagian,
            'bagian' => $bagian,
            'bagian_teks' => RincianBiaya::rupiah($bagian),
            'sisa_tagihan' => $sisaTagihan,
            'sisa_tagihan_teks' => RincianBiaya::rupiah($sisaTagihan),
            'dapat_dikembalikan' => $pool,

            // Yang boleh kembali menurut KEBIJAKAN, dan apakah keputusan tim
            // sudah melampauinya. Dikirim supaya layar bisa menyebut dasarnya
            // sebelum admin mengetik, bukan cuma menolak sesudahnya.
            'kembali_kebijakan' => $kembaliKebijakan,
            'kembali_kebijakan_teks' => RincianBiaya::rupiah($kembaliKebijakan),
            'di_luar_kebijakan' => $kembali > $kembaliKebijakan,
        ];
    }

    /**
     * Baris tangga yang berlaku untuk sisa waktu ini.
     *
     * Tangganya diurutkan dari yang paling jauh; yang dipakai adalah baris
     * pertama yang jam_min-nya masih terpenuhi. Baris ber-jam_min null adalah
     * keadaan "sudah lewat" — tidak datang tanpa kabar.
     */
    private static function baris(bool $sewa, int $jamTersisa): array
    {
        $tangga = config($sewa ? 'orcha.pengembalian.tangga_sewa' : 'orcha.pengembalian.tangga', []);

        if ($jamTersisa < 0) {
            foreach ($tangga as $baris) {
                if (($baris['jam_min'] ?? 0) === null) {
                    return $baris;
                }
            }
        }

        foreach ($tangga as $baris) {
            $min = $baris['jam_min'] ?? null;

            if ($min !== null && $jamTersisa >= $min) {
                return $baris;
            }
        }

        return end($tangga) ?: [];
    }

    private static function waktuMulai(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan, bool $sewa): ?Carbon
    {
        if ($sewa) {
            return $pesanan->jadwal_mulai;
        }

        // Tanggal paketnya lebih dipercaya daripada salinan di pendaftaran:
        // jadwal yang digeser panitia diperbarui di paket, tidak di tiap baris
        // pendaftaran yang sudah masuk.
        $tanggal = $pesanan->paket?->tanggal_berangkat ?? $pesanan->tanggal_berangkat;

        return $tanggal ? Carbon::parse($tanggal)->startOfDay() : null;
    }
}
