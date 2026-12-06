<?php

namespace App\Support\Rab;

use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Support\RincianBiaya;
use Illuminate\Support\Collection;

/**
 * Seluruh hitungan RAB, di satu tempat.
 *
 * Layar lemon, PDF penawaran, PDF internal, dan "Jadikan Pendaftaran" semuanya
 * membaca dari sini. Hitungan yang diulang di dua tempat akan berbeda suatu
 * hari — dan pada RAB, "berbeda" berarti pelanggan menerima penawaran dengan
 * angka yang tidak sama dengan yang dicatat kantor.
 */
class HitungRab
{
    /**
     * Pengali sebuah satuan untuk RAB ini.
     *
     * unit_hari dan kamar_malam menghitung JUMLAH UNIT dari kapasitasnya:
     * 17 peserta di Hiace berkapasitas 14 butuh dua unit, bukan 1,2. Membulatkan
     * ke bawah berarti tiga orang tidak punya kursi; membulatkan ke atas memang
     * kenyataannya — unit kedua disewa utuh walau setengah kosong.
     */
    /**
     | Satuan yang DIKALI durasi, jadi kotak malam/harinya berarti.
     |
     | Satu daftar untuk tiga pembaca: faktor(), ringkasan baris, dan
     | validasi di RabController. Daftar kedua di salah satunya akan
     | berselisih begitu satuan baru ditambahkan, dan yang kalah selalu
     | validasinya — sama seperti satuan_berkapasitas dulu.
     |
     | 'unit' TIDAK di sini: tiket masuk kendaraan dibayar sekali di gerbang.
     */
    public const SATUAN_BERDURASI = ['orang_hari', 'hari', 'unit_hari', 'kamar_malam'];

    public static function faktor(
        string $satuan,
        ?int $kapasitas,
        Rab $rab,
        ?int $unitManual = null,
        ?int $malamManual = null,
    ): int {
        $peserta = max(1, (int) $rab->jumlah_peserta);
        $hari = max(1, (int) $rab->jumlah_hari);
        $malam = max(0, (int) $rab->jumlah_malam);

        /*
         | Durasi yang DITENTUKAN admin mengalahkan panjang perjalanan.
         |
         | Memakai jumlah_malam untuk tiap baris benar selama satu akomodasi
         | menutup seluruh perjalanan. Begitu rombongannya pindah menginap,
         | Homestay 1 malam dan Sans Hotel 2 malam KEDUANYA tertagih 3 malam
         | — enam malam dibayar untuk tiga malam menginap.
         |
         | Nol dibiarkan sebagai nol dan bukan dinaikkan jadi satu: "0 malam"
         | adalah jawaban yang sah untuk baris yang batal dipakai tetapi
         | sengaja ditahan di penawaran sebagai catatan. Keduanya diperlakukan
         | sama — kalau hari dinaikkan ke 1 sementara malam dibiarkan 0, "0"
         | yang sama berarti gratis di kartu hotel dan sehari penuh di kartu
         | armada.
         |
         | NULL berarti "ikut perjalanan", jadi baris lama tidak berubah.
         */
        if ($malamManual !== null) {
            $malam = max(0, $malamManual);
            $hari = max(0, $malamManual);
        }

        /*
         | Jumlah unit yang DITENTUKAN admin mengalahkan penurunan otomatis.
         |
         | ceil(peserta ÷ kapasitas) benar selama seluruh rombongan memakai
         | satu jenis unit. Begitu pelanggan minta campuran — dua kamar Family
         | dan tiga kamar Standard di hotel yang sama — setiap baris
         | menginapkan SELURUH rombongan, dan tagihannya berlipat.
         |
         | NULL berarti "hitung seperti biasa", jadi baris yang sudah ada
         | tidak berubah sedikit pun.
         */
        $unit = $unitManual !== null && $unitManual > 0
            ? $unitManual
            : ($kapasitas && $kapasitas > 0 ? (int) ceil($peserta / $kapasitas) : 1);

        return match ($satuan) {
            'orang' => $peserta,
            'orang_hari' => $peserta * $hari,
            'rombongan' => 1,
            'hari' => $hari,
            // Sekali per unit: tiket masuk kendaraan dibayar di gerbang,
            // bukan tiap hari.
            'unit' => $unit,
            'unit_hari' => $unit * $hari,
            'kamar_malam' => $unit * $malam,
            default => 0,
        };
    }

    /**
     * Keterangan pengali dalam kalimat: "Rp 850.000 × 2 unit × 3 hari".
     *
     * Admin yang membaca subtotal Rp 5.100.000 untuk satu baris sewa bus perlu
     * tahu dari mana angka itu datang tanpa membuka kalkulator. Angka tanpa
     * asal-usul adalah angka yang tidak dipercaya — lalu dihitung ulang di
     * kertas, dan kertasnya yang dipakai.
     */
    public static function penjelasan(RabBiaya $b, Rab $rab): string
    {
        $peserta = max(1, (int) $rab->jumlah_peserta);
        $hari = max(1, (int) $rab->jumlah_hari);
        $malam = max(0, (int) $rab->jumlah_malam);

        /*
         | Kalimatnya harus memakai angka yang BENAR-BENAR dikalikan.
         |
         | "Rp 450.000 × 4 kamar × 3 malam" di bawah subtotal yang dihitung
         | dari 2 malam adalah penjelasan yang membantah angkanya sendiri —
         | dan yang dipercaya orang adalah kalimatnya, lalu subtotalnya
         | dikira salah hitung.
         */
        if ($b->malam_manual !== null) {
            $malam = max(0, (int) $b->malam_manual);
            $hari = max(0, (int) $b->malam_manual);
        }

        $unit = self::faktor('unit', $b->kapasitas, $rab, $b->unit_manual);

        $bagian = [RincianBiaya::rupiah($b->harga_satuan)];

        if ($b->jumlah > 1) {
            $bagian[] = $b->jumlah.'×';
        }

        $bagian = array_merge($bagian, match ($b->satuan) {
            'orang' => [$peserta.' orang'],
            'orang_hari' => [$peserta.' orang', $hari.' hari'],
            'rombongan' => [],
            'hari' => [$hari.' hari'],
            'unit' => [$unit.' unit'],
            'unit_hari' => [$unit.' unit', $hari.' hari'],
            'kamar_malam' => [$unit.' kamar', $malam.' malam'],
            default => [],
        });

        return implode(' × ', $bagian);
    }

    /**
     * Baris biaya yang memang bagian dari RENCANA.
     *
     * Pengeluaran tak terduga (di_luar_rab) tinggal di tabel biaya yang sama
     * supaya ikut memakai perkakas rekap yang sudah ada — tagihan, PIC,
     * pembayaran, bukti. Tetapi ia BUKAN rencana: ia muncul sesudah trip
     * jalan, dan penawaran yang sudah disetujui pelanggan tidak boleh
     * berubah karenanya.
     *
     * Harga satuannya selalu nol, jadi sekalipun ada tempat yang lupa
     * memanggil penolong ini tidak ada satu rupiah pun yang bergeser. Yang
     * dijaga di sini bukan angkanya, melainkan DAFTARNYA: tanpa saringan ini
     * "Ban bocor" ikut berdiri di tabel biaya RAB, ikut masuk PDF internal,
     * dan ikut dituduh peringatan "harga masih Rp 0".
     *
     * @return Collection<int, RabBiaya>
     */
    private static function biayaRencana(Rab $rab)
    {
        return $rab->biaya->where('di_luar_rab', false);
    }

    /**
     * Modal pada jumlah peserta tertentu — BUKAN modal dibagi rata.
     *
     * Biaya tetapnya sendiri ikut berubah saat jumlahnya berubah: peserta
     * ke-9 memaksa kamar ketiga, peserta ke-15 memaksa armada kedua. Membagi
     * modal secara lurus menyembunyikan tangga itu, dan tangga itulah yang
     * membuat satu peserta tambahan kadang justru menambah rugi.
     *
     * @return array{variabel:int, tetap:int, total:int}
     */
    public static function modalPada(Rab $rab, int $peserta): array
    {
        $bayangan = clone $rab;
        $bayangan->jumlah_peserta = max(1, $peserta);

        $variabel = 0;
        $tetap = 0;

        foreach (self::biayaRencana($rab) as $b) {
            $sub = self::subtotal($b, $bayangan);

            if (self::variabel($b->satuan)) {
                $variabel += $sub;
            } else {
                $tetap += $sub;
            }
        }

        return ['variabel' => $variabel, 'tetap' => $tetap, 'total' => $variabel + $tetap];
    }

    /**
     * Untung-rugi pada tiap jumlah peserta, dengan harga jual yang sudah
     * diumumkan.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function simulasi(Rab $rab, int $harga, int $sampai): array
    {
        $hasil = [];

        for ($pax = 1; $pax <= max(1, $sampai); $pax++) {
            $modal = self::modalPada($rab, $pax);
            $masuk = $harga * $pax;

            $hasil[] = [
                'peserta' => $pax,
                'modal' => $modal['total'],
                'modal_tetap' => $modal['tetap'],
                'pemasukan' => $masuk,
                'laba' => $masuk - $modal['total'],
                'modal_teks' => RincianBiaya::rupiah($modal['total']),
                'pemasukan_teks' => RincianBiaya::rupiah($masuk),
                'laba_teks' => RincianBiaya::rupiah($masuk - $modal['total']),
            ];
        }

        return $hasil;
    }

    /**
     * Jumlah peserta terkecil yang sudah tidak rugi, DICARI — bukan dibagi.
     *
     * Biaya tetap ÷ sumbangan per kepala memberi angka yang salah justru di
     * sekitar tangga kamar dan armada: pada contoh tiga hari Banyuwangi ia
     * menjawab 13, padahal pada 12 peserta trip sudah untung.
     *
     * @param  array<int, array<string, mixed>>  $simulasi
     */
    public static function impas(array $simulasi): ?int
    {
        foreach ($simulasi as $baris) {
            if ($baris['laba'] >= 0) {
                return (int) $baris['peserta'];
            }
        }

        return null;
    }

    /**
     * Sebelum & sesudah kesepakatan, berdampingan.
     *
     * Yang ditanyakan saat menyetujui tawaran bukan "turun berapa", melainkan
     * "sesudah turun, kita masih untung berapa, dan apakah masih sehat".
     * Selisih harganya sendiri adalah angka yang paling tidak berguna di
     * antara semuanya: Rp 500 per orang terdengar kecil, dan bisa berarti
     * separuh untung yang dilepas.
     *
     * @param  array<string, mixed>  $sebelum
     * @param  array<string, mixed>  $sesudah
     * @return array<string, mixed>
     */
    private static function bandingkanNego(Rab $rab, array $sebelum, array $sesudah, int $hargaBatas, bool $aktif): array
    {
        $rp = fn ($n) => RincianBiaya::rupiah((int) $n);
        $beriTeks = function (array $sisi) use ($rp): array {
            foreach (['harga_per_orang', 'harga_total', 'untung', 'untung_per_orang', 'sumbangan_per_orang'] as $k) {
                $sisi[$k.'_teks'] = $rp($sisi[$k]);
            }

            return $sisi;
        };

        $untungSebelum = (int) $sebelum['untung'];
        $untungSesudah = (int) $sesudah['untung'];
        $lepas = $untungSebelum - $untungSesudah;

        return [
            'aktif' => $aktif,
            'alasan' => $rab->alasan_nego,
            'sebelum' => $beriTeks($sebelum),
            'sesudah' => $beriTeks($sesudah),
            'selisih' => [
                'harga_per_orang' => (int) $sesudah['harga_per_orang'] - (int) $sebelum['harga_per_orang'],
                'harga_total' => (int) $sesudah['harga_total'] - (int) $sebelum['harga_total'],
                'untung' => -$lepas,
                'untung_per_orang' => (int) $sesudah['untung_per_orang'] - (int) $sebelum['untung_per_orang'],
                // Berapa POIN persen margin yang bergeser, bukan persen dari persen.
                'poin_persen' => $sebelum['persen_untung'] !== null && $sesudah['persen_untung'] !== null
                    ? round($sesudah['persen_untung'] - $sebelum['persen_untung'], 1)
                    : null,
                /*
                 | Bagian untung yang dilepas — angka yang paling sering
                 | mengejutkan. Potongan 8% dari harga bisa berarti 45% untung
                 | yang hilang, karena yang dipotong adalah selisihnya, bukan
                 | harganya. Tidak punya arti bila untung semula nol atau
                 | minus, jadi tidak dipaksakan jadi angka.
                 */
                'bagian_untung_dilepas' => $untungSebelum > 0 ? round($lepas / $untungSebelum * 100, 1) : null,
                /*
                 | null bila salah satu sisinya tidak punya titik impas di
                 | dalam rentang simulasi. (int) null adalah nol, dan nol di
                 | sini terbaca "tidak bergeser" — persis kebalikan dari
                 | kenyataannya, karena yang terjadi justru impasnya terlempar
                 | ke luar jangkauan.
                 */
                'bep_bergeser' => $sebelum['bep_peserta'] !== null && $sesudah['bep_peserta'] !== null
                    ? (int) $sesudah['bep_peserta'] - (int) $sebelum['bep_peserta']
                    : null,
            ],
            'batas' => [
                'harga' => $hargaBatas,
                // Sisa jarak ke harga yang sudah rugi. Negatif berarti terlewat.
                'jarak' => (int) $sesudah['harga_per_orang'] - $hargaBatas,
                'jarak_teks' => $rp((int) $sesudah['harga_per_orang'] - $hargaBatas),
                'harga_teks' => $rp($hargaBatas),
            ],
        ];
    }

    /**
     * Baris kamar yang jumlahnya masih diturunkan dari peserta, padahal ada
     * lebih dari satu tipe.
     *
     * Satu tipe kamar saja TIDAK dilaporkan: di sana penurunan otomatis
     * memang benar, dan penanda yang menyala di tempat yang tidak mungkin
     * salah akan membuat orang berhenti membacanya.
     *
     * @param  Collection<int, array<string, mixed>>  $baris
     * @return array<int, string>
     */
    private static function kamarBelumDipilah($baris): array
    {
        $kamar = $baris->filter(fn ($b) => $b['satuan'] === 'kamar_malam');

        if ($kamar->count() < 2) {
            return [];
        }

        return $kamar->filter(fn ($b) => ($b['unit_manual'] ?? null) === null)
            ->pluck('nama')->values()->all();
    }

    /**
     * Cukup tidaknya kamar yang dipesan untuk seluruh rombongan.
     *
     * Dihitung HANYA dari baris ber-satuan kamar yang jumlah kamarnya diisi
     * sendiri. RAB yang membiarkan sistem menurunkannya dari peserta tidak
     * pernah kekurangan, jadi penandanya tidak boleh menyala di sana dan
     * membuat orang berhenti membacanya.
     *
     * @param  Collection<int, array<string, mixed>>  $baris
     * @return array{manual: bool, muat: int, peserta: int, kurang: int}|null
     */
    private static function dayaTampung(Rab $rab, $baris): ?array
    {
        $kamar = $baris->filter(fn ($b) => $b['satuan'] === 'kamar_malam'
            && ($b['unit_manual'] ?? null) !== null);

        if ($kamar->isEmpty()) {
            return null;
        }

        $peserta = max(1, (int) $rab->jumlah_peserta);
        $muat = (int) $kamar->sum(fn ($b) => (int) $b['unit_manual'] * max(1, (int) ($b['kapasitas'] ?: 1)));

        return [
            'manual' => true,
            'muat' => $muat,
            'peserta' => $peserta,
            'kurang' => max(0, $peserta - $muat),
        ];
    }

    public static function subtotal(RabBiaya $b, Rab $rab): int
    {
        return (int) $b->harga_satuan * max(1, (int) $b->jumlah)
            * self::faktor($b->satuan, $b->kapasitas, $rab, $b->unit_manual, $b->malam_manual);
    }

    public static function variabel(string $satuan): bool
    {
        return (bool) config("orcha.rab.satuan.{$satuan}.variabel", false);
    }

    /**
     * Margin yang DIMINTA admin, sebelum pembulatan harga.
     *
     * Tiga cara, karena tiga cara itu memang dipakai orang menawar:
     *   persen    — "untung 20% dari modal"
     *   per_orang — "tambah Rp 150.000 per kepala"
     *   total     — "saya mau bersih Rp 3 juta dari rombongan ini"
     */
    public static function margin(Rab $rab, int $modal, ?int $peserta = null): int
    {
        $nilai = max(0, (int) $rab->margin_nilai);

        return match ($rab->margin_jenis) {
            'persen' => (int) round($modal * $nilai / 100),
            /*
             | Margin yang diminta disisakan DI DALAM harga jual, bukan
             | ditambahkan di atas modal: harga = modal / (1 - p), jadi
             | marginnya = modal × p / (100 - p).
             |
             | Pembaginya dijaga minimal 1 supaya 100% tidak meledak di
             | tempat yang jauh dari sebabnya; nilai segitu sudah ditolak
             | validasi, dan harga jual yang marginnya 100% berarti modalnya
             | nol.
             */
            'persen_harga' => (int) round($modal * $nilai / max(1, 100 - $nilai)),
            // Per kepala dihitung atas jumlah yang sama dengan pembagi
            // harganya; kalau tidak, "tambah Rp 150.000 per kepala" pada open
            // trip menghasilkan tambahan yang bukan Rp 150.000 per kepala.
            'per_orang' => $nilai * max(1, $peserta ?? (int) $rab->jumlah_peserta),
            'total' => $nilai,
            default => 0,
        };
    }

    /**
     * Ringkasan lengkap sebuah RAB.
     *
     * @return array<string, mixed>
     */
    /**
     * Satuan yang dikali lamanya perjalanan — jadi ia memang menempati
     * SELURUH hari, bukan satu hari tertentu.
     */
    private const SATUAN_SEPANJANG_TRIP = ['unit_hari', 'kamar_malam', 'hari', 'orang_hari'];

    /**
     * Hari ke berapa tiap baris biaya terpakai, diturunkan dari jadwal.
     *
     * Dicocokkan lewat DUA jalur, karena biaya sampai ke RAB lewat dua
     * pintu: tiket yang ditarik dari kunjungan (cocok lewat destinasi
     * masternya), dan biaya yang dipilih dari hasil cari lalu ikut
     * ditambahkan sebagai kegiatan (cocok lewat namanya).
     *
     * Nama dicocokkan apa adanya sesudah dirapikan spasi & hurufnya — bukan
     * pencarian longgar. "Makan siang" yang cocok dengan "Makan siang di
     * Bromo" akan menempelkan hari yang salah, dan hari yang salah lebih
     * buruk daripada hari yang kosong.
     *
     * @return array<int, array<int, int>> id baris biaya → daftar hari
     */
    private static function hariPerBiaya(Rab $rab): array
    {
        $rapi = fn (?string $t) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $t)));

        $perDestinasi = [];
        $perNama = [];

        foreach ($rab->itinerary as $k) {
            $hari = (int) $k->hari_ke;

            if (trim((string) $k->destinasi) !== '') {
                $perDestinasi[$rapi($k->destinasi)][] = $hari;
            }

            $perNama[$rapi($k->nama)][] = $hari;
        }

        $hasil = [];

        foreach (self::biayaRencana($rab) as $b) {
            /*
             | Tiket terusan dipakai di SEMUA hari destinasinya.
             |
             | Yang dibaca dulu cuma destinasi utamanya, jadi tiket Dieng
             | berpil "Hari 1" padahal Kawah Sikidang dikunjungi hari 2 dengan
             | tiket yang sama — dan yang membacanya di lapangan mengira hari
             | kedua belum ada tiketnya.
             */
            /*
             | Nama destinasinya dicocokkan ke DUA tempat: kolom destinasi
             | baris itinerary, dan nama kegiatannya.
             |
             | Sebabnya tempat yang diketik tangan. Sebelum tiket ikut masuk
             | jadwal sendiri (20 Nov 2026), admin mengetik tempatnya sebagai
             | kegiatan biasa — "mikutopia" — sehingga kolom destinasinya
             | kosong. Tiketnya ada, jadwalnya ada, tetapi keduanya tidak
             | pernah bertemu: pil "Hari 2" tidak muncul, dan yang membacanya
             | di lapangan mengira harinya belum ada tiketnya.
             |
             | Dicocokkan di sini, bukan dengan menulis ulang data lama, supaya
             | RAB yang sudah terlanjur begitu pulih sendiri tanpa disunting
             | ulang satu per satu.
             */
            $hari = collect($b->master?->semuaDestinasi() ?? [])
                ->flatMap(fn ($d) => array_merge(
                    $perDestinasi[$rapi($d)] ?? [],
                    $perNama[$rapi($d)] ?? [],
                ))
                ->all();

            if ($hari === []) {
                $hari = $perNama[$rapi($b->nama)] ?? [];
            }

            $hasil[$b->id] = collect($hari)->unique()->sort()->values()->all();
        }

        return $hasil;
    }

    /**
     * Sisi master yang bisa dipilih "Simpan ke master" untuk baris ini.
     *
     * Hanya sisi yang BENAR-BENAR ada. Menawarkan "harga Nataru" pada baris
     * yang masternya tidak punya tarif Nataru berarti menawarkan pembuatan
     * tarif baru lewat tombol yang namanya "simpan" — dan tarif musim yang
     * lahir tanpa sengaja akan dipakai seluruh RAB berikutnya.
     *
     * @return array<int, array{nilai: string, label: string, harga: int}>
     */
    private static function sisiMaster(RabBiaya $b): array
    {
        if (! $b->master) {
            return [];
        }

        $sisi = [['nilai' => 'hari_kerja', 'label' => 'Harga hari kerja', 'harga' => (int) $b->master->harga]];

        if ($b->master->harga_akhir_pekan !== null) {
            $sisi[] = [
                'nilai' => 'akhir_pekan',
                'label' => 'Harga akhir pekan',
                'harga' => (int) $b->master->harga_akhir_pekan,
            ];
        }

        foreach ($b->master->musim as $hm) {
            $sisi[] = [
                'nilai' => 'musim:'.$hm->musim_id,
                'label' => 'Harga '.($hm->musim?->nama ?? 'musim #'.$hm->musim_id),
                'harga' => (int) $hm->harga,
            ];
        }

        return $sisi;
    }

    /**
     * Akomodasi menutup berapa malam, dan apakah itu cukup.
     *
     * Penjaga yang LAHIR BERSAMA malam_manual, dan tidak boleh dikirim
     * terpisah darinya.
     *
     * Sebelum kolom itu ada, kesalahan ini mustahil: tiap baris kamar_malam
     * otomatis sepanjang perjalanan, jadi akomodasi selalu menutup semuanya.
     * Begitu malamnya diisi tangan, perjalanan 3 malam dengan Homestay 1
     * malam dan Sans Hotel 1 malam berarti SATU MALAM rombongan tidak tidur
     * di mana pun — dan tidak ada satu pun angka yang salah, jadi tidak ada
     * yang berbunyi. Penawarannya terkirim, dan yang menemukannya adalah
     * tour leader pada pukul sembilan malam.
     *
     * Dihitung hanya dari baris kamar_malam: armada per hari boleh saja
     * lebih pendek daripada perjalanan — rombongan yang naik kereta di hari
     * terakhir memang tidak menyewa bus hari itu.
     *
     * Baris yang DIGANDAKAN untuk menutup malam yang sama — dua tipe kamar
     * di hotel yang sama, satu malam — tidak boleh dihitung dua kali. Karena
     * itu yang dijumlahkan malam TERBANYAK per nama akomodasi, bukan total
     * seluruh baris.
     *
     * @return array{tertutup: int, perjalanan: int, cukup: bool}|null
     */
    private static function malamAkomodasi(Rab $rab): ?array
    {
        $perjalanan = max(0, (int) $rab->jumlah_malam);

        $menginap = self::biayaRencana($rab)->where('satuan', 'kamar_malam');

        /*
         | Tidak ada baris menginap sama sekali = tidak ada yang bisa
         | dikatakan. Perjalanan sehari memang tidak punya akomodasi, dan
         | penawaran yang belum diisi biayanya belum punya apa pun — menuduh
         | keduanya "kurang 3 malam" adalah peringatan yang muncul sebelum
         | ada yang bisa salah.
         */
        if ($menginap->isEmpty() || $perjalanan === 0) {
            return null;
        }

        $tertutup = $menginap
            ->groupBy(fn (RabBiaya $b) => mb_strtolower(trim((string) $b->nama)))
            ->map(fn ($baris) => $baris->max(fn (RabBiaya $b) => $b->malam_manual !== null
                ? max(0, (int) $b->malam_manual)
                : $perjalanan))
            ->sum();

        return [
            'tertutup' => (int) $tertutup,
            'perjalanan' => $perjalanan,
            'cukup' => (int) $tertutup >= $perjalanan,
        ];
    }

    public static function ringkas(Rab $rab): array
    {
        // biaya.master.musim ikut dimuat: tingkat harga sebuah baris dibaca
        // per baris, dan tanpa dimuat di sini jadi satu kueri per baris.
        $rab->loadMissing('biaya.master.musim.musim', 'biaya.vendor', 'biaya.musim', 'itinerary');
        $peserta = max(1, (int) $rab->jumlah_peserta);
        // Dibuat sekali, lalu ditanya per baris — lihat HargaHari.
        $hariHarga = new HargaHari($rab);
        $hariBiaya = self::hariPerBiaya($rab);

        $baris = self::biayaRencana($rab)->map(function (RabBiaya $b) use ($rab, $hariHarga, $hariBiaya) {
            $subtotal = self::subtotal($b, $rab);

            // Aturannya di RabBiaya, bukan di sini: tombol "Pakai harga
            // master" harus memakai aturan yang sama persis.
            $hargaMaster = $b->hargaMasterKini();

            return [
                'id' => $b->id,
                'master_harga_id' => $b->master_harga_id,
                /*
                 | Vendornya dibaca HIDUP, tidak ikut dibekukan seperti
                 | harganya. Yang dibutuhkan saat menelepon selalu nomor yang
                 | berlaku hari ini, bukan nomor yang berlaku saat penawaran
                 | dibuat — dan nomor lama yang tersimpan rapi justru lebih
                 | berbahaya daripada nomor yang kosong.
                 */
                'vendor_id' => $b->vendor_id,
                'vendor' => $b->vendor?->nama,
                'vendor_kontak' => $b->vendor?->kontak,
                /*
                 | Catatan master harga & catatan vendor, dibaca HIDUP seperti
                 | nomor teleponnya.
                 |
                 | Keduanya sudah lama diketik admin — "tutup hari Senin",
                 | "DP 50% H-3", "minta Pak Budi, jangan lewat CS" — lalu
                 | tidak pernah terlihat lagi di layar mana pun selain
                 | formulirnya sendiri. Yang terjadi: tim menelepon di hari
                 | tutup, atau lupa DP, padahal peringatannya sudah ditulis
                 | berbulan-bulan lalu.
                 |
                 | TIDAK dibekukan bersama harganya: yang dibutuhkan saat
                 | menelepon selalu syarat yang berlaku hari ini.
                 */
                'master_catatan' => $b->master?->catatan,
                'vendor_catatan' => $b->vendor?->catatan,
                'kategori' => $b->kategori,
                'kategori_label' => config("orcha.rab.kategori.{$b->kategori}") ?? ucfirst($b->kategori),
                'nama' => $b->nama,
                'satuan' => $b->satuan,
                'satuan_label' => config("orcha.rab.satuan.{$b->satuan}.label") ?? $b->satuan,
                'harga_satuan' => $b->harga_satuan,
                /*
                 | Mengapa harganya sekian — dibekukan bersama angkanya.
                 |
                 | Tanpa kalimat ini, tiket Rp 31.000 di sebelah master yang
                 | tertulis Rp 21.000 terbaca sebagai salah ketik.
                 */
                'harga_sebab' => $b->harga_sebab,
                'pakai_akhir_pekan' => (bool) $b->pakai_akhir_pekan,
                /*
                 | TINGKAT yang dibekukan baris ini, dibaca kode.
                 |
                 | pakai_akhir_pekan tetap dikirim demi layar versi lama,
                 | tetapi ia tidak bisa lagi membedakan tarif Nataru dari
                 | tarif hari kerja — keduanya false. "Simpan ke master" yang
                 | menebak dari boolean itu akan menulis harga Nataru ke kolom
                 | akhir pekan.
                 */
                'tingkat_harga' => $b->tingkat,
                'musim_id' => $b->musim_id,
                // Nama musimnya dibaca HIDUP dari tabel musim, bukan dari
                // harga_sebab yang sudah dibekukan: musim yang diganti nama
                // harus terbaca baru di seluruh baris yang memakainya.
                'musim_nama' => $b->musim?->nama,
                /*
                 | Harga beku yang sudah tidak cocok dengan itinerary-nya.
                 |
                 | Memindahkan Baluran dari Sabtu ke Senin tidak menurunkan
                 | harga yang sudah dibekukan — itu memang aturannya — tetapi
                 | tanpa baris ini tidak ada apa pun yang mengatakan bahwa
                 | penawarannya kini kemahalan Rp 10.000 per orang. Menarik
                 | biaya lagi pun tidak menolong: baris yang sudah ada tidak
                 | ditambahkan dua kali.
                 */
                'harga_sebab_seharusnya' => $hariHarga->tidakCocok($b),
                'kapasitas' => $b->kapasitas,
                // Jumlah unit yang ditentukan admin; null = diturunkan dari
                // peserta seperti biasa.
                'unit_manual' => $b->unit_manual,
                /*
                 | Berapa malam/hari baris ini dipakai; null = sepanjang
                 | perjalanan.
                 |
                 | Dipulangkan apa adanya, BUKAN sudah diisi angka
                 | perjalanan: layar perlu membedakan "sengaja 3 malam" dari
                 | "ikut perjalanan yang kebetulan 3 malam". Keduanya
                 | berperilaku beda saat panjang perjalanannya diubah.
                 */
                'malam_manual' => $b->malam_manual,
                // Satuan ini dikali durasi, jadi kotak malam/harinya berarti.
                // Dihitung di sini supaya layar tidak menyimpan daftar
                // satuannya sendiri — daftar kedua yang akan berselisih.
                'pakai_durasi' => in_array($b->satuan, self::SATUAN_BERDURASI, true),
                'durasi_sebutan' => $b->satuan === 'kamar_malam' ? 'malam' : 'hari',
                'jumlah' => $b->jumlah,
                'faktor' => self::faktor($b->satuan, $b->kapasitas, $rab, $b->unit_manual, $b->malam_manual),
                'penjelasan' => self::penjelasan($b, $rab),
                'subtotal' => $subtotal,
                'subtotal_teks' => RincianBiaya::rupiah($subtotal),
                'variabel' => self::variabel($b->satuan),
                /*
                 | Harga master yang sekarang, bila sudah berbeda dari yang
                 | dibekukan. Harganya TIDAK ikut berubah sendiri — penawaran
                 | yang sudah dikirim tidak boleh bergeser diam-diam — tetapi
                 | admin berhak tahu sebelum mengirim penawaran berikutnya
                 | dengan harga tiket bulan lalu.
                 */
                'harga_master_kini' => $hargaMaster !== null && $hargaMaster !== (int) $b->harga_satuan
                    ? $hargaMaster
                    : null,
                /*
                 | Selisihnya BERTANDA: negatif berarti baris ini lebih murah
                 | daripada master. Arahnya yang menentukan tawaran mana yang
                 | masuk akal — lebih mahal berarti harga master sudah usang
                 | di RAB ini, lebih murah berarti tim menemukan sesuatu yang
                 | layak dibawa pulang ke master.
                 */
                'selisih_master' => $hargaMaster !== null ? (int) $b->harga_satuan - $hargaMaster : null,
                /*
                 | Masternya punya DUA harga — hari kerja dan akhir pekan.
                 |
                 | Layar perlu tahu ini supaya "Simpan ke master" menanyakan
                 | sisi mana yang dimaksud. Pada baris yang ditarik sendiri
                 | dari jadwal, sisinya memang sudah pasti dari tanggal
                 | kunjungannya; pada baris yang DIGANDAKAN tangan ia tidak
                 | pasti sama sekali — admin menggandakan justru untuk menutup
                 | hari yang jenisnya berbeda.
                 */
                'master_dua_harga' => $b->master?->harga_akhir_pekan !== null,
                /*
                 | SISI master mana saja yang ada untuk baris ini, berikut
                 | sebutannya — dipakai "Simpan ke master" untuk bertanya.
                 |
                 | Dirakit di sini, bukan di layar: layar yang merakitnya
                 | sendiri harus tahu bahwa musim yang tidak punya harga di
                 | baris ini tidak boleh ditawarkan, dan aturan itu akan
                 | berselisih dengan yang dipakai peladen saat menyimpannya.
                 */
                'sisi_master' => self::sisiMaster($b),
                /*
                 | Hari ke berapa biaya ini terpakai.
                 |
                 | TIDAK disimpan di kolom — ia DITURUNKAN dari jadwal, dan
                 | itu disengaja: hari yang tersimpan akan diam saat
                 | kunjungannya dipindah ke hari lain, dan angka yang diam
                 | sambil terlihat benar lebih berbahaya daripada angka yang
                 | tidak ada.
                 |
                 | Kosong berarti "tidak bisa dipastikan", bukan "hari 1".
                 */
                'hari' => $hariBiaya[$b->id] ?? [],
                'seluruh_perjalanan' => in_array($b->satuan, self::SATUAN_SEPANJANG_TRIP, true),
                'catatan' => $b->catatan,
            ];
        })
            /*
             | Dikelompokkan menurut urutan kategori di config — tiket,
             | transportasi, akomodasi, … — bukan urutan baris ditambahkan.
             | Tanpa ini "Pemandu" (biaya wajib, masuk paling dulu) memimpin
             | rincian di layar dan PDF internal, padahal yang dicari mata
             | pertama kali adalah tiket dan armada. sortBy stabil, jadi urutan
             | di dalam satu kategori tetap urutan admin.
             */
            ->sortBy(function ($b) {
                $i = array_search($b['kategori'], array_keys(config('orcha.rab.kategori', [])), true);

                return $i === false ? PHP_INT_MAX : $i;
            })
            ->values();

        $modalVariabel = (int) $baris->where('variabel', true)->sum('subtotal');
        $modalTetap = (int) $baris->where('variabel', false)->sum('subtotal');
        $modal = $modalVariabel + $modalTetap;

        /*
         | Harga dihitung dari jumlah DASAR, modalnya dari jumlah NYATA.
         |
         | Pada private trip keduanya sama — orangnya sudah pasti, dan tidak
         | ada satu rupiah pun yang bergeser dari cara lama.
         |
         | Pada open trip keduanya sengaja berbeda: harga diumumkan lebih dulu
         | atas dasar jumlah paling rendah yang masih mau diberangkatkan,
         | sementara modal yang ditampilkan adalah modal pada jumlah yang
         | ditargetkan. Menyamakan keduanya berarti harga ikut turun tiap kali
         | targetnya dinaikkan — persis kebalikan dari yang dimaksud.
         */
        $pesertaDasar = $rab->pesertaDasar();
        $modalDasar = $pesertaDasar === $peserta
            ? $modal
            : self::modalPada($rab, $pesertaDasar)['total'];

        $marginDiminta = self::margin($rab, $modalDasar, $pesertaDasar);
        $bulat = max(1, (int) ($rab->pembulatan ?: 1));

        // Dibulatkan KE ATAS: margin boleh sedikit bertambah karena
        // pembulatan, tetapi tidak boleh berkurang diam-diam di bawah yang
        // diminta admin.
        $hargaMentah = ($modalDasar + $marginDiminta) / $pesertaDasar;
        $hargaAsli = (int) (ceil($hargaMentah / $bulat) * $bulat);

        /*
         | Berapa rupiah yang MASUK ke untung semata-mata karena pembulatan.
         |
         | Tanpa angka ini, layar menulis "margin diminta Rp 20.000" tepat di
         | atas "untung Rp 50.000" dan tidak ada apa pun yang menjelaskan
         | selisih Rp 30.000 di antara keduanya. Pada harga kecil selisihnya
         | justru paling besar: harga mentah Rp 12.000 yang dibulatkan ke
         | kelipatan Rp 5.000 melompat ke Rp 15.000, dan margin yang diminta
         | 20% berubah jadi 50% tanpa ada yang memintanya.
         */
        $tambahanBulat = (int) round(($hargaAsli - $hargaMentah) * $peserta);

        /*
         | Harga yang DISEPAKATI menang atas harga yang dihitung.
         |
         | Saat pelanggan menawar, yang diketahui admin adalah angkanya —
         | bukan margin berapa persen yang kebetulan menghasilkan angka itu.
         | Jadi arahnya dibalik: harga nego dipakai apa adanya, TANPA
         | dibulatkan (angka hasil kesepakatan tidak boleh digeser sistem),
         | dan untungnya menjadi hasil hitungan, bukan sebabnya.
         |
         | Nego yang membuat rugi TIDAK ditolak di sini. Kadang memang itu
         | keputusannya — menutup kerugian lewat trip lain, atau menjaga
         | pelanggan lama. Yang wajib adalah angkanya terlihat, dan itu
         | tugas 'nego_rugi' serta 'harga_batas' di bawah.
         */
        $negoAktif = $rab->harga_nego !== null && (int) $rab->harga_nego > 0;
        $hargaPerOrang = $negoAktif ? (int) $rab->harga_nego : $hargaAsli;
        $hargaTotal = $hargaPerOrang * $peserta;
        $untung = $hargaTotal - $modal;

        /*
         | Harga per orang terendah yang masih belum rugi.
         |
         | Dihitung atas jumlah DASAR, sama seperti harga jualnya: pada open
         | trip yang perlu dijaga adalah keadaan saat hanya peserta minimum
         | yang datang, bukan saat targetnya tercapai. Dibulatkan ke atas,
         | karena membulatkan ke bawah menghasilkan batas yang justru sudah
         | rugi beberapa ratus rupiah.
         */
        $hargaBatas = (int) (ceil($modalDasar / $pesertaDasar / $bulat) * $bulat);

        /*
         | Pemecahan untuk pendaftaran, dirakit supaya modal totalnya SAMA
         | PERSIS dengan RAB.
         |
         | Pendaftaran menghitung modal = harga_modal × peserta + biaya_tetap.
         | Membagi modal variabel dengan peserta hampir tidak pernah bulat, dan
         | sisa pembagian yang dibuang membuat laporan keuntungan berbeda
         | beberapa rupiah dari RAB yang disetujui pelanggan. Sisanya
         | dipindahkan ke biaya tetap, jadi selisihnya nol.
         */
        $modalPerOrang = intdiv($modalVariabel, $peserta);
        $biayaTetap = $modal - $modalPerOrang * $peserta;

        $perKategori = $baris->groupBy('kategori')->map(fn ($isi, $k) => [
            'kategori' => $k,
            'label' => $isi->first()['kategori_label'],
            'total' => (int) $isi->sum('subtotal'),
            'total_teks' => RincianBiaya::rupiah((int) $isi->sum('subtotal')),
        ])->values();

        /*
         | Titik impas: berapa peserta minimal supaya trip tidak rugi.
         |
         | DICARI dengan menghitung ulang di tiap jumlah, bukan dengan membagi
         | biaya tetap dengan sumbangan per kepala. Pembagian itu memberi
         | angka yang salah justru di sekitar tangga kamar dan armada: pada
         | contoh tiga hari Banyuwangi ia menjawab 13, padahal pada 12 peserta
         | trip sudah untung — dan selisih satu kursi itulah yang dipakai
         | memutuskan berangkat atau tidak.
         |
         | Simulasinya ikut dikirim: angka impas tanpa tabelnya menuntut
         | pembacanya percaya begitu saja.
         */
        $variabelPerOrang = (int) ceil($modalVariabel / $peserta);
        $sumbanganPerOrang = $hargaPerOrang - $variabelPerOrang;

        $batasSimulasi = max($peserta, $rab->pesertaDasar()) + 2;
        $simulasi = self::simulasi($rab, $hargaPerOrang, $batasSimulasi);
        $bep = self::impas($simulasi);

        /*
         | Perbandingan sebelum & sesudah kesepakatan, DIHITUNG — bukan
         | diselisihkan dari harganya saja.
         |
         | "Turun Rp 500 per orang" tidak menjawab pertanyaan yang sebenarnya
         | ditanyakan saat menyetujui tawaran: untungnya tinggal berapa, dan
         | masih sehat atau tidak. Titik impasnya pun ikut bergeser — harga
         | yang lebih rendah menuntut lebih banyak kepala untuk menutup biaya
         | tetap yang sama, dan itu justru keputusan yang paling mahal bila
         | salah.
         |
         | Selalu dirakit, juga saat tidak ada nego: layar memakai sisi
         | "sebelum"-nya sebagai pembanding, dan angka yang hanya ada kadang-
         | kadang adalah angka yang lupa diuji.
         */
        $hitungSisi = function (int $harga) use ($rab, $modal, $peserta, $modalVariabel, $batasSimulasi): array {
            $untungSisi = $harga * $peserta - $modal;

            return [
                'harga_per_orang' => $harga,
                'harga_total' => $harga * $peserta,
                'untung' => $untungSisi,
                'untung_per_orang' => (int) floor($untungSisi / $peserta),
                'persen_untung' => $modal > 0 ? round($untungSisi / $modal * 100, 1) : null,
                'sumbangan_per_orang' => $harga - (int) ceil($modalVariabel / $peserta),
                'bep_peserta' => self::impas(self::simulasi($rab, $harga, $batasSimulasi)),
            ];
        };

        $sebelum = $hitungSisi($hargaAsli);
        $sesudah = $hitungSisi($hargaPerOrang);

        $angka = [
            'modal_variabel' => $modalVariabel,
            'modal_tetap' => $modalTetap,
            'modal_total' => $modal,
            'modal_per_kepala' => (int) round($modal / $peserta),
            'modal_variabel_per_orang' => $variabelPerOrang,
            'margin_diminta' => $marginDiminta,
            'tambahan_pembulatan' => $tambahanBulat,
            /*
             | Harga per orang SEBELUM dibulatkan.
             |
             | Tanpa angka ini, kelipatan yang terlalu kasar membuat kotak
             | margin terlihat mati: pada modal Rp 5.500 dengan kelipatan
             | Rp 5.000, margin 0% sampai 80% semuanya memulangkan harga
             | Rp 10.000 yang sama persis. Yang mengubahnya tidak melihat
             | apa pun bergerak, dan menyimpulkan isiannya rusak.
             */
            'harga_sebelum_bulat' => (int) round($hargaMentah),
            'harga_per_orang' => $hargaPerOrang,
            'harga_total' => $hargaTotal,
            'untung' => $untung,
            'untung_per_orang' => (int) floor($untung / $peserta),
            'sumbangan_per_orang' => $sumbanganPerOrang,
        ];

        /*
         | Rincian harga PER ORANG yang dijamin berjumlah pas.
         |
         | Layar menampilkannya sebagai penjumlahan, jadi kolomnya harus
         | benar-benar menjumlah: membagi tiap angka totalnya sendiri lalu
         | membulatkan masing-masing menghasilkan selisih satu-dua rupiah
         | yang terlihat seperti salah hitung justru di layar yang dibuat
         | untuk meyakinkan.
         |
         | Karena itu baris terakhirnya DITURUNKAN dari sisanya, bukan
         | dibagi sendiri. Semuanya atas dasar peserta DASAR — dasar yang
         | sama dengan harga jualnya.
         */
        $modalPerOrangDasar = (int) round($modalDasar / $pesertaDasar);
        $marginPerOrang = (int) round($marginDiminta / $pesertaDasar);
        $rincianPerOrang = [
            'modal' => $modalPerOrangDasar,
            'margin' => $marginPerOrang,
            'pembulatan' => $hargaAsli - $modalPerOrangDasar - $marginPerOrang,
            /*
             | Untung per orang yang SEJALAN dengan rinciannya: margin +
             | tambahan pembulatan, persis. 'untung_per_orang' di luar blok
             | ini dibulatkan ke bawah dari untung rombongan dan bisa
             | berselisih satu rupiah — selisih yang tidak berbahaya sebagai
             | ringkasan, tetapi merusak penjumlahan yang ditulis di layar
             | sebagai "479 + 21 = 500".
             */
            'untung' => $hargaAsli - $modalPerOrangDasar,
            'harga' => $hargaAsli,
        ];

        return $angka + [
            'per_orang' => $rincianPerOrang + collect($rincianPerOrang)
                ->mapWithKeys(fn ($v, $k) => [$k.'_teks' => RincianBiaya::rupiah($v)])->all(),
            'baris' => $baris->all(),
            'per_kategori' => $perKategori->all(),
            'persen_untung' => $modal > 0 ? round($untung / $modal * 100, 1) : null,
            'peserta_dasar' => $rab->pesertaDasar(),
            'simulasi' => $simulasi,
            'bep_peserta' => $bep,
            // Rombongan sekecil ini sudah menutup biaya tetapnya? Pertanyaan
            // yang ditanyakan admin adalah ini, bukan angka BEP-nya sendiri.
            'bep_tercapai' => $bep !== null && $peserta >= $bep,
            'untuk_pendaftaran' => [
                'harga_jual' => $hargaPerOrang,
                'harga_modal' => $modalPerOrang,
                'biaya_tetap' => $biayaTetap,
            ],
            'ada_harga_basi' => $baris->contains(fn ($b) => $b['harga_master_kini'] !== null),
            /*
             | Ada baris yang harga bekunya tidak cocok lagi dengan tanggal
             | kunjungannya — lihat HargaHari::tidakCocok(). Dipulangkan
             | sebagai satu penanda supaya layar bisa memasang spanduk tanpa
             | menelusuri seluruh baris sendiri.
             */
            'ada_harga_salah_hari' => $baris->contains(fn ($b) => $b['harga_sebab_seharusnya'] !== null),
            /*
             | Akomodasinya menutup berapa malam dari perjalanan ini.
             |
             | Dipulangkan walau sudah cukup: layar memakainya untuk berkata
             | "3 dari 3 malam tertutup", dan konfirmasi yang terlihat jauh
             | lebih menenangkan daripada tidak ada apa-apa di tempat yang
             | kadang berisi peringatan.
             */
            'malam_akomodasi' => self::malamAkomodasi($rab),
            /*
             | Baris yang tanggalnya masuk MUSIM tetapi masternya belum punya
             | tarif musim itu.
             |
             | Bukan galat — tidak semua harga naik di Nataru, dan tiket Candi
             | Arjuna memang tetap Rp 10.000 pada 25 Desember. Tetapi "memang
             | tidak naik" dan "lupa diisi" terlihat persis sama dari tabel,
             | dan yang kedua baru terbaca di meja resepsionis hotel.
             |
             | Jadi disebut NAMANYA, bukan dihitung jumlahnya saja: daftar
             | yang bisa dibaca sekali lirik akan diperiksa; angka "3 baris"
             | yang tidak menyebut baris mana tidak akan.
             */
            'musim_belum_diisi' => $hariHarga->belumPunyaHargaMusim(
                self::biayaRencana($rab)->map(fn (RabBiaya $b) => $b->master)->filter()->unique('id'),
            ),
            /*
             | Musim yang memuat tanggal BERANGKAT perjalanan ini.
             |
             | Dipulangkan walau tidak ada satu pun harga musim terpasang:
             | justru RAB yang jatuh di Nataru tanpa satu pun tarif musim yang
             | paling perlu diberi tahu.
             */
            'musim_perjalanan' => ($m = $hariHarga->musimUntuk(null)) ? [
                'id' => $m->id,
                'nama' => $m->nama,
                'rentang_teks' => $m->rentang_teks,
            ] : null,
            /*
             | Baris yang harganya masih NOL.
             |
             | Item yang selalu ikut — dokumentasi, P3K, banner, tour leader —
             | masuk sendiri ke tiap RAB lewat tanda `otomatis` di master
             | harga, dan sebagiannya sengaja dibuat berharga nol supaya
             | admin mengisinya sendiri. Sampai diisi, barisnya ADA di layar
             | dan IKUT tercetak sebagai "sudah termasuk" di penawaran, tetapi
             | tidak menyumbang satu rupiah pun ke modal.
             |
             | Itulah bentuk kesalahan yang paling mahal di sini: penawaran
             | yang menjanjikan banner dan P3K dengan harga jual yang tidak
             | pernah menghitung keduanya. Nol bukan kesalahan — gratis itu
             | ada — jadi yang benar menyebut namanya, bukan menolak
             | menghitung.
             */
            'harga_nol' => $baris->filter(fn ($b) => (int) $b['harga_satuan'] === 0)
                ->pluck('nama')->values()->all(),
            /*
             | Kamar yang dipesan tidak cukup untuk seluruh rombongan.
             |
             | Begitu jumlah unitnya ditentukan sendiri, penurunan otomatis
             | yang dulu menjamin "semua kebagian" tidak berlaku lagi — dan
             | dua kamar Family berisi 8 orang untuk rombongan 20 adalah
             | kesalahan yang tidak menampakkan diri di satu angka pun.
             | Hanya dihitung bila MEMANG ada baris yang mengisi sendiri;
             | RAB biasa tidak pernah memasang penandanya.
             */
            'daya_tampung' => self::dayaTampung($rab, $baris),
            /*
             | Beberapa tipe kamar, tetapi jumlah kamarnya belum dipilah.
             |
             | Keadaan yang persis dialami admin sesudah menarik dua tipe dari
             | master: keduanya masih menghitung diri dari jumlah peserta,
             | jadi masing-masing menginapkan SELURUH rombongan. Modalnya
             | berlipat tanpa satu pun tanda — bukan galat, bukan angka merah.
             |
             | Disebut namanya, karena "periksa lagi" tanpa menunjuk barisnya
             | hanya memindahkan pekerjaan mencari ke admin.
             */
            'kamar_belum_dipilah' => self::kamarBelumDipilah($baris),
            'nego_aktif' => $negoAktif,
            'alasan_nego' => $rab->alasan_nego,
            // Kesepakatan yang sudah di bawah modal. Bukan larangan — tanda.
            'nego_rugi' => $untung < 0,
            /*
             | SATU-SATUNYA sumber angka perbandingan: harga hitungan, batas
             | aman, dan selisihnya semuanya hidup di sini. Sempat ada
             | kembarannya sebagai kunci datar di ringkasan, dan kembaran itu
             | langsung terbukti bisa berselisih — layar menuliskan "turun
             | Rp 0" di atas tabel yang menunjukkan turun Rp 26.000.
             */
            'nego' => self::bandingkanNego($rab, $sebelum, $sesudah, $hargaBatas, $negoAktif),
        ] + collect($angka)->mapWithKeys(fn ($v, $k) => [$k.'_teks' => RincianBiaya::rupiah($v)])->all();
    }
}
