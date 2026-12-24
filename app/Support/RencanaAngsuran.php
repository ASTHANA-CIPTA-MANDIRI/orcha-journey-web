<?php

namespace App\Support;

use App\Models\OpenTrip\Angsuran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aturan angsuran: berapa kali boleh, berapa nominalnya, dan kapan jatuh
 * temponya.
 *
 * BERAPA KALI DITENTUKAN SISTEM, bukan diketik siapa pun — admin hanya memilih
 * dari yang diizinkan. Nominal bebas pernah dipertimbangkan dan ditolak:
 * pelanggan yang membayar Rp 10.000 tiga kali merasa sudah mencicil, padahal
 * pada H-5 ia masih harus melunasi hampir seluruhnya. Yang dipindahkan bukan
 * bebannya, melainkan waktu kejutannya.
 *
 * Dua hal membatasi, dan YANG LEBIH KECIL yang berlaku:
 *
 *   HARGA — tangga di config. Pesanan kecil tidak bisa diangsur sama sekali;
 *   memecah Rp 1,5 juta jadi tiga kali menambah dua kali pekerjaan menagih
 *   tanpa meringankan siapa pun.
 *
 *   KALENDER — tenggat pelunasan TIDAK ikut mundur. Biaya operasional sudah
 *   keluar sebelum berangkat, jadi rencananya harus habis sebelum H-5. Ini
 *   batasan yang paling mudah terlupa, dan akibat melupakannya bukan
 *   pelanggan tertolong melainkan jadwal yang gagal sejak hari pertama.
 */
class RencanaAngsuran
{
    /**
     * Terbitkan rencana angsuran untuk sebuah pesanan.
     *
     * SATU-SATUNYA tempat rencana dibuat — dipakai admin lewat
     * AngsuranController maupun pelanggan lewat halaman bayar. Sebelumnya
     * aturannya hidup di dalam controller, dan menambah satu jalan masuk
     * berarti menyalin aturan yang sama ke tempat kedua: cukup satu dari
     * keduanya lupa diperbarui untuk menerbitkan jadwal yang tidak sah.
     *
     * Memulangkan null bila jumlah terminnya tidak diizinkan. Diperiksa DI
     * SINI, bukan hanya di layar: batas terminnya bergantung pada tanggal
     * berangkat, dan tanggal itu bisa berubah antara layar dibuka dan tombol
     * ditekan.
     */
    public static function terbitkan(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        int $jumlahTermin,
        ?string $dibuatOleh = null,
        ?string $catatan = null,
    ): ?Angsuran {
        $jadwal = self::susun($pesanan, $jumlahTermin);

        if ($jadwal === []) {
            return null;
        }

        /*
         | Totalnya dari TagihanPesanan, bukan dari $pesanan->omzet.
         |
         | PenyewaanKendaraan tidak punya atribut omzet sama sekali — ia
         | memulangkan null, dan kolom tbl_angsuran.total NOT NULL menolaknya
         | dengan galat basis data, bukan dengan kalimat. Tidak ada yang merah
         | sebelum ini karena tidak satu pun rencana angsuran sewa pernah
         | terbit; jalurnya memang belum ada.
         |
         | TagihanPesanan::total() sudah tahu bedanya: omzet untuk
         | pendaftaran, total_tagihan (termasuk denda) untuk sewa. Dan itu
         | angka yang SAMA dengan yang dipakai maksMenurutHarga() memutuskan
         | boleh atau tidak — dua angka berbeda di satu rencana adalah
         | rencana yang tidak bisa dijelaskan kepada siapa pun.
         */
        $total = (int) (TagihanPesanan::untuk($pesanan)['total'] ?? 0);

        return DB::transaction(function () use ($pesanan, $jadwal, $dibuatOleh, $catatan, $total) {
            // Satu pesanan hanya boleh punya satu rencana aktif. Yang lama
            // ditandai dibatalkan, TIDAK dihapus: saat ada sengketa, yang perlu
            // dijawab adalah "dulu dijanjikan apa".
            Angsuran::aktif()->where('kode', $pesanan->kode)
                ->update(['dibatalkan_pada' => now()]);

            $rencana = Angsuran::create([
                'kode' => $pesanan->kode,
                'jumlah_termin' => count($jadwal),
                'total' => $total,
                'dibuat_oleh' => $dibuatOleh,
                'catatan' => $catatan,
            ]);

            foreach ($jadwal as $baris) {
                $rencana->termin()->create([
                    'urutan' => $baris['urutan'],
                    'nominal' => $baris['nominal'],
                    'jatuh_tempo' => $baris['jatuh_tempo'],
                ]);
            }

            return $rencana;
        });
    }

    /**
     * Berapa kali pesanan ini boleh diangsur. 1 berarti tidak boleh.
     *
     * Termin pertama selalu terhitung: rencana "3x" berarti uang muka plus dua
     * angsuran, bukan uang muka plus tiga.
     */
    public static function maksTermin(PendaftaranOpenTrip|PenyewaanKendaraan|null $pesanan): int
    {
        $tagihan = TagihanPesanan::untuk($pesanan);

        if ($pesanan === null || $tagihan === [] || $tagihan['lunas']) {
            return 1;
        }

        return min(
            self::maksMenurutHarga($tagihan['total'], $pesanan),
            self::maksMenurutKalender($pesanan),
        );
    }

    /**
     * Tangga harga yang berlaku untuk pesanan ini.
     *
     * Sewa punya tangganya sendiri sejak 22 Des 2026 — lewat sejuta boleh
     * sampai lima kali, sementara trip berhenti di tiga. SATU pintu untuk
     * keduanya, karena pembacanya dua: penghitung maks termin di bawah, dan
     * perakit kalimat penolakan di AngsuranController yang menyebutkan
     * ambangnya. Pembaca yang memilih kunci config sendiri-sendiri adalah
     * dua tempat yang bisa menyebut ambang berbeda untuk satu pesanan.
     *
     * Jatuh kembali ke tangga trip kalau kunci sewanya kosong: config yang
     * belum diperbarui di satu lingkungan tidak boleh berarti "tidak ada
     * pesanan yang bisa diangsur sama sekali".
     *
     * @return array<int, array{min_total: int|string, maks_termin: int|string}>
     */
    public static function tangga(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): array
    {
        $tangga = $pesanan instanceof PenyewaanKendaraan
            ? (array) config('orcha.pembayaran.angsuran.tangga_sewa', [])
            : [];

        return $tangga !== []
            ? $tangga
            : (array) config('orcha.pembayaran.angsuran.tangga', []);
    }

    /**
     * Paling SEDIKIT berapa termin yang boleh diterbitkan untuk pesanan ini.
     *
     * Termin menghitung uang muka sebagai yang pertama, jadi angka ini selalu
     * satu lebih besar daripada jumlah cicilan terkecil. Keduanya berhenti di
     * 3 (uang muka + 2 cicilan) — sewa sejak 22 Des 2026, trip menyusul 24
     * Des 2026: satu cicilan saja sudah punya bentuknya sendiri yang lebih
     * sederhana — DP lalu Pelunasan — dan bentuk itu tidak menyeret jadwal
     * serta pengingat yang harus diurus.
     *
     * DUA KUNCI, bukan satu, walaupun nilainya kini sama. Yang membatasi
     * kedua jenis pesanan dihitung dari tanggal yang berbeda — trip H-5
     * sebelum berangkat, sewa hari unit diserahkan — jadi menyatukannya
     * berarti menaikkan salah satunya kelak diam-diam menaikkan yang lain.
     * Dan selama nilainya sama, cabang yang keliru TIDAK terlihat dari
     * nilainya; ujinya menggeser kunci trip di tempat untuk membuktikannya.
     *
     * Tidak pernah di bawah 2: satu termin bukan angsuran, itu pembayaran
     * biasa. Itu juga yang dipakai kalau kuncinya hilang dari config —
     * kemunduran yang melonggarkan lebih mudah ketahuan daripada yang
     * mengetatkan, karena yang kedua cuma membuat pilihan tidak muncul.
     */
    public static function minTermin(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        $kunci = $pesanan instanceof PenyewaanKendaraan
            ? 'orcha.pembayaran.angsuran.min_termin_sewa'
            : 'orcha.pembayaran.angsuran.min_termin';

        return max(2, (int) config($kunci, 2));
    }

    /** Ambang terkecil yang membuat pesanan ini boleh diangsur sama sekali. */
    public static function ambangHarga(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        $ambang = collect(self::tangga($pesanan))->min('min_total');

        return (int) ($ambang ?? 0);
    }

    /** Tangga harga; ambang pertama yang terpenuhi yang berlaku. */
    private static function maksMenurutHarga(int $total, PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        foreach (self::tangga($pesanan) as $jenjang) {
            if ($total >= (int) $jenjang['min_total']) {
                return (int) $jenjang['maks_termin'];
            }
        }

        return 1;
    }

    /**
     * Berapa termin yang MUAT sampai tenggat pelunasan.
     *
     * Termin pertama jatuh tempo besok — pelanggan yang meminta keringanan
     * tetap harus menahan kursinya. Sisanya berjarak minimal jarak_hari, dan
     * yang terakhir mendarat tepat di tenggat. Jadi untuk n termin dibutuhkan
     * (n-1) jarak.
     */
    private static function maksMenurutKalender(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        $tenggat = self::tenggat($pesanan);

        if (! $tenggat) {
            return 1;
        }

        $jarak = self::jarakHari($pesanan);
        $tersedia = self::mulai()->diffInDays($tenggat, false);

        if ($tersedia < 0) {
            return 1;
        }

        return intdiv((int) $tersedia, $jarak) + 1;
    }

    /**
     * Jadwal yang akan terbit bila rencana ini dibuat — belum disimpan.
     *
     * Dipakai layar admin untuk memperlihatkan angkanya SEBELUM disepakati.
     * Menjanjikan "3x angsuran" tanpa menyebut nominalnya adalah janji yang
     * tidak bisa dinilai pelanggan.
     *
     * @return array<int, array{urutan: int, nominal: int, jatuh_tempo: Carbon, label: string}>
     */
    public static function susun(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan, int $jumlahTermin): array
    {
        $tagihan = TagihanPesanan::untuk($pesanan);
        $maks = self::maksTermin($pesanan);

        /*
         | Lantainya DITANYAKAN untuk pesanan ini, bukan tetap 2.
         |
         | Sewa berhenti di 3 (uang muka + 2 cicilan). Dulu angka 2 ditulis
         | di sini apa adanya, dan selama begitu permintaan "uang muka + 1
         | cicilan" tetap diterbitkan jadwalnya walaupun layar tidak pernah
         | menawarkannya — muatan bisa dikirim tanpa melewati layar mana pun.
         */
        if ($tagihan === [] || $jumlahTermin < self::minTermin($pesanan) || $jumlahTermin > $maks) {
            return [];
        }

        $mulai = self::mulai();
        $tenggat = self::tenggat($pesanan);

        /*
         | Termin pertama sebesar UANG MUKA, bukan sepertiga rata.
         |
         | Kursi ditahan setelah uang muka masuk (orcha.pembayaran.dp_lepas_jam).
         | Termin pertama yang lebih kecil berarti kursi tertahan berhari-hari
         | oleh pembayaran seuprit — persis hal yang membuat nominal bebas
         | ditolak, cuma pindah tempat.
         */
        $jadwal = [[
            'urutan' => 1,
            'nominal' => $tagihan['dp'],
            'jatuh_tempo' => $mulai,
            'label' => 'Uang muka '.$tagihan['dp_persen'].'%',
        ]];

        $sisa = $tagihan['total'] - $tagihan['dp'];
        $banyak = $jumlahTermin - 1;

        // Dibulatkan ke ribuan supaya angkanya enak dibaca dan diketik; sisa
        // pembulatannya diserap termin terakhir, jadi jumlahnya selalu pas.
        $per = (int) (floor($sisa / $banyak / 1000) * 1000);

        // Jaraknya dibagi rata antara termin pertama dan tenggat, jadi yang
        // terakhir mendarat TEPAT di tenggat pelunasan.
        $rentang = $mulai->diffInDays($tenggat, false);

        for ($i = 1; $i <= $banyak; $i++) {
            $terakhir = $i === $banyak;

            $jadwal[] = [
                'urutan' => $i + 1,
                'nominal' => $terakhir ? $sisa - ($per * ($banyak - 1)) : $per,
                'jatuh_tempo' => $mulai->copy()->addDays((int) round($rentang * $i / $banyak)),
                'label' => 'Angsuran ke-'.$i,
            ];
        }

        return $jadwal;
    }

    /**
     * Posisi tiap termin terhadap uang yang sudah masuk.
     *
     * Status DITURUNKAN, bukan disimpan: termin ke-n lunas bila total
     * pembayaran sudah menutup jumlah termin 1..n. Tidak ada alokasi, tidak
     * ada kasus khusus untuk yang membayar lebih, kurang, atau dua termin
     * sekaligus — dan karena itu mustahil desinkron dengan tagihan.
     *
     * @return array<int, array{urutan: int, nominal: int, jatuh_tempo: Carbon, kurang: int, status: string}>
     */
    public static function posisi(?Angsuran $rencana): array
    {
        if (! $rencana) {
            return [];
        }

        $sudah = (int) (TagihanPesanan::untuk($rencana->pesanan(), hanyaDiterima: true)['sudah'] ?? 0);

        $kumulatif = 0;
        $hasil = [];

        foreach ($rencana->termin as $termin) {
            $kumulatif += $termin->nominal;
            $kurang = max(0, $kumulatif - $sudah);

            $hasil[] = [
                'urutan' => $termin->urutan,
                'nominal' => $termin->nominal,
                'jatuh_tempo' => $termin->jatuh_tempo,
                'kurang' => $kurang,
                'status' => match (true) {
                    $kurang === 0 => 'lunas',
                    $termin->jatuh_tempo->isPast() => 'telat',
                    default => 'menunggu',
                },
            ];
        }

        return $hasil;
    }

    /**
     * Nama termin sebagaimana dibaca pelanggan.
     *
     * Termin pertama SELALU uang muka — bukan "Angsuran ke-1". Rencana 3x
     * berarti uang muka plus dua angsuran, dan menyebut yang pertama sebagai
     * angsuran membuat pelanggan mengira ada empat pembayaran.
     *
     * Satu tempat, dipakai halaman pembayaran maupun surat tanda terima.
     * Sebelumnya kalimatnya dirakit ulang di tiap layar, dan penamaan yang
     * dirakit dua kali akan berbeda suatu saat — pelanggan lalu membaca
     * "Angsuran ke-1" di email untuk baris yang di layar bernama "Uang muka".
     */
    public static function labelTermin(int $urutan): string
    {
        return $urutan === 1 ? 'Uang muka' : 'Angsuran ke-'.($urutan - 1);
    }

    /**
     * Fakta angsuran yang perlu diketahui pelanggan, siap dirangkai jadi
     * kalimat.
     *
     * Mengembalikan FAKTA, bukan kalimat jadi, karena tempat yang memakainya
     * berbeda mediumnya: surat tanda terima menulis teks biasa, sedangkan
     * berkas pendaftaran menulis HTML bertebal. Yang tidak boleh berbeda
     * angkanya — dan angka yang dihitung di dua tempat akan berbeda suatu
     * hari.
     *
     * null berarti pesanan ini tidak berangsur, atau seluruh terminnya sudah
     * tertutup. Pemanggil lalu memakai kalimat pelunasan biasa.
     *
     * @return array{lunas:int, jumlah:int, label:string, kurang:int, kurang_teks:string, jatuh_tempo_teks:string, telat:bool}|null
     */
    public static function ringkasUntukPelanggan(?string $kode): ?array
    {
        $rencana = Angsuran::aktifUntuk($kode);

        if (! $rencana) {
            return null;
        }

        $posisi = self::posisi($rencana);
        $berikutnya = collect($posisi)->firstWhere('status', '!=', 'lunas');

        if (! $berikutnya) {
            return null;
        }

        return [
            'lunas' => collect($posisi)->where('status', 'lunas')->count(),
            'jumlah' => count($posisi),
            'label' => self::labelTermin((int) $berikutnya['urutan']),
            'kurang' => (int) $berikutnya['kurang'],
            'kurang_teks' => RincianBiaya::rupiah((int) $berikutnya['kurang']),
            'jatuh_tempo_teks' => $berikutnya['jatuh_tempo']->locale(app()->getLocale())->translatedFormat('j F Y'),
            'telat' => $berikutnya['status'] === 'telat',
        ];
    }

    /** Termin terdekat yang belum tertutup pembayaran. */
    public static function terminBerikutnya(?Angsuran $rencana): ?array
    {
        foreach (self::posisi($rencana) as $termin) {
            if ($termin['status'] !== 'lunas') {
                return $termin;
            }
        }

        return null;
    }

    /**
     * Batas akhir pelunasan.
     *
     * DUA ATURAN, bukan satu, dan bedanya sudah tertulis di config sejak
     * lama: trip dilunasi H-5 sebelum berangkat
     * (orcha.pembayaran.pelunasan_hari_sebelum), sewa dilunasi SAAT UNIT
     * DISERAHKAN (orcha.pembayaran.pelunasan_sewa_kendaraan).
     *
     * Sebelum 22 Des 2026 keduanya memakai H-5. Tidak ada yang merah karena
     * tidak ada satu pun rencana angsuran sewa yang pernah terbit — jalurnya
     * memang belum ada. Begitu jalurnya dibuka, lima hari itu langsung
     * berarti: masa sewa paling sering dipesan beberapa minggu di muka, dan
     * lima hari yang dipotong tanpa dasar adalah lima hari yang menentukan
     * satu termin muat atau tidak.
     */
    /**
     * Tenggat dan sisa harinya, untuk DIJELASKAN kepada admin.
     *
     * Pesan penolakan dulu cuma menyebut aturannya ("butuh jarak minimal 7
     * hari") tanpa satu pun angka yang bisa dicocokkan admin. Di layar sewa
     * yang tertulis "ditunggu kembali", dan tenggat pelunasan sewa bukan
     * tanggal itu melainkan tanggal MULAInya — jadi yang membacanya tidak
     * punya cara memeriksa kebenarannya, dan mulai mencari pilihan cicilan
     * yang disangkanya hilang. Dilaporkan pemilik proyek 22 Des 2026:
     * "untuk termin nya di mana?".
     *
     * Null kalau tenggatnya tidak diketahui — trip tanpa tanggal berangkat.
     * Hari bisa negatif: tenggatnya sudah lewat.
     *
     * @return array{tenggat: Carbon, hari: int}|null
     */
    public static function ruangKalender(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): ?array
    {
        $tenggat = self::tenggat($pesanan);

        if (! $tenggat) {
            return null;
        }

        return [
            'tenggat' => $tenggat,
            'hari' => (int) self::mulai()->diffInDays($tenggat, false),
        ];
    }

    private static function tenggat(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): ?Carbon
    {
        if ($pesanan instanceof PenyewaanKendaraan) {
            return $pesanan->tanggal_mulai?->copy()->startOfDay();
        }

        $mulai = $pesanan->tanggal_berangkat;

        if (! $mulai) {
            return null;
        }

        return $mulai->copy()->startOfDay()
            ->subDays((int) config('orcha.pembayaran.pelunasan_hari_sebelum', 5));
    }

    /** Jatuh tempo termin pertama: besok, sesuai batas uang muka. */
    /**
     * Jarak minimal antar termin untuk pesanan ini, dalam hari.
     *
     * Sewa berjarak lebih rapat daripada trip, dan alasannya ada di config.
     * Publik karena pesan penolakan di AngsuranController menyebut angkanya —
     * dan angka yang disebut WAJIB angka yang sama dengan yang menolak.
     * Sebelum ini pesannya membaca config langsung, jadi sewa yang ditolak
     * karena jaraknya tujuh hari tetap berbunyi "minimal 14 hari": admin
     * menunda pesanan seminggu lebih lama daripada perlu.
     */
    public static function jarakHari(PendaftaranOpenTrip|PenyewaanKendaraan $pesanan): int
    {
        $kunci = $pesanan instanceof PenyewaanKendaraan
            ? 'orcha.pembayaran.angsuran.jarak_hari_sewa'
            : 'orcha.pembayaran.angsuran.jarak_hari';

        return max(1, (int) config($kunci, 14));
    }

    private static function mulai(): Carbon
    {
        return now()->startOfDay()
            ->addDays((int) ceil(config('orcha.pembayaran.dp_batas_jam', 24) / 24));
    }
}
