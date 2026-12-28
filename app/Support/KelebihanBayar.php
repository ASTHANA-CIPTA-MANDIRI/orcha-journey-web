<?php

namespace App\Support;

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
}
