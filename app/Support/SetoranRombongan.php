<?php

namespace App\Support;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\OpenTrip\SetoranPeserta;

/**
 * Posisi setoran sebuah rombongan: siapa yang sudah menyetor ke panitia, dan
 * berapa dari uang itu yang sudah sampai ke kami.
 *
 * Dua angka yang SENGAJA tidak dijumlahkan, dan itu seluruh alasan kelas ini
 * ada terpisah dari TagihanPesanan:
 *
 *   terkumpul      — uang yang sudah dipegang panitia (tabel setoran)
 *   sampai_ke_kami — uang yang sudah masuk rekening kami (tagihan)
 *
 * Selisihnya adalah uang yang masih di tangan panitia. Angka itu tidak bisa
 * dihitung siapa pun sebelum ini, dan ia yang paling sering jadi perkara:
 * panitia yakin sudah mengumpulkan hampir semuanya, kami mencatat baru
 * separuh, dan keduanya benar.
 *
 * YANG TIDAK DIPUTUSKAN DI SINI: berapa jatah tiap peserta. Harga per orang
 * memang bisa dibagi rata dari total tagihan, tetapi rombongan dengan
 * pendamping gratis atau peserta berharga beda membuat pembagian rata itu
 * SALAH untuk sebagian orang — dan menandai seseorang "belum lunas"
 * berdasarkan angka yang salah lebih buruk daripada tidak menandai apa pun.
 * Jatah rata tetap disebut sebagai ANCAR-ANCAR (jatah_rata), bukan sebagai
 * dasar status lunas. Lihat docs/RENCANA.md.
 *
 * Yang dijawab tanpa menebak apa pun: siapa yang BELUM menyetor sama sekali.
 * Itu pertanyaan yang paling sering diajukan, dan jawabannya tidak menuntut
 * satu pun asumsi tentang harga.
 */
class SetoranRombongan
{
    /**
     * @return array{
     *     peserta: array<int, array{nama: string, terkumpul: int, terkumpul_teks: string, kali: int, belum_setor: bool}>,
     *     terkumpul: int,
     *     terkumpul_teks: string,
     *     sampai_ke_kami: int,
     *     sampai_ke_kami_teks: string,
     *     di_tangan_panitia: int,
     *     di_tangan_panitia_teks: string,
     *     belum_setor: int,
     *     sudah_setor: int,
     *     jatah_rata: ?int,
     *     jatah_rata_teks: ?string,
     *     luar_daftar: array<int, array{nama: string, terkumpul: int, terkumpul_teks: string}>,
     * }
     */
    public static function untuk(PendaftaranOpenTrip $pendaftaran): array
    {
        $setoran = SetoranPeserta::milik($pendaftaran->kode)->get();

        /*
         | Dikelompokkan dengan nama yang DIRAPIKAN — huruf kecil, spasi
         | dipangkas. "Rani " dan "rani" adalah satu anak yang sama, dan
         | panitia yang mengetik dua-duanya akan melihatnya sebagai dua orang
         | yang masing-masing baru menyetor separuh.
         */
        $per = $setoran->groupBy(fn ($satu) => self::kunci($satu->nama_peserta));

        $daftar = [];
        $namaPeserta = collect($pendaftaran->peserta ?? [])
            ->map(fn ($satu) => is_array($satu) ? ($satu['nama'] ?? '') : (string) $satu)
            ->filter(fn ($nama) => trim((string) $nama) !== '')
            ->values();

        foreach ($namaPeserta as $nama) {
            $baris = $per->get(self::kunci($nama));
            $terkumpul = (int) ($baris?->sum('nominal') ?? 0);

            $daftar[] = [
                'nama' => (string) $nama,
                'terkumpul' => $terkumpul,
                'terkumpul_teks' => RincianBiaya::rupiah($terkumpul),
                'kali' => (int) ($baris?->count() ?? 0),
                'belum_setor' => $terkumpul <= 0,
            ];
        }

        /*
         | Setoran yang namanya TIDAK ADA di daftar peserta tetap disebut,
         | bukan dibuang diam-diam.
         |
         | Ia muncul dari dua keadaan yang sama-sama nyata: nama peserta
         | diganti setelah setorannya dicatat, dan panitia salah ketik.
         | Membuangnya dari hitungan membuat totalnya tidak pernah cocok
         | dengan isi tabelnya — dan yang mencari sebabnya tidak punya satu
         | pun petunjuk.
         */
        $dikenal = $namaPeserta->map(fn ($nama) => self::kunci($nama))->all();

        $luar = $per
            ->reject(fn ($baris, $kunci) => in_array($kunci, $dikenal, true))
            ->map(fn ($baris) => [
                'nama' => (string) $baris->first()->nama_peserta,
                'terkumpul' => (int) $baris->sum('nominal'),
                'terkumpul_teks' => RincianBiaya::rupiah((int) $baris->sum('nominal')),
            ])
            ->values()
            ->all();

        $terkumpul = (int) $setoran->sum('nominal');
        $tagihan = TagihanPesanan::untuk($pendaftaran, hanyaDiterima: true);
        $masuk = (int) ($tagihan['sudah'] ?? 0);
        $ditagih = max(1, (int) $pendaftaran->peserta_dibayar);
        $total = (int) ($tagihan['total'] ?? 0);

        return [
            'peserta' => $daftar,
            'terkumpul' => $terkumpul,
            'terkumpul_teks' => RincianBiaya::rupiah($terkumpul),
            'sampai_ke_kami' => $masuk,
            'sampai_ke_kami_teks' => RincianBiaya::rupiah($masuk),

            /*
             | Boleh MINUS, dan minusnya tidak disembunyikan.
             |
             | Panitia yang sudah mentransfer lebih banyak daripada yang
             | tercatat terkumpul berarti ada setoran yang belum dicatat — itu
             | keterangan yang berguna. Memotongnya ke nol (max(0, …)) membuat
             | keadaan itu terlihat persis seperti keadaan seimbang.
             */
            'di_tangan_panitia' => $terkumpul - $masuk,
            'di_tangan_panitia_teks' => RincianBiaya::rupiah(abs($terkumpul - $masuk)),

            'belum_setor' => collect($daftar)->where('belum_setor', true)->count(),
            'sudah_setor' => collect($daftar)->where('belum_setor', false)->count(),

            // ANCAR-ANCAR, bukan dasar status lunas — lihat catatan kelas ini.
            'jatah_rata' => $total > 0 ? intdiv($total, $ditagih) : null,
            'jatah_rata_teks' => $total > 0 ? RincianBiaya::rupiah(intdiv($total, $ditagih)) : null,

            'luar_daftar' => $luar,
        ];
    }

    private static function kunci(?string $nama): string
    {
        return mb_strtolower(trim((string) $nama));
    }
}
