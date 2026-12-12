<?php

namespace App\Http\Resources\OpenTrip;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Support\PenandaAngsuran;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PendaftaranOpenTrip $resource
 */
class PendaftaranResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'nama' => $this->nama,
            'whatsapp' => $this->whatsapp,
            'email' => $this->email,
            'jumlah_peserta' => $this->jumlah_peserta,
            /*
             | Dua angka yang memang berbeda, dan keduanya dikirim.
             |
             | jumlah_peserta menjawab berapa orang BERANGKAT — kursi bus,
             | manifes, riwayat kesehatan. peserta_dibayar menjawab berapa yang
             | DITAGIH. Guru pendamping study tour masuk yang pertama dan tidak
             | masuk yang kedua.
             */
            'pendamping_gratis' => (int) ($this->pendamping_gratis ?? 0),
            'peserta_dibayar' => $this->peserta_dibayar,
            // Bentuk seragam: tiap peserta punya nama dan titik jemputnya
            'peserta' => $this->peserta,
            'jemput_per_titik' => $this->jemput_per_titik,
            // Dikelompokkan di sini, bukan di lemon: yang membacanya di
            // lapangan perlu satu daftar per bus, dan pengelompokan yang
            // dikerjakan dua kali akan berbeda suatu saat.
            'bus_per_kelompok' => $this->bus_per_kelompok,
            'kamar_per_kelompok' => $this->kamar_per_kelompok,
            'kesehatan_terisi' => $this->kesehatan_terisi,
            'kesehatan_lengkap' => $this->kesehatan_lengkap,
            'peserta_belum_isi' => $this->peserta_belum_isi,
            'paket' => [
                'id' => $this->travel_package_id,
                'nama' => $this->nama_paket,
                // Titik jemput yang ditawarkan paketnya. Dipakai lemon sebagai
                // daftar pilihan saat admin mengisikan peserta: mengetik bebas
                // menghasilkan ejaan yang berbeda-beda untuk tempat yang sama,
                // dan manifes lalu mencetak dua kelompok bernama sama.
                'titik_jemput' => $this->paket?->titik_jemput_list ?? [],

                /*
                 | Jenis paketnya: open_trip / private_trip / study_tour.
                 |
                 | Dikirim karena di daftar pendaftaran lemon, satu-satunya
                 | cara membedakan ketiganya adalah MEMBACA nama paketnya —
                 | dan namanya ditulis orang, jadi tidak bisa diandalkan.
                 | "Dieng Sunrise Open Trip" dan "Open Trip Dieng Sunrise"
                 | menyebut jenis di tempat berbeda, dan paket study tour
                 | sekolah sering tidak menyebutnya sama sekali. Admin yang
                 | memindai dua puluh baris tidak membaca, ia melihat.
                 |
                 | Dua-duanya dikirim: kuncinya untuk diwarnai mesin,
                 | labelnya supaya lemon tidak menyalin tabel terjemahan yang
                 | akan ketinggalan begitu kategori keempat ditambahkan.
                 */
                'kategori' => $this->paket?->category,
                'kategori_label' => $this->paket?->category_label,
            ],
            /*
             | Tautan formulir riwayat kesehatan, dirakit di SINI.
             |
             | Alamat publiknya milik Orcha. Merakitnya di lemon berarti nama
             | rutenya ditebak dari sana, dan tebakan itu diam saat rutenya
             | berubah — tautan yang salah membawa peserta ke halaman galat,
             | dan yang menyalahkan dirinya sendiri pesertanya.
             |
             | Ikut di setiap baris, bukan cuma saat pendaftarannya baru
             | dibuat: yang paling sering diminta justru pengiriman ULANG,
             | berhari-hari kemudian, kepada peserta yang belum juga mengisi.
             */
            'tautan_kesehatan' => route('riwayat-kesehatan', ['kode' => $this->kode]),
            'tanggal_berangkat' => $this->tanggal_berangkat?->toDateString(),

            /*
             | Rombongan yang diikuti orang ini.
             |
             | tanggal_berangkat di atas sudah benar, tetapi tidak memberi
             | tahu rombongan MANA — dan pada paket yang punya dua tanggal
             | berdekatan, dua baris bertanggal mirip terbaca seperti salah
             | satunya salah ketik. Kosong untuk pendaftaran lama yang masuk
             | sebelum tabel keberangkatan ada.
             */
            'keberangkatan_id' => $this->keberangkatan_id,
            'keberangkatan' => $this->whenLoaded('keberangkatan', fn () => $this->keberangkatan ? [
                'id' => $this->keberangkatan->id,
                'rentang_tanggal' => $this->keberangkatan->rentang_tanggal,
                'aktif' => (bool) $this->keberangkatan->aktif,
            ] : null),
            // Selisih harinya dihitung di sini, bukan di lemon: keduanya
            // memakai zona waktu server yang sama hanya kalau angkanya datang
            // dari server.
            'hari_ke_berangkat' => $this->hari_ke_berangkat,
            // Kapan pengingat pelunasannya sudah berangkat. Yang membuka daftar
            // tagihan perlu tahu apakah orang ini sudah dikirimi surat dan
            // tetap diam, atau memang belum pernah dihubungi sama sekali —
            // dua keadaan yang menuntut nada telepon yang berbeda.
            'pengingat_pelunasan_pada' => $this->pengingat_pelunasan_pada?->toIso8601String(),
            'titik_jemput' => $this->titik_jemput,
            'catatan' => $this->catatan,
            /*
             | Catatan internal admin — TIDAK PERNAH terbaca pelanggan.
             |
             | Dipisahkan dari `catatan` di atas, yang milik pemesan dan ikut
             | tercetak di kwitansi. Satu kolom untuk keduanya berarti "belum
             | bisa dihubungi, nomornya tidak aktif" berpeluang tercetak di
             | dokumen yang diserahkan ke orangnya sendiri.
             */
            'catatan_internal' => $this->catatan_internal,
            'status' => $this->status,
            'status_label' => $this->status_label,
            'jumlah_riwayat_kesehatan' => $this->whenCounted('riwayatKesehatan'),

            /*
             | Jejak perubahan nama peserta: [{dari, ke, pada, oleh}].
             |
             | Nama lama tidak dihapus dari mana pun. Ia yang membayar, atau yang
             | riwayat kesehatannya sudah masuk — dan pertanyaan "dulu siapa yang
             | didaftarkan" hampir selalu muncul belakangan, saat tidak ada lagi
             | yang mengingatnya.
             */
            'riwayat_penggantian' => $this->riwayat_penggantian ?? [],

            // Surat bertanda tangan: alamat penuh supaya lemon bisa langsung
            // menautkannya tanpa menebak host berkasnya.
            'surat_penggantian' => $this->surat_penggantian
                ? url($this->surat_penggantian)
                : null,
            'surat_penggantian_pada' => $this->surat_penggantian_pada?->toIso8601String(),

            /*
             | Keuntungan pendaftaran ini, memakai harga jual dan modal yang
             | dibekukan saat kodenya dibuat. Ikut di sini supaya halaman
             | detail di lemon tidak perlu memanggil laporan hanya untuk
             | menampilkan satu baris — dan angkanya pasti sama, karena
             | hitungannya satu kelas yang sama.
             */
            'keuntungan' => [
                'jual_satuan' => $this->jual_satuan,
                'modal_satuan' => $this->modal_satuan,
                'margin_satuan' => $this->margin_satuan,
                /*
                 | Biaya yang tidak ikut bertambah bersama pesertanya — carter
                 | bus, guide, sopir, tol. Nol untuk hampir seluruh open trip;
                 | yang membutuhkannya private trip dan study tour.
                 |
                 | modal_per_kepala mengirimkan akibatnya: modal sesungguhnya
                 | per orang setelah biaya tetap dibagi rata. Itu yang
                 | menentukan apakah harganya masuk akal, dan itu yang tidak
                 | pernah terlihat kalau lemon hanya menerima modal_satuan.
                 */
                'biaya_tetap' => (int) ($this->biaya_tetap ?? 0),
                'modal_per_kepala' => $this->modal_per_kepala,
                'omzet' => $this->omzet,

                /*
                 | Potongan promonya ikut dikirim.
                 |
                 | Tanpa ini omzet terlihat lebih kecil daripada harga dikali
                 | jumlah peserta, dan admin yang menghitung sendiri menyangka
                 | ada yang salah. Angka yang tidak bisa dijelaskan lebih buruk
                 | daripada angka yang tidak ditampilkan.
                 */
                'potongan_promo' => (int) ($this->potongan_promo ?? 0),
                'modal' => $this->modal_total,
                'untung' => $this->keuntungan,
                'modal_terisi' => $this->modal_satuan !== null,
                'dihitung' => $this->status === 'lunas',
            ],
            /*
             | Penanda "pesanan ini diangsur", untuk daftar di lemon.
             |
             | Ada di baris daftar dan bukan cuma di halaman detail karena yang
             | membaca daftar sedang memutuskan siapa yang ditelepon hari ini.
             | Pesanan yang belum lunas pada H-20 berarti dua hal yang sangat
             | berbeda: ia menunggak, atau ia memang sedang menjalani jadwal
             | yang kita sendiri berikan. Menelepon yang kedua dengan nada yang
             | pertama merusak kesepakatan yang baru saja kita buat.
             |
             | Hanya muncul saat relasinya sengaja dimuat. Membaca rencananya
             | di sini tanpa itu berarti satu kueri per baris untuk penanda
             | yang belum tentu dipakai pemanggilnya.
             */
            'angsuran' => $this->when(
                $this->relationLoaded('angsuranAktif'),
                fn () => PenandaAngsuran::untuk(
                    $this->angsuranAktif,
                    (int) ($this->pembayaran_diterima ?? 0),
                ),
            ),
            'dibuat_pada' => $this->created_at?->toIso8601String(),
        ];
    }
}
