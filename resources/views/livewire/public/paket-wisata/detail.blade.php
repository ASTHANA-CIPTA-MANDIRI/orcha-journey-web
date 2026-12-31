<?php

use App\Models\PaketWisata\TravelPackage;
use App\Support\Seo;
use Illuminate\Validation\Rule;
use App\Support\NomorTelepon;
use App\Models\PaketWisata\DaftarTunggu;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.guest')] class extends Component
{
    public TravelPackage $paket;

    /** Halaman ini sedang dibuka sebagai pratinjau admin, bukan oleh pengunjung. */
    public bool $pratinjau = false;

    public function mount(TravelPackage $paket): void
    {
        /*
         | Paket draf, terjadwal, atau yang sudah berakhir tidak boleh terbuka
         | meski alamatnya diketahui — halamannya diperlakukan seperti tidak ada.
         |
         | SATU pengecualian: tautan bertanda tangan dari dashboard admin.
         | Tanpa itu, satu-satunya cara melihat rupa sebuah paket adalah
         | menerbitkannya dulu — menaruhnya di katalog untuk semua orang
         | justru pada saat isinya belum siap dilihat siapa pun.
         |
         | Bertanda tangan dan kedaluwarsa, bukan sekadar parameter rahasia:
         | tanda tangannya diperiksa aplikasi, tidak bisa ditebak, dan mati
         | sendiri. Tautan yang terlanjur tersebar berhenti bekerja tanpa
         | perlu ada yang mencabutnya.
         */
        $this->pratinjau = ! $paket->sedang_tayang && request()->hasValidSignature();

        abort_unless($paket->sedang_tayang || $this->pratinjau, 404);

        $this->paket = $paket;
    }

    /**
     * Keterangan halaman untuk mesin pencari dan pratinjau tautan.
     *
     * Halaman ini SUDAH didaftarkan di peta situs sejak lama, tetapi tidak
     * pernah mengirim judul maupun keterangannya sendiri. Akibatnya tiap paket
     * muncul di Google dengan judul dan kalimat yang persis sama dengan
     * beranda — "Orcha Journey — Open Trip, Private Trip, Study Tour & Sewa
     * Kendaraan" — sehingga sepuluh hasil pencarian yang berbeda terbaca
     * sebagai sepuluh salinan halaman yang sama, dan tidak satu pun menyebut
     * paket mana yang sedang dilihat.
     *
     * Itu lebih merugikan daripada halaman yang belum ada sama sekali:
     * halamannya sudah diberikan ke mesin pencari, hanya tanpa identitas.
     */
    public function rendering(View $view): void
    {
        $paket = $this->paket;

        // Kategorinya ikut di judul karena itu yang diketik orang: yang
        // mencari "study tour bromo" tidak mengetik nama paketnya.
        $view->title($paket->teks('name').' — '.$paket->category_label.' | Orcha Journey');

        $view->layoutData([
            'seoKeterangan' => Seo::keterangan(khusus: $this->kalimatSeo()),
            'seoGambar' => $paket->sampul,
        ]);
    }

    /**
     * Kalimat cuplikan di hasil pencarian.
     *
     * Disusun dari yang MEMBEDAKAN satu paket dari paket lain — jadwal, lama
     * perjalanan, harga, tempat yang didatangi — bukan kalimat pemasaran umum.
     * Bagian yang datanya belum diisi dilewati begitu saja, sehingga paket yang
     * tanggalnya belum ditetapkan tetap punya kalimat yang utuh, bukan kalimat
     * berlubang.
     */
    private function kalimatSeo(): string
    {
        $paket = $this->paket;

        $bagian = array_filter([
            $paket->category_label.' '.$paket->teks('name'),
            $paket->jadwal_label ? __('Berangkat :tanggal', ['tanggal' => $paket->jadwal_label]) : null,
            filled($paket->teks('duration')) ? $paket->teks('duration') : null,
            $paket->price > 0 ? __('Rp :harga per orang', ['harga' => number_format((float) $paket->price, 0, ',', '.')]) : null,
        ]);

        $kalimat = implode('. ', $bagian).'.';

        // Daftar tempatnya ditaruh terakhir: bagian inilah yang paling mungkin
        // terpotong oleh batas panjang, dan kehilangan ekor daftar tempat jauh
        // lebih ringan daripada kehilangan harga atau tanggalnya.
        $tempat = collect($paket->teks('destination_list') ?? [])
            ->map(fn ($satu) => is_array($satu) ? ($satu['nama'] ?? $satu['name'] ?? null) : $satu)
            ->filter()
            ->take(4);

        if ($tempat->isNotEmpty()) {
            $kalimat .= ' Mengunjungi '.$tempat->implode(', ').'.';
        }

        return $kalimat;
    }

    /* ------------------------- DAFTAR TUNGGU ------------------------- */

    public string $tungguNama = '';

    public string $tungguWa = '';

    /*
     | Surel OPSIONAL, dan itu bukan basa-basi: ia satu-satunya jalan kami
     | mengabari orang ini tanpa seseorang mengangkat telepon.
     |
     | Sampai 31 Des 2026 borang ini tidak pernah menanyakannya sama sekali,
     | sementara kolomnya SUDAH ada, pelepas kursi otomatis SUDAH menyiapkan
     | suratnya, dan layar admin SUDAH berkata "mereka dikabari otomatis".
     | Tidak ada satu pun yang salah di ketiganya; yang tidak ada cuma
     | alamatnya. Akibatnya nol surat terkirim sejak fitur ini hidup, dan
     | seluruh antrean jatuh ke tumpukan "perlu ditelepon".
     |
     | Tetap opsional. Yang antre sedang kecewa karena kursinya habis, dan
     | medan wajib tambahan pada saat itu mengurangi orang yang mengisinya —
     | sedangkan tanpa nomor WhatsApp pun kami masih bisa menghubunginya.
     */
    public string $tungguEmail = '';

    /*
     | Tanggal yang DIMINTA orangnya. Boleh kosong: "tanggal mana saja"
     | jawaban yang sah, dan itu pula bawaannya.
     |
     | Antreannya selama ini per PAKET. Paket dengan enam tanggal menampung
     | satu antrean campur, jadi orang yang cuma bisa Februari ikut dikabari
     | untuk kursi Januari — lalu menolak, dan kursinya menganggur satu
     | putaran.
     */
    public string $tungguTanggal = '';

    public $tungguJumlah = 1;

    public bool $tungguTerkirim = false;

    /**
     * Menyimpan peminat trip yang kursinya sedang penuh.
     *
     * Sebelumnya halaman ini cuma mengarahkan ke WhatsApp, dan jawabannya tidak
     * tersimpan di mana pun: begitu percakapannya berakhir, peminat itu hilang.
     * Padahal merekalah yang paling mungkin langsung mengambil kursi yang
     * dilepas otomatis tiap jam.
     */
    public function antre(): void
    {
        $this->validate([
            'tungguNama' => 'required|string|min:3|max:120',
            'tungguWa' => ['required', 'string', 'max:25', fn ($a, $n, $gagal) => NomorTelepon::sah($n)
                ? null
                : $gagal(__('Nomor WhatsApp belum benar. Contoh: 0812-3456-7890.'))],
            'tungguEmail' => 'nullable|email|max:150',
            /*
             | Tanggalnya harus milik paket INI.
             |
             | Nilainya datang dari kotak pilih di halaman yang sama, jadi
             | satu-satunya cara ia berisi tanggal paket lain adalah muatan
             | yang dikarang sendiri — dan hasilnya antrean yang menunggu
             | rombongan yang tidak pernah berhubungan dengan paket yang
             | dibukanya.
             */
            'tungguTanggal' => ['nullable', Rule::exists('tbl_paket_keberangkatan', 'id')
                ->where('travel_package_id', $this->paket->id)],
            'tungguJumlah' => 'required|integer|min:1|max:60',
        ], [
            'tungguEmail.email' => __('Alamat email belum benar. Contoh: nama@gmail.com.'),
        ], [
            'tungguNama' => 'nama',
            'tungguWa' => 'nomor WhatsApp',
            'tungguEmail' => 'email',
            'tungguTanggal' => __('tanggal'),
            'tungguJumlah' => __('jumlah peserta'),
        ]);

        /*
         | updateOrCreate, bukan create.
         |
         | Orang yang bertanya dua kali tidak boleh menempati dua tempat di
         | antrean — dan tanpa ini ia juga menerima dua kabar saat kursinya
         | terbuka. Yang diperbarui jumlah pesertanya, karena rombongan sering
         | bertambah selama menunggu.
         */
        DaftarTunggu::updateOrCreate(
            [
                'travel_package_id' => $this->paket->id,
                'whatsapp' => NomorTelepon::angka($this->tungguWa),
            ],
            [
                'nama' => $this->tungguNama,
                'jumlah_peserta' => (int) $this->tungguJumlah,
                'email' => $this->tungguEmail !== '' ? $this->tungguEmail : null,
                'keberangkatan_diminati_id' => $this->tungguTanggal !== '' ? (int) $this->tungguTanggal : null,
                // Dikosongkan lagi: yang memperbarui antreannya berarti masih
                // menunggu, jadi ia berhak dikabari pada kesempatan berikutnya
                // walau pernah dikabari sebelumnya.
                'dikabari_pada' => null,
            ],
        );

        $this->tungguTerkirim = true;
        $this->reset(['tungguNama', 'tungguWa', 'tungguEmail', 'tungguTanggal', 'tungguJumlah']);
    }

    public function with(): array
    {
        return [
            'paketLain' => TravelPackage::tayang()->where('category', $this->paket->category)
                ->whereKeyNot($this->paket->id)
                ->orderBy('price')
                ->limit(3)
                ->get(),
        ];
    }
}; ?>

@php
    /*
     | Data terstruktur TouristTrip.
     |
     | Yang membedakannya dari sekadar meta description: harga, mata uang, dan
     | ketersediaan dikirim sebagai DATA, bukan kalimat — itu yang membuat
     | Google boleh menampilkan harga langsung di bawah tautan, bukan menebaknya
     | dari teks halaman.
     |
     | Ditulis di sini, bukan lewat seoSkema di layout, karena hanya bagian
     | tampilan ini yang tahu bentuk akhir datanya. Layout tetap menggambar
     | skema TravelAgency untuk situsnya; keduanya berdampingan dan memang
     | boleh — yang satu menerangkan penjualnya, yang satu barangnya.
     */
    $skemaPaket = array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'TouristTrip',
        'name' => $paket->teks('name'),
        'description' => $paket->category_label . ' ' . $paket->teks('name')
            . ($paket->teks('duration') ? ' — ' . $paket->teks('duration') : ''),
        'image' => $paket->sampul,
        'url' => tautan('paket-detail', $paket->uuid),
        'provider' => [
            '@type' => 'TravelAgency',
            'name' => 'Orcha Journey',
            'url' => tautan('home'),
        ],
        // Tanggal keberangkatan hanya dikirim bila memang sudah ditetapkan.
        // Menyebut tanggal yang belum pasti lebih buruk daripada tidak
        // menyebutnya: yang tertulis di hasil pencarian akan dipegang orang.
        'startDate' => $paket->tanggal_berangkat?->toDateString(),
        'endDate' => $paket->tanggal_pulang?->toDateString(),
        'itinerary' => collect($paket->teks('destination_list') ?? [])
            ->map(fn ($satu) => is_array($satu) ? ($satu['nama'] ?? $satu['name'] ?? null) : $satu)
            ->filter()
            ->values()
            ->map(fn ($nama) => ['@type' => 'TouristAttraction', 'name' => $nama])
            ->all() ?: null,
        'offers' => $paket->price > 0 ? array_filter([
            '@type' => 'Offer',
            'price' => (string) (int) $paket->price,
            'priceCurrency' => 'IDR',
            'url' => tautan('paket-detail', $paket->uuid),
            // sedang_tayang sudah dijamin oleh mount(): halaman ini menjawab
            // 404 untuk paket yang tidak tayang, jadi yang sampai di sini
            // pasti sedang dijual.
            'availability' => 'https://schema.org/InStock',
        ]) : null,
    ], fn ($nilai) => $nilai !== null && $nilai !== [] && $nilai !== '');

    $rupiah = fn ($angka) => 'Rp ' . number_format((float) $angka, 0, ',', '.');
    $wa = 'https://api.whatsapp.com/send?phone=' . config('orcha.whatsapp') . '&text=' . rawurlencode("Halo Orcha Journey, saya ingin bertanya soal {$paket->teks('name')}.");

    /*
     | Pesan terpisah untuk trip yang kuotanya sudah habis.
     |
     | Isinya menanyakan TANGGAL BERIKUTNYA, bukan sisa tempat di trip ini.
     | Pertanyaan "masih ada tempat?" mengundang jawaban yang melunakkan
     | kabarnya, dan begitu dilunakkan, orang yang terlambat tidak punya alasan
     | bergegas lain kali. Yang ditawarkan keberangkatan berikutnya — di situ
     | ia masih bisa memutuskan cepat.
     */
    $waPenuh = 'https://api.whatsapp.com/send?phone=' . config('orcha.whatsapp') . '&text=' . rawurlencode("Halo Orcha Journey, saya terlambat mendaftar {$paket->teks('name')}. Kapan keberangkatan berikutnya?");
    $dp = config('orcha.pembayaran.dp_persen');
    $pelunasan = config('orcha.pembayaran.pelunasan_hari_sebelum');
@endphp

<div>
    {{-- Pita pratinjau.

         Tanpa penanda apa pun, halaman pratinjau terlihat persis seperti
         halaman yang sudah terbit — dan admin yang mengiranya sudah tayang
         tidak akan pernah menekan Terbitkan. Ditaruh paling atas, sebelum
         apa pun yang lain, supaya tidak bisa terlewat. --}}
    @if ($pratinjau)
        <div class="px-4 py-3 text-sm font-semibold text-center text-white bg-amber-600">
            {{ __('PRATINJAU — paket ini') }} <strong>{{ __('belum tampil') }}</strong> {{ __('di website. Hanya yang memegang tautan ini yang bisa membukanya.') }}
        </div>
    @endif

    <script type="application/ld+json">{!! \App\Support\SkemaJson::tag($skemaPaket) !!}</script>

    {{-- Foto PAKETNYA sendiri di kepala halaman, bukan ilustrasi yang sama
         untuk semua paket.

         Dipakai $paket->foto, bukan $paket->sampul: accessor sampul punya
         cadangan sendiri yang jatuh ke foto pantai umum, dan pantai umum itu
         JUSTRU lebih buruk daripada kolase "paket-trip" yang memang dirancang
         untuk kepala halaman ini. Jadi cadangannya tetap kolase, dan foto
         paket dipakai hanya kalau adminnya benar-benar mengunggah satu. --}}
    <x-page-hero :title="$paket->teks('name')" :eyebrow="$paket->category_label"
        :subtitle="$paket->jadwal_label ? __('Keberangkatan :tanggal', ['tanggal' => $paket->jadwal_label]) : $paket->teks('duration')"
        :gambarPenuh="filled($paket->foto) ? $paket->foto : null"
        image="images/HERO/paket-trip.webp" />

    {{-- rak-panel + panel-orcha: bahasa rupa yang SAMA dengan beranda,
         Tentang Kami, Paket Wisata, Destinasi, dan Sewa Kendaraan.

         Sebelumnya halaman ini berdiri sendiri: `section-orcha` di atas latar
         putih memberi jarak atas clamp(4rem, 9vw, 8.5rem) — pada layar lebar
         itu 130px bidang kosong antara kepala halaman dan isi pertama, dan
         kotak-kotaknya memakai .card-orcha yang sudutnya lebih tajam dan
         bingkainya kebiruan. Berdampingan dengan halaman lain, halaman
         inilah yang terbaca "belum selesai dirapikan". --}}
    <div class="container-orcha rak-panel pb-6">
        <div class="grid gap-4 sm:gap-5 lg:grid-cols-12">

                <div class="space-y-6 lg:col-span-8">

                    {{-- Ringkasan perjalanan --}}
                    <div class="panel-orcha reveal">
                        <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Sekilas') }}</p>
                        <h2 class="mt-3 judul-panel-kecil">{{ __('Ringkasan perjalanan.') }}</h2>

                        <dl class="grid gap-5 mt-5 sm:grid-cols-2">
                            @php
                                $ringkasan = array_filter([
                                    // Menyebut berapa tanggal lain yang dibuka: satu tanggal
                                    // saja membuat pembaca yang tidak bisa di tanggal itu
                                    // berhenti membaca, padahal daftarnya ada di bawah.
                                    ['o-calendar-days', __('Keberangkatan'), $paket->jadwal_label
                                        . (0 < $paket->jumlah_tanggal_lain ? ' '.__('(+:jumlah tanggal lain)', ['jumlah' => $paket->jumlah_tanggal_lain]) : '')],
                                    ['o-clock', __('Durasi'), $paket->teks('duration')],
                                    ['o-map-pin', __('Titik jemput'), $paket->teks('titik_jemput')],
                                    ['o-user-group', __('Minimal peserta'), $paket->minimal_peserta > 1 ? __('Min. :jumlah orang', ['jumlah' => $paket->minimal_peserta]) : null],
                                ], fn ($baris) => filled($baris[2]));
                            @endphp

                            {{-- Ubin ikon dan labelnya memakai kelas sendiri, bukan
                                 utilitas warna.

                                 Yang lama: bg-gradient-to-br from-orcha-sky
                                 to-orcha-ocean. Gradasi itu ditulis untuk palet LAMA
                                 yang biru — sky biru langit ke ocean biru laut. Palet
                                 beranda kemudian menimpa kedua peubah itu dengan warna
                                 hangat: sky jadi emas pucat (#eab766) dan ocean jadi
                                 hijau keabuan (#4a5a52). Gradasi emas-ke-abu itulah
                                 yang terlihat sekarang — warna lumpur, dan tidak ada
                                 satu pun galat yang menyebutnya karena kelasnya memang
                                 masih ada dan masih menghasilkan warna.

                                 Labelnya juga: text-slate-400 itu abu KEBIRUAN di
                                 halaman yang seluruhnya hangat, dan kontrasnya cuma
                                 2,8:1 di atas putih. --}}
                            @foreach ($ringkasan as [$ikon, $label, $nilai])
                                <div class="flex items-start gap-3">
                                    <span
                                        class="flex items-center justify-center w-10 h-10 shrink-0 rounded-xl ubin-toska">
                                        <x-dynamic-component :component="'heroicon-' . $ikon" class="w-5 h-5" />
                                    </span>
                                    <div>
                                        <dt class="text-xs font-semibold tracking-wider uppercase label-ringkas">
                                            {{ $label }}</dt>
                                        <dd class="font-bold text-orcha-navy">{{ $nilai }}</dd>
                                    </div>
                                </div>
                            @endforeach
                        </dl>

                        {{-- Pilihan tanggal keberangkatan.

                             Trip yang sama kerap dijual untuk beberapa tanggal: isinya —
                             itinerary, destinasi, fasilitas — persis sama, yang berbeda
                             hanya tanggalnya, dan kadang harganya. Sebelum ada ini,
                             ketiganya hanya tertulis di gambar sampul, sehingga pengunjung
                             tidak bisa memilih dan kuotanya tidak terhitung per tanggal.

                             Muncul hanya bila memang ada lebih dari satu; satu tanggal
                             sudah disebut di Ringkasan Perjalanan di atas. --}}
                        @php $pilihanTanggal = $paket->keberangkatanTersedia()->get(); @endphp

                        @if ($pilihanTanggal->count() > 1)
                            <div class="mt-6">
                                <h3 class="text-sm font-bold tracking-wider uppercase text-orcha-ocean">
                                    {{ __('Pilihan tanggal keberangkatan') }}
                                </h3>

                                {{-- Kisinya mengisi barisnya sampai habis.

                                     Tiga tanggal di kisi dua kolom menyisakan satu
                                     lubang kosong di sebelah yang terakhir — dan lubang
                                     itu terbaca sebagai tanggal keempat yang gagal
                                     dimuat, bukan sebagai ruang. Yang ganjil di baris
                                     terakhir karena itu dilebarkan memenuhi barisnya. --}}
                                <ul class="grid gap-3 mt-3 sm:grid-cols-2">
                                    @foreach ($pilihanTanggal as $kb)
                                        <li @class(['sm:col-span-2' => $loop->last && $loop->count % 2 === 1])>
                                            <a href="{{ tautan('pendaftaran-open-trip', ['paket' => $paket->uuid, 'keberangkatan' => $kb->id]) }}"
                                                @class([
                                                    'flex items-center justify-between gap-3 p-4 border rounded-2xl transition',
                                                    'border-slate-200 hover:border-orcha-sky hover:bg-orcha-foam/50' => ! $kb->penuh,
                                                    'border-slate-200 bg-slate-50 pointer-events-none opacity-60' => $kb->penuh,
                                                ])>
                                                <span>
                                                    <span class="block font-bold text-orcha-navy">{{ $kb->rentang_tanggal }}</span>
                                                    @if ($kb->harga_dipakai)
                                                        <span class="block text-sm text-slate-500">
                                                            Rp {{ number_format($kb->harga_dipakai, 0, ',', '.') }}{{ __('/orang') }}
                                                        </span>
                                                    @endif
                                                </span>

                                                {{-- Sisa kursinya TIDAK disebut angkanya.

                                                     Ketersediaan dibicarakan lewat WhatsApp, dan angka
                                                     di layar akan dibandingkan orang dengan yang
                                                     dikatakan tim — dua angka berbeda melemahkan
                                                     keduanya. Yang perlu diketahui pengunjung cuma
                                                     masih bisa atau tidak. --}}
                                                @if ($kb->penuh)
                                                    <span class="px-3 py-1 text-xs font-bold rounded-full shrink-0 bg-slate-200 text-slate-600">{{ __('Penuh') }}</span>
                                                @else
                                                    <span class="px-3 py-1 text-xs font-bold text-white rounded-full shrink-0 bg-orcha-ocean">{{ __('Pilih') }}</span>
                                                @endif
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($paket->sudah_lewat && $pilihanTanggal->isEmpty())
                            <div class="p-4 mt-6 text-sm border rounded-2xl border-orcha-sun/40 bg-orcha-sun/10 text-orcha-navy">
                                {{ __('Tanggal keberangkatan paket ini sudah lewat. Hubungi kami untuk menanyakan jadwal berikutnya.') }}
                            </div>
                        @endif
                    </div>

                    {{-- Destinasi --}}
                    @if (!empty($paket->teks('destination_list')))
                        <div class="panel-orcha reveal">
                            <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Rute') }}</p>
                            <h2 class="mt-3 judul-panel-kecil">{{ __('Tempat yang dikunjungi.') }}</h2>
                            <ul class="grid gap-3 mt-5 sm:grid-cols-2">
                                @foreach ($paket->teks('destination_list') as $destinasi)
                                    <li class="flex items-start gap-2 text-sm text-slate-600">
                                        <x-heroicon-s-map-pin class="w-5 h-5 shrink-0 text-orcha-sky" />
                                        <span>{{ $destinasi }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    {{-- Termasuk dan tidak termasuk: SATU panel, dua lajur.

                         Dulu dua panel berurutan, dan itu membuat pertanyaan
                         yang sebenarnya satu — "apa yang saya dapat dengan
                         uang ini?" — harus dijawab dengan menggulung dua kali
                         dan mengingat isi panel pertama saat membaca yang
                         kedua.

                         Yang TIDAK boleh berubah: kedua daftarnya tetap
                         terpisah tegas, berkepala sendiri, berwarna sendiri,
                         dan tidak pernah berselang-seling. Kalau keduanya
                         dicampur jadi satu daftar, "Tiket masuk wisata"
                         terbaca sebagai yang DIDAPAT — justru kebalikan dari
                         maksudnya, dan itulah yang paling sering berakhir
                         jadi keluhan di lokasi.

                         Satu lajur saja bila salah satunya belum diisi: kisi
                         dua lajur dengan satu sisi kosong terbaca sebagai
                         daftar yang gagal dimuat. --}}
                    @php
                        $adaFasilitas = ! empty($paket->teks('fasilitas'));
                        $adaTidakTermasuk = ! empty($paket->teks('tidak_termasuk'));
                    @endphp

                    @if ($adaFasilitas || $adaTidakTermasuk)
                        <div class="panel-orcha reveal">
                            <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Fasilitas') }}</p>
                            <h2 class="mt-3 judul-panel-kecil">{{ __('Yang sudah termasuk, dan yang belum.') }}</h2>

                            <div
                                class="grid gap-6 mt-6 sm:gap-8 {{ $adaFasilitas && $adaTidakTermasuk ? 'sm:grid-cols-2' : '' }}">
                                @if ($adaFasilitas)
                                    <div>
                                        <p class="kepala-daftar-paket kepala-daftar-paket-ya">
                                            <x-heroicon-s-check-circle class="w-4 h-4" />
                                            {{ __('Sudah termasuk') }}
                                        </p>
                                        {{-- Satu daftar sendirian jadi DUA lajur. Tanpa ini
                                             enam fasilitas berbaris menurun di lajur kiri dan
                                             separuh kanan panel menganga kosong — persis
                                             keadaan yang dihindari saat kisinya tidak dipakai
                                             untuk dua daftar. --}}
                                        <ul class="mt-4 space-y-2.5 {{ $adaTidakTermasuk ? '' : 'sm:grid sm:grid-cols-2 sm:gap-x-8 sm:space-y-0 sm:gap-y-2.5' }}">
                                            @foreach ($paket->teks('fasilitas') as $fasilitas)
                                                <li class="flex items-start gap-2.5 text-sm text-slate-600">
                                                    <x-heroicon-s-check-circle class="w-5 h-5 mt-px shrink-0 ikon-ya-paket" />
                                                    <span>{{ $fasilitas }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                @if ($adaTidakTermasuk)
                                    <div
                                        class="{{ $adaFasilitas ? 'sm:pl-8 sm:border-l sm:border-orcha-foam' : '' }}">
                                        <p class="kepala-daftar-paket kepala-daftar-paket-tidak">
                                            <x-heroicon-s-x-circle class="w-4 h-4" />
                                            {{ __('Disiapkan sendiri') }}
                                        </p>
                                        <ul class="mt-4 space-y-2.5 {{ $adaFasilitas ? '' : 'sm:grid sm:grid-cols-2 sm:gap-x-8 sm:space-y-0 sm:gap-y-2.5' }}">
                                            @foreach ($paket->teks('tidak_termasuk') as $luar)
                                                <li class="flex items-start gap-2.5 text-sm text-slate-600">
                                                    <x-heroicon-s-x-circle class="w-5 h-5 mt-px shrink-0 text-slate-400" />
                                                    <span>{{ $luar }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endif

                    {{-- Galeri foto paket --}}
                    @if (!empty($paket->foto_galeri))
                        <div class="panel-orcha reveal">
                            <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Foto') }}</p>
                            <h2 class="mt-3 judul-panel-kecil">{{ __('Galeri perjalanan.') }}</h2>
                            <div class="grid gap-3 mt-5 sm:grid-cols-3">
                                @foreach ($paket->foto_galeri as $urutan => $foto)
                                    <a href="{{ $foto }}" target="_blank" rel="noopener"
                                        class="block overflow-hidden rounded-2xl bg-orcha-foam">
                                        {{-- Perbandingan dipatok supaya barisnya tidak bergerigi
                                             saat fotonya campur tegak dan mendatar. --}}
                                        <img src="{{ $foto }}" alt="Foto {{ $paket->teks('name') }} {{ $urutan + 1 }}"
                                            loading="lazy" class="object-cover w-full aspect-[4/3]">
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Itinerary --}}
                    @if (!empty($paket->teks('itinerary')))
                        <div class="panel-orcha reveal">
                            <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Hari per hari') }}</p>
                            <h2 class="mt-3 judul-panel-kecil">{{ __('Susunan acaranya.') }}</h2>

                            <div class="mt-6 space-y-6">
                                @foreach ($paket->teks('itinerary') as $hari)
                                    @php
                                        $agendaHari = collect($hari['agenda'] ?? [])->filter(fn ($a) => filled($a['kegiatan'] ?? null));
                                        $jamHari = $agendaHari->pluck('jam')->filter()->values();
                                    @endphp

                                    <div>
                                        {{-- Sisi kanan baris hari dulu kosong; diisi ringkasan hari itu
                                             supaya sekilas terlihat padat-tidaknya acara. --}}
                                        <div class="flex flex-wrap items-center justify-between gap-3">
                                            <span
                                                class="inline-block px-4 py-1.5 text-sm font-bold text-white rounded-full pita-hari">
                                                {{ $hari['hari'] ?? __('Hari') }}
                                            </span>

                                            @if ($agendaHari->isNotEmpty())
                                                <span class="text-xs font-semibold text-slate-400">
                                                    {{ __(':jumlah kegiatan', ['jumlah' => $agendaHari->count()]) }}
                                                    @if ($jamHari->count() > 1)
                                                        · {{ $jamHari->first() }} – {{ $jamHari->last() }}
                                                    @endif
                                                </span>
                                            @endif
                                        </div>

                                        <ul class="relative mt-4 space-y-3 before:absolute before:left-[5px] before:top-2 before:bottom-2 before:w-px before:bg-orcha-foam">
                                            @foreach ($hari['agenda'] ?? [] as $agenda)
                                                {{-- Titik, jam, dan kegiatan sejajar karena ketiganya
                                                     memakai tinggi baris yang sama (leading-6 = 24px);
                                                     titiknya dipusatkan di dalam kotak setinggi itu,
                                                     bukan digeser dengan angka ajaib. --}}
                                                <li class="relative flex items-start gap-3">
                                                    {{-- Cincin putih memutus garis penghubung tepat di
                                                         titiknya, jadi garis tidak tampak menembus titik. --}}
                                                    <span class="relative z-10 flex items-center h-6 shrink-0">
                                                        <span
                                                            class="w-2.5 h-2.5 rounded-full bg-orcha-sky ring-4 ring-white"></span>
                                                    </span>
                                                    {{-- w-28, bukan w-16: jamnya kini boleh berupa rentang
                                                         ("00.00 - 01.20") sejak jam selesai ikut dibawa dari
                                                         RAB. Pada lebar lama angkanya patah jadi dua baris dan
                                                         barisnya tidak lagi sejajar dengan titiknya. --}}
                                                    <span
                                                        class="font-mono text-xs sm:text-sm font-bold leading-6 shrink-0 text-orcha-ocean w-28 tabular-nums whitespace-nowrap">{{ $agenda['jam'] ?? '' }}</span>
                                                    <span
                                                        class="text-sm leading-6 text-slate-600">{{ $agenda['kegiatan'] ?? '' }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endforeach
                            </div>

                            <p class="mt-6 text-xs text-slate-500">
                                {{ __('Urutan kunjungan dapat menyesuaikan kondisi cuaca, lalu lintas, dan keamanan di lokasi.') }}
                            </p>
                        </div>
                    @endif
                </div>

                {{-- Sisi kanan: harga & pendaftaran --}}
                <aside class="lg:col-span-4">
                    <div class="space-y-6 lg:sticky lg:top-24">
                        <div class="overflow-hidden panel-orcha !p-0">
                            @php
                                $adaDiskon = $paket->ada_diskon;
                                $hemat = $paket->hemat_rupiah;
                                $persen = $paket->diskon_tampil;
                            @endphp

                            {{-- Sisi kanan panel harga dulu kosong. Diisi hal yang memang
                                 berguna — besar potongannya — bukan sekadar hiasan. Bila
                                 tidak ada diskon, yang tampil cuma sapuan ombak samar. --}}
                            {{-- Kepala harga.

                                 Ini bidang yang paling lama dipandang di seluruh
                                 halaman — orang menggulung ke sini untuk satu
                                 pertanyaan: berapa. Sebelumnya ia bidang gelap
                                 rata dengan tepi bawah lurus, angka coret
                                 keabu-abuan, dan lencana hemat yang nyaris
                                 tembus pandang; semuanya benar isinya tetapi
                                 tidak ada yang menarik mata ke angkanya.

                                 pb-16: tepi bawahnya kini lengkung, dan tulisan
                                 yang duduk di bawah angka itu akan tertelan
                                 kalau ruang bawahnya tidak ditambah. --}}
                            <div class="relative overflow-hidden p-6 pb-16 text-white kepala-harga sm:p-7 sm:pb-[4.5rem]">
                                {{-- Ombak selebar panel, bukan cahaya di satu sudut: sudut
                                     yang menyala membuat sisi kiri terlihat gelap sebelah. --}}
                                <svg class="absolute inset-x-0 bottom-0 w-full h-28 pointer-events-none text-white/[.07]"
                                    viewBox="0 0 400 100" preserveAspectRatio="none" fill="none" aria-hidden="true">
                                    <path d="M0 62c33-20 66-20 100 0s67 20 100 0 67-20 100 0 67 20 100 0" stroke="currentColor"
                                        stroke-width="5" stroke-linecap="round" />
                                    <path d="M0 86c33-20 66-20 100 0s67 20 100 0 67-20 100 0 67 20 100 0" stroke="currentColor"
                                        stroke-width="5" stroke-linecap="round" />
                                </svg>

                                <div class="relative flex items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        @if ($paket->teks('catatan_promo'))
                                            <span
                                                class="inline-block px-3 py-1 mb-3 text-xs font-bold rounded-full bg-orcha-sun text-orcha-navy">
                                                {{ $paket->teks('catatan_promo') }}
                                            </span>
                                        @endif

                                        @if ($adaDiskon)
                                            <p class="harga-coret">{{ $rupiah($paket->original_price) }}</p>
                                        @endif

                                        <p class="angka-harga">{{ $rupiah($paket->price) }}</p>
                                        <p class="label-harga">{{ __('per orang') }}</p>
                                    </div>

                                    @if ($adaDiskon && $persen > 0)
                                        <div class="segel-hemat">
                                            <span class="segel-hemat-label">{{ __('Hemat') }}</span>
                                            <span class="segel-hemat-angka">{{ $persen }}%</span>
                                        </div>
                                    @endif
                                </div>

                                @if ($adaDiskon)
                                    <p class="pita-hemat">
                                        {{ __('Lebih hemat') }} <strong>{{ $rupiah($hemat) }}</strong> {{ __('per orang dari harga normal.') }}
                                    </p>
                                @endif

                                {{-- Tepi bawah lengkung, lengkung yang SAMA seperti di kartu
                                     destinasi dan jendela detailnya. Jalurnya ditarik sampai
                                     y=64 melewati dasar viewBox dengan alasan yang sama:
                                     tepi isian yang berimpit dengan tepi elemen menyisakan
                                     satu baris piksel bidang gelap di Safari. --}}
                                <svg class="lengkung-harga" viewBox="0 0 400 48" preserveAspectRatio="none"
                                    aria-hidden="true" focusable="false">
                                    <path d="M0,64 L0,30 C84,6 168,8 244,20 C306,30 352,38 400,31 L400,64 Z"
                                        fill="#fffdfb" />
                                    <path d="M0,30 C84,6 168,8 244,20 C306,30 352,38 400,31" fill="none"
                                        stroke="var(--color-orcha-sun)" stroke-width="2.5" stroke-linecap="round"
                                        vector-effect="non-scaling-stroke" />
                                </svg>
                            </div>

                            <div class="p-6 space-y-3 sm:p-7">
                                @if ($paket->category === 'open_trip')
                                    @if ($paket->kursi_habis)
                                        {{-- Kuotanya habis dan itu DISEBUT; yang tidak disebut angkanya.

                                             Sisa kursi sengaja tidak diumumkan di halaman
                                             publik: urusan ketersediaan dibicarakan lewat
                                             WhatsApp, dan angka di layar yang berbeda dari
                                             yang dikatakan tim di percakapan justru
                                             melemahkan keduanya.

                                             Yang tetap dilakukan halaman ini: berhenti
                                             menerima pendaftaran ketika armadanya memang
                                             sudah penuh, lalu mengantar orangnya ke tempat
                                             pertanyaannya bisa dijawab. Menerima pendaftaran
                                             yang tidak muat bukan menjaga peluang — ia
                                             menunda kabar buruknya sampai orang itu sudah
                                             mentransfer. --}}
                                        <div class="p-5 text-center rounded-2xl bg-orcha-foam">
                                            {{-- Tanpa ikon api.

                                                 Ikon api berwarna di sebelah kalimat pemasaran
                                                 terbaca sebagai emoji, bukan sebagai bagian
                                                 tampilan — dan itu membuat halamannya terasa
                                                 dirakit cepat. Kalimatnya sendiri sudah cukup
                                                 tegas; yang menguatkannya huruf tebal, bukan
                                                 gambar di sebelahnya. --}}
                                            <p class="text-base font-bold text-center text-orcha-navy">
                                                {{ __('Kuota untuk trip ini sudah habis') }}
                                            </p>
                                            <p class="mt-1.5 text-sm leading-relaxed text-slate-600">
                                                {{ __('Jangan sampai terlewat lagi — tanggal berikutnya biasanya cepat penuh juga.') }}
                                            </p>

                                            {{-- Tombolnya di dalam kotak, bukan menyerahkan orang ke
                                                 tombol WhatsApp umum di bawah: yang ini membawa pesan
                                                 pembuka yang sudah menanyakan tanggal berikutnya,
                                                 sehingga percakapannya mulai dari tempat yang masih
                                                 bisa ditutup jadi pendaftaran. --}}
                                            {{-- Daftar tunggu, bukan cuma tautan WhatsApp.

                                                 Tautan mengantar percakapan; yang tersimpan cuma di
                                                 kepala orang yang membalasnya. Kursi di trip ini
                                                 dilepas otomatis tiap jam ketika ada yang tidak
                                                 membayar — dan yang antre di sini adalah orang
                                                 pertama yang bisa dikabari saat itu terjadi. --}}
                                            @if ($tungguTerkirim)
                                                <div class="p-4 mt-4 text-sm text-left rounded-2xl bg-white/70">
                                                    <p class="flex items-center gap-2 font-bold text-orcha-navy">
                                                        <x-heroicon-s-check-circle class="w-5 h-5 text-orcha-ocean" />
                                                        {{ __('Anda masuk daftar tunggu') }}
                                                    </p>
                                                    <p class="mt-1 text-slate-600">
                                                        {{ __('Kami kabari begitu ada kursi yang terbuka — biasanya karena ada yang batal. Lewat email kalau Anda mengisinya, dan lewat WhatsApp kalau tidak.') }}
                                                    </p>
                                                </div>
                                            @else
                                                <div class="p-4 mt-4 text-left bg-white/70 rounded-2xl">
                                                    <p class="flex items-center gap-2 text-sm font-bold text-orcha-navy">
                                                        <x-heroicon-s-bell-alert class="w-5 h-5 text-orcha-ocean" />
                                                        {{ __('Mau dikabari kalau ada kursi terbuka?') }}
                                                    </p>

                                                    {{-- Nomor dan jumlah orang BERDAMPINGAN.

                                                         Ditumpuk ke bawah, kotak ini jadi hampir setinggi kartu
                                                         harganya sendiri — dan tawaran yang panjang di dasar
                                                         halaman lebih sering dilewati daripada diisi. Keduanya
                                                         pendek dan saling berkaitan, jadi memang muat sebaris.

                                                         Yang TIDAK ikut dipadatkan: labelnya. Tanpa label, kotak
                                                         angka di sebelah nomor tidak menyebut apa-apa dan yang
                                                         mengisinya harus menebak. --}}
                                                    <div class="grid gap-3 mt-3">
                                                        <div>
                                                            <label for="tunggu-nama" class="label-orcha">
                                                                {{ __('Nama') }} <x-wajib />
                                                            </label>
                                                            <input id="tunggu-nama" type="text" wire:model="tungguNama"
                                                                maxlength="120" placeholder="{{ __('Nama lengkap Anda') }}"
                                                                class="isian-orcha @error('tungguNama') isian-galat @enderror">
                                                            @error('tungguNama')
                                                                <p class="galat-orcha">{{ $message }}</p>
                                                            @enderror
                                                        </div>

                                                        {{-- Label DIPENDEKKAN, dan itu bukan soal selera.

                                                             Kartu ini duduk di kolom samping selebar ~380px.
                                                             "Nomor WhatsApp" pecah jadi dua baris di situ,
                                                             mendorong kotaknya turun sehingga tidak lagi sejajar
                                                             dengan kotak di sebelahnya — dan yang terlihat dua
                                                             isian yang tingginya berbeda tanpa alasan.

                                                             items-end menjaganya tetap rata bawah seandainya
                                                             salah satu label tetap pecah di layar yang lebih
                                                             sempit lagi. --}}
                                                        {{-- FLEX, bukan grid berkolom-span.

                                                             col-span-2 dan col-span-3 TIDAK ADA di CSS terbangun:
                                                             Tailwind hanya membuat kelas yang ditemukannya saat
                                                             build, dan keduanya belum pernah dipakai di proyek
                                                             ini. Akibatnya grid-cols-3 dengan dua isian menyisakan
                                                             satu kolom kosong di kanan — itulah ruang menganga
                                                             yang terlihat sejak awal, bukan salah tata letak.
                                                             Sudah diperiksa langsung di public/build/assets.
                                                             
                                                             flex-1 dan w-24 sudah ada di sana, jadi bentuk ini
                                                             tidak menunggu aset dibangun ulang. --}}
                                                        <div class="flex items-end gap-3">
                                                            <div class="flex-1">
                                                                <label for="tunggu-wa" class="label-orcha">
                                                                    {{ __('WhatsApp') }} <x-wajib />
                                                                </label>
                                                                <input id="tunggu-wa" type="tel" inputmode="tel"
                                                                    wire:model="tungguWa" maxlength="25"
                                                                    placeholder="0812 3456 7890"
                                                                    class="isian-orcha orcha-telp @error('tungguWa') isian-galat @enderror">
                                                            </div>

                                                            <div class="w-24 shrink-0">
                                                                <label for="tunggu-jumlah" class="label-orcha">
                                                                    {{ __('Orang') }} <x-wajib />
                                                                </label>
                                                                <input id="tunggu-jumlah" type="number" min="1" max="60"
                                                                    wire:model="tungguJumlah"
                                                                    class="isian-orcha @error('tungguJumlah') isian-galat @enderror">
                                                            </div>
                                                        </div>

                                                        @error('tungguWa')
                                                            <p class="galat-orcha">{{ $message }}</p>
                                                        @enderror
                                                        @error('tungguJumlah')
                                                            <p class="galat-orcha">{{ $message }}</p>
                                                        @enderror

                                                        {{-- Email OPSIONAL, dan keterangannya menyebut APA
                                                             bedanya kalau diisi.

                                                             Medan opsional tanpa alasan dilewati hampir semua
                                                             orang — dan yang melewatinya di sini kehilangan
                                                             satu-satunya jalan dikabari tanpa menunggu
                                                             seseorang mengangkat telepon. Jadi yang ditulis
                                                             bukan "opsional", melainkan untungnya. --}}
                                                        <div>
                                                            <label for="tunggu-email" class="label-orcha">
                                                                {{ __('Email') }}
                                                            </label>
                                                            <input id="tunggu-email" type="email" inputmode="email"
                                                                wire:model="tungguEmail" maxlength="150"
                                                                placeholder="nama@gmail.com"
                                                                class="isian-orcha @error('tungguEmail') isian-galat @enderror">
                                                            <p class="mt-1 text-xs text-slate-500">
                                                                {{ __('Boleh dikosongkan. Kalau diisi, kabar kursi terbuka terkirim otomatis — tidak menunggu kami sempat menelepon.') }}
                                                            </p>
                                                            @error('tungguEmail')
                                                                <p class="galat-orcha">{{ $message }}</p>
                                                            @enderror
                                                        </div>

                                                        {{-- Tanggal yang diminati, hanya kalau tanggalnya
                                                             memang lebih dari satu.

                                                             Kotak pilih berisi satu pilihan adalah pertanyaan
                                                             yang jawabannya sudah pasti — ia cuma menambah
                                                             satu benda yang harus dilewati mata pada borang
                                                             yang memang sengaja dibuat pendek. --}}
                                                        @php $tanggalAntre = $paket->keberangkatanTersedia()->get(); @endphp

                                                        @if ($tanggalAntre->count() > 1)
                                                            <div>
                                                                <label for="tunggu-tanggal" class="label-orcha">
                                                                    {{ __('Tanggal yang ditunggu') }}
                                                                </label>
                                                                <select id="tunggu-tanggal" wire:model="tungguTanggal"
                                                                    class="isian-orcha @error('tungguTanggal') isian-galat @enderror">
                                                                    <option value="">{{ __('Tanggal mana saja') }}</option>
                                                                    @foreach ($tanggalAntre as $kb)
                                                                        <option value="{{ $kb->id }}">{{ $kb->rentang_tanggal }}</option>
                                                                    @endforeach
                                                                </select>
                                                                <p class="mt-1 text-xs text-slate-500">
                                                                    {{ __('Pilih satu kalau Anda hanya bisa di tanggal tertentu — supaya kami tidak mengabari Anda untuk tanggal yang tidak cocok.') }}
                                                                </p>
                                                                @error('tungguTanggal')
                                                                    <p class="galat-orcha">{{ $message }}</p>
                                                                @enderror
                                                            </div>
                                                        @endif

                                                        <button type="button" wire:click="antre"
                                                            wire:loading.attr="disabled" wire:target="antre"
                                                            class="w-full btn-orcha btn-orcha-primary">
                                                            {{-- Span-nya dijadikan flex sendiri.

                                                                 .btn-orcha memang sudah align-items:center, tetapi
                                                                 perataan itu berlaku pada ANAK LANGSUNGNYA — yaitu
                                                                 span ini. Ikon dan tulisan di dalamnya kembali
                                                                 sejajar garis dasar, dan glif ikon duduk sedikit di
                                                                 bawahnya.

                                                                 Aman terhadap wire:loading: utilitas Tailwind di
                                                                 proyek ini TIDAK memakai !important, jadi
                                                                 style="display:none" yang dipasang Livewire tetap
                                                                 menang. Sudah diperiksa di tailwind.config.js —
                                                                 pada Bootstrap, .d-flex justru mengalahkannya dan
                                                                 kedua keadaan tombol tampil bersamaan. --}}
                                                            <span wire:loading.remove wire:target="antre"
                                                                class="inline-flex items-center gap-2">
                                                                <x-heroicon-o-bell-alert class="w-5 h-5" />
                                                                {{ __('Kabari Saya') }}
                                                            </span>
                                                            <span wire:loading wire:target="antre">{{ __('Menyimpan…') }}</span>
                                                        </button>

                                                        {{-- Satu baris keterangan untuk keduanya, di BAWAH tombol.

                                                             Di atas tombol ia menyisipkan jeda antara isian
                                                             terakhir dan tindakannya; di bawah, ia jadi penutup
                                                             yang menjawab "lalu apa" tanpa menahan siapa pun. --}}
                                                        <p class="text-xs leading-relaxed text-slate-500">
                                                            {{ __('Kami kabari begitu ada kursi terbuka — yang paling lama menunggu didahulukan, dan jumlahnya kami cocokkan dengan kursi yang tersedia.') }}
                                                        </p>
                                                    </div>
                                                </div>
                                            @endif

                                            <a href="{{ $waPenuh }}" target="_blank" rel="noopener noreferrer"
                                                class="w-full mt-3 btn-orcha btn-orcha-outline">
                                                <x-bi-whatsapp class="w-5 h-5" />
                                                {{ __('Tanya Tanggal Berikutnya') }}
                                            </a>
                                        </div>
                                    @else
                                        {{-- btn-orcha-sun, bukan btn-orcha-primary.

                                             Keduanya sama-sama emas, jadi di layar admin
                                             perbedaannya nyaris tidak terasa — tetapi
                                             .btn-orcha-sun itulah tombol yang dipakai beranda
                                             untuk ajakan utamanya, dan ia punya badan padat di
                                             bawahnya, kilau tipis di tepi atas, serta gerak
                                             turun saat ditekan. .btn-orcha-primary rata tanpa
                                             ketiganya.

                                             Ini SATU-SATUNYA tindakan utama di halaman ini:
                                             tombol di bawahnya hanya bertanya lewat WhatsApp.
                                             Keduanya tampil dengan bobot yang sama membuat
                                             pengunjung yang sudah siap mendaftar tetap memilih
                                             bertanya dulu — jalan yang jauh lebih panjang bagi
                                             keduanya.

                                             !py-4 dan !text-base: sedikit lebih besar daripada
                                             tombol lain di panel ini, supaya bobotnya terbaca
                                             sebelum tulisannya dibaca. --}}
                                        <a href="{{ tautan('pendaftaran-open-trip', ['paket' => $paket->uuid]) }}"
                                            class="w-full btn-orcha btn-orcha-sun !py-4 !text-base">
                                            <x-heroicon-o-pencil-square class="w-5 h-5" />
                                            {{ __('Daftar Sekarang') }}
                                            <x-heroicon-o-arrow-right class="w-5 h-5" />
                                        </a>
                                    @endif
                                @endif

                                {{-- Tombol WhatsApp umum, TIDAK digambar saat kuotanya habis.

                                     Kotak di atas sudah punya tombol WhatsApp sendiri, dan yang
                                     itu membawa pesan pembuka yang lebih tepat: menanyakan
                                     tanggal berikutnya, bukan bertanya umum soal paket yang
                                     sudah tidak bisa diikuti.

                                     Dua tombol WhatsApp bersusun bukan cuma berulang — yang
                                     kedua justru membatalkan maksud yang pertama, karena ia
                                     mengembalikan percakapan ke "tanya-tanya soal trip ini". --}}
                                @unless ($paket->category === 'open_trip' && $paket->kursi_habis)
                                    <a href="{{ $wa }}" target="_blank" rel="noopener noreferrer"
                                        class="w-full btn-orcha btn-orcha-outline">
                                        <x-bi-whatsapp class="w-5 h-5" />
                                        {{ __('Tanya via WhatsApp') }}
                                    </a>
                                @endunless

                                <div class="pt-4 mt-4 text-xs border-t border-orcha-foam text-slate-500">
                                    <p>{{ __('Uang muka') }} <strong class="text-orcha-navy">{{ $dp }}%</strong> {{ __('saat pemesanan. Pelunasan paling lambat') }}
                                        <strong class="text-orcha-navy">H-{{ $pelunasan }}</strong>
                                        {{-- Tanggalnya disebut HANYA bila paket ini memang
                                             cuma punya satu keberangkatan.

                                             Paket yang dijual untuk tiga tanggal punya tiga
                                             batas pelunasan, dan yang tertulis di sini dulu
                                             dihitung dari tanggal berangkat paket — benar
                                             untuk satu rombongan, dan terlalu awal untuk dua
                                             lainnya. Angka yang salah lebih buruk daripada
                                             tidak ada angka: pembacanya tidak punya alasan
                                             meragukannya. --}}
                                        @php
                                            $kbSatu = $pilihanTanggal->count() === 1 ? $pilihanTanggal->first() : null;
                                            $batasTampil = $kbSatu?->batas_pelunasan ?? ($pilihanTanggal->isEmpty() ? $paket->batas_pelunasan : null);
                                        @endphp
                                        @if ($batasTampil)
                                            ({{ $batasTampil->translatedFormat('j F Y') }})
                                        @endif
                                        {{ __('sebelum tanggal keberangkatan yang Anda pilih.') }}
                                    </p>
                                    <a href="{{ tautan('ketentuan-pembayaran') }}"
                                        class="inline-block mt-2 font-semibold text-orcha-ocean hover:underline">
                                        {{ __('Lihat ketentuan pembayaran') }}
                                    </a>

                                    <x-peringatan-pembayaran ringkas class="mt-3" />
                                </div>
                            </div>
                        </div>

                        @if ($paketLain->isNotEmpty())
                            <div class="panel-orcha reveal">
                                <h2 class="text-lg font-bold font-heading text-orcha-navy">
                                    {{ __(':kategori lainnya', ['kategori' => __($paket->category_label)]) }}</h2>
                                <div class="mt-4 space-y-3">
                                    @foreach ($paketLain as $lain)
                                        <a href="{{ tautan('paket-detail', $lain->uuid) }}"
                                            class="block p-4 transition border rounded-2xl border-orcha-foam hover:border-orcha-sky hover:bg-orcha-foam/40">
                                            <p class="text-sm font-bold text-orcha-navy">{{ $lain->teks('name') }}</p>
                                            <p class="mt-1 text-sm text-orcha-ocean">{{ $rupiah($lain->price) }}
                                                <span class="text-slate-500">{{ __('/ orang') }}</span>
                                            </p>
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </aside>
            </div>
        </div>
    </div>
</div>
