<?php

namespace App\Support\FindYourJourney;

use App\Models\FindYourJourney\Peserta;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use Illuminate\Support\Facades\Log;

/**
 * Voucher pameran "Find Your Journey": diperiksa, dipakai sekali, kedaluwarsa.
 *
 * Sebelum ini kodenya tidak punya wujud apa pun. Halaman kuis menjanjikan
 * potongan dan mencetak ORCHA-xxxxx di layar hasil yang difoto peserta, lalu
 * kode itu tidak muncul di satu baris pun di luar tabel pesertanya. Akibatnya
 * tiga hal sekaligus, dan ketiganya soal uang:
 *
 *   - Staf memutuskan sendiri potongannya di depan pelanggan, setiap kali.
 *   - Kode yang sama bisa dipakai sepuluh kali tanpa ada yang tahu.
 *   - Yang janjinya tidak ditepati tidak bisa dibuktikan siapa pun, karena
 *     tidak ada catatan bahwa kodenya pernah ada.
 *
 * Bentuknya SENGAJA mengikuti App\Support\Rujukan: periksa() mengembalikan
 * sah/sebab, potongan() membaca config, dan penolakannya SELALU menyebut
 * sebabnya. Kode yang ditolak tanpa keterangan membuat orang mengetik ulang
 * tiga kali lalu menyerah — dan yang menyerah di langkah ini adalah
 * pendaftaran yang sudah hampir jadi.
 *
 * SATU PERBEDAAN YANG DISENGAJA dari kode rujukan: voucher ini TIDAK dicocokkan
 * dengan nomor WhatsApp pemegangnya. Kode rujukan melarang pemakaian oleh
 * pemiliknya sendiri karena di situlah celahnya; voucher pameran justru
 * sebaliknya — ia selembar kertas digital yang berlaku bagi pembawanya.
 * Suami mengisi kuis, istrinya yang mendaftarkan sekeluarga, dan menolaknya
 * berarti menolak persis keadaan yang paling sering terjadi. Yang menahan
 * penyalahgunaan bukan pencocokan nomor melainkan SEKALI PAKAI: satu kode,
 * satu pendaftaran, selamanya.
 */
class VoucherFyj
{
    /**
     * Memeriksa satu kode voucher.
     *
     * @return array{sah: bool, peserta: ?Peserta, sebab: ?string}
     */
    public static function periksa(?string $kode): array
    {
        $kode = mb_strtoupper(trim((string) $kode));

        if ($kode === '') {
            return ['sah' => false, 'peserta' => null, 'sebab' => null];
        }

        if (! config('orcha.voucher_fyj.aktif', true)) {
            return self::tolak('Program voucher pameran sedang tidak berjalan.');
        }

        $peserta = Peserta::whereRaw('UPPER(voucher) = ?', [$kode])->first();

        if (! $peserta) {
            return self::tolak('Kode voucher ini tidak dikenali. Periksa lagi ejaannya.');
        }

        if ($peserta->voucher_dipakai_pada) {
            /*
             | Penolakannya menyebut KAPAN dan DI PENDAFTARAN MANA.
             |
             | "Sudah dipakai" tanpa keterangan membuat pelanggan merasa
             | dituduh, dan staf tidak punya apa pun untuk memeriksanya. Dengan
             | kode pendaftarannya, keduanya bisa langsung melihat sendiri —
             | dan kalau ternyata itu memang pendaftaran orang ini, soalnya
             | selesai di tempat.
             */
            $di = $peserta->voucher_kode_pendaftaran
                ? " di pendaftaran {$peserta->voucher_kode_pendaftaran}"
                : '';

            return self::tolak(
                'Voucher ini sudah dipakai pada '
                .$peserta->voucher_dipakai_pada->timezone(config('app.timezone'))->translatedFormat('d F Y')
                .$di.'. Satu voucher berlaku untuk satu pendaftaran.'
            );
        }

        if ($lewat = self::kedaluwarsa($peserta)) {
            return self::tolak($lewat);
        }

        return ['sah' => true, 'peserta' => $peserta, 'sebab' => null];
    }

    /**
     * Keterangan kedaluwarsa, atau null bila masih berlaku.
     *
     * Dihitung dari `diisi_pada` — kapan orangnya benar-benar mengisi di
     * booth — bukan dari created_at. Kiriman yang sempat tertahan di antrean
     * peramban bisa baru sampai berjam-jam kemudian, dan memakai created_at
     * diam-diam memperpanjang masa berlaku milik orang yang sinyalnya buruk.
     */
    public static function kedaluwarsa(Peserta $peserta): ?string
    {
        $hari = (int) config('orcha.voucher_fyj.berlaku_hari', 0);

        if ($hari <= 0) {
            return null;
        }

        $mulai = $peserta->diisi_pada ?? $peserta->created_at;

        if (! $mulai) {
            return null;
        }

        $batas = $mulai->copy()->addDays($hari);

        if ($batas->isFuture()) {
            return null;
        }

        return 'Voucher ini berlaku sampai '
            .$batas->timezone(config('app.timezone'))->translatedFormat('d F Y')
            .' dan sudah lewat.';
    }

    /**
     * Potongan yang dibekukan ke pendaftaran.
     *
     * Nol berarti pemilik belum menetapkan nilainya — bukan berarti
     * potongannya nol rupiah. Yang membedakan keduanya `bernilai()`.
     */
    public static function potongan(): int
    {
        return max(0, (int) config('orcha.voucher_fyj.potongan', 0));
    }

    /** Vouchernya sudah punya nilai yang ditetapkan pemilik. */
    public static function bernilai(): bool
    {
        return self::potongan() > 0;
    }

    /**
     * Menandai vouchernya terpakai oleh satu pendaftaran.
     *
     * Dibungkus try/catch dengan alasan yang sama seperti
     * KeluarkanDariDaftarTunggu: pendaftarannya SUDAH tersimpan saat ini
     * dipanggil. Kegagalan mencatat pemakaian voucher tidak boleh
     * menggagalkan pendaftaran yang uangnya sudah dihitung — yang rugi dari
     * pembatalan itu pelanggan yang tidak melakukan kesalahan apa pun.
     */
    public static function tandaiDipakai(PendaftaranOpenTrip $daftar): void
    {
        if (blank($daftar->voucher_fyj)) {
            return;
        }

        try {
            Peserta::whereRaw('UPPER(voucher) = ?', [mb_strtoupper($daftar->voucher_fyj)])
                ->whereNull('voucher_dipakai_pada')
                ->update([
                    'voucher_dipakai_pada' => now(),
                    'voucher_kode_pendaftaran' => $daftar->kode,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Voucher FYJ gagal ditandai terpakai', [
                'pendaftaran' => $daftar->kode,
                'galat' => $e->getMessage(),
            ]);
        }
    }

    /** @return array{sah: false, peserta: null, sebab: string} */
    private static function tolak(string $sebab): array
    {
        return ['sah' => false, 'peserta' => null, 'sebab' => $sebab];
    }
}
