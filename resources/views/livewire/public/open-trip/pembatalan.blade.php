<?php

use App\Models\OpenTrip\Pembatalan;
use App\Support\BerkasKwitansi;
use App\Support\KirimPemberitahuan;
use App\Support\SalinanPelanggan;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\NomorTelepon;
use App\Support\PemilikPesanan;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('components.layouts.guest')] #[Title('Pengajuan Pembatalan — Orcha Journey')] class extends Component {
    public string $kode = '';

    public string $nama = '';

    public string $whatsapp = '';

    /**
     * Empat digit terakhir nomor WhatsApp yang dipakai saat memesan.
     *
     * Kunci kedua. Tanpa ini kode pesanan adalah satu-satunya penjaga, dan
     * kode itu bisa ditebak — lihat App\Support\PemilikPesanan.
     */
    public string $empatDigit = '';

    public string $email = '';

    public string $alasan = '';

    public string $penjelasan = '';

    public $jumlahDibatalkan = 1;

    public string $bank = '';

    public string $nomorRekening = '';

    public string $atasNama = '';

    public bool $setuju = false;

    /** Perangkap bot. */
    public string $situs = '';

    public bool $terkirim = false;

    public function mount(): void
    {
        $this->kode = strtoupper((string) request()->query('kode', ''));

        // Tautan dari email dan WhatsApp membawa kodenya sendiri. Tanpa ini,
        // pengisian otomatis baru jalan kalau kodenya diketik ulang — padahal
        // justru orang yang datang lewat tautan yang paling tidak perlu
        // mengetik apa pun.
        $this->updatedKode();
    }

    protected function rules(): array
    {
        return [
            // Kodenya boleh menunjuk open trip maupun sewa kendaraan. Dulu
            // hanya tabel pendaftaran yang diperiksa, jadi penyewa kendaraan
            // yang ingin membatalkan selalu ditolak "kode tidak ditemukan"
            // padahal kodenya benar.
            /*
             | Kode DAN empat digit diperiksa sebagai satu syarat, dengan satu
             | pesan yang sama untuk kedua kegagalan.
             |
             | Pesan yang membedakan "kode tidak ada" dari "nomor salah" akan
             | mengubah halaman ini jadi alat pemeriksa kode: penebak cukup
             | melihat pesan mana yang muncul untuk tahu kodenya sudah benar.
             */
            'kode' => ['required', 'string', 'max:20', fn ($atribut, $nilai, $gagal) => PemilikPesanan::cari($nilai, $this->empatDigit)
                ? null
                : $gagal(__('Kode pesanan dan empat digit terakhir WhatsApp tidak cocok. Periksa kembali keduanya.'))],
            'empatDigit' => ['required', 'digits:4'],
            'nama' => 'required|string|min:3|max:120',
            'whatsapp' => ['required', 'string', 'max:25', fn ($atribut, $nilai, $gagal) => NomorTelepon::sah($nilai)
                ? null
                : $gagal(__('Nomor WhatsApp belum benar. Contoh: 0812-3456-7890.'))],
            'email' => 'nullable|email|max:150',
            'alasan' => 'required|in:' . implode(',', array_keys(config('orcha.alasan_pembatalan'))),
            'penjelasan' => 'nullable|string|max:1000',
            'jumlahDibatalkan' => 'required|integer|min:1|max:60',
            /*
             | Rekening hanya diminta bila MEMANG ada yang dikirim.
             |
             | Pada pembatalan mendadak potongannya 100% dan kembaliannya nol —
             | meminta nomor rekening di situ berarti menyuruh orang mengetik
             | tiga medan yang tidak akan pernah dipakai, tepat saat ia baru tahu
             | uangnya hangus. Admin pun menerima nomor rekening yang harus
             | diabaikan, dan harus membuka tiap pengajuan untuk tahu mana yang
             | sebenarnya memindahkan uang.
             |
             | Diperiksa ULANG di server, bukan hanya disembunyikan di layar:
             | medan yang tersembunyi tetap bisa dikirim dari peramban.
             */
            'bank' => $this->adaPengembalian() ? 'required|string|max:60' : 'nullable|string|max:60',
            'nomorRekening' => $this->adaPengembalian()
                ? 'required|string|min:6|max:40|regex:/^[0-9\-\s]+$/'
                : 'nullable|string|max:40',
            'atasNama' => $this->adaPengembalian() ? 'required|string|min:3|max:120' : 'nullable|string|max:120',
            'setuju' => 'accepted',
        ];
    }

    /**
     * Adakah uang yang benar-benar kembali bila dibatalkan hari ini?
     *
     * Dipakai di dua tempat yang harus sepakat: aturan validasi dan tampilan.
     * Kalau keduanya menghitungnya sendiri-sendiri, suatu saat layar
     * menyembunyikan rekening sementara server masih mewajibkannya — dan yang
     * dibaca pengunjung hanyalah "nomor rekening wajib diisi" untuk medan yang
     * tidak ada di layarnya.
     *
     * Belum ada pesanan = dianggap ADA pengembalian: lebih baik meminta yang
     * tidak perlu daripada diam-diam melepas syarat pada pesanan yang justru
     * mengembalikan uang.
     */
    public function adaPengembalian(): bool
    {
        $pesanan = PemilikPesanan::cariTerbatas($this->kode, $this->empatDigit, request()->ip());

        if (! $pesanan) {
            return true;
        }

        $perkiraan = \App\Support\PerkiraanPotongan::untuk($pesanan);

        return $perkiraan === null || ($perkiraan['kembali'] ?? 0) > 0;
    }

    protected function validationAttributes(): array
    {
        return [
            'kode' => __('kode pesanan'),
            'jumlahDibatalkan' => __('jumlah peserta yang dibatalkan'),
            'nomorRekening' => __('nomor rekening'),
            'atasNama' => __('nama pemilik rekening'),
            'setuju' => __('persetujuan kebijakan pembatalan'),
        ];
    }

    /** Nomor dirapikan jadi 0812-3456-7890, apa pun cara pengguna menuliskannya. */
    public function updatedWhatsapp(): void
    {
        $this->whatsapp = NomorTelepon::rapi($this->whatsapp);
    }

    /**
     * Begitu kodenya cocok, isian yang sudah kami ketahui diisikan sendiri.
     *
     * Orang yang sedang membatalkan biasanya sedang kesal atau terburu-buru —
     * menyuruhnya mengetik ulang nama, nomor, dan email yang sudah ada di
     * pesanannya hanya menambah peluang salah ketik, dan nomor yang salah
     * ketik berarti perhitungan pengembaliannya tidak sampai ke siapa pun.
     *
     * Yang terisi tetap bisa diubah: rekening pengembalian kadang memang atas
     * nama orang lain, dan nomor WhatsApp bisa saja sudah berganti.
     */
    /** Digitnya diketik belakangan, jadi pemeriksaannya harus ikut berjalan. */
    public function updatedEmpatDigit(): void
    {
        $this->updatedKode();
    }

    public function updatedKode(): void
    {
        $pesanan = PemilikPesanan::cariTerbatas($this->kode, $this->empatDigit, request()->ip());

        if (! $pesanan) {
            return;
        }

        $this->nama = $this->nama ?: (string) $pesanan->nama;
        $this->whatsapp = $this->whatsapp ?: NomorTelepon::rapi((string) $pesanan->whatsapp);
        $this->email = $this->email ?: (string) $pesanan->email;

        // Pemesan dan pemilik rekening hampir selalu orang yang sama; kalau
        // tidak, tinggal diganti.
        $this->atasNama = $this->atasNama ?: (string) $pesanan->nama;

        // Sewa kendaraan dibatalkan utuh — tidak ada "dua dari lima peserta"
        // pada satu unit mobil. Isiannya pun disembunyikan di layar.
        $this->jumlahDibatalkan = $pesanan instanceof PenyewaanKendaraan
            ? 1
            : ($pesanan->jumlah_peserta ?: 1);
    }

    public function ajukan(): void
    {
        if (filled($this->situs)) {
            return;
        }

        $this->kode = strtoupper(trim($this->kode));
        $this->validate();

        $kunci = 'pembatalan:' . request()->ip();
        if (RateLimiter::tooManyAttempts($kunci, 5)) {
            $this->addError('nama', __('Terlalu banyak pengajuan dari perangkat ini. Silakan hubungi kami lewat WhatsApp.'));

            return;
        }
        RateLimiter::hit($kunci, 3600);

        $pembatalan = Pembatalan::create([
            'kode_pendaftaran' => $this->kode,
            'nama_pemohon' => $this->nama,
            'whatsapp' => $this->whatsapp,
            'email' => $this->email ?: null,
            'alasan' => $this->alasan,
            'penjelasan' => $this->penjelasan ?: null,
            'jumlah_dibatalkan' => $this->jumlahDibatalkan,
            /*
             | Tanpa pengembalian, ketiganya disimpan KOSONG — bukan string
             | kosong, dan bukan sisa isian otomatis.
             |
             | atasNama diisikan sendiri dari nama pemesan (lihat isi otomatis
             | di atas), jadi tanpa penegasan ini baris pembatalan berakhir
             | punya "atas nama" tanpa bank dan tanpa nomor: bentuk yang
             | terbaca seperti data rekening yang separuh hilang. Null di
             | ketiganya membuat admin bisa membedakan "tidak perlu dikirim"
             | dari "rekeningnya belum lengkap" hanya dengan melihat barisnya.
             */
            'bank' => $this->adaPengembalian() ? ($this->bank ?: null) : null,
            'nomor_rekening' => $this->adaPengembalian() ? ($this->nomorRekening ?: null) : null,
            'atas_nama_rekening' => $this->adaPengembalian() ? ($this->atasNama ?: null) : null,
        ]);

        $pesanan = $pembatalan->pesanan();
        $sewa = $pesanan instanceof PenyewaanKendaraan;

        $rincian = array_filter([
            'Jenis pesanan' => $sewa ? 'Sewa Kendaraan' : 'Open Trip',
            'Yang dibatalkan' => $sewa
                ? ($pesanan->nama_kendaraan ?: 'Unit kendaraan')
                : ($pesanan?->nama_paket ?: 'Open Trip'),
            'Pemohon' => $pembatalan->nama_pemohon,
            'WhatsApp' => $pembatalan->whatsapp,
            'Email' => $pembatalan->email,
            'Alasan' => $pembatalan->alasan_label,
            // Jumlah peserta hanya bermakna pada open trip; pada sewa kendaraan
            // yang dibatalkan adalah unitnya, dan "1 orang" hanya membingungkan.
            'Peserta dibatalkan' => $sewa ? null : $pembatalan->jumlah_dibatalkan.' orang',
            'Rekening pengembalian' => $pembatalan->bank.' · '.$pembatalan->nomor_rekening
                .' a.n. '.$pembatalan->atas_nama_rekening,
        ]);

        // Tanda terima pengajuan — bukan tanda pengembalian dana. Capnya
        // "Diajukan" supaya tidak terbaca sebagai janji dana sudah dikirim.
        $tandaTerima = BerkasKwitansi::buat(
            'Tanda Terima Pengajuan Pembatalan',
            $pembatalan->kode_pendaftaran,
            $rincian,
            $pembatalan->penjelasan,
            null,
            null,
            'Diajukan',
        );

        KirimPemberitahuan::kirim(
            'Pengajuan Pembatalan',
            $pembatalan->kode_pendaftaran,
            $rincian,
            $pembatalan->penjelasan,
            [],
            $tandaTerima
                ? [BerkasKwitansi::namaBerkas('pengajuan-pembatalan', $pembatalan->kode_pendaftaran) => $tandaTerima]
                : [],
            pelanggan: new SalinanPelanggan(
                email: $pembatalan->email,
                judul: 'Pengajuan Pembatalan Sudah Kami Terima',
                langkah: 'Pengajuan Anda tercatat. Tim kami menghitung besaran pengembalian sesuai kebijakan '
                    ."yang berlaku, lalu mengirim rinciannya lewat WhatsApp untuk Anda setujui.\n\n"
                    .'Dana dikirim paling lambat '.config('orcha.pengembalian.proses_hari_kerja').' hari kerja '
                    .'setelah perhitungan itu disetujui. Tanda terima terlampir adalah bukti pengajuan — bukan '
                    .'tanda dana sudah dikirim.',
            ),
        );

        $this->terkirim = true;
    }

    public function with(): array
    {
        $pesanan = PemilikPesanan::cariTerbatas($this->kode, $this->empatDigit, request()->ip());
        $sewa = $pesanan instanceof PenyewaanKendaraan;

        // Dua jenis pesanan diringkas jadi satu bentuk yang sama, supaya
        // tampilannya tidak bercabang dua di layar. Yang berbeda hanya isi
        // barisnya — unit dan jadwal ambil untuk sewa, trip dan tanggal
        // berangkat untuk open trip.
        $ringkas = match (true) {
            ! $pesanan => [],
            $sewa => [
                [__('Pemesan'), $pesanan->nama],
                [__('Kendaraan'), $pesanan->nama_kendaraan ?: __('Belum ditentukan')],
                [__('Mulai sewa'), $pesanan->jadwal_mulai?->locale(app()->getLocale())->translatedFormat('j F Y, H:i') ?: __('Menyusul')],
                [__('Lama sewa'), $pesanan->durasi_label],
            ],
            default => [
                [__('Pemesan'), $pesanan->nama],
                [__('Trip'), $pesanan->nama_paket ?: __('Belum ditentukan')],
                // Rombongan yang dipesan orang ini, bukan yang terdekat milik paket.
                [__('Tanggal berangkat'), $pesanan->keberangkatan?->rentang_tanggal
                    ?: ($pesanan->tanggal_berangkat?->locale(app()->getLocale())->translatedFormat('j F Y') ?: __('Menyusul'))],
                [__('Jumlah peserta'), (int) $pesanan->jumlah_peserta === 1
                    ? __('1 orang')
                    : __(':jumlah orang', ['jumlah' => $pesanan->jumlah_peserta])],
            ],
        };

        return [
            'pesanan' => $pesanan,
            'sewa' => $sewa,
            'ringkas' => $ringkas,
            // "Kalau saya batal sekarang, kembali berapa?" adalah pertanyaan
            // pertama pada tiap pembatalan. Dijawab di layar ini, bukan sehari
            // kemudian lewat WhatsApp.
            'perkiraan' => \App\Support\PerkiraanPotongan::untuk($pesanan),
            // Satu sumber untuk layar: aturan validasi memakai penolong yang sama.
            'adaPengembalian' => $this->adaPengembalian(),
            'daftarAlasan' => config('orcha.alasan_pembatalan'),
            // Tangga yang ditampilkan mengikuti jenis pesanannya. Menampilkan
            // tangga open trip kepada penyewa kendaraan bukan sekadar keliru
            // di layar — orang membuat keputusan membatalkan berdasarkan angka
            // yang ia baca di sini.
            'tanggaPengembalian' => $sewa
                ? config('orcha.pengembalian.tangga_sewa')
                : config('orcha.pengembalian.tangga'),
            // Dua aturan pengikatnya tampil untuk kedua jenis pesanan. Yang
            // paling perlu dibaca justru pelanggan yang sudah melunasi: sejak
            // aturan ini, melunasi lebih awal tidak lagi menghapus potongan.
            'aturanDasar' => config('orcha.pengembalian.aturan_dasar', []),
            'catatanSewa' => $sewa ? config('orcha.pengembalian.catatan_sewa', []) : [],
            'prosesHari' => config('orcha.pengembalian.proses_hari_kerja'),
        ];
    }
}; ?>

@php
    $wa = fn (string $pesan) => 'https://api.whatsapp.com/send?phone=' . config('orcha.whatsapp') . '&text=' . rawurlencode($pesan);
@endphp

<div>
    <x-page-hero :title="__('Pengajuan Pembatalan')" :eyebrow="__('Formulir Pembatalan')"
        subtitle="{{ __('Ajukan pembatalan open trip maupun sewa kendaraan di sini. Besaran pengembalian dana mengikuti jarak waktu pembatalan terhadap tanggal keberangkatan atau tanggal mulai sewa.') }}"
        image="images/HERO/pengajuan-pembatalan.webp" posisi="center 100%" />

    {{-- rak-panel + panel-orcha: bahasa rupa yang SAMA dengan beranda, blog,
         FAQ, dan testimoni.

         Sebelumnya halaman ini memakai .section-orcha di atas latar putih,
         yang memberi jarak atas clamp(4rem, 9vw, 8.5rem) — di layar lebar itu
         pita putih kosong setinggi hampir 150px antara foto kepala halaman
         dan isi pertama — dan kotak-kotaknya memakai .card-orcha yang sudutnya
         lebih tajam dan bingkainya kebiruan. --}}
    <div class="container-orcha rak-panel pb-6">
        <div>
            <div class="grid gap-6 lg:grid-cols-12">

                <div class="lg:col-span-8">
                    @if ($terkirim)
                        <div class="text-center panel-orcha reveal">
                            <x-heroicon-s-check-circle class="w-16 h-16 mx-auto text-orcha-sky" />
                            <h2 class="mt-4 text-2xl font-bold font-heading text-orcha-navy">{{ __('Pengajuan pembatalan diterima') }}</h2>
                            <p class="mt-2 text-sm text-slate-600">
                                Tim kami menghitung besaran pengembalian sesuai kebijakan, lalu mengirimkan rinciannya
                                lewat WhatsApp untuk Anda setujui. Dana dikirim paling lambat {{ $prosesHari }} hari
                                kerja setelah perhitungan disetujui.
                            </p>

                            <div class="flex flex-col justify-center gap-3 mt-6 sm:flex-row">
                                <a href="{{ $wa("Halo Orcha Journey, saya baru mengajukan pembatalan untuk kode $kode.") }}"
                                    target="_blank" rel="noopener noreferrer" class="btn-orcha btn-orcha-primary">
                                    <x-bi-whatsapp class="w-5 h-5" />
                                    {{ __('Konfirmasi via WhatsApp') }}
                                </a>
                                <a href="{{ tautan('kebijakan-pengembalian') }}" class="btn-orcha btn-orcha-outline">
                                    {{ __('Baca Kebijakan Pengembalian') }}
                                </a>
                            </div>
                        </div>
                    @else
                        <form wire:submit="ajukan" class="space-y-6 panel-orcha reveal">
                            <div class="hidden" aria-hidden="true">
                                <label for="pb-situs">{{ __('Jangan diisi') }}</label>
                                <input id="pb-situs" type="text" wire:model="situs" tabindex="-1" autocomplete="off">
                            </div>

                            <div>
                                <h2 class="text-xl font-bold font-heading text-orcha-navy">{{ __('Data Pemesanan') }}</h2>
                                <p class="mt-1 text-sm text-slate-500">{{ __('Berlaku untuk open trip maupun sewa kendaraan. Pembatalan hanya bisa diajukan oleh pemesan yang terdaftar.') }}</p>
                            </div>

                            <div>
                                {{-- Kode dan empat digit BERDAMPINGAN.

                                     Keduanya satu kunci yang sama: tidak ada gunanya mengisi
                                     salah satu saja, dan tidak ada yang bisa dicari sebelum
                                     dua-duanya terisi. Ditumpuk ke bawah, keduanya terbaca
                                     seperti dua langkah berurutan — pengisi mengetik kode,
                                     menunggu sesuatu terjadi, lalu baru menemukan isian
                                     kedua di bawahnya. Bersebelahan, hubungan itu terlihat
                                     sejak pandangan pertama.

                                     Di layar sempit grid-nya kembali satu kolom sendiri. --}}
                                <div class="grid gap-5 sm:grid-cols-2 sm:items-start">
                                    <div>
                                        <label for="pb-kode" class="label-orcha">{{ __('Kode pesanan') }} <x-wajib /></label>
                                        <input id="pb-kode" type="text" wire:model.live.debounce.500ms="kode" required
                                            maxlength="20" placeholder="{{ __('OT-1408-A7K3 atau SK-1608-ZGAN') }}"
                                            class="uppercase orcha-kode isian-orcha @error('kode') isian-galat @enderror">
                                        @error('kode')
                                            <p class="galat-orcha">{{ $message }}</p>
                                        @enderror
                                        <p class="mt-2 text-xs text-slate-500">
                                            {{ __('Kode ada di email dan tanda terima yang Anda terima saat memesan — diawali') }}
                                            <strong>OT-</strong> {{ __('untuk open trip,') }} <strong>SK-</strong> {{ __('untuk sewa kendaraan.') }}
                                        </p>
                                    </div>

                                    {{-- Kunci kedua.

                                         Kode saja tidak cukup: siapa pun yang menebaknya bisa
                                         melihat nama, trip, dan tanggal berangkat orang lain, lalu
                                         mengajukan pembatalan berikut rekening tujuan dananya
                                         sendiri. Empat digit terakhir nomor sendiri dipilih karena
                                         pemiliknya selalu tahu tanpa perlu mencari, sedangkan
                                         penebak kode tidak. --}}
                                    <div>
                                        <label for="pb-digit" class="label-orcha">
                                            {{ __('4 digit terakhir WhatsApp Anda') }} <x-wajib />
                                        </label>
                                        {{-- Mengisi lebar kolomnya, tidak lagi dipatok 9rem:
                                             sebagai kotak kecil di samping isian kode yang
                                             selebar kolom, keduanya tidak lagi terbaca sejajar.
                                             Angkanya ditengahkan supaya kotak selebar itu tetap
                                             terbaca sebagai isian empat digit. --}}
                                        <input id="pb-digit" type="text" inputmode="numeric" required
                                            wire:model.live.debounce.500ms="empatDigit" maxlength="4" placeholder="7890"
                                            class="text-center isian-orcha tracking-[.5em] font-bold @error('empatDigit') isian-galat @enderror">
                                        @error('empatDigit')
                                            <p class="galat-orcha">{{ $message }}</p>
                                        @enderror
                                        <p class="mt-2 text-xs text-slate-500">
                                            {{ __('Nomor yang Anda pakai saat memesan. Contoh: untuk 0812-3456-') }}<strong>7890</strong>{{ __(', isi') }} <strong>7890</strong>.
                                        </p>
                                    </div>
                                </div>

                                @if ($pesanan)
                                    <div class="p-5 mt-3 rounded-2xl bg-orcha-foam/70">
                                        <p
                                            class="flex items-center gap-2 text-xs font-bold tracking-wider uppercase text-orcha-ocean">
                                            <x-heroicon-s-check-badge class="w-4 h-4" />
                                            {{ $sewa ? __('Pesanan sewa ditemukan') : __('Pemesanan ditemukan') }}
                                        </p>
                                        <dl class="grid gap-4 mt-4 sm:grid-cols-2">
                                            @foreach ($ringkas as [$label, $nilai])
                                                <div>
                                                    <dt
                                                        class="text-xs font-semibold tracking-wider uppercase text-slate-500">
                                                        {{ $label }}</dt>
                                                    <dd class="font-bold text-orcha-navy">{{ $nilai }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                        {{-- Isian di bawah sudah terisi dari pesanan ini. Disebutkan
                                             supaya pengguna tahu itu bukan tebakan sistem, dan tahu
                                             bahwa ia boleh mengubahnya. --}}
                                        <p class="mt-4 text-xs text-slate-500">
                                            {{ __('Data pemohon di bawah kami isikan dari pesanan ini. Silakan ubah bila ada yang sudah berganti.') }}
                                        </p>
                                    </div>

                                    {{-- Perkiraan pengembalian.

                                         Angka ini yang dicari orang sebelum memutuskan, dan selama
                                         ini baru diketahuinya sehari kemudian lewat WhatsApp. Disebut
                                         perkiraan apa adanya: tim masih memeriksa hal yang tidak
                                         diketahui sistem, misalnya biaya yang sudah terlanjur
                                         dibayarkan ke pihak ketiga. --}}
                                    @if ($perkiraan)
                                        <div class="p-5 mt-3 border rounded-2xl border-orcha-foam">
                                            <p class="text-xs font-bold tracking-wider uppercase text-slate-500">
                                                {{ __('Perkiraan bila dibatalkan hari ini') }}
                                            </p>

                                            <div class="grid gap-4 mt-3 sm:grid-cols-3">
                                                @foreach ([
                                                    [__('Sudah dibayar'), $perkiraan['dibayar_teks'], 'text-orcha-navy'],
                                                    [__('Potongan (:persen%)', ['persen' => $perkiraan['persen']]), '− ' . $perkiraan['potongan_teks'], 'text-rose-600'],
                                                    [__('Perkiraan kembali'), $perkiraan['kembali_teks'], 'text-emerald-700'],
                                                ] as [$label, $nilai, $warna])
                                                    <div>
                                                        <dt class="text-xs text-slate-500">{{ $label }}</dt>
                                                        <dd class="text-lg font-bold {{ $warna }}">{{ $nilai }}</dd>
                                                    </div>
                                                @endforeach
                                            </div>

                                            <p class="mt-3 text-xs text-slate-500">
                                                {!! __('Dasarnya: :batas — potongan :persen% dari total biaya :total.', [
                                                    'batas' => '<strong>'.e(__($perkiraan['batas'])).'</strong>',
                                                    'persen' => $perkiraan['persen'],
                                                    'total' => e($perkiraan['total_teks']),
                                                ]) !!}
                                                @if ($perkiraan['potongan'] >= $perkiraan['dibayar'] && $perkiraan['persen'] > 0)
                                                    {{ __('Potongan dibatasi sebesar pembayaran Anda; sisanya tidak ditagihkan.') }}
                                                @endif
                                            </p>

                                            <p class="mt-2 text-xs text-slate-500">
                                                {{ __('Angka ini perkiraan. Tim kami memeriksa dulu biaya yang sudah terlanjur dikeluarkan, lalu mengirim perhitungan resminya untuk Anda setujui.') }}
                                            </p>
                                        </div>
                                    @endif
                                @elseif (filled($kode))
                                    <p class="mt-3 text-sm text-slate-500">{{ __('Kode belum cocok. Periksa kembali huruf dan angkanya.') }}</p>
                                @endif
                            </div>

                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="pb-nama" class="label-orcha">{{ __('Nama pemohon') }} <x-wajib /></label>
                                    <input id="pb-nama" type="text" wire:model="nama" required minlength="3"
                                        maxlength="120" placeholder="{{ __('Nama sesuai pendaftaran') }}"
                                        class="isian-orcha @error('nama') isian-galat @enderror">
                                    @error('nama')
                                        <p class="galat-orcha">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label for="pb-wa" class="label-orcha">{{ __('Nomor WhatsApp') }} <x-wajib /></label>
                                    <input id="pb-wa" type="tel" inputmode="tel" wire:model.blur="whatsapp" required minlength="8"
                                        maxlength="30" placeholder="0812-3456-7890"
                                        class="isian-orcha orcha-telp @error('whatsapp') isian-galat @enderror">
                                    @error('whatsapp')
                                        <p class="galat-orcha">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>

                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="pb-email" class="label-orcha">{{ __('Email') }} <span
                                            class="font-normal text-slate-400">{{ __('(opsional)') }}</span></label>
                                    <input id="pb-email" type="email" wire:model="email" maxlength="150"
                                        placeholder="{{ __('nama@email.com') }}"
                                        class="isian-orcha @error('email') isian-galat @enderror">
                                    @error('email')
                                        <p class="galat-orcha">{{ $message }}</p>
                                    @enderror
                                </div>
                                {{-- Satu unit kendaraan tidak bisa dibatalkan sebagian —
                                     tidak ada "dua dari lima peserta" pada satu mobil. Isiannya
                                     disembunyikan supaya tidak ada yang perlu dijawab, bukan
                                     ditampilkan terkunci. --}}
                                @unless ($sewa)
                                    <div>
                                        <label for="pb-jumlah" class="label-orcha">{{ __('Jumlah peserta yang dibatalkan') }}
                                            <x-wajib /></label>
                                        <input id="pb-jumlah" type="number" min="1" max="60" required
                                            wire:model="jumlahDibatalkan"
                                            class="isian-orcha @error('jumlahDibatalkan') isian-galat @enderror">
                                        @error('jumlahDibatalkan')
                                            <p class="galat-orcha">{{ $message }}</p>
                                        @enderror
                                        <p class="mt-2 text-xs text-slate-500">
                                            {{ __('Terisi sesuai jumlah peserta pada pesanan Anda. Kurangi bila hanya sebagian yang batal ikut.') }}
                                        </p>
                                    </div>
                                @endunless
                            </div>

                            <hr class="border-orcha-foam">

                            <div>
                                <h2 class="text-xl font-bold font-heading text-orcha-navy">{{ __('Alasan Pembatalan') }}</h2>
                            </div>

                            <div>
                                <label for="pb-alasan" class="label-orcha">{{ __('Alasan') }} <x-wajib /></label>
                                <select id="pb-alasan" wire:model="alasan" required
                                    class="isian-orcha @error('alasan') isian-galat @enderror">
                                    <option value="">{{ __('— Pilih alasan —') }}</option>
                                    @foreach ($daftarAlasan as $kunci => $label)
                                        <option value="{{ $kunci }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                                @error('alasan')
                                    <p class="galat-orcha">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="pb-penjelasan" class="label-orcha">{{ __('Penjelasan singkat') }} <span
                                        class="font-normal text-slate-400">{{ __('(opsional)') }}</span></label>
                                <textarea id="pb-penjelasan" rows="4" wire:model="penjelasan" maxlength="1000"
                                    placeholder="{{ __('Ceritakan situasinya agar tim kami bisa mempertimbangkan dengan tepat.') }}"
                                    class="isian-orcha @error('penjelasan') isian-galat @enderror"></textarea>
                                @error('penjelasan')
                                    <p class="galat-orcha">{{ $message }}</p>
                                @enderror
                            </div>

                            <hr class="border-orcha-foam">

                            {{-- Rekening hanya ditanyakan bila MEMANG ada yang dikirim.

                                 Pada pembatalan mendadak potongannya 100% dan kembaliannya
                                 nol. Meminta nomor rekening di situ berarti menyuruh orang
                                 mengetik tiga medan yang tidak akan pernah dipakai, tepat
                                 saat ia baru tahu uangnya hangus — dan admin menerima nomor
                                 rekening yang harus diabaikan. --}}
                            @if ($adaPengembalian)
                            <div>
                                <h2 class="text-xl font-bold font-heading text-orcha-navy">{{ __('Rekening Pengembalian') }}</h2>

                                <x-peringatan-pembayaran ringkas class="mt-3" />
                                <p class="mt-1 text-sm text-slate-500">{{ __('Dana hanya dikirim ke rekening atas nama pemesan yang melakukan pembayaran.') }}</p>
                            </div>

                            <div class="grid gap-5 sm:grid-cols-3">
                                <div>
                                    <label for="pb-bank" class="label-orcha">{{ __('Bank') }} <x-wajib /></label>
                                    <input id="pb-bank" type="text" wire:model="bank" required maxlength="60"
                                        placeholder="{{ __('Contoh: BCA') }}"
                                        class="isian-orcha @error('bank') isian-galat @enderror">
                                    @error('bank')
                                        <p class="galat-orcha">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label for="pb-rek" class="label-orcha">{{ __('Nomor rekening') }} <x-wajib /></label>
                                    <input id="pb-rek" type="text" wire:model="nomorRekening" required minlength="6"
                                        maxlength="40" placeholder="0000000000"
                                        class="isian-orcha @error('nomorRekening') isian-galat @enderror">
                                    @error('nomorRekening')
                                        <p class="galat-orcha">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label for="pb-an" class="label-orcha">{{ __('Atas nama') }} <x-wajib /></label>
                                    <input id="pb-an" type="text" wire:model="atasNama" required minlength="3"
                                        maxlength="120" placeholder="{{ __('Nama pemilik rekening') }}"
                                        class="isian-orcha @error('atasNama') isian-galat @enderror">
                                    @error('atasNama')
                                        <p class="galat-orcha">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                            @else
                                {{-- Tanpa pengembalian, mengabari TETAP berguna — dan
                                     alasannya harus tertulis, kalau tidak orang menutup
                                     halaman ini dan pergi tanpa kabar. Kebijakan Orcha
                                     sendiri membedakan "batal" dari "tidak datang tanpa
                                     kabar"; yang kedua tidak menolong siapa pun. --}}
                                <div class="p-5 rounded-2xl bg-orcha-foam/60">
                                    <p class="text-sm font-bold text-orcha-navy">{{ __('Tidak ada dana yang kembali untuk tanggal ini') }}</p>
                                    <p class="mt-1 text-sm text-slate-600">
                                        {{ __('Karena itu rekening tidak kami minta. Mengabari kami tetap penting: kursi Anda dilepas, dan tim tidak menunggu Anda di titik jemput.') }}
                                    </p>
                                    <p class="mt-3 text-sm text-slate-600">
                                        {{ __('Masih ingin berangkat di tanggal lain? Menjadwalkan ulang hampir selalu lebih baik daripada membatalkan — tanyakan dulu sebelum mengirim formulir ini.') }}
                                    </p>
                                    <a href="{{ $wa(__('Halo Orcha Journey, saya ingin menanyakan penjadwalan ulang trip saya.')) }}"
                                        target="_blank" rel="noopener noreferrer"
                                        class="mt-3 btn-orcha btn-orcha-outline !py-2 !text-sm">
                                        <x-bi-whatsapp class="w-4 h-4" />
                                        {{ __('Tanya Penjadwalan Ulang') }}
                                    </a>
                                </div>
                            @endif

                            <label class="flex items-start gap-3 text-sm cursor-pointer text-slate-600">
                                <input type="checkbox" wire:model="setuju" required
                                    class="mt-0.5 w-5 h-5 rounded border-orcha-foam text-orcha-ocean focus:ring-orcha-sky">
                                <span>
                                    @if ($adaPengembalian)
                                        <x-wajib /> {{ __('Saya memahami bahwa besaran pengembalian mengikuti') }}
                                        <a href="{{ tautan('kebijakan-pengembalian') }}"
                                            class="font-semibold text-orcha-ocean hover:underline">{{ __('Kebijakan Pembatalan & Pengembalian Dana') }}</a>{{ __(', dan perhitungannya dihitung dari tanggal pengajuan ini diterima.') }}
                                    @else
                                        <x-wajib /> {{ __('Saya memahami bahwa pembatalan pada tanggal ini TIDAK mendapat pengembalian dana, sesuai') }}
                                        <a href="{{ tautan('kebijakan-pengembalian') }}"
                                            class="font-semibold text-orcha-ocean hover:underline">{{ __('Kebijakan Pembatalan & Pengembalian Dana') }}</a>.
                                    @endif
                                </span>
                            </label>
                            @error('setuju')
                                <p class="galat-orcha">{{ $message }}</p>
                            @enderror

                            <p class="text-xs text-slate-500">{{ __('Kolom bertanda') }} <x-wajib /> {{ __('wajib diisi.') }}</p>

                            <button type="submit" class="w-full btn-orcha btn-orcha-primary"
                                wire:loading.attr="disabled">
                                <span wire:loading.remove wire:target="ajukan">{{ $adaPengembalian ? __('Ajukan Pembatalan') : __('Beri Tahu Kami Batal') }}</span>
                                <span wire:loading wire:target="ajukan">{{ __('Mengirim…') }}</span>
                            </button>
                        </form>
                    @endif
                </div>

                <aside class="lg:col-span-4">
                    {{-- Ikut menggulung bersama halaman, berhenti di atas layar --}}
                    <div class="space-y-6 lg:sticky lg:top-24">
                        <div class="panel-orcha reveal">
                            <h2 class="text-lg font-bold font-heading text-orcha-navy">{{ __('Besaran pengembalian') }}</h2>
                            <div class="mt-4 space-y-3">
                                {{-- Yang ditebalkan adalah POTONGANNYA, bukan kalimat
                                     "pembayaran dikurangi potongan". Angka itu yang dicari
                                     mata orang yang sedang menimbang batal atau tidak;
                                     kalimatnya sendiri tidak memberi tahu apa-apa. --}}
                                @foreach ($tanggaPengembalian as $baris)
                                    <div class="p-3 rounded-2xl bg-orcha-foam/60">
                                        <p class="text-xs text-slate-500">{{ __($baris['batas']) }}</p>
                                        {{-- strtolower() HANYA untuk Bahasa Indonesia.

                                             Kalimatnya dirakit "Potongan " + potongan, jadi
                                             huruf besarnya diturunkan supaya menyambung. Dalam
                                             Bahasa Inggris kuncinya kalimat utuh, dan
                                             menurunkan hurufnya di sana merusak kata yang
                                             memang berawalan kapital. --}}
                                        <p class="text-sm font-bold text-orcha-navy">
                                            {{ __('Potongan :potongan', ['potongan' => \App\Support\Bahasa::inggris() ? __($baris['potongan']) : strtolower(__($baris['potongan']))]) }}
                                        </p>
                                        <p class="text-xs text-slate-500">{{ __('Kembali: :nilai', ['nilai' => __($baris['kembali'])]) }}</p>
                                    </div>
                                @endforeach
                            </div>
                            {{-- Dua aturan pengikatnya ikut tampil di sini, bukan hanya di
                                 halaman kebijakan. Orang membuat keputusan membatalkan di
                                 layar ini, dan yang paling perlu membacanya adalah
                                 pelanggan yang sudah melunasi. --}}
                            <ul class="mt-4 space-y-2 text-xs text-slate-600">
                                @foreach ($aturanDasar as $aturan)
                                    <li class="flex gap-2">
                                        <span class="font-bold text-orcha-ocean">•</span>
                                        <span>{{ __($aturan) }}</span>
                                    </li>
                                @endforeach
                            </ul>

                            @if ($catatanSewa)
                                <ul class="mt-3 space-y-2 text-xs text-slate-500">
                                    @foreach ($catatanSewa as $catatan)
                                        <li class="flex gap-2">
                                            <span class="text-orcha-ocean">•</span>
                                            <span>{{ __($catatan) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            <p class="mt-4 text-xs text-slate-500">
                                {{ __('Dihitung dari tanggal pengajuan diterima, bukan tanggal pengajuan lisan.') }}
                                {{ $sewa ? __('Jaraknya dihitung ke waktu mulai sewa.') : '' }}
                            </p>
                        </div>

                        <div class="panel-orcha reveal">
                            <h2 class="text-lg font-bold font-heading text-orcha-navy">{{ __('Yang terjadi setelah ini') }}</h2>
                            <ol class="mt-4 space-y-3 text-sm text-slate-600">
                                @foreach ([
                                    __('Tim kami memeriksa data pemesanan Anda.'),
                                    __('Kami kirim perhitungan pengembalian lewat WhatsApp.'),
                                    __('Setelah Anda setujui, dana diproses ke rekening yang dicantumkan.'),
                                    __('Dana masuk paling lambat :hari hari kerja.', ['hari' => $prosesHari]),
                                ] as $i => $langkah)
                                    <li class="flex gap-3">
                                        <span
                                            class="flex items-center justify-center w-6 h-6 text-xs font-bold text-white rounded-full shrink-0 bg-orcha-ocean">{{ $i + 1 }}</span>
                                        <span>{{ $langkah }}</span>
                                    </li>
                                @endforeach
                            </ol>
                        </div>

                        <div class="panel-orcha reveal bg-orcha-foam/50">
                            <p class="text-sm text-slate-600">{{ __('Ingin mengubah tanggal saja, bukan membatalkan?') }}</p>
                            <a href="{{ $wa('Halo Orcha Journey, saya ingin menanyakan penjadwalan ulang trip saya.') }}"
                                target="_blank" rel="noopener noreferrer"
                                class="w-full mt-3 btn-orcha btn-orcha-primary !py-2.5 !text-sm">
                                <x-bi-whatsapp class="w-4 h-4" />
                                {{ __('Tanya Penjadwalan Ulang') }}
                            </a>
                        </div>
                    </div>
                </aside>
            </div>
        </div>
    </div>

    <x-skrip-isian />
</div>
