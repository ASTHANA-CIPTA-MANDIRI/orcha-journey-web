<?php

use App\Services\DokuCheckout;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\PemilikPesanan;
use App\Support\TagihanPesanan;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Satu halaman untuk pertanyaan "pesanan saya sekarang bagaimana?".
 *
 * Sebelumnya pelanggan menerima surat DUA kali — saat mengirim formulir, dan
 * saat pembayarannya diperiksa. Di antara keduanya ia buta: kursinya sudah
 * dikunci belum, peserta mana yang belum mengisi formulir kesehatan, kapan
 * batas pelunasannya, buktinya yang kemarin sudah dibuka atau belum.
 *
 * Semua jawabannya sudah tersimpan; yang tidak ada cuma tempat melihatnya.
 * Akibatnya tiap pertanyaan itu berubah jadi percakapan WhatsApp yang harus
 * dijawab manusia satu per satu — beban yang tumbuh seiring jumlah pesanan,
 * padahal jawabannya selalu sama.
 *
 * Kuncinya sama dengan halaman pembatalan: kode DAN empat digit terakhir
 * nomor WhatsApp. Halaman ini menampilkan lebih banyak daripada halaman mana
 * pun, jadi justru di sini penjagaannya paling penting.
 */
new #[Layout('components.layouts.guest')] #[Title('Lacak Pesanan — Orcha Journey')] class extends Component {
    #[Url(as: 'kode', except: '')]
    public string $kode = '';

    public string $empatDigit = '';

    /** Sudah menekan "Lihat", supaya pesan gagal tidak muncul sebelum dicoba. */
    public bool $dicari = false;

    public function lihat(): void
    {
        $this->dicari = true;
    }

    public function with(): array
    {
        $pesanan = PemilikPesanan::cariTerbatas($this->kode, $this->empatDigit, request()->ip());

        // Dipakai menentukan ajakan yang ditampilkan, jadi harus ada di kedua
        // cabang — termasuk saat pesanannya belum ketemu.
        $gerbangAktif = app(DokuCheckout::class)->aktif();

        if (! $pesanan) {
            return [
                'pesanan' => null,
                'sewa' => false,
                'tagihan' => [],
                'pembayaran' => collect(),
                'gerbangAktif' => $gerbangAktif,
            ];
        }

        return [
            'pesanan' => $pesanan,
            'gerbangAktif' => $gerbangAktif,
            'sewa' => $pesanan instanceof PenyewaanKendaraan,
            'tagihan' => TagihanPesanan::untuk($pesanan),

            /*
             | Riwayat bukti yang pernah dikirim, terbaru di atas.
             |
             | Catatan admin ikut ditampilkan HANYA untuk bukti yang ditolak.
             | Itu satu-satunya keadaan yang menuntut pelanggan berbuat sesuatu,
             | dan alasannya harus terbaca olehnya — bukan menunggu ada yang
             | sempat menuliskannya lagi lewat WhatsApp.
             */
            'pembayaran' => KonfirmasiPembayaran::where('kode', $pesanan->kode)
                ->latest()
                ->get(),
        ];
    }
}; ?>

@php
    $rupiah = fn ($angka) => 'Rp ' . number_format((float) $angka, 0, ',', '.');

    $rupaStatus = [
        'baru' => ['bg-orcha-sky/15 text-orcha-ocean', __('Pesanan Anda sudah kami terima dan sedang kami periksa ketersediaannya.')],
        'dihubungi' => ['bg-orcha-sun/25 text-orcha-navy', __('Tim kami sudah menghubungi Anda. Kursi dikunci setelah uang muka masuk.')],
        'dp_masuk' => ['bg-emerald-100 text-emerald-800', __('Uang muka sudah kami terima — kursi Anda terkunci. Tinggal pelunasan.')],
        'lunas' => ['bg-emerald-100 text-emerald-800', __('Pembayaran lunas. Jam kumpul dikirim H-1 sebelum keberangkatan.')],
        'batal' => ['bg-rose-100 text-rose-800', __('Pesanan ini sudah dibatalkan.')],
    ];
@endphp

<div>
    <x-page-hero :title="__('Lacak Pesanan')" :eyebrow="__('Open Trip & Sewa Kendaraan')"
        subtitle="{{ __('Lihat status pesanan, sisa tagihan, dan pembayaran yang sudah masuk — tanpa perlu bertanya lewat WhatsApp.') }}"
        image="images/HERO/form-konfirmasi-pembayaran.webp" />

    {{-- rak-panel: panel pertama NAIK MENINDIH kepala halaman, sama seperti
         beranda, blog, FAQ, dan testimoni. Sebelumnya pembungkusnya memberi
         jarak atas di atas latar putih — pita putih kosong antara foto kepala
         halaman dan isi pertama. --}}
    {{-- PETAK DUA KOLOM, bukan satu lajur panjang.

         Hasil pencarian ini lima panel yang bertumpuk: status, tagihan,
         daftar pembayaran, formulir kesehatan, dan pembatalan. Satu lajur
         sempit di tengah layar selebar 1440 berarti menggulung empat layar
         penuh untuk membaca yang sebagian besar muat berdampingan — dan yang
         paling dicari pelanggan, SISA TAGIHAN, justru paling jauh dari mata
         saat halaman pertama terbuka. --}}
    <div class="container-orcha rak-panel pb-6">
        <div class="grid gap-4 sm:gap-5 lg:grid-cols-12">

            <div class="panel-orcha reveal lg:col-span-12">
                <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Pesanan Anda') }}</p>
                <h2 class="mt-3 judul-panel-kecil">{{ __('Cari pesanan.') }}</h2>

                <div class="grid gap-4 mt-5 sm:grid-cols-12 sm:items-end">
                    <div class="sm:col-span-6">
                        <label for="lp-kode" class="label-orcha">{{ __('Kode pesanan') }} <x-wajib /></label>
                        <input id="lp-kode" type="text" wire:model="kode" maxlength="30"
                            placeholder="{{ __('OT-3108-K7QMXV atau SK-3108-B2MQXV') }}" class="uppercase orcha-kode isian-orcha">
                    </div>

                    <div class="sm:col-span-3">
                        <label for="lp-digit" class="label-orcha">{{ __('4 digit WhatsApp') }} <x-wajib /></label>
                        <input id="lp-digit" type="text" inputmode="numeric" maxlength="4" wire:model="empatDigit"
                            placeholder="7890" class="font-bold text-center isian-orcha tracking-[.4em]">
                    </div>

                    <div class="sm:col-span-3">
                        <button type="button" wire:click="lihat" class="w-full btn-orcha btn-orcha-sun">
                            <span wire:loading.remove wire:target="lihat">{{ __('Lihat Pesanan') }}</span>
                            <span wire:loading wire:target="lihat">{{ __('Mencari…') }}</span>
                        </button>
                    </div>
                </div>

                <p class="mt-3 catatan-isian">
                    {{ __('Kode ada di email dan tanda terima yang Anda terima saat memesan. Empat digitnya diambil dari nomor WhatsApp yang Anda pakai waktu itu.') }}
                </p>
            </div>

            @if ($dicari && ! $pesanan)
                {{-- Satu pesan untuk kedua kegagalan. Pesan yang membedakan
                     "kode tidak ada" dari "nomor salah" akan mengubah halaman ini
                     jadi alat pemeriksa kode. --}}
                <div class="p-5 text-sm rounded-2xl bg-rose-50 text-rose-800 lg:col-span-12">
                    {{ __('Kode pesanan dan empat digit WhatsApp tidak cocok. Periksa kembali keduanya — keduanya ada di email yang Anda terima saat memesan.') }}
                </div>
            @endif

            @if ($pesanan)
                @php
                    $status = $pesanan->status ?? 'baru';
                    [$rupa, $penjelasan] = $rupaStatus[$status] ?? ['bg-slate-100 text-slate-700', ''];
                @endphp

                {{-- KIRI: siapa, trip apa, kapan — lalu kesiapan peserta. --}}
                <div class="space-y-4 sm:space-y-5 lg:col-span-7">

                <div class="panel-orcha reveal">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="px-3 py-1 text-xs font-bold rounded-full {{ $rupa }}">
                            {{ __($pesanan->status_label ?? 'Baru') }}
                        </span>
                        <span class="font-mono text-sm text-slate-500">{{ $pesanan->kode }}</span>
                    </div>

                    @if ($penjelasan)
                        <p class="mt-3 leading-relaxed text-slate-700">{{ $penjelasan }}</p>
                    @endif

                    <dl class="grid gap-4 mt-6 sm:grid-cols-2">
                        <div>
                            <dt class="label-fakta">{{ __('Pemesan') }}</dt>
                            <dd class="nilai-fakta">{{ $pesanan->nama }}</dd>
                        </div>
                        <div>
                            <dt class="label-fakta">
                                {{ $sewa ? __('Kendaraan') : __('Trip') }}
                            </dt>
                            <dd class="nilai-fakta">
                                {{ $sewa ? ($pesanan->nama_kendaraan ?: __('Belum ditentukan')) : ($pesanan->nama_paket ?: __('Belum ditentukan')) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="label-fakta">
                                {{ $sewa ? __('Mulai sewa') : __('Tanggal berangkat') }}
                            </dt>
                            <dd class="nilai-fakta">
                                @if ($sewa)
                                    {{ $pesanan->jadwal_mulai?->locale(app()->getLocale())->translatedFormat('j F Y, H:i') ?: __('Menyusul') }}
                                @else
                                    {{-- Rombongan yang DIPESAN orang ini lebih dulu.
                                         jadwal_label milik paket memulangkan rombongan
                                         terdekat, yang pada paket bertanggal banyak
                                         bukan tanggal pesanan ini. --}}
                                    {{ $pesanan->keberangkatan?->rentang_tanggal
                                        ?: ($pesanan->tanggal_berangkat?->locale(app()->getLocale())->translatedFormat('j F Y')
                                            ?: ($pesanan->paket?->jadwal_label ?: __('Menyusul'))) }}
                                @endif
                            </dd>
                        </div>
                        @unless ($sewa)
                            <div>
                                <dt class="label-fakta">{{ __('Peserta') }}</dt>
                                <dd class="nilai-fakta">
                                    {{ $pesanan->jumlah_peserta == 1
                                        ? __('1 orang')
                                        : __(':jumlah orang', ['jumlah' => $pesanan->jumlah_peserta]) }}
                                </dd>
                            </div>
                        @endunless
                    </dl>
                </div>



                {{-- KANAN: uang. Ditaruh di kolom sendiri supaya SISA TAGIHAN
                     terlihat tanpa menggulung — itu yang dicari hampir semua
                     orang yang membuka halaman ini. --}}
                </div>

                <div class="space-y-4 sm:space-y-5 lg:col-span-5 lg:row-span-2">

                @if ($tagihan)
                    <div class="panel-orcha reveal">
                        <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Uang') }}</p>
                        <h2 class="mt-3 judul-panel-kecil">{{ __('Tagihan.') }}</h2>

                        <dl class="mt-4 divide-y divide-[#f1e8dc]">
                            {{-- Warnanya dipilih lewat PENANDA ('sisa'), bukan lewat
                                 labelnya: begitu labelnya diterjemahkan, perbandingan
                                 dengan kata Indonesia berhenti cocok di /en dan sisa
                                 tagihan kehilangan warnanya tanpa galat apa pun. --}}
                            @foreach ([['total', __('Total'), $tagihan['total']], ['sudah', __('Sudah dibayar'), $tagihan['sudah']], ['sisa', __('Sisa'), $tagihan['sisa']]] as [$kunci, $label, $angka])
                                <div class="flex items-center justify-between py-3">
                                    <dt class="text-slate-600">{{ $label }}</dt>
                                    <dd
                                        class="font-bold {{ $kunci === 'sisa' && $angka > 0 ? 'text-orcha-toska' : 'text-orcha-navy' }}">
                                        {{ $rupiah($angka) }}
                                    </dd>
                                </div>
                            @endforeach
                        </dl>

                        {{-- Ajakannya mengikuti yang benar-benar ditemui pelanggan saat
                             tautannya dibuka: tombol bayar, atau formulir bukti bila
                             gerbangnya sedang tidak bisa dihubungi. --}}
                        @if ($tagihan['sisa'] > 0 && $status !== 'batal')
                            <a href="{{ tautan('konfirmasi-pembayaran', ['kode' => $pesanan->kode]) }}" wire:navigate
                                class="w-full mt-5 btn-orcha btn-orcha-sun">
                                {{ $gerbangAktif ? __('Bayar Sekarang') : __('Kirim Bukti Pembayaran') }}
                            </a>
                        @endif
                    </div>
                @endif

                @if ($pembayaran->isNotEmpty())
                    <div class="panel-orcha reveal">
                        {{-- "Bukti yang Anda Kirim" hanya benar bila pelanggan memang
                             mengirimkannya. Sejak pembayaran publik lewat gerbang, daftar
                             ini berisi pembayaran yang masuk sendiri — dan sebagian
                             dicatatkan admin. Judul yang salah membuat pelanggan mencari
                             gambar yang tidak pernah ia unggah. --}}
                        <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Riwayat') }}</p>
                        <h2 class="mt-3 judul-panel-kecil">
                            {{ $gerbangAktif ? __('Pembayaran Anda.') : __('Bukti yang Anda kirim.') }}
                        </h2>

                        <ul class="mt-4 divide-y divide-[#f1e8dc]">
                            @foreach ($pembayaran as $bayar)
                                <li class="py-4">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-bold text-orcha-navy">{{ $rupiah($bayar->nominal) }}</span>
                                        <span
                                            class="px-2.5 py-1 text-xs font-bold rounded-full @class([
                                                'bg-emerald-100 text-emerald-800' => $bayar->status === 'diterima',
                                                'bg-rose-100 text-rose-800' => $bayar->status === 'ditolak',
                                                'bg-orcha-sun/25 text-orcha-navy' => !in_array($bayar->status, ['diterima', 'ditolak']),
                                            ])">
                                            {{ __(config('orcha.status_pembayaran')[$bayar->status] ?? 'Menunggu Dicek') }}
                                        </span>
                                    </div>
                                    <p class="mt-1 text-sm text-slate-500">
                                        {{ __('Dikirim :tanggal', [
                                            'tanggal' => $bayar->created_at?->locale(app()->getLocale())->translatedFormat('j F Y, H:i'),
                                        ]) }}
                                    </p>

                                    {{-- Alasan penolakan ditampilkan apa adanya: itu
                                         satu-satunya keadaan yang menuntut pelanggan
                                         berbuat sesuatu, dan tanpa alasannya ia cuma
                                         tahu "ditolak" tanpa tahu harus bagaimana. --}}
                                    @if ($bayar->status === 'ditolak' && $bayar->catatan_admin)
                                        <p class="p-3 mt-2 text-sm rounded-xl bg-rose-50 text-rose-800">
                                            {{ $bayar->catatan_admin }}
                                        </p>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                </div>

                {{-- Kesiapan peserta ditaruh SESUDAH kolom uang di markah.

                     Di layar sempit urutannya menentukan: yang dicari hampir
                     semua orang yang membuka halaman ini adalah SISA TAGIHAN,
                     dan menaruh formulir kesehatan di atasnya berarti ia harus
                     digulung dulu. Di layar lebar ia kembali ke bawah kartu
                     status lewat petak sendiri — kolom uang sudah menempati
                     dua baris di sebelahnya. --}}
                @unless ($sewa)
                    <div class="panel-orcha reveal lg:col-span-7">
                        <p class="label-bagian"><span class="w-6 h-px bg-orcha-sun"></span> {{ __('Peserta') }}</p>
                        <h2 class="mt-3 judul-panel-kecil">{{ __('Formulir kesehatan.') }}</h2>

                        <p class="mt-2 text-slate-600">
                            {{ __(':terisi dari :total peserta sudah mengisi.', [
                                'terisi' => $pesanan->kesehatan_terisi,
                                'total' => $pesanan->jumlah_peserta,
                            ]) }}
                        </p>

                        @if (!$pesanan->kesehatan_lengkap)
                            {{-- Nama yang BELUM mengisi disebut satu per satu.
                                 "3 dari 5 sudah" memaksa ketua rombongan menanyai
                                 kelimanya lagi untuk tahu dua yang mana. --}}
                            @if ($pesanan->peserta_belum_isi)
                                <p class="mt-3 text-sm text-slate-600">{{ __('Belum mengisi:') }}</p>
                                <ul class="flex flex-wrap gap-2 mt-2">
                                    @foreach ($pesanan->peserta_belum_isi as $nama)
                                        <li
                                            class="px-3 py-1 text-sm font-semibold rounded-full bg-orcha-foam text-orcha-navy">
                                            {{ $nama }}
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            <a href="{{ tautan('riwayat-kesehatan', ['kode' => $pesanan->kode]) }}" wire:navigate
                                class="mt-5 btn-orcha btn-orcha-outline">
                                {{ __('Isi Formulir Kesehatan') }}
                            </a>
                        @endif
                    </div>
                @endunless

                @if ($status !== 'batal')
                    <p class="text-sm text-center lg:col-span-12 label-ringkas">
                        {{ __('Perlu membatalkan?') }}
                        <a href="{{ tautan('pembatalan', ['kode' => $pesanan->kode]) }}" wire:navigate
                            class="font-semibold text-orcha-toska hover:underline">{{ __('Ajukan pembatalan') }}</a>.
                    </p>
                @endif
            @endif
        </div>
    </div>
    {{-- Perapi isian: kode pesanan diberi tanda hubungnya sambil diketik. --}}
    <x-skrip-isian />
</div>
