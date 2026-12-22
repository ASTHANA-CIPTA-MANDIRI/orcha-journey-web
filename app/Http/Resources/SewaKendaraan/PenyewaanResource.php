<?php

namespace App\Http\Resources\SewaKendaraan;

use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\BerkasRahasia;
use App\Support\SewaKendaraan\PilihanVendor;
use App\Support\TagihanPesanan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PenyewaanKendaraan $resource
 */
class PenyewaanResource extends JsonResource
{
    /**
     * Ikut mengirim daftar vendor yang bisa memasok unitnya.
     *
     * NYALA SEBAGAI BAWAAN, dimatikan sekali untuk koleksi di bawah. Arah
     * sebaliknya — mati, lalu dinyalakan tiap pemanggil — pernah dipilih dan
     * ditinggalkan: pesanan tunggal dipulangkan dari sembilan tempat
     * (menyimpan, memilih vendor, mencatat penawaran, membatalkan, …), dan
     * satu saja yang lupa menyalakannya membuat kartunya kosong HANYA
     * sesudah tindakan tertentu. Gejala seperti itu tidak terbaca sebagai
     * cacat kode; ia terbaca sebagai "kadang-kadang vendornya tidak muncul".
     */
    private bool $pilihanVendor = true;

    /**
     * Daftar TIDAK ikut menghitung pilihan vendor.
     *
     * Hitungannya satu kueri per baris. Di layar daftar itu sepuluh kueri
     * untuk kolom yang tidak ditampilkan sama sekali, dan di dasbor ia
     * menempel pada halaman yang dibuka paling sering.
     */
    public static function collection($resource)
    {
        $koleksi = parent::collection($resource);

        $koleksi->collection->each(fn (self $r) => $r->tanpaPilihanVendor());

        return $koleksi;
    }

    public function tanpaPilihanVendor(): static
    {
        $this->pilihanVendor = false;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'whatsapp' => $this->whatsapp,
            'email' => $this->email,
            // Keterangan unitnya ikut dikirim supaya admin lemon melihat hal yang
            // sama dengan yang tertulis di surat penyewa: sebutan lengkap,
            // kapasitas, keterangan sopir, dan pos biaya yang termasuk. Tanpa itu
            // admin membaca "HiAce Commuter" sementara penyewa memegang surat
            // yang menyebut merek, tipe, tahun, dan siapa menanggung BBM.
            'kendaraan' => [
                'id' => $this->car_id,
                // nama_kendaraan disimpan pada penyewaannya sebagai jejak: unit
                // boleh berganti nama, catatan penyewaan lama tidak ikut berubah.
                'nama' => $this->nama_kendaraan,
                'transmisi' => $this->transmisi,
                // Menentukan bagian mana yang muncul di ceklis serah terima:
                // bus tidak punya ban serep sebagaimana mobil.
                'jenis' => $this->kendaraan?->type,
                'sebutan' => $this->kendaraan?->sebutan_lengkap,
                'kapasitas' => $this->kendaraan?->capacity,
                'kursi_total' => $this->kendaraan?->kursi_total,
                // Dibaca menurut WILAYAH pesanan ini, bukan aturan dalam kota.
                // Unit yang dalam kota diserahkan apa adanya bisa ditawarkan
                // sepaket bersama sopir dan BBM untuk perjalanan luar kota —
                // dan aturan yang salah wilayah menjanjikan hal yang tidak
                // berlaku bagi penyewa yang memegang suratnya.
                'sopir_label' => $this->kendaraan?->sopirLabel((bool) $this->luar_kota),
                'operasional_label' => $this->kendaraan?->operasionalLabel((bool) $this->luar_kota),
                // Bentuk daftar dari keterangan yang sama: yang ditanya di loket
                // cuma "BBM ditanggung siapa", dan itu bisa dijawab dengan
                // melirik, tanpa membaca kalimatnya sampai habis.
                'termasuk' => $this->kendaraan
                    ?->apaSajaTermasuk((bool) $this->luar_kota, (bool) $this->dengan_sopir) ?? [],
            ],
            'satuan' => $this->satuan,
            'satuan_label' => $this->satuan_label,
            'durasi' => $this->durasi,
            'durasi_label' => $this->durasi_label,
            'tanggal_mulai' => $this->tanggal_mulai?->toDateString(),
            'jam_mulai' => $this->jam_mulai ? substr((string) $this->jam_mulai, 0, 5) : null,
            'dengan_sopir' => (bool) $this->dengan_sopir,
            'lokasi_antar' => $this->lokasi_antar,
            'lokasi_kembali' => $this->lokasi_kembali,
            'tujuan' => $this->tujuan,
            'luar_kota' => (bool) $this->luar_kota,

            // Kapan unit ditunggu kembali, dan apakah sudah lewat
            'tanggal_selesai' => $this->jadwal_selesai?->toDateString(),
            'jam_selesai' => $this->jadwal_selesai?->format('H:i'),
            'jadwal_selesai' => $this->jadwal_selesai?->toIso8601String(),
            'terlambat' => $this->terlambat,
            'terlambat_menit' => $this->terlambat_menit,
            'denda_keterlambatan_usulan' => $this->denda_keterlambatan_usulan,
            'denda_kerusakan_usulan' => $this->denda_kerusakan_usulan,
            'rincian_denda_kerusakan' => $this->rincian_denda_kerusakan,
            // Yang di atas usulan, yang ini keputusan. Keduanya dikirim karena
            // artinya berbeda: usulan hilang sendiri begitu kondisi unit
            // diperbarui, sedangkan yang ditetapkan harus tetap bisa
            // ditunjukkan selama tagihannya masih berlaku.
            'rincian_denda' => $this->rincian_denda ?? [],

            // Serah terima
            'diserahkan_pada' => $this->diserahkan_pada?->toIso8601String(),
            'dikembalikan_pada' => $this->dikembalikan_pada?->toIso8601String(),
            'kilometer_awal' => $this->kilometer_awal,
            'kilometer_akhir' => $this->kilometer_akhir,
            'bahan_bakar_awal' => $this->bahan_bakar_awal,
            'bahan_bakar_akhir' => $this->bahan_bakar_akhir,
            // Tanda untuk tim: unitnya bentrok dengan pesanan lain, jadi
            // perlu dicarikan dari vendor rekanan. Dihitung saat dibaca —
            // lihat aksesornya di model.
            'perlu_dicarikan' => $this->perlu_dicarikan,
            'jaminan' => $this->jaminan,
            'berkas_jaminan' => BerkasRahasia::tautan($this->berkas_jaminan),
            'kondisi_awal' => $this->kondisi_awal ?? [],
            'kondisi_akhir' => $this->kondisi_akhir ?? [],
            // Hanya bagian yang memburuk selama masa sewa — lecet lama tidak
            // ikut, dan itulah yang membedakan tagihan yang adil dari sengketa.
            'kerusakan_baru' => $this->kerusakan_baru,
            // Kondisi terakhir unit yang tercatat, dipakai lemon mengisi kolom
            // "saat diserahkan" tanpa admin mengetik ulang lecet lama.
            'kondisi_unit_terkini' => $this->kendaraan?->kondisi_terkini ?? [],

            'estimasi_biaya' => $this->estimasi_biaya,
            // Asal angkanya, baris demi baris — tarif dikali lama sewa, sopir,
            // BBM. Admin yang ditanya "kok segitu?" saat menagih tidak punya
            // jawabannya kalau yang sampai ke lemon cuma satu bilangan.
            // Kosong untuk pesanan lama, dibuat sebelum perinciannya disimpan.
            'rincian_estimasi' => $this->rincian_estimasi ?? [],
            'denda_keterlambatan' => $this->denda_keterlambatan,
            'denda_kerusakan' => $this->denda_kerusakan,
            'denda_lain' => $this->denda_lain,
            'catatan_denda' => $this->catatan_denda,
            'total_denda' => $this->total_denda,
            'total_tagihan' => $this->total_tagihan,

            /*
             | Sisi biaya. Sampai sekarang layar sewa hanya memuat sisi
             | pendapatan, jadi pertanyaan "sewa ini untung berapa" tidak bisa
             | dijawab sistem sama sekali.
             |
             | modal dan untung sengaja boleh null, dan lemon HARUS
             | membedakannya dari nol: modal nol membuat untungnya terbaca
             | sebesar seluruh harga sewa, dan angka itu akan dipercaya karena
             | tampil seperti hasil hitungan.
             */
            'vendor' => $this->vendor ? [
                'id' => $this->vendor->id,
                'nama' => $this->vendor->nama,
                'kontak' => $this->vendor->kontak,
                // 'jenis' dulu ada di tbl_vendor dan menyebut macam usahanya
                // (katering, tiket, armada). Vendor sewa semuanya pemilik
                // armada, jadi kolom itu tidak ikut pindah; yang berguna di
                // layar sewa adalah wilayah layanannya.
                'provinsi' => $this->vendor->provinsi,
            ] : null,
            'vendor_ditentukan' => $this->vendor_ditentukan,
            // Unit milik sendiri tidak perlu dicarikan vendornya — dan tanpa
            // penanda ini lemon akan terus menagih admin mengisi vendor untuk
            // unit yang memang tidak punya vendor.
            'milik_sendiri' => (bool) ($this->kendaraan?->milik_sendiri ?? false),
            'modal' => $this->modal,
            'rincian_modal' => $this->rincian_modal ?? [],
            /*
             | Saran modal dari katalog unitnya — angka yang menjawab "kira-kira
             | vendor minta berapa" SEBELUM admin menelepon.
             |
             | Mesinnya sudah berdiri sejak lama (Car::rincianModal) dan dipakai
             | saat pesanan dibuat, lalu ditimpa angka yang diketik admin dan
             | tidak pernah bisa dilihat lagi. Jadi yang kurang bukan hitungannya,
             | melainkan jalan dari hitungan itu ke borang vendor.
             |
             | SARAN, bukan nilai terpasang: angka yang diketik admin adalah
             | harga yang benar-benar disepakati untuk pesanan ini, sering
             | berbeda dari katalog. Katalog yang menimpanya akan menghapus
             | kesepakatan itu diam-diam.
             */
            'saran_modal' => $this->saranModal(),
            /*
             | Jejak pencarian unitnya: siapa sudah ditanya, jawabannya apa,
             | harganya berapa. Tanpa ini layar hanya memperlihatkan vendor yang
             | AKHIRNYA dipakai — tiga vendor yang menolak lebih dulu tidak
             | terekam, jadi admin berikutnya menelepon ulang vendor yang
             | kemarin sudah bilang tidak punya unit.
             */
            'penawaran' => $this->penawaran
                /*
                 | Urutannya ditulis, tidak diwariskan dari abjad.
                 |
                 | Abjad kebetulan menghasilkan urutan yang benar hari ini
                 | (bisa, menunggu, tidak) — dan itu justru jebakannya:
                 | menambah jawaban "bisa sebagian" akan menyelipkannya di
                 | antara keduanya tanpa ada yang mengubah apa pun, dan tidak
                 | akan ada yang tahu kenapa urutannya berubah.
                 |
                 | Yang bisa dipakai lebih dulu; yang menuntut tindakan di
                 | tengah; yang sudah selesai ditolak paling bawah. Di dalam
                 | satu jawaban: harga termurah lebih dulu, dan yang belum
                 | menyebut harga di belakang yang sudah.
                 */
                ->sortBy(fn ($p) => [
                    ['bisa' => 0, 'menunggu' => 1, 'tidak' => 2][$p->jawaban] ?? 3,
                    $p->harga === null ? 1 : 0,
                    $p->harga ?? 0,
                ])
                ->values()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'vendor_id' => $p->vendor_id,
                    'vendor' => $p->vendor?->nama,
                    'jawaban' => $p->jawaban,
                    'jawaban_label' => $p->jawaban_label,
                    // null = belum menyebut harga. Nol berarti unitnya gratis.
                    'harga' => $p->harga,
                    'catatan' => $p->catatan,
                    'ditanya_pada' => $p->ditanya_pada?->toIso8601String(),
                    'dijawab_pada' => $p->dijawab_pada?->toIso8601String(),
                ])->all(),
            // Berapa yang belum membalas — satu-satunya jawaban yang menuntut
            // tindakan, dan yang menjawab "masih menunggu siapa".
            'penawaran_menunggu' => $this->penawaran->where('jawaban', 'menunggu')->count(),
            /*
             | Siapa yang BISA memasok unit ini, berikut harga dan untungnya —
             | permintaan pemilik proyek 22 Des 2026. Bedanya dari 'penawaran'
             | di atas: penawaran merekam siapa yang SUDAH DITANYA untuk
             | pesanan ini, pilihan_vendor menjawab siapa yang pantas ditanya
             | SEBELUM satu telepon pun diangkat.
             */
            'pilihan_vendor' => $this->pilihanVendor ? PilihanVendor::untuk($this->resource) : [],
            'untung' => $this->untung,
            'margin_persen' => $this->margin_persen,

            // Posisi uangnya. Yang dihitung hanya bukti yang SUDAH DITERIMA —
            // status pesanan tidak boleh maju karena klaim.
            'tagihan' => TagihanPesanan::untuk($this->resource, hanyaDiterima: true),
            // Dan yang masih menunggu dicek, dipisah. Inilah keterangan yang
            // dicari admin di loket saat statusnya masih "Baru" padahal penyewa
            // bersikeras sudah mentransfer: buktinya ada, belum sempat dibuka.
            'menunggu_dicek' => TagihanPesanan::menungguDicek($this->resource),
            // Uang yang sudah diterima, dipecah per jenis. Satu baris "sudah
            // dibayar" menjawab berapa, tetapi tidak menjawab yang ditanyakan
            // berikutnya: itu uang mukanya atau pelunasannya.
            'pembayaran_diterima' => TagihanPesanan::diterimaPerJenis($this->resource),

            'catatan' => $this->catatan,
            // Milik admin, bukan penyewa: tidak pernah dikirim ke mana pun
            // selain layar admin.
            'catatan_internal' => $this->catatan_internal,
            'status' => $this->status,
            'status_label' => $this->status_label,

            /*
             | Jejak pembatalan. Labelnya ikut dikirim, bukan cuma kuncinya:
             | lemon yang menerjemahkan sendiri akan berbeda begitu satu
             | alasan ditambahkan di sini, dan yang terbaca admin lalu
             | "unit_tidak_ada" mentah.
             */
            'alasan_pembatalan' => $this->alasan_pembatalan,
            'alasan_pembatalan_label' => $this->alasan_pembatalan
                ? (config('orcha.alasan_pembatalan_sewa')[$this->alasan_pembatalan] ?? 'Lainnya')
                : null,
            'catatan_pembatalan' => $this->catatan_pembatalan,
            'dibatalkan_pada' => $this->dibatalkan_pada?->toIso8601String(),

            'dibuat_pada' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Modal menurut katalog unit untuk pesanan INI, berikut vendor pemilik unitnya.
     *
     * null — bukan nol — kalau modalnya belum dicatat di katalog. Nol berarti
     * "unitnya gratis", dan saran sebesar nol akan membuat untung terbaca
     * sebesar seluruh harga sewa begitu admin menekan "pakai angka ini".
     *
     * @return array<string, mixed>|null
     */
    private function saranModal(): ?array
    {
        $mobil = $this->kendaraan;

        if (! $mobil) {
            return null;
        }

        $rincian = $mobil->rincianModal(
            (string) $this->satuan,
            (int) $this->durasi,
            (bool) $this->dengan_sopir,
            (bool) $this->luar_kota,
        );

        if ($rincian === []) {
            return null;
        }

        return [
            'jumlah' => (int) array_sum(array_column($rincian, 'jumlah')),
            'rincian' => $rincian,
            /*
             | Vendor pemilik unitnya, dari tbl_cars.vendor_id — saran SIAPA,
             | bukan cuma berapa. Inilah yang menjawab pertanyaan aslinya:
             | kalau satu tipe unit dipasok beberapa vendor, mana yang memang
             | punya unit ini.
             |
             | Tetap dikirim walau vendornya nonaktif; borangnya yang memutuskan
             | apa saran itu masih boleh dipakai.
             */
            'vendor' => $mobil->vendor ? [
                'id' => $mobil->vendor->id,
                'nama' => $mobil->vendor->nama,
                'aktif' => (bool) $mobil->vendor->aktif,
            ] : null,
        ];
    }
}
