<?php

namespace App\Http\Controllers\Api\OpenTrip;

use App\Http\Controllers\Api\ApiController;
use App\Models\OpenTrip\Angsuran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\RencanaAngsuran;
use App\Support\TagihanPesanan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Rencana angsuran, dikelola admin dari lemon.
 *
 * BERAPA KALI DITENTUKAN SISTEM. Admin memilih dari yang diizinkan, tidak
 * pernah mengetik angkanya sendiri — dan batas itu ditegakkan di sini, bukan
 * hanya di layar. Layar bisa dilewati; endpoint tidak.
 *
 * MELAYANI DUA JENIS PESANAN: pendaftaran open trip dan penyewaan kendaraan.
 * Disatukan, bukan disalin — RencanaAngsuran sudah menerima keduanya sejak
 * lama, dan controller kedua berarti dua tempat yang menolak dengan kalimat
 * berbeda untuk sebab yang sama. Yang berbeda cuma satu kata di kalimat
 * penutup pembatalan: trip punya "berangkat", sewa punya "unit diserahkan".
 */
class AngsuranController extends ApiController
{
    /**
     * Apa yang boleh ditawarkan untuk pesanan ini, berikut rencana yang
     * sedang berlaku bila ada.
     *
     * Jadwalnya ikut dihitung untuk SETIAP jumlah yang diizinkan, supaya admin
     * bisa menyebutkan nominalnya saat berbicara dengan pelanggan. Menjanjikan
     * "boleh 3x" tanpa menyebut angkanya adalah janji yang tidak bisa dinilai
     * orang yang sedang menghitung kemampuannya.
     */
    public function show(PendaftaranOpenTrip $pendaftaran): JsonResponse
    {
        return $this->tampilkan($pendaftaran);
    }

    /**
     * Pintu yang sama untuk pesanan SEWA.
     *
     * Metode terpisah, bukan satu metode bertipe gabungan: pengikatan model
     * implisit Laravel mencocokkan NAMA parameter rute dengan nama parameter
     * metode lalu menyelesaikannya dari tipenya — dan tipe gabungan tidak
     * bisa diselesaikan. Dicoba, dan yang terjadi "Argument #1 must be of
     * type …, string given" pada setiap pemanggilan.
     *
     * Yang dibagi badannya, bukan pintunya. Itu yang penting: aturan dan
     * kalimat penolakannya tetap satu.
     */
    public function showSewa(PenyewaanKendaraan $penyewaan): JsonResponse
    {
        return $this->tampilkan($penyewaan);
    }

    private function tampilkan(PendaftaranOpenTrip|PenyewaanKendaraan $pendaftaran): JsonResponse
    {
        $maks = RencanaAngsuran::maksTermin($pendaftaran);
        $min = RencanaAngsuran::minTermin($pendaftaran);

        $pilihan = [];

        for ($n = $min; $n <= $maks; $n++) {
            $jadwal = RencanaAngsuran::susun($pendaftaran, $n);

            if ($jadwal === []) {
                continue;
            }

            $pilihan[] = [
                'jumlah_termin' => $n,

                /*
                 | Berapa CICILANNYA — satu kurang dari terminnya, karena
                 | uang muka bukan cicilan.
                 |
                 | Dikirim dari sini, tidak dihitung lagi di layar: pemilik
                 | proyek menghitungnya begitu ("dp tidak di hitung sebagai
                 | cicilan"), dan pengurangan satu yang diulang di tiap
                 | pemanggil adalah pengurangan yang suatu hari terlewat di
                 | salah satunya — lalu dua layar menyebut angka berbeda
                 | untuk jadwal yang sama.
                 */
                'jumlah_cicilan' => $n - 1,
                'termin' => array_map(fn ($b) => [
                    'urutan' => $b['urutan'],
                    'label' => $b['label'],
                    'nominal' => $b['nominal'],
                    'nominal_teks' => 'Rp '.number_format($b['nominal'], 0, ',', '.'),
                    'jatuh_tempo' => $b['jatuh_tempo']->toDateString(),
                ], $jadwal),
            ];
        }

        $tagihan = TagihanPesanan::untuk($pendaftaran);

        return response()->json([
            'data' => [
                'maks_termin' => $maks,
                'min_termin' => $min,

                /*
                 | Dalam satuan CICILAN juga, karena itu satuan yang dipakai
                 | admin saat bertanya ke penyewa: "mau dicicil berapa kali?".
                 | Layar menyebut angka ini, bukan terminnya.
                 */
                'maks_cicilan' => max(0, $maks - 1),
                'min_cicilan' => max(1, $min - 1),

                'boleh_diangsur' => $maks >= $min,

                /*
                 | Lunas dikirim terpisah dari boleh_diangsur.
                 |
                 | Keduanya sama-sama menghasilkan "tidak boleh", tetapi
                 | artinya berlawanan: yang satu belum memenuhi syarat, yang
                 | satu sudah selesai. Layar yang cuma menerima "tidak boleh"
                 | terpaksa menampilkan penolakan untuk pesanan yang justru
                 | tidak punya masalah apa pun.
                 */
                'lunas' => (bool) ($tagihan['lunas'] ?? false),

                /*
                 | Total tagihan ikut dikirim sebagai KONTEKS keputusan.
                 |
                 | Admin yang memilih "3x" sedang membagi sebuah angka, dan
                 | angka itu harus terlihat di layar yang sama — bukan diingat
                 | dari kartu lain yang sudah tergulung ke atas. Dihitung di
                 | sini, bukan dijumlahkan dari terminnya di Blade: penjumlahan
                 | di tampilan adalah tempat selisih receh lahir tanpa ada yang
                 | menyadarinya.
                 */
                'total' => (int) ($tagihan['total'] ?? 0),
                'total_teks' => $tagihan['total_teks'] ?? null,
                'sisa_teks' => $tagihan['sisa_teks'] ?? null,
                'ingatkan_hari_sebelum' => (int) config('orcha.pembayaran.angsuran.ingatkan_hari_sebelum', 3),
                // Alasan penolakan disebut, bukan sekadar "tidak boleh". Admin
                // yang harus menjelaskannya ke pelanggan butuh kalimatnya.
                'alasan' => $maks >= $min ? null : self::alasanTolak($pendaftaran),
                'pilihan' => $pilihan,
                'rencana' => self::bentukRencana(Angsuran::aktifUntuk($pendaftaran->kode)),
            ],
        ]);
    }

    public function store(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        return $this->buat($pendaftaran, $request);
    }

    public function storeSewa(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        return $this->buat($penyewaan, $request);
    }

    private function buat(PendaftaranOpenTrip|PenyewaanKendaraan $pendaftaran, Request $request): JsonResponse
    {
        $data = $request->validate([
            'jumlah_termin' => ['required', 'integer', 'min:2'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        /*
         | Aturannya hidup di RencanaAngsuran::terbitkan(), bukan di sini.
         |
         | Halaman bayar publik menerbitkan rencana lewat jalan yang sama
         | persis; menyalin aturannya ke tempat kedua berarti cukup satu dari
         | keduanya lupa diperbarui untuk menerbitkan jadwal yang tidak sah.
         |
         | Penolakannya tetap di sisi SERVER, bukan hanya di layar: batas
         | terminnya bergantung pada tanggal berangkat, dan tanggal itu bisa
         | berubah antara layar dibuka dan tombol ditekan.
         */
        $rencana = RencanaAngsuran::terbitkan(
            $pendaftaran,
            (int) $data['jumlah_termin'],
            $request->attributes->get('admin_pemanggil'),
            $data['catatan'] ?? null,
        );

        if (! $rencana) {
            return response()->json([
                'pesan' => 'Jumlah termin itu tidak diizinkan untuk pesanan ini. '
                    .'Minimal '.RencanaAngsuran::minTermin($pendaftaran)
                    .', maksimal '.RencanaAngsuran::maksTermin($pendaftaran).' termin.',
            ], 422);
        }

        $this->catat($request, 'membuat rencana angsuran', [
            'kode' => $pendaftaran->kode,
            'termin' => $rencana->jumlah_termin,
        ]);

        return response()->json([
            'data' => self::bentukRencana($rencana->fresh('termin')),
            'pesan' => 'Rencana angsuran '.$rencana->jumlah_termin.' termin dibuat.',
        ], 201);
    }

    public function destroy(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        return $this->batalkan($pendaftaran, $request);
    }

    public function destroySewa(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        return $this->batalkan($penyewaan, $request);
    }

    private function batalkan(PendaftaranOpenTrip|PenyewaanKendaraan $pendaftaran, Request $request): JsonResponse
    {
        $rencana = Angsuran::aktifUntuk($pendaftaran->kode);

        if (! $rencana) {
            return response()->json(['pesan' => 'Tidak ada rencana angsuran yang berlaku.'], 404);
        }

        /*
         | Rencana yang seluruh terminnya sudah tertutup TIDAK bisa dibatalkan.
         |
         | Bukan sekadar tidak berguna — merusak. Yang tersisa dari rencana
         | yang sudah tuntas cuma catatannya: bukti bahwa pelanggan diberi
         | keringanan, jadwalnya apa, dan ia menyelesaikannya. Itu persis yang
         | dicari saat belakangan ada yang dipersoalkan, dan sekali ditandai
         | batal ia tidak lagi terbaca sebagai jadwal yang berjalan.
         |
         | Dijaga DI SINI, bukan cuma dengan menyembunyikan tombolnya. Layar
         | boleh dilewati; endpoint tidak.
         */
        if (collect(RencanaAngsuran::posisi($rencana))->every(fn ($t) => $t['status'] === 'lunas')) {
            return response()->json([
                'pesan' => 'Rencana ini sudah selesai — seluruh terminnya lunas, '
                    .'jadi tidak ada jadwal yang bisa dibatalkan.',
            ], 422);
        }

        $rencana->update(['dibatalkan_pada' => now()]);

        $this->catat($request, 'membatalkan rencana angsuran', ['kode' => $pendaftaran->kode]);

        /*
         | Tagihannya TIDAK berubah, dan itu perlu disebut.
         |
         | Membatalkan jadwal hanya menghapus jadwalnya; uang yang sudah masuk
         | tetap masuk, sisanya tetap sisa, dan tenggatnya kembali ke H-5
         | seperti pesanan biasa.
         */
        $patokan = $pendaftaran instanceof PenyewaanKendaraan
            ? 'sebelum unit diserahkan'
            : 'sebelum berangkat';

        return response()->json([
            'pesan' => 'Rencana angsuran dibatalkan. Sisa tagihan kembali jatuh tempo H-'
                .config('orcha.pembayaran.pelunasan_hari_sebelum').' '.$patokan.'.',
        ]);
    }

    /** @return array<string, mixed>|null */
    private static function bentukRencana(?Angsuran $rencana): ?array
    {
        if (! $rencana) {
            return null;
        }

        return [
            'id' => $rencana->id,
            'jumlah_termin' => $rencana->jumlah_termin,

            /*
             | Dalam satuan cicilan juga — sama alasannya dengan pilihan di
             | atas. Rencana yang sudah berlaku DIBACAKAN ke penyewa ("jadi
             | dicicil 3 kali ya pak"), dan layar yang harus mengurangi satu
             | sendiri adalah layar yang suatu hari lupa menguranginya.
             */
            'jumlah_cicilan' => max(0, $rencana->jumlah_termin - 1),
            'catatan' => $rencana->catatan,
            'dibuat_oleh' => $rencana->dibuat_oleh,
            'dibuat_pada' => $rencana->created_at?->toIso8601String(),
            'termin' => array_map(fn ($t) => [
                'urutan' => $t['urutan'],
                'nominal' => $t['nominal'],
                'nominal_teks' => 'Rp '.number_format($t['nominal'], 0, ',', '.'),
                'jatuh_tempo' => $t['jatuh_tempo']->toDateString(),
                'kurang' => $t['kurang'],
                'status' => $t['status'],
            ], RencanaAngsuran::posisi($rencana)),
        ];
    }

    private static function alasanTolak(PendaftaranOpenTrip|PenyewaanKendaraan $pendaftaran): string
    {
        $tagihan = TagihanPesanan::untuk($pendaftaran);

        /*
         | Diperiksa PALING DULU, sebelum harga dan sebelum kalender.
         |
         | Pesanan lunas ditolak oleh maksTermin() lewat cabangnya sendiri,
         | tetapi alasannya dulu jatuh ke pemeriksaan berikutnya — dan yang
         | terbaca admin adalah "waktu sampai tenggat tidak cukup" untuk
         | pesanan yang berangkatnya masih puluhan hari lagi. Alasan yang
         | dikarang lebih buruk daripada tidak ada alasan: yang membacanya
         | mulai membetulkan hal yang tidak rusak.
         */
        if ($tagihan === [] || ($tagihan['lunas'] ?? false)) {
            return 'Pesanan ini sudah lunas — tidak ada sisa tagihan yang bisa diangsur.';
        }

        /*
         | Dari TAGIHAN, bukan dari omzet.
         |
         | Keduanya sama untuk pendaftaran — TagihanPesanan::total() memang
         | memulangkan omzet di sana. Untuk SEWA tidak: totalnya termasuk
         | denda keterlambatan dan kerusakan, dan itulah angka yang dipakai
         | RencanaAngsuran::maksMenurutHarga() untuk memutuskan boleh atau
         | tidak. Memakai omzet di sini berarti alasan penolakan menyebut
         | angka yang bukan angka yang menolaknya.
         */
        $total = (int) ($tagihan['total'] ?? 0);
        /*
         | Ambangnya ditanyakan untuk PESANAN INI, bukan dibaca dari satu
         | kunci config — sama alasannya dengan jarak hari di bawah. Sewa
         | punya tangganya sendiri sejak 22 Des 2026, dan kalimat yang
         | menyebut ambang trip untuk sewa yang ditolak membuat admin
         | menunggu angka yang bukan angka penahannya.
         */
        $ambang = RencanaAngsuran::ambangHarga($pendaftaran);

        if ($total < $ambang) {
            return 'Total tagihan Rp '.number_format($total, 0, ',', '.')
                .' di bawah ambang angsuran (Rp '.number_format($ambang, 0, ',', '.').').';
        }

        /*
         | Jaraknya ditanyakan untuk PESANAN INI, bukan dibaca dari satu kunci
         | config. Sewa berjarak tujuh hari dan trip empat belas; pesan yang
         | menyebut 14 untuk sewa yang ditolak membuat admin menunda
         | pesanannya seminggu lebih lama daripada perlu — angka yang disebut
         | harus angka yang menolaknya.
         */
        /*
         | Angkanya DISEBUT, bukan cuma aturannya.
         |
         | Sebelum ini kalimatnya berhenti pada "butuh jarak minimal 7 hari" —
         | aturan tanpa satu pun angka yang bisa dicocokkan admin. Di layar
         | sewa yang tertulis besar justru "ditunggu kembali", dan tenggat
         | pelunasan sewa bukan tanggal itu melainkan tanggal MULAInya. Jadi
         | yang membacanya tidak punya cara memeriksa kebenarannya, lalu
         | mencari pilihan cicilan yang disangkanya hilang dari layar.
         | Dilaporkan pemilik proyek 22 Des 2026: "untuk termin nya di mana?".
         |
         | Patokannya disebut dengan kata yang sesuai jenis pesanannya: sewa
         | dihitung sampai HARI MULAI, trip sampai jatuh tempo pelunasan yang
         | jatuh beberapa hari sebelum berangkat. Satu kalimat untuk keduanya
         | akan benar di satu sisi dan menyesatkan di sisi lain.
         */
        $jarak = RencanaAngsuran::jarakHari($pendaftaran);
        $ruang = RencanaAngsuran::ruangKalender($pendaftaran);

        /*
         | Dihitung dalam CICILAN, bukan termin, dan angkanya disebut.
         |
         | Uang muka bukan cicilan — begitu pemilik proyek menghitungnya, dan
         | begitu pula yang tertulis di layar. Kalimat yang menyebut "termin"
         | memaksa admin menerjemahkan sendiri saat menjelaskannya lewat
         | telepon, dan terjemahan itu meleset satu ke salah satu arah.
         |
         | Dua keadaan yang berbeda dan tidak boleh berbunyi sama: tidak ada
         | ruang sama sekali, dan ada ruang tetapi kurang dari lantainya.
         | Yang kedua itu yang baru muncul sejak lantai sewa naik ke 2
         | cicilan (22 Des 2026) — admin berhak tahu bahwa yang menolak
         | bukan "tidak muat" melainkan "cuma muat satu".
         */
        $minCicilan = max(1, RencanaAngsuran::minTermin($pendaftaran) - 1);
        $muat = max(0, RencanaAngsuran::maksTermin($pendaftaran) - 1);

        /*
         | Kalimat jaraknya DITINGGALKAN kalau tidak ada jaraknya.
         |
         | Sewa tidak punya jarak minimal lagi sejak 22 Des 2026, dan
         | "butuh jarak minimal 1 hari" adalah aturan yang terdengar seperti
         | penahan padahal bukan — yang menolak di situ murni kalendernya,
         | dan admin yang membaca aturan palsu akan mencoba menggesernya.
         */
        $sebabJarak = $jarak > 1
            ? ' Cicilan butuh jarak minimal '.$jarak.' hari antar pembayaran.'
            : '';

        $aturan = $muat < 1
            ? 'Waktunya tidak cukup untuk satu cicilan pun.'.$sebabJarak
            : 'Waktunya cuma cukup untuk '.$muat.' cicilan, '
                .'sedangkan paling sedikit '.$minCicilan.'.'.$sebabJarak;

        if (! $ruang) {
            return $aturan;
        }

        $patokan = $pendaftaran instanceof PenyewaanKendaraan
            ? 'Sewanya mulai '
            : 'Pelunasannya jatuh tempo ';

        /*
         | Nol dan minus dibedakan dari "tinggal n hari".
         |
         | "Tinggal 0 hari" dan "tinggal -3 hari" adalah kalimat yang membuat
         | orang berhenti membaca dan bertanya. Keduanya keadaan yang sah:
         | sewa yang mulai hari ini, dan tagihan yang tenggatnya sudah lewat.
         */
        $sisa = match (true) {
            $ruang['hari'] < 0 => 'tenggatnya sudah lewat',
            $ruang['hari'] === 0 => 'tidak ada hari tersisa',
            default => 'tinggal '.$ruang['hari'].' hari',
        };

        /*
         | Fakta yang bisa dicocokkan DULU, aturannya sesudahnya.
         |
         | Yang dicari admin saat membaca ini bukan aturannya — ia sudah tahu
         | ada aturan, itu sebabnya ia membaca. Yang ia cari: tanggal berapa,
         | dan kurang berapa. Aturan di depan membuat kalimatnya dibaca
         | separuh lalu ditinggalkan.
         */
        // Koma, bukan tanda pisah: lemon sudah memakai tanda pisah untuk
        // menyambung "Belum bisa dicicil — ", dan dua tanda pisah dalam satu
        // kalimat membuat keduanya berhenti memisahkan apa pun.
        return $patokan.$ruang['tenggat']->translatedFormat('j F Y')
            .', '.$sisa.'. '.$aturan;
    }
}
