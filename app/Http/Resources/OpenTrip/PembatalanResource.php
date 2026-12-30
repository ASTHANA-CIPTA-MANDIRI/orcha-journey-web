<?php

namespace App\Http\Resources\OpenTrip;

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\BerkasRahasia;
use App\Support\PerkiraanPotongan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Pembatalan $resource
 */
class PembatalanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kode_pendaftaran' => $this->kode_pendaftaran,

            /*
             | Jenis pesanannya, sampai ke kategori paketnya.
             |
             | Sempat cuma dua: sewa kendaraan, atau "Open Trip" untuk segala
             | yang bukan sewa. Akibatnya pembatalan private trip dan study tour
             | ikut berlabel Open Trip — padahal ketiganya beda kebijakan
             | potongannya, dan admin yang menyaring "Open Trip" mendapat
             | rombongan sekolah di dalamnya.
             |
             | Paketnya sudah ikut termuat lewat with('pendaftaran.paket'), jadi
             | ini tidak menambah satu query pun per baris.
             */
            'jenis' => self::jenisPesanan($this->resource),
            'jenis_label' => self::labelJenis(self::jenisPesanan($this->resource)),
            'nama_pemohon' => $this->nama_pemohon,
            'whatsapp' => $this->whatsapp,
            'email' => $this->email,
            'alasan' => $this->alasan,
            'alasan_label' => $this->alasan_label,
            'penjelasan' => $this->penjelasan,
            'jumlah_dibatalkan' => $this->jumlah_dibatalkan,
            'rekening' => [
                'bank' => $this->bank,
                'nomor' => $this->nomor_rekening,
                'atas_nama' => $this->atas_nama_rekening,
            ],
            'status' => $this->status,
            'status_label' => $this->status_label,
            'catatan_admin' => $this->catatan_admin,

            /*
             | Alasan kenapa pengembaliannya MELAMPAUI tangga kebijakan.
             |
             | Terisi hanya pada yang benar-benar melampaui. Dikirim supaya
             | layar bisa menampilkannya di tempat angkanya — alasan yang
             | tersimpan tetapi tidak pernah terbaca sama saja tidak ada, dan
             | yang membacanya biasanya orang lain, berbulan-bulan kemudian.
             */
            'alasan_di_luar_kebijakan' => $this->alasan_di_luar_kebijakan,

            // Perkiraan potongan menurut tangga yang berlaku. Dikirim supaya
            // admin tidak menghitungnya ulang satu per satu — pertanyaan
            // pertama pada tiap pengajuan selalu "kembalinya berapa".
            //
            // Tetap perkiraan: yang menetapkan tim, karena ada hal yang tidak
            // diketahui sistem (biaya yang sudah terlanjur dibayarkan ke pihak
            // ketiga, kesepakatan menjadwal ulang).
            'perkiraan' => PerkiraanPotongan::untuk(
                $this->pesanan(),
                $this->potongan_ditetapkan,
                $this->jumlah_dibatalkan,
            ),
            'potongan_ditetapkan' => $this->potongan_ditetapkan,

            /*
             | Transfer pengembaliannya, sebagai PERISTIWA yang sudah terjadi.
             |
             | Dibedakan dari 'perkiraan' dan 'potongan_ditetapkan' di atas:
             | keduanya niat dan boleh berubah, yang ini uang yang sudah
             | berangkat dan tidak boleh berubah tanpa jejak. Dikirim
             | terpisah supaya layar tidak mungkin menampilkan yang satu
             | sambil mengira itu yang lain.
             */
            'pengembalian' => [
                'nominal' => $this->nominal_dikembalikan,
                'nominal_teks' => $this->nominal_dikembalikan === null
                    ? null
                    : 'Rp '.number_format($this->nominal_dikembalikan, 0, ',', '.'),
                'pada' => $this->dikembalikan_pada?->toDateString(),
                'bukti' => BerkasRahasia::tautan($this->bukti_transfer),
                'dicatat_oleh' => $this->dicatat_oleh,
                'tercatat' => $this->resource->pengembalianTercatat(),
                /*
                 | Ditransfer balik, atau disimpan jadi titipan.
                 |
                 | Dikirim sebagai NILAI, bukan disimpulkan layar dari ada
                 | tidaknya bukti transfer. Menyimpulkannya berarti setiap
                 | pengembalian yang buktinya belum sempat diunggah terbaca
                 | sebagai titipan — dan layar menampilkan "dana disimpan"
                 | untuk uang yang sebenarnya sudah berangkat.
                 */
                'cara' => $this->cara_pengembalian ?: 'transfer',
                'disimpan_jadi_titipan' => $this->resource->disimpanJadiTitipan(),
                'titipan_id' => $this->saldo_id,
            ],
            'pendaftaran' => $this->whenLoaded('pendaftaran', fn () => [
                'kode' => $this->pendaftaran?->kode,
                'nama_paket' => $this->pendaftaran?->nama_paket,
                'tanggal_berangkat' => $this->pendaftaran?->tanggal_berangkat?->toDateString(),
                'jumlah_peserta' => $this->pendaftaran?->jumlah_peserta,
            ]),

            // Pesanan yang dibatalkan, dalam satu bentuk untuk kedua jenisnya.
            // Halaman detail perlu tahu siapa pemesannya dan apa yang batal —
            // tanpa ini admin harus membuka halaman lain hanya untuk mencocokkan
            // nama pemohon dengan nama pemesan.
            'pesanan' => self::ringkasPesanan($this->pesanan()),

            // Riwayat pembayarannya ikut, karena itulah dasar angka yang akan
            // dikirim balik. Pengembalian yang dihitung tanpa melihat bukti
            // yang masuk adalah pengembalian yang menunggu dipersoalkan.
            'pembayaran' => KonfirmasiPembayaran::where('kode', $this->kode_pendaftaran)
                ->latest('id')
                ->get()
                ->map(fn (KonfirmasiPembayaran $bayar) => [
                    'id' => $bayar->id,
                    'jenis_label' => $bayar->jenis_label,
                    'nominal' => $bayar->nominal,
                    'nominal_formatted' => $bayar->nominal_formatted,
                    'tanggal_transfer' => $bayar->tanggal_transfer?->toDateString(),
                    'bank_pengirim' => $bayar->bank_pengirim,
                    'atas_nama_pengirim' => $bayar->atas_nama_pengirim,
                    'bukti' => BerkasRahasia::tautan($bayar->bukti),
                    'status' => $bayar->status,
                    'status_label' => $bayar->status_label,
                    'catatan_admin' => $bayar->catatan_admin,
                ])->all(),

            'dibuat_pada' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Pesanan yang dibatalkan, diringkas jadi satu bentuk untuk kedua jenisnya.
     *
     * Yang berbeda hanya isi barisnya — unit dan jadwal ambil untuk sewa, paket
     * dan tanggal berangkat untuk open trip. Tampilan di lemon tidak perlu
     * bercabang dua hanya karena sumbernya dua tabel.
     */
    /**
     * Jenis pesanan yang dibatalkan: sewa kendaraan, atau kategori paketnya.
     *
     * Kode "SK-" sudah cukup menandai sewa. Selebihnya dibaca dari kategori
     * paketnya; kalau pesanannya tidak ketemu — kode salah ketik — jatuh ke
     * open trip, sebutan yang paling sering benar.
     *
     * Daftar kategori yang diakui diambil dari config, BUKAN diketik di sini.
     * Dulu ketiganya diketik, dan saat kategori "Event Kantor" ditambahkan
     * pembatalan event kantor terbaca sebagai open trip tanpa galat apa pun —
     * diam-diam salah, dan salahnya baru kelihatan di laporan.
     */
    private static function jenisPesanan($pembatalan): string
    {
        if (str_starts_with((string) $pembatalan->kode_pendaftaran, 'SK-')) {
            return 'sewa_kendaraan';
        }

        $kategori = $pembatalan->pendaftaran?->paket?->category;

        return array_key_exists((string) $kategori, config('orcha.kategori_paket', []))
            ? (string) $kategori
            : 'open_trip';
    }

    private static function labelJenis(string $jenis): string
    {
        return $jenis === 'sewa_kendaraan'
            ? 'Sewa Kendaraan'
            : (config('orcha.kategori_paket')[$jenis] ?? 'Open Trip');
    }

    private static function ringkasPesanan($pesanan): ?array
    {
        if (! $pesanan) {
            return null;
        }

        $sewa = $pesanan instanceof PenyewaanKendaraan;

        return [
            'jenis' => $sewa ? 'sewa_kendaraan' : 'open_trip',
            'nama' => $pesanan->nama,
            'whatsapp' => $pesanan->whatsapp,
            'email' => $pesanan->email,
            'status' => $pesanan->status,
            'status_label' => $pesanan->status_label,
            'keterangan' => $sewa ? $pesanan->nama_kendaraan : $pesanan->nama_paket,
            'mulai' => $sewa
                ? $pesanan->jadwal_mulai?->toIso8601String()
                : $pesanan->tanggal_berangkat?->toIso8601String(),
            'jumlah_peserta' => $sewa ? null : $pesanan->jumlah_peserta,
            'durasi_label' => $sewa ? $pesanan->durasi_label : null,
        ];
    }
}
