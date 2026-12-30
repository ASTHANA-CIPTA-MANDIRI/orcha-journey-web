<?php

use App\Models\OpenTrip\Angsuran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Services\DokuCheckout;
use App\Support\MulaiPembayaranDoku;
use App\Support\PemilikPesanan;
use App\Support\RencanaAngsuran;
use App\Support\TagihanPesanan;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Halaman pembayaran pelanggan.
 *
 * Dulu halaman ini sebuah formulir: pelanggan mentransfer sendiri ke rekening
 * yang dikirim admin lewat WhatsApp, lalu mengunggah tangkapan layarnya untuk
 * dicek manusia. Seluruh jalur itu SUDAH DICABUT dari sisi publik.
 *
 * Yang menggantikannya bukan hanya kenyamanan. Bukti unggahan cuma klaim —
 * ia harus diperiksa satu per satu terhadap mutasi rekening, dan selama
 * pemeriksaan itu kursi pelanggan menggantung. Pembayaran lewat gerbang
 * memastikan uangnya sebelum halaman ini selesai memuat.
 *
 * Unggah bukti transfer tetap ada, tetapi HANYA DI SISI ADMIN (lemon):
 * pelanggan yang kesulitan membayar daring ditolong lewat percakapan, dan
 * admin yang mencatatkan pembayarannya sesudah mencocokkan mutasi sendiri.
 * Itu sengaja bukan sesuatu yang bisa dikerjakan orang tanpa admin — bedanya
 * persis di situ.
 */
new #[Layout('components.layouts.guest')] #[Title('Bayar Pesanan — Orcha Journey')] class extends Component
{
    public string $kode = '';

    /**
     * Empat digit terakhir nomor WhatsApp pemesan — kunci kedua.
     *
     * Lihat App\Support\PemilikPesanan untuk alasannya.
     */
    public string $empatDigit = '';

    /** dp | pelunasan */
    public string $jenis = 'dp';

    /** Begitu pelanggan memilih sendiri, sistem berhenti menebak. */
    public bool $jenisDipilihSendiri = false;

    /**
     * Kegagalan saat membuka halaman DOKU, untuk ditampilkan apa adanya.
     *
     * Sengaja tidak lewat addError(): ini bukan kesalahan pengisian yang
     * menempel pada satu kolom, melainkan kabar bahwa gerbangnya tidak bisa
     * dihubungi. Menggantungkannya di bawah salah satu isian membuat orang
     * mengira ada yang salah dengan ketikannya.
     */
    public string $galatBayar = '';

    /**
     * Sedang menanyakan "yakin membatalkan cicilan?".
     *
     * Dua langkah, bukan satu. Tombol batal yang langsung bekerja adalah
     * tombol yang menghapus jadwal seseorang karena salah tekan — dan yang
     * paling mungkin salah tekan justru yang paling tidak terbiasa dengan
     * layar, orang yang sama yang paling perlu jadwal itu.
     */
    public bool $tanyaBatalAngsuran = false;

    /**
     * Tagihan yang sudah dibuka di DOKU dan menunggu dilanjutkan pelanggan.
     *
     * Diisi bayar(), lalu digambar sebagai panel konfirmasi. Halaman TIDAK
     * langsung melompat ke DOKU, dan itu disengaja: kode uniknya baru
     * ditempelkan pada saat ini, dan pelanggan berhak melihat angka akhirnya
     * berikut asal-usulnya selagi masih di situs kami — bukan mendadak
     * menemukan nominal yang berbeda dari yang ia tekan, di halaman milik
     * pihak lain.
     *
     * @var array{invoice: string, label: string, pokok: int, kode_unik: int, nominal: int, url: string}|null
     */
    public ?array $siapBayar = null;

    public function mount(): void
    {
        $this->kode = strtoupper(trim((string) request()->query('kode', '')));

        // Tautan dari surat pendaftaran sudah membawa kodenya, jadi pilihan
        // yang pantas sudah bisa ditentukan sebelum halaman tampil.
        $this->selaraskanJenis();
    }

    /** Digitnya diketik belakangan, jadi pemeriksaannya harus ikut berjalan. */
    public function updatedEmpatDigit(): void
    {
        $this->updatedKode();
    }

    public function updatedKode(): void
    {
        $this->kode = strtoupper(trim($this->kode));
        $this->selaraskanJenis();
    }

    public function updatedJenis(): void
    {
        $this->jenisDipilihSendiri = true;
    }

    /**
     * Membuka halaman pembayaran DOKU, lalu mengantar pelanggan ke sana.
     *
     * Perhatikan yang TIDAK dikirim ke sini: nominalnya. Angka yang ditagihkan
     * dihitung ulang di server dari tagihan yang tersimpan (lihat
     * MulaiPembayaranDoku). Dulu nominal memang datang dari peramban, dan itu
     * tidak apa-apa karena ia cuma laporan yang nanti dicocokkan admin. Di
     * sini angkanya adalah yang benar-benar akan ditagihkan, jadi menerimanya
     * dari peramban sama saja membiarkan orang menentukan harganya sendiri.
     */
    public function bayar(): void
    {
        $this->galatBayar = '';

        $pesanan = $this->pesanan();

        if (! $pesanan) {
            $this->addError('kode', __('Pesanan tidak ditemukan. Periksa lagi kode pesanan dan 4 digit terakhir nomor WhatsApp Anda.'));

            return;
        }

        // Jenis yang tidak sedang ditawarkan ditolak, bukan diam-diam
        // diperbaiki: pelanggan yang mengirimkannya tidak sedang menekan
        // tombol di halaman ini, dan menuruti kiriman semacam itu berarti
        // membiarkan orang memilih sendiri berapa yang ia bayar.
        if (! array_key_exists($this->jenis, $this->pilihanBayar())) {
            $this->galatBayar = __('Pilihan pembayaran itu tidak tersedia untuk pesanan ini.');

            return;
        }

        /*
         | Dibatasi, meski tiap percobaan cuma membuat baris "menunggu" yang
         | tidak mempengaruhi tagihan.
         |
         | Yang dijaga bukan basis data kita, melainkan kuota panggilan ke
         | DOKU: satu skrip yang menekan tombol ini berulang kali menghabiskan
         | jatah permintaan yang dibutuhkan pelanggan yang sungguhan sedang
         | membayar. Batasnya longgar — dua belas per jam cukup untuk orang
         | yang berganti pikiran soal channel beberapa kali.
         */
        $kunci = 'bayar-doku:'.request()->ip();

        if (RateLimiter::tooManyAttempts($kunci, 12)) {
            $this->galatBayar = __('Terlalu banyak percobaan pembayaran dari perangkat ini. ')
                .__('Coba lagi nanti, atau hubungi kami lewat WhatsApp.');

            return;
        }
        RateLimiter::hit($kunci, 3600);

        try {
            $bayar = MulaiPembayaranDoku::untuk($pesanan, $this->jenis);
        } catch (RuntimeException $e) {
            $this->galatBayar = $e->getMessage();

            return;
        }

        $this->siapBayar = [
            'invoice' => $bayar->invoice,
            'label' => $this->pilihanBayar()[$this->jenis]['label'] ?? 'Pembayaran',
            'pokok' => $bayar->nominal_pokok,
            'kode_unik' => $bayar->kode_unik,
            'nominal' => $bayar->nominal,
            'url' => (string) $bayar->url,
        ];
    }

    /** Kembali memilih; tagihan yang telanjur dibuka dibiarkan kedaluwarsa sendiri. */
    public function ulangi(): void
    {
        $this->siapBayar = null;
        $this->galatBayar = '';
    }

    /**
     | Pilihan bayar bertahap yang boleh diambil pelanggan untuk pesanan ini.
     |
     | Kosong berarti tidak ditawarkan sama sekali — dan itu yang terjadi pada
     | sebagian besar pesanan. Syaratnya empat, masing-masing karena alasannya
     | sendiri:
     |
     |  - belum ada rencana yang berjalan (satu pesanan satu rencana);
     |  - BELUM ADA pembayaran yang masuk. RencanaAngsuran::susun() menyusun
     |    jadwalnya dari TOTAL tagihan, bukan dari sisanya — menerbitkannya
     |    setelah uang muka masuk akan menagih uang muka itu untuk kedua
     |    kalinya;
     |  - tagihannya belum lunas;
     |  - sistem mengizinkan minimal dua termin. Batasnya gabungan tangga
     |    harga dan kalender; lihat RencanaAngsuran::maksTermin().
     *
     * @return array<int, array<string, mixed>>
     */
    public function pilihanAngsuran(): array
    {
        $pesanan = $this->pesanan();

        if (! $pesanan) {
            return [];
        }

        $tagihan = TagihanPesanan::untuk($pesanan);

        if ($tagihan === [] || $tagihan['lunas'] || $tagihan['sudah'] > 0) {
            return [];
        }

        if (Angsuran::aktifUntuk($pesanan->kode)) {
            return [];
        }

        $pilihan = [];

        // Lantainya DITANYAKAN, tidak ditulis 2 di sini: sejak 22 Des 2026
        // sewa berlantai 3 (uang muka + 2 cicilan). Halaman ini memang cuma
        // melayani trip, tempat lantainya masih 2 — tetapi angka yang
        // diketik tetap angka yang suatu hari berbeda dari yang dipakai
        // susun() menolak, dan selisih itu muncul sebagai pilihan kosong
        // tanpa sebab.
        for ($n = RencanaAngsuran::minTermin($pesanan); $n <= RencanaAngsuran::maksTermin($pesanan); $n++) {
            $jadwal = RencanaAngsuran::susun($pesanan, $n);

            if ($jadwal !== []) {
                $pilihan[] = ['jumlah' => $n, 'termin' => $jadwal];
            }
        }

        return $pilihan;
    }

    /**
     * Pelanggan memilih bayar bertahap.
     *
     * Lewat RencanaAngsuran::terbitkan() — jalan yang SAMA PERSIS dengan yang
     * dipakai admin dari lemon. Ia memeriksa ulang kelayakannya di sisi
     * server: jumlah termin yang sah lima menit lalu bisa tidak sah hari ini
     * bila tanggal berangkatnya digeser, dan tombol di layar bukan alasan
     * untuk menerbitkan jadwal yang tidak muat.
     */
    public function pilihAngsuran(int $jumlahTermin): void
    {
        $pesanan = $this->pesanan();

        if (! $pesanan) {
            return;
        }

        $tagihan = TagihanPesanan::untuk($pesanan);

        // Penjagaan yang sama dengan pilihanAngsuran(), diulang DI SINI karena
        // yang menekan tombol belum tentu melihat layar yang masih berlaku.
        if ($tagihan === [] || $tagihan['lunas'] || $tagihan['sudah'] > 0 || Angsuran::aktifUntuk($pesanan->kode)) {
            $this->galatBayar = 'Pembayaran bertahap tidak bisa dipakai untuk pesanan ini lagi.';

            return;
        }

        $rencana = RencanaAngsuran::terbitkan($pesanan, $jumlahTermin, 'pelanggan');

        if (! $rencana) {
            $this->galatBayar = 'Pilihan itu sudah tidak tersedia. Silakan pilih yang lain.';

            return;
        }

        $this->jenis = 'angsuran';
        $this->jenisDipilihSendiri = true;
    }

    /**
     * Boleh membatalkan cicilan selama BELUM ADA uang yang masuk.
     *
     * Batasnya di situ, bukan di "termin pertama belum lunas": begitu ada
     * rupiah pertama yang diterima, uang itu sudah tercatat sebagai pembayaran
     * termin — membatalkan jadwalnya sesudah itu membuat uang yang sudah masuk
     * kehilangan keterangan untuk apa ia dibayarkan. Yang terlanjur mencicil
     * dan ingin berubah tetap bisa, lewat admin, yang memang punya wewenang
     * merapikannya.
     */
    public function bolehBatalkanAngsuran(): bool
    {
        $pesanan = $this->pesanan();

        if (! $pesanan || ! Angsuran::aktifUntuk($pesanan->kode)) {
            return false;
        }

        $tagihan = TagihanPesanan::untuk($pesanan);

        return $tagihan !== [] && ! $tagihan['lunas'] && $tagihan['sudah'] === 0;
    }

    /**
     * Batalkan cicilan, kembali ke pilihan uang muka / bayar lunas.
     *
     * Rencananya DITANDAI batal, tidak dihapus: saat belakangan ada yang
     * dipersoalkan, yang perlu dijawab adalah "dulu dijanjikan apa".
     *
     * Tagihannya sendiri tidak berubah sama sekali — yang hilang cuma
     * jadwalnya, dan sisanya kembali jatuh tempo H-5 seperti pesanan biasa.
     */
    /**
     * Membuka pertanyaan "yakin?"; belum mengubah apa pun.
     *
     * NAMANYA SENGAJA BERBEDA dari properti $tanyaBatalAngsuran. Metode dan
     * properti bernama sama membuat wire:click="tanyaBatalAngsuran" tidak
     * memanggil metodenya sama sekali: tombolnya ditekan, Livewire menjawab
     * dengan gembira, dan tidak terjadi apa pun — tanpa satu pun galat, di
     * peramban maupun di log.
     */
    public function mintaBatalAngsuran(): void
    {
        $this->tanyaBatalAngsuran = $this->bolehBatalkanAngsuran();
    }

    public function urungBatalAngsuran(): void
    {
        $this->tanyaBatalAngsuran = false;
    }

    public function batalkanAngsuran(): void
    {
        $pesanan = $this->pesanan();

        // Diperiksa ulang DI SINI: yang menekan tombol belum tentu melihat
        // layar yang masih berlaku, dan pembayaran bisa masuk di sela itu.
        if (! $pesanan || ! $this->bolehBatalkanAngsuran()) {
            $this->galatBayar = 'Cicilan ini tidak bisa dibatalkan lagi. Hubungi kami lewat WhatsApp.';

            return;
        }

        Angsuran::aktif()->where('kode', $pesanan->kode)->update(['dibatalkan_pada' => now()]);

        $this->jenis = 'dp';
        $this->jenisDipilihSendiri = false;
        $this->siapBayar = null;
        $this->tanyaBatalAngsuran = false;

        /*
         | Pesannya lewat $galatBayar yang memang TERGAMBAR di layar ini,
         | bukan lewat dispatch('cek-error') — nama peristiwa itu kebiasaan
         | dari proyek lain, dan di sini tidak ada satu pun penangkapnya.
         | Pesan yang dikirim ke peristiwa yang tak bertelinga hilang tanpa
         | jejak: pelanggan menekan tombol, tidak terjadi apa-apa, dan tidak
         | ada galat yang memberi tahu siapa pun.
         */

        $this->galatBayar = '';
    }

    /**
     * Pesanan yang kodenya cocok DAN nomornya cocok.
     *
     * Kode saja tidak cukup. Halaman ini menampilkan posisi tagihan begitu
     * kodenya dikenali, jadi kode yang ditebak dengan beruntung ikut memberi
     * tahu siapa orangnya, ikut trip apa, dan berapa sisa utangnya — dan
     * kodenya memang bisa ditebak (lihat App\Support\PemilikPesanan).
     */
    private function pesanan(): PendaftaranOpenTrip|PenyewaanKendaraan|null
    {
        return PemilikPesanan::cariTerbatas($this->kode, $this->empatDigit, request()->ip());
    }

    /**
     * Menyetel jenis pembayaran ke yang paling masuk akal untuk pesanan ini.
     *
     * Berhenti bekerja begitu pelanggan memilih sendiri. Pilihan yang berubah
     * sendiri setelah ditekan adalah cara tercepat membuat orang berhenti
     * mempercayai angka di layar — dan yang sedang dibaca di sini adalah
     * angka yang akan keluar dari rekeningnya.
     */
    private function selaraskanJenis(): void
    {
        if ($this->jenisDipilihSendiri) {
            return;
        }

        $pilihan = $this->pilihanBayar();

        if ($pilihan === [] || array_key_exists($this->jenis, $pilihan)) {
            return;
        }

        $this->jenis = (string) array_key_first($pilihan);
    }

    /**
     * Pilihan pembayaran yang pantas ditawarkan, berikut angkanya.
     *
     * Dihitung di satu tempat lalu dipakai tiga kali — untuk menggambar
     * tombolnya, untuk menentukan pilihan bawaannya, dan untuk memeriksa
     * pilihan yang dikirim balik. Dua hitungan terpisah untuk pertanyaan yang
     * sama adalah asal celah tempat tombol menawarkan satu angka sementara
     * server menagihkan angka lain.
     *
     * Angkanya HARGA APA ADANYA, tanpa kode unik.
     *
     * Kode unik ditempelkan belakangan, saat percobaan bayarnya dibuat.
     * Menampilkannya sudah tertempel di sini membuat pelanggan membandingkan
     * dua angka ganjil yang tidak ia mengerti asalnya, tepat pada langkah
     * ketika yang ia butuhkan cuma satu perbandingan: uang muka atau lunas.
     *
     * @return array<string, array{label: string, keterangan: string, pokok: int}>
     */
    private function pilihanBayar(): array
    {
        $pesanan = $this->pesanan();
        $tagihan = TagihanPesanan::untuk($pesanan);

        if (! $pesanan || $tagihan === [] || $tagihan['lunas']) {
            return [];
        }

        $susun = function (string $jenis, string $label, string $keterangan) use ($tagihan): ?array {
            $pokok = TagihanPesanan::nominalUntukJenis($tagihan, $jenis);

            if (! $pokok || $pokok < 1000) {
                return null;
            }

            return [
                'label' => $label,
                'keterangan' => $keterangan,
                'pokok' => $pokok,
            ];
        };

        /*
         | Pesanan berencana angsuran hanya menawarkan SATU pilihan: termin
         | yang jatuh tempo berikutnya.
         |
         | Menyodorkan "bayar lunas" di sebelahnya membatalkan gunanya
         | keringanan — yang meminta angsuran justru orang yang tidak sanggup
         | membayar sekaligus, dan tombol itu cuma mengingatkannya pada hal
         | yang sedang ia hindari. Yang ingin melunasi lebih awal tetap bisa,
         | lewat admin.
         */
        $rencana = Angsuran::aktifUntuk($pesanan->kode);
        $termin = RencanaAngsuran::terminBerikutnya($rencana);

        if ($termin) {
            return ['angsuran' => [
                'label' => $termin['urutan'] === 1 ? __('Uang Muka') : __('Angsuran ke-:ke', ['ke' => $termin['urutan'] - 1]),
                'keterangan' => __('Jatuh tempo :tanggal.', ['tanggal' => $termin['jatuh_tempo']->translatedFormat('j F Y')]),
                'pokok' => $termin['kurang'],
            ]];
        }

        /*
         | Uang muka berhenti ditawarkan saat uang muka itu TERTUTUP — bukan
         | saat ada uang masuk.
         |
         | Bentuk lamanya "$tagihan['sudah'] > 0", dengan alasan yang masih
         | berlaku: menawarkan "DP" kepada orang yang sudah membayar DP cuma
         | membingungkan. Yang tidak diperhitungkan adalah uang masuk yang
         | TIDAK menutup uang mukanya — titipan saldo yang dipakaikan admin,
         | dan transfer bulat yang kurang sedikit.
         |
         | Akibatnya persis kebalikan dari maksudnya: pesanan dengan uang muka
         | Rp 500.000 yang terbantu titipan Rp 300.000 kehilangan pilihan
         | "bayar Rp 200.000" dan hanya disodori "Lunasi Sisa Rp 700.000" —
         | seluruh sisa tagihan, kepada orang yang sebenarnya tinggal
         | menggenapi uang mukanya. Terukur 30 Des 2026, lihat
         | TagihanDibantuTitipanTest.
         */
        $dpTertutup = $tagihan['sudah'] >= $tagihan['dp'];

        if ($dpTertutup) {
            return array_filter(['pelunasan' => $susun(
                'pelunasan', __('Lunasi Sisa'), __('Sisa tagihan Anda.')
            )]);
        }

        // Uang muka yang sudah terbantu sebagian disebut apa adanya: yang
        // ditagih kekurangannya, dan angka pembantunya ikut disebut supaya
        // tidak terbaca sebagai uang muka yang tiba-tiba mengecil.
        [$labelDp, $keteranganDp] = $tagihan['sudah'] > 0
            ? [
                __('Sisa Uang Muka'),
                __('Uang muka :dp, sudah masuk :sudah.', [
                    'dp' => $tagihan['dp_teks'],
                    'sudah' => $tagihan['sudah_teks'],
                ]),
            ]
            : [
                __('Uang Muka :persen%', ['persen' => $tagihan['dp_persen']]),
                __('Kursi ditahan setelah uang muka masuk.'),
            ];

        return array_filter([
            'dp' => $susun('dp', $labelDp, $keteranganDp),
            'pelunasan' => $susun('pelunasan', __('Bayar Lunas'), __('Sekali bayar, selesai.')),
        ]);
    }

    public function with(): array
    {
        $pesanan = $this->pesanan();

        return [
            'pesanan' => $pesanan,
            'tagihan' => TagihanPesanan::untuk($pesanan),

            /*
             | Gerbang mati BUKAN berarti kembali ke formulir unggahan.
             |
             | Formulir itu sudah dicabut dari sisi publik, dan menghidupkannya
             | kembali diam-diam saat gerbangnya bermasalah justru memulihkan
             | persis hal yang hendak dihilangkan: pembayaran yang dinyatakan
             | lewat gambar, dicek manusia, sementara kursinya menggantung.
             |
             | Yang ditampilkan sebagai gantinya adalah kabar jujur berikut
             | jalan keluarnya — hubungi admin, dan admin yang mencatatkan
             | pembayarannya dari sisi dalam.
             */
            'gerbangAktif' => app(DokuCheckout::class)->aktif(),
            'pilihanBayar' => $this->pilihanBayar(),

            // Jadwal ditampilkan seluruhnya, bukan hanya termin berikutnya:
            // yang sedang kesulitan keuangan perlu melihat seluruh
            // kewajibannya untuk merencanakan, bukan disodori satu per satu.
            'jadwalAngsuran' => RencanaAngsuran::posisi(
                $pesanan ? Angsuran::aktifUntuk($pesanan->kode) : null
            ),
        ];
    }
}; ?>

@php
    $wa = 'https://api.whatsapp.com/send?phone=' . config('orcha.whatsapp');
@endphp

<div>
    <x-page-hero :title="__('Bayar Pesanan')" eyebrow="Pembayaran Online"
        subtitle="{{ __('Bayar uang muka atau pelunasan langsung di sini — lewat transfer bank, QRIS, atau dompet digital.') }}"
        image="images/HERO/form-konfirmasi-pembayaran.webp" />

    {{-- rak-panel + panel-orcha: bahasa rupa yang SAMA dengan beranda dan
         halaman paket.

         Sebelumnya halaman ini berdiri sendiri: `section-orcha` di atas latar
         putih memberi jarak atas clamp(4rem, 9vw, 8.5rem) — pada layar lebar
         itu bidang kosong setinggi 130px antara kepala halaman dan isi
         pertama — dan kotak-kotaknya memakai .card-orcha yang sudutnya lebih
         tajam dan bingkainya kebiruan. Berdampingan dengan halaman lain,
         halaman inilah yang terbaca "belum selesai dirapikan". --}}
    <div class="container-orcha rak-panel pb-6">
        <div class="grid gap-4 sm:gap-5 lg:grid-cols-12">

                <div class="lg:col-span-8">
                    @if ($gerbangAktif)
                        <div class="panel-orcha reveal space-y-7">
                            @include('livewire.public.open-trip.partials.pencari-pesanan')

                            @if ($galatBayar)
                                <div
                                    class="p-4 text-sm border rounded-2xl border-red-200 bg-red-50 text-red-800">
                                    {{ $galatBayar }}
                                    <a href="{{ $wa }}" target="_blank" rel="noopener"
                                        class="font-semibold underline">{{ __('Hubungi kami lewat WhatsApp') }}</a>
                                    {{ __('bila berulang.') }}
                                </div>
                            @endif

                            @if ($siapBayar)
                                {{-- Langkah terakhir sebelum meninggalkan situs.

                                     Di sinilah kode uniknya muncul — sesudah dipilih, bukan
                                     sebelumnya. Angka ganjil di ujung nominal akan disangka
                                     salah hitung kalau tidak diterangkan, dan orang yang
                                     mengira begitu berhenti untuk bertanya, tepat pada
                                     langkah yang paling tidak boleh terputus. --}}
                                <div class="p-5 border-2 rounded-2xl border-orcha-ocean bg-orcha-foam/50 sm:p-6">
                                    <p class="text-sm font-bold text-orcha-ocean">{{ $siapBayar['label'] }}</p>

                                    <p class="mt-1 text-xs font-semibold tracking-wide uppercase text-slate-500">
                                        {{ __('Total yang harus dibayar') }}
                                    </p>
                                    <p class="text-3xl font-bold font-heading text-orcha-navy">
                                        Rp {{ number_format($siapBayar['nominal'], 0, ',', '.') }}
                                    </p>

                                    <dl class="pt-4 mt-4 space-y-1 text-sm border-t border-white/70">
                                        <div class="flex justify-between">
                                            <dt class="text-slate-600">{{ __('Tagihan') }}</dt>
                                            <dd class="font-semibold text-orcha-navy">
                                                Rp {{ number_format($siapBayar['pokok'], 0, ',', '.') }}
                                            </dd>
                                        </div>
                                        <div class="flex justify-between">
                                            <dt class="text-slate-600">{{ __('Kode unik') }}</dt>
                                            <dd class="font-semibold text-orcha-ocean">
                                                + {{ number_format($siapBayar['kode_unik'], 0, ',', '.') }}
                                            </dd>
                                        </div>
                                    </dl>

                                    <p class="mt-3 text-sm text-slate-600">
                                        {{ __('Kode unik') }} <strong>{{ $siapBayar['kode_unik'] }}</strong> {{ __('adalah penanda pembayaran ini supaya langsung kami kenali. Harga pesanan Anda tidak naik.') }}
                                    </p>

                                    <p class="mt-2 text-xs text-slate-500">
                                        {{ __('Nomor tagihan:') }} <span class="font-mono">{{ $siapBayar['invoice'] }}</span>
                                    </p>

                                    {{-- Tautan biasa, bukan tombol Livewire.

                                         Alamat DOKU-nya sudah ada di tangan; melompatinya lewat
                                         satu perjalanan bolak-balik ke server hanya menambah satu
                                         titik yang bisa gagal, tepat sebelum uang berpindah. --}}
                                    <a href="{{ $siapBayar['url'] }}" class="w-full mt-5 btn-orcha btn-orcha-primary">
                                        {{ __('Lanjutkan ke Pembayaran') }}
                                    </a>

                                    <button type="button" wire:click="ulangi"
                                        class="w-full mt-2 text-sm font-semibold text-slate-500 hover:text-orcha-ocean">
                                        {{ __('Ganti pilihan') }}
                                    </button>
                                </div>
                            @elseif ($pilihanBayar)
                                {{-- Jadwal angsuran, bila pesanan ini mendapatkannya.

                                     Ditampilkan SELURUHNYA, bukan hanya termin
                                     berikutnya. Yang sedang kesulitan keuangan perlu
                                     melihat seluruh kewajibannya untuk merencanakan;
                                     disodori satu per satu ia tidak pernah tahu kapan
                                     ini berakhir. --}}
                                @if ($jadwalAngsuran)
                                    @php
                                        $lunasTermin = collect($jadwalAngsuran)->where('status', 'lunas')->count();
                                        $totalTermin = count($jadwalAngsuran);
                                        // 'kurang' sudah KUMULATIF — termin ke-3 memuat
                                        // kekurangan termin ke-2 di dalamnya. Menjumlahkannya
                                        // menghitung uang yang sama dua kali, dan angka sisa yang
                                        // lebih besar daripada tagihannya adalah jenis salah yang
                                        // membuat orang berhenti percaya seluruh halaman.
                                        $sisaTermin = (int) collect($jadwalAngsuran)->max('kurang');
                                        // Termin terdekat yang belum tertutup — satu-satunya baris
                                        // yang menuntut tindakan, jadi satu-satunya yang ditonjolkan.
                                        $terminBerikutnya = collect($jadwalAngsuran)->firstWhere('status', '!=', 'lunas')['urutan'] ?? null;
                                    @endphp

                                    <div class="mb-7">
                                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                                            <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span>
                                                {{ __('Angsuran') }}</p>
                                            <h2 class="mt-3 judul-panel-kecil">{{ __('Jadwal angsuran Anda.') }}</h2>

                                            {{-- Ringkasan sebelum daftarnya.

                                                 Yang membuka halaman ini sedang menjawab satu
                                                 pertanyaan: saya masih harus bayar berapa. Menyuruhnya
                                                 menjumlahkan sendiri tiga baris di bawah adalah
                                                 pekerjaan yang bisa kita kerjakan untuknya, dan
                                                 hasilnya tidak akan salah hitung. --}}
                                            <p class="text-sm font-semibold text-slate-500">
                                                <span class="text-emerald-700">{{ $lunasTermin }} dari {{ $totalTermin }}</span> termin lunas
                                                @if ($sisaTermin > 0)
                                                    · sisa <span class="text-orcha-navy">Rp {{ number_format($sisaTermin, 0, ',', '.') }}</span>
                                                @endif
                                            </p>
                                        </div>

                                        {{-- Keadaan tiap termin ditandai TIGA kali: garis warna di
                                             tepi kiri, ikon, dan pilnya. Berlebihan dengan sengaja —
                                             yang membaca halaman ini sedang cemas soal uang, dan
                                             satu pil kecil di pojok kanan terlewat persis saat ia
                                             paling perlu terbaca. Garis tepinya juga yang membuat
                                             seluruh jadwal terbaca dalam sekali sapu, tanpa
                                             membaca satu kata pun. --}}
                                        <ul class="mt-4 overflow-hidden border divide-y divide-slate-100 rounded-2xl border-orcha-mist">
                                            @foreach ($jadwalAngsuran as $baris)
                                                <li @class([
                                                    'flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-l-4',
                                                    'border-l-emerald-500 bg-emerald-50/60' => $baris['status'] === 'lunas',
                                                    'border-l-red-500 bg-red-50/60' => $baris['status'] === 'telat',
                                                    // Kedua cabang ini SALING MENIADAKAN dengan
                                                    // sengaja. Menempelkan dua kelas border-l pada
                                                    // elemen yang sama membuat warnanya ditentukan
                                                    // urutan di berkas CSS terbangun, bukan oleh
                                                    // niat yang tertulis di sini — dan urutan itu
                                                    // bisa berubah tanpa satu pun baris blade
                                                    // disentuh.
                                                    'border-l-slate-200' =>
                                                        $baris['status'] === 'menunggu' && $baris['urutan'] !== $terminBerikutnya,
                                                    // Termin yang sedang ditagih diberi biru yang
                                                    // sama dengan kartu di bawahnya — keduanya
                                                    // bicara tentang uang yang sama.
                                                    'border-l-orcha-ocean bg-orcha-foam/50' =>
                                                        $baris['status'] === 'menunggu' && $baris['urutan'] === $terminBerikutnya,
                                                ])>
                                                    <div class="flex items-start gap-2.5">
                                                        @if ($baris['status'] === 'lunas')
                                                            <x-heroicon-s-check-circle class="w-5 h-5 mt-0.5 shrink-0 text-emerald-600" />
                                                        @elseif ($baris['status'] === 'telat')
                                                            <x-heroicon-s-exclamation-triangle class="w-5 h-5 mt-0.5 shrink-0 text-red-600" />
                                                        @else
                                                            <x-heroicon-o-clock class="w-5 h-5 mt-0.5 shrink-0 text-slate-400" />
                                                        @endif

                                                        <div>
                                                            <p class="font-bold text-orcha-navy">
                                                                {{-- Nama terminnya dari satu tempat, bukan dirakit
                                                                     di sini. Surat tanda terima menyebut termin yang
                                                                     sama, dan penamaan yang dirakit dua kali akan
                                                                     berbeda suatu saat — pelanggan lalu membaca
                                                                     "Angsuran ke-1" di email untuk baris yang di
                                                                     layar ini bernama "Uang muka". --}}
                                                                {{ \App\Support\RencanaAngsuran::labelTermin($baris['urutan']) }}

                                                                @if ($baris['status'] !== 'lunas' && $baris['urutan'] === $terminBerikutnya)
                                                                    <span class="ml-1 text-xs font-bold align-middle text-orcha-ocean">{{ __('← giliran ini') }}</span>
                                                                @endif
                                                            </p>
                                                            <p class="text-sm text-slate-500">
                                                                Jatuh tempo {{ $baris['jatuh_tempo']->translatedFormat('j F Y') }}
                                                            </p>
                                                        </div>
                                                    </div>

                                                    <div class="text-right">
                                                        <p @class([
                                                            'font-bold',
                                                            // Yang sudah lunas tidak perlu menuntut
                                                            // perhatian lagi; angkanya dipudarkan
                                                            // supaya yang belum dibayar menonjol
                                                            // tanpa harus dibuat lebih besar.
                                                            'text-slate-400 line-through' => $baris['status'] === 'lunas',
                                                            'text-orcha-navy' => $baris['status'] !== 'lunas',
                                                        ])>
                                                            Rp {{ number_format($baris['nominal'], 0, ',', '.') }}
                                                        </p>
                                                        <span @class([
                                                            'inline-flex items-center gap-1 mt-0.5 text-xs font-bold px-2 py-0.5 rounded-full',
                                                            'bg-emerald-100 text-emerald-800' => $baris['status'] === 'lunas',
                                                            'bg-red-100 text-red-800' => $baris['status'] === 'telat',
                                                            'bg-slate-100 text-slate-600' => $baris['status'] === 'menunggu',
                                                        ])>
                                                            {{ ['lunas' => __('Sudah dibayar'), 'telat' => __('Lewat jatuh tempo'), 'menunggu' => __('Belum dibayar')][$baris['status']] }}
                                                        </span>
                                                    </div>
                                                </li>
                                            @endforeach
                                        </ul>

                                        @if (collect($jadwalAngsuran)->where('status', 'telat')->isNotEmpty())
                                            {{-- Yang terlewat disebutkan sekali lagi di luar daftar.
                                                 Nadanya sengaja tenang: yang menunggak tahu ia
                                                 menunggak, dan kalimat yang menghakimi membuatnya
                                                 menghindari kami — persis kebalikan dari yang kita
                                                 butuhkan. --}}
                                            <p class="px-4 py-3 mt-3 text-sm font-semibold text-red-800 border border-red-200 bg-red-50 rounded-xl">
                                                {{ __('Ada termin yang sudah lewat jatuh tempo. Silakan selesaikan lewat tombol di bawah, atau hubungi kami bila perlu penyesuaian jadwal.') }}
                                            </p>
                                        @endif

                                        {{-- Batal mencicil — selama BELUM ADA uang yang masuk.

                                             Sesudah rupiah pertama diterima, uang itu sudah tercatat
                                             sebagai pembayaran termin; membatalkan jadwalnya membuat
                                             uang yang sudah masuk kehilangan keterangan untuk apa ia
                                             dibayarkan. Yang terlanjur mencicil tetap bisa berubah
                                             lewat admin.

                                             Rupanya sengaja TENANG — tautan biasa, bukan tombol
                                             merah. Membatalkan cicilan bukan tindakan berbahaya,
                                             cuma berpindah pikiran, dan tombol yang menakutkan
                                             membuat orang menghindari halaman ini sama sekali. --}}
                                        @if ($this->bolehBatalkanAngsuran())
                                            {{-- TOMBOL, bukan tautan kecil.

                                                 Sebagai tautan tenang di bawah jadwal, jalan keluar ini
                                                 tidak terlihat oleh orang yang tidak terbiasa dengan
                                                 layar — dan merekalah yang paling mungkin berubah
                                                 pikiran lalu tidak tahu harus berbuat apa, selain
                                                 menelepon. Jalan keluar yang tidak terlihat sama saja
                                                 dengan tidak ada.

                                                 DUA LANGKAH: tombolnya membuka pertanyaan dulu, baru
                                                 yang kedua benar-benar membatalkan. Tombol batal yang
                                                 langsung bekerja menghapus jadwal orang karena salah
                                                 tekan, dan yang paling mungkin salah tekan justru yang
                                                 paling perlu jadwal itu. --}}
                                            <div class="p-4 mt-4 border rounded-2xl border-[#e4d7c3] bg-[#fbf6ef] sm:p-5">
                                                @if ($tanyaBatalAngsuran)
                                                    <p class="font-bold text-orcha-navy">
                                                        {{ __('Yakin membatalkan cicilan?') }}
                                                    </p>
                                                    <p class="mt-1.5 text-sm text-slate-600">
                                                        Jadwal {{ count($jadwalAngsuran) }} termin di atas dihapus.
                                                        Pesanan Anda tetap aman — Anda kembali memilih uang muka
                                                        atau bayar lunas, dan pelunasannya kembali paling lambat
                                                        H-{{ config('orcha.pembayaran.pelunasan_hari_sebelum') }}
                                                        sebelum berangkat.
                                                    </p>

                                                    <div class="flex flex-col gap-2.5 mt-4 sm:flex-row">
                                                        <button type="button" wire:click="batalkanAngsuran"
                                                            wire:loading.attr="disabled" wire:target="batalkanAngsuran"
                                                            class="btn-orcha btn-orcha-outline !py-2.5 !text-sm">
                                                            <x-heroicon-o-arrow-uturn-left class="w-4 h-4" />
                                                            <span wire:loading.remove
                                                                wire:target="batalkanAngsuran">{{ __('Ya, batalkan cicilan') }}</span>
                                                            <span wire:loading
                                                                wire:target="batalkanAngsuran">{{ __('Membatalkan…') }}</span>
                                                        </button>

                                                        {{-- "Tidak jadi" ditaruh SESUDAH tombol batal dan dibuat
                                                             lebih menonjol: yang membuka pertanyaan ini sebagian
                                                             hanya ingin membacanya, dan jalan kembali harus
                                                             paling gampang ditemukan. --}}
                                                        <button type="button" wire:click="urungBatalAngsuran"
                                                            class="btn-orcha btn-orcha-sun !py-2.5 !text-sm">
                                                            {{ __('Tidak jadi, lanjutkan cicilan') }}
                                                        </button>
                                                    </div>
                                                @else
                                                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                                        <p class="text-sm text-slate-600">
                                                            {{ __('Berubah pikiran? Cicilan ini masih bisa dibatalkan karena belum ada pembayaran yang masuk.') }}
                                                        </p>

                                                        <button type="button" wire:click="mintaBatalAngsuran"
                                                            class="shrink-0 btn-orcha btn-orcha-outline !py-2.5 !text-sm">
                                                            <x-heroicon-o-arrow-uturn-left class="w-4 h-4" />
                                                            {{ __('Batalkan Cicilan') }}
                                                        </button>
                                                    </div>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                @endif

                                <div>
                                    {{-- Kepala bagian berbentuk sama dengan panel beranda. Judul
                                         telanjang di tengah panel yang kepalanya berlabel membuat
                                         bagian ini terbaca seperti potongan dari halaman lain. --}}
                                    <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span>
                                        {{ $jadwalAngsuran ? __('Termin') : __('Nominal') }}</p>
                                    <h2 class="mt-3 judul-panel-kecil">
                                        {{ $jadwalAngsuran ? __('Bayar termin berikutnya.') : __('Pilih pembayaran.') }}
                                    </h2>

                                    {{-- Kartu, bukan dropdown.

                                         Yang dipilih di sini menentukan berapa uang yang keluar dari
                                         rekening orang, dan angkanya harus terbaca SEBELUM memilih —
                                         bukan sesudah, setelah isian lain ikut berubah. Dropdown
                                         menyembunyikan tepat bagian yang paling perlu dibandingkan. --}}
                                    <div class="grid gap-3 mt-4 sm:grid-cols-2">
                                        @foreach ($pilihanBayar as $kunci => $opsi)
                                            <label
                                                class="relative flex flex-col p-4 transition border-2 cursor-pointer rounded-2xl
                                                    {{ $jenis === $kunci ? 'border-orcha-ocean bg-orcha-foam/60' : 'border-orcha-mist hover:border-orcha-sky' }}">
                                                <input type="radio" wire:model.live="jenis" value="{{ $kunci }}"
                                                    class="sr-only">
                                                <span class="text-sm font-bold text-orcha-ocean">{{ $opsi['label'] }}</span>
                                                <span class="mt-1 text-2xl font-bold font-heading text-orcha-navy">
                                                    Rp {{ number_format($opsi['pokok'], 0, ',', '.') }}
                                                </span>
                                                <span class="mt-1 text-sm text-slate-500">{{ $opsi['keterangan'] }}</span>

                                                @if ($jenis === $kunci)
                                                    <x-heroicon-s-check-circle
                                                        class="absolute w-6 h-6 top-3 right-3 text-orcha-ocean" />
                                                @endif
                                            </label>
                                        @endforeach
                                    </div>

                                    <button type="button" wire:click="bayar" class="w-full mt-5 btn-orcha btn-orcha-primary"
                                        wire:loading.attr="disabled" wire:target="bayar">
                                        <span wire:loading.remove wire:target="bayar">{{ __('Bayar Sekarang') }}</span>
                                        <span wire:loading wire:target="bayar">{{ __('Menyiapkan pembayaran…') }}</span>
                                    </button>

                                    <p class="mt-3 text-sm text-center text-slate-500">
                                        {{ __('Harga di atas belum termasuk kode unik — penandanya ditambahkan pada langkah berikutnya, dan angkanya kami tampilkan sebelum Anda membayar.') }}
                                    </p>

                                    {{-- Bayar bertahap.

                                         Ditawarkan SESUDAH kartu nominal, bukan di sebelahnya: yang
                                         sanggup membayar sekaligus tidak perlu ditawari cicilan, dan
                                         pilihan yang disodorkan berdampingan membuat keduanya tampak
                                         sama ringannya padahal yang satu menambah dua tagihan lagi
                                         yang harus diingat.

                                         Daftarnya dirakit RencanaAngsuran, sumber yang sama dengan
                                         yang dipakai admin — termasuk batas kalendernya, jadi yang
                                         muncul di sini memang yang benar-benar muat sampai tenggat
                                         pelunasan. --}}
                                    @php $pilihanTermin = $this->pilihanAngsuran(); @endphp

                                    @if ($pilihanTermin !== [])
                                        <div class="pt-5 mt-5 border-t border-dashed border-[#e4d7c3]">
                                            <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span>
                                                {{ __('Belum sanggup sekaligus?') }}</p>
                                            <h3 class="mt-2 judul-panel-kecil">{{ __('Bayar bertahap.') }}</h3>
                                            <p class="mt-1.5 text-sm text-slate-600">
                                                {{ __('Termin pertama sebesar uang muka — kursi Anda ditahan setelah termin itu masuk. Sisanya dibagi rata sampai batas pelunasan.') }}
                                            </p>

                                            <div class="grid gap-3 mt-4 sm:grid-cols-2">
                                                @foreach ($pilihanTermin as $opsi)
                                                    <button type="button"
                                                        wire:click="pilihAngsuran({{ $opsi['jumlah'] }})"
                                                        wire:loading.attr="disabled" wire:target="pilihAngsuran"
                                                        class="ubin-termin">
                                                        <span class="ubin-termin-judul">{{ $opsi['jumlah'] }}x
                                                            bayar</span>

                                                        <div class="mt-2">
                                                            @foreach ($opsi['termin'] as $baris)
                                                                <div class="baris-termin">
                                                                    <span>{{ $baris['label'] }}</span>
                                                                    <span>
                                                                        <strong>Rp
                                                                            {{ number_format($baris['nominal'], 0, ',', '.') }}</strong>
                                                                        · {{ $baris['jatuh_tempo']->translatedFormat('j M') }}
                                                                    </span>
                                                                </div>
                                                            @endforeach
                                                        </div>
                                                    </button>
                                                @endforeach
                                            </div>

                                            <p class="mt-3 text-xs label-ringkas">
                                                {{ __('Pilihannya mengikuti sisa waktu sampai keberangkatan, jadi jumlahnya bisa berkurang bila tanggalnya makin dekat.') }}
                                            </p>
                                        </div>
                                    @endif
                                </div>
                            @elseif ($pesanan && $tagihan && $tagihan['lunas'])
                                <div
                                    class="p-5 text-center border rounded-2xl border-emerald-200 bg-emerald-50">
                                    <x-heroicon-s-check-circle class="w-12 h-12 mx-auto text-emerald-600" />
                                    <p class="mt-2 font-bold text-emerald-800">{{ __('Pesanan ini sudah lunas') }}</p>
                                    <p class="mt-1 text-sm text-emerald-700">
                                        {{ __('Tidak ada yang perlu dibayar lagi. Sampai jumpa di perjalanan.') }}
                                    </p>
                                </div>

                            @elseif ($pesanan)
                                {{-- Pesanan ketemu, belum lunas, tetapi tidak ada satu pun
                                     pilihan bayar yang bisa disusun.

                                     Sebelum cabang ini ada, rantainya berakhir di @endif dan
                                     halaman berhenti begitu saja: pelanggan membaca "Pilih di
                                     bawah", lalu tidak ada apa-apa di bawah. Buntu tanpa
                                     sepatah kata, dan tidak ada cara menebak apa yang salah.

                                     Penyebabnya penjaga nominal minimum di pilihanBayar():
                                     tagihan di bawah Rp 1.000 tidak bisa dikirim ke gerbang
                                     mana pun. Nyata pada pesanan uji bertotal Rp 3, dan bisa
                                     terjadi pada pesanan sungguhan yang menyisakan recehan
                                     setelah promo atau pembayaran sebagian. --}}
                                <div class="p-5 border rounded-2xl border-amber-200 bg-amber-50">
                                    <div class="flex gap-3">
                                        <x-heroicon-s-exclamation-triangle
                                            class="w-6 h-6 shrink-0 text-amber-600" />
                                        <div>
                                            <p class="font-bold text-amber-900">
                                                {{ __('Sisa tagihannya terlalu kecil untuk dibayar online') }}
                                            </p>
                                            <p class="mt-1 text-sm text-amber-900">
                                                {{-- SATU kunci, bukan lima penggal yang disambung.

                                                     Dijahit per penggal, terjemahannya terpaksa
                                                     mengikuti urutan kata Indonesia — dan kata
                                                     "Sisa" di awal kalimat terkunci memakai bentuk
                                                     yang sama dengan kepala kolom di atas, padahal
                                                     yang satu kalimat dan yang satu label. --}}
                                                {!! __('Sisa :jumlah berada di bawah batas terendah yang bisa diproses gerbang pembayaran. Hubungi kami lewat :whatsapp dengan menyebut kode :kode — tim kami yang menyelesaikannya dari sisi dalam.', [
                                                    'jumlah' => '<strong>'.e($tagihan['sisa_teks'] ?? '-').'</strong>',
                                                    'whatsapp' => '<a href="'.e($wa).'" target="_blank" rel="noopener" class="font-semibold underline">'.e(__('WhatsApp')).'</a>',
                                                    'kode' => '<strong>'.e($pesanan->kode).'</strong>',
                                                ]) !!}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @else
                        {{-- Gerbang tidak bisa dihubungi.

                             Yang TIDAK dilakukan di sini: menghidupkan kembali formulir
                             unggah bukti. Formulir itu sudah dicabut dari sisi publik, dan
                             memunculkannya diam-diam saat gerbang bermasalah justru
                             memulihkan persis hal yang hendak dihilangkan — pembayaran yang
                             dinyatakan lewat gambar, dicek manusia, sementara kursinya
                             menggantung.

                             Yang ditampilkan: kabar jujur berikut jalan keluarnya. Admin
                             tetap bisa mencatatkan pembayaran dari sisi dalam, dan jalur
                             itu memang sengaja tidak bisa ditempuh tanpa admin. --}}
                        {{-- Dibentuk sebagai JALAN KELUAR yang berlangkah, bukan sebagai
                             pengumuman kerusakan.

                             Yang lama memajang ikon kunci inggris setinggi 4rem di tengah
                             kartu putih rata. Perkakas raksasa terbaca "rusak", dan yang
                             membaca "rusak" di halaman pembayaran menutup tab — padahal
                             jalurnya tidak hilang, hanya berpindah lewat tim kami. --}}
                        <div class="kartu-alihan reveal">
                            <div class="text-center">
                                <span
                                    class="grid mx-auto w-14 h-14 place-items-center rounded-2xl ubin-toska">
                                    <x-heroicon-o-chat-bubble-left-right class="w-7 h-7" />
                                </span>

                                <h2 class="mt-4 text-2xl font-bold font-heading text-orcha-navy">
                                    {{ __('Pembayaran online sedang tidak tersedia') }}
                                </h2>
                                <p class="max-w-lg mx-auto mt-2 text-slate-600">
                                    {{ __('Untuk sementara pembayarannya kami selesaikan bersama tim, lewat WhatsApp. Jalurnya tetap ada.') }}
                                </p>

                                {{-- Kalimat yang paling ditunggu orang yang baru membaca "tidak
                                     tersedia": kursinya aman atau tidak. Sebagai kalimat ketiga di
                                     paragraf abu, ia terbaca belakangan — padahal justru ini yang
                                     menahan orang menutup tab. --}}
                                <p class="mt-4 lencana-aman">
                                    <x-heroicon-s-lock-closed class="w-4 h-4" />
                                    <span>{{ __('Pesanan Anda tetap tersimpan — kursinya tidak hilang.') }}</span>
                                </p>
                            </div>

                            <ol class="grid gap-5 mt-8 text-left sm:grid-cols-3">
                                @foreach ([
        'Tekan tombol WhatsApp di bawah.',
        'Sebutkan kode pesanan Anda.',
        'Tim kami menuntun pembayarannya dan mencatatnya langsung.',
    ] as $i => $langkah)
                                    <li class="langkah-daftar">
                                        <span class="langkah-nomor">{{ $i + 1 }}</span>
                                        <span class="text-sm leading-relaxed text-slate-600">{{ $langkah }}</span>
                                    </li>
                                @endforeach
                            </ol>

                            {{-- Kodenya dipajang sebagai potongan karcis, bukan disebut di dalam
                                 kalimat: ia barang yang harus DISALIN ke percakapan WhatsApp. --}}
                            @if ($pesanan)
                                <div class="mt-8 text-center">
                                    <p class="label-fakta">{{ __('Kode pesanan Anda') }}</p>
                                    <p class="inline-block mt-2 karcis-kode">{{ $pesanan->kode }}</p>
                                </div>
                            @endif

                            <div class="mt-8 text-center">
                                <a href="{{ $wa }}" target="_blank" rel="noopener"
                                    class="inline-flex btn-orcha btn-orcha-sun">
                                    <x-bi-whatsapp class="w-5 h-5" />
                                    {{ __('Hubungi Kami') }}
                                </a>
                            </div>
                        </div>
                    @endif
                </div>

                <aside class="lg:col-span-4">
                    <div class="space-y-4 sm:space-y-5 lg:sticky lg:top-24">
                        <x-peringatan-pembayaran class="reveal" />

                        {{-- Langkah-langkahnya hanya ditampilkan saat memang bisa
                             ditempuh. Daftar "pilih uang muka → diarahkan ke DOKU"
                             di sebelah kartu yang menyatakan pembayaran online sedang
                             mati adalah dua kalimat yang saling membantah di layar
                             yang sama. --}}
                        @if ($gerbangAktif)
                            <div class="panel-orcha reveal">
                                <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Alurnya') }}</p>
                                <h2 class="mt-3 judul-panel-kecil">{{ __('Bagaimana prosesnya.') }}</h2>
                                <ol class="mt-5 space-y-3 text-sm text-slate-600">
                                    @foreach ([__('Masukkan kode pesanan dan 4 digit terakhir WhatsApp Anda.'), __('Pilih uang muka atau bayar lunas.'), __('Bayar lewat bank, QRIS, atau dompet digital.'), __('Pembayaran tercatat sendiri dalam hitungan detik — tanpa menunggu dicek.')] as $i => $langkah)
                                        <li class="flex gap-3">
                                            {{-- .ubin-toska, bukan bg-orcha-ocean: peubah itu ditimpa
                                                 palet hangat beranda jadi #4a5a52, abu kehijauan yang
                                                 terbaca seperti bulatan mati. --}}
                                            <span
                                                class="flex items-center justify-center w-6 h-6 text-xs font-bold rounded-full shrink-0 ubin-toska">{{ $i + 1 }}</span>
                                            <span>{{ $langkah }}</span>
                                        </li>
                                    @endforeach
                                </ol>

                                <p class="mt-5 text-sm text-slate-500">
                                    {{ __('Pembayaran diproses DOKU, penyedia jasa pembayaran berizin Bank Indonesia. Kami tidak pernah meminta PIN, OTP, atau nomor kartu Anda lewat pesan apa pun.') }}
                                </p>

                                <a href="{{ tautan('ketentuan-pembayaran') }}" class="mt-3 tautan-lanjut">
                                    <span>{{ __('Lihat ketentuan pembayaran') }}</span>
                                    <x-heroicon-s-arrow-right class="w-4 h-4" />
                                </a>
                            </div>
                        @endif
                    </div>
                </aside>
        </div>
    </div>

    {{-- Perapi isian: kode pesanan diberi tanda hubungnya sambil diketik.
         Halaman ini memakai isian kode yang sama dengan halaman pembatalan,
         tetapi skripnya dulu hanya dimuat di sana. --}}
    <x-skrip-isian />
</div>
