{{-- REKAP PENGELUARAN — realisasi, BUKAN rencana.

     Dokumen ketiga di samping penawaran dan RAB internal. Yang dibawa ke
     rapat keuangan bukan rencana belanja melainkan apa yang benar-benar
     ditagih vendor dan apa yang sudah dibayar — dan selama satu-satunya
     cetakan adalah RAB internal, angka RENCANA yang dibacakan sebagai
     realisasi.

     Berisi modal, tagihan, dan untung: internal, sama seperti rab-internal.
     Tata letaknya pun mengikutinya — tabel saja (dompdf tidak mengenal
     flexbox/grid), Helvetica, gaya di dokumen ini sendiri. --}}
@php
    $navy = '#0f2d4a';
    $ocean = '#1d6fa5';
    $langit = '#7fb4d6';
    $emas = '#ffc74e';
    $kabut = '#f4f8fb';
    $hijau = '#1f7a44';
    $merah = '#b42318';

    $aman = fn ($t) => strtr((string) $t, ['→' => '->', '←' => '<-', '−' => '-', '✓' => '', '×' => 'x']);
    $rp = fn ($n) => \App\Support\RincianBiaya::rupiah((int) $n);

    $kurang = (int) $rekap['kurang_bayar'];
    $hemat = (int) $rekap['hemat'];
    $untung = (int) $rekap['untung_nyata'];
    $luar = collect($rekap['baris'])->where('di_luar_rab', true);
    $masuk = collect($rekap['pemasukan'] ?? []);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Rekap Pengeluaran {{ $rab->judul }} — {{ $rab->kode }}</title>
<style>
    @page { margin: 0 0 56px; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 9.5px; color: #475569; margin: 0; }
    .isi { padding: 0 32px; }
    table { border-collapse: collapse; width: 100%; }

    .kepala { background-color: {{ $navy }}; padding: 16px 32px 14px; }
    .merek { font-size: 15px; font-weight: bold; color: #fff; letter-spacing: .6px; }
    .merek span { color: {{ $emas }}; }
    .lencana { display: inline-block; background-color: {{ $merah }}; color: #fff; font-size: 7.5px; font-weight: bold; letter-spacing: 1.4px; padding: 3px 8px; margin-top: 4px; }
    .jenis-dok { font-size: 7.5px; color: {{ $emas }}; letter-spacing: 2.4px; text-transform: uppercase; font-weight: bold; text-align: right; }
    .kode-dok { font-family: Courier, monospace; font-size: 12px; color: #fff; font-weight: bold; text-align: right; padding-top: 3px; }
    .terbit { font-size: 8px; color: {{ $langit }}; text-align: right; padding-top: 2px; }
    .garis-emas { height: 3px; background-color: {{ $emas }}; font-size: 0; line-height: 0; }

    .judul { font-size: 19px; font-weight: bold; color: {{ $navy }}; padding-top: 18px; }
    .sub { font-size: 9.5px; color: #64748b; padding-top: 4px; }
    .sub b { color: {{ $navy }}; }

    /* Kartunya SELNYA sendiri, bukan div di dalam sel: sel sebaris selalu
       setinggi yang tertinggi, sedangkan div hanya setinggi isinya — jadi
       kartu berketerangan dua baris berdiri lebih tinggi dari tetangganya. */
    .ubin { width: 100%; table-layout: fixed; }
    .ubin td.ubin-sel { width: 23.5%; vertical-align: top; background-color: {{ $kabut }}; border: 1px solid #dbe7f0; padding: 9px 11px; }
    .ubin td.ubin-sela { width: 2%; padding: 0; border: 0; }
    .ubin-label { font-size: 6.5px; letter-spacing: 1.5px; color: #94a3b8; text-transform: uppercase; font-weight: bold; }
    .ubin-nilai { font-size: 13px; color: {{ $navy }}; font-weight: bold; padding-top: 3px; }
    .ubin-ket { font-size: 7.5px; color: #64748b; padding-top: 2px; }
    .ubin-untung .ubin-nilai { color: {{ $hijau }}; }
    .ubin-rugi .ubin-nilai { color: {{ $merah }}; }

    .bagian { padding-top: 18px; }
    .bagian-judul { font-size: 8.5px; letter-spacing: 2.2px; color: {{ $ocean }}; font-weight: bold; text-transform: uppercase; }
    .bagian-garis { height: 2px; width: 30px; background-color: {{ $emas }}; margin-top: 4px; font-size: 0; line-height: 0; }
    .bagian-ket { font-size: 8px; color: #94a3b8; padding-top: 5px; }

    .biaya { margin-top: 10px; }
    .biaya th { background-color: {{ $navy }}; color: #fff; font-size: 7.5px; letter-spacing: 1px; text-transform: uppercase; text-align: left; padding: 6px 8px; }
    .biaya td { padding: 6px 8px; border-bottom: 1px solid #eef3f7; vertical-align: top; }
    .biaya .nama { color: {{ $navy }}; font-weight: bold; }
    .biaya .vendor { color: {{ $ocean }}; font-size: 7.5px; padding-top: 2px; }
    .biaya .jelas { color: #64748b; font-size: 8.5px; }
    .biaya .total td { background-color: {{ $kabut }}; font-weight: bold; color: {{ $navy }}; border-top: 1px solid #dbe7f0; }
    .kanan { text-align: right; white-space: nowrap; }

    /* Daftar pembayaran menempel di bawah nama biayanya, bukan jadi tabel
       sendiri. Yang ditanya saat angkanya dipersoalkan selalu "yang 7 juta
       itu dibayar kapan dan ada buktinya tidak" — pertanyaan tentang BARIS
       itu, bukan tentang daftar pembayaran secara umum. */
    .bayar { font-size: 7.5px; color: #64748b; padding-top: 3px; }
    .bayar b { color: {{ $navy }}; }
    .tanpa-bukti { color: {{ $merah }}; }

    .tanda { font-size: 7px; font-weight: bold; letter-spacing: .6px; padding: 1px 5px; }
    .t-lunas { background-color: #e7f6ed; color: {{ $hijau }}; }
    .t-kurang { background-color: #fdecea; color: {{ $merah }}; }
    .t-belum { background-color: #fef6e7; color: #92400e; }
    .t-luar { background-color: #fff4e5; color: #92400e; }

    .peringatan { margin-top: 12px; border-left: 3px solid #e0912f; background-color: #fffaf0; padding: 8px 12px; font-size: 9px; color: #92400e; }

    .kaki-luar { position: fixed; bottom: -56px; left: 0; right: 0; }
    .kaki { background-color: {{ $navy }}; padding: 9px 32px 10px; border-top: 2px solid {{ $merah }}; }
    .kaki td { font-size: 7.5px; color: {{ $langit }}; }
    .hal:after { content: counter(page); }
</style>
</head>
<body>

<div class="kaki-luar">
    <div class="kaki">
        <table><tr>
            <td><b style="color:#fff">DOKUMEN INTERNAL</b> — berisi modal, tagihan vendor & untung. Jangan dikirim ke pelanggan.</td>
            <td style="text-align:right">{{ $rab->kode }} · dicetak {{ $terbit }} &nbsp;·&nbsp; <span class="hal"></span></td>
        </tr></table>
    </div>
</div>

<div class="kepala">
    <table><tr>
        <td>
            <div class="merek">ORCHA <span>JOURNEY</span></div>
            <div class="lencana">REKAP PENGELUARAN — INTERNAL</div>
        </td>
        <td>
            <div class="jenis-dok">Realisasi sesudah trip</div>
            <div class="kode-dok">{{ $rab->kode }}</div>
            <div class="terbit">Dicetak {{ $terbit }}</div>
        </td>
    </tr></table>
</div>
<div class="garis-emas"></div>

<div class="isi">
    <div class="judul">{{ $aman($rab->judul) }}</div>
    <div class="sub">
        {{ $rentang }} · <b>{{ $durasi }}</b> · <b>{{ $rab->jumlah_peserta }} peserta</b>
        @if ($rab->nama_pelanggan) · {{ $aman($rab->nama_pelanggan) }} @endif
    </div>

    {{-- EMPAT angka, dan dua di antaranya tidak boleh digabung: "hemat"
         (vendor menagih lebih murah) dan "kurang bayar" (kita belum
         melunasi) memberi selisih yang sama persis terhadap RAB, tetapi yang
         satu untung dan yang satu utang. --}}
    <div class="bagian">
        <table class="ubin"><tr>
            <td class="ubin-sel">
                <div class="ubin-label">Modal rencana (RAB)</div>
                <div class="ubin-nilai">{{ $rp($rekap['rab_total']) }}</div>
                <div class="ubin-ket">{{ $rekap['jumlah_baris'] }} baris biaya</div>
            </td>
            <td class="ubin-sela"></td>
            <td class="ubin-sel">
                <div class="ubin-label">Ditagih vendor</div>
                <div class="ubin-nilai">{{ $rp($rekap['tagihan_total']) }}</div>
                <div class="ubin-ket">
                    @if ($hemat > 0) hemat {{ $rp($hemat) }} dari RAB
                    @elseif ($hemat < 0) {{ $rp(abs($hemat)) }} di atas RAB
                    @else pas dengan RAB @endif
                </div>
            </td>
            <td class="ubin-sela"></td>
            <td class="ubin-sel">
                <div class="ubin-label">Sudah dibayar</div>
                <div class="ubin-nilai">{{ $rp($rekap['dibayar_total']) }}</div>
                <div class="ubin-ket">
                    @if ($kurang > 0) masih kurang {{ $rp($kurang) }}
                    @elseif ($kurang < 0) kelebihan {{ $rp(abs($kurang)) }}
                    @else semua tagihan lunas @endif
                </div>
            </td>
            <td class="ubin-sela"></td>
            <td class="ubin-sel {{ $untung < 0 ? 'ubin-rugi' : 'ubin-untung' }}">
                <div class="ubin-label">{{ $untung < 0 ? 'Rugi nyata' : 'Untung nyata' }}</div>
                <div class="ubin-nilai">{{ $rp(abs($untung)) }}</div>
                <div class="ubin-ket">
                    dari tagihan sebenarnya, bukan dari RAB
                    @if ($masuk->isNotEmpty()) · termasuk pemasukan lain {{ $rp($rekap['pemasukan_total']) }} @endif
                </div>
            </td>
        </tr></table>
    </div>

    @if (! $rekap['lengkap'] || $rekap['bayar_tanpa_bukti'] > 0)
        {{-- Disebut di halaman pertama, bukan di catatan kaki: rekap yang
             belum lengkap menampilkan untung yang lebih besar daripada yang
             sebenarnya, dan angka yang menyenangkan jarang diperiksa. --}}
        <div class="peringatan">
            <b>Rekap ini belum bisa dianggap final.</b>
            @if (! $rekap['lengkap'])
                {{ count($rekap['belum_direkap']) }} biaya belum diisi tagihannya
                ({{ $aman(implode(', ', $rekap['belum_direkap'])) }}) — untuk sementara dihitung
                sebesar RAB-nya.
            @endif
            @if ($rekap['bayar_tanpa_bukti'] > 0)
                {{ $rekap['bayar_tanpa_bukti'] }} pembayaran belum ada buktinya.
            @endif
        </div>
    @endif

    <div class="bagian">
        <div class="bagian-judul">Rincian per biaya</div>
        <div class="bagian-garis"></div>
        <table class="biaya">
            <thead><tr>
                <th style="width:34%">Biaya</th>
                <th class="kanan" style="width:14%">RAB</th>
                <th class="kanan" style="width:14%">Tagihan</th>
                <th class="kanan" style="width:14%">Dibayar</th>
                <th style="width:24%">Keadaan</th>
            </tr></thead>
            <tbody>
                @foreach ($rekap['baris'] as $b)
                    <tr>
                        <td>
                            <div class="nama">{{ $aman($b['nama']) }}</div>
                            <div class="vendor">
                                {{ $b['kategori_label'] }}@if ($b['vendor']) · {{ $aman($b['vendor']) }} @endif
                                @if ($b['pic']) · PIC {{ $aman($b['pic']) }} @endif
                            </div>
                            @if ($b['catatan'])
                                <div class="vendor" style="color:#92400e">{{ $aman($b['catatan']) }}</div>
                            @endif
                            @foreach ($b['bayar'] as $p)
                                <div class="bayar">
                                    {{ $p['jenis_label'] }} <b>{{ $p['arah'] < 0 ? '-' : '' }}{{ $p['nominal_teks'] }}</b>
                                    @if ($p['tanggal_teks']) · {{ $p['tanggal_teks'] }} @endif
                                    @if ($p['oleh']) · {{ $aman($p['oleh']) }} @endif
                                    @if (($p['bukti_jumlah'] ?? 0) > 0)
                                        · {{ $p['bukti_jumlah'] }} lembar bukti
                                    @else
                                        · <span class="tanpa-bukti">tanpa bukti</span>
                                    @endif
                                </div>
                            @endforeach
                        </td>
                        <td class="kanan jelas">{{ $b['di_luar_rab'] ? '-' : $b['rab_teks'] }}</td>
                        <td class="kanan jelas">{{ $b['tagihan_teks'] ?? '-' }}</td>
                        <td class="kanan jelas">{{ $b['dibayar_teks'] }}</td>
                        <td>
                            @if ($b['di_luar_rab'])
                                <span class="tanda t-luar">DI LUAR RAB</span>
                            @endif
                            @if (! $b['sudah_direkap'])
                                <span class="tanda t-belum">BELUM DIREKAP</span>
                            @elseif ($b['lunas'])
                                <span class="tanda t-lunas">LUNAS</span>
                            @elseif ($b['kurang_bayar'] > 0)
                                <span class="tanda t-kurang">KURANG {{ $rp($b['kurang_bayar']) }}</span>
                            @else
                                <span class="tanda t-belum">LEBIH BAYAR</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                <tr class="total">
                    <td>Total {{ $rekap['jumlah_baris'] }} baris</td>
                    <td class="kanan">{{ $rp($rekap['rab_total']) }}</td>
                    <td class="kanan">{{ $rp($rekap['tagihan_total']) }}</td>
                    <td class="kanan">{{ $rp($rekap['dibayar_total']) }}</td>
                    <td></td>
                </tr>
            </tbody>
        </table>
    </div>

    @if (! empty($rekap['per_vendor']))
        <div class="bagian">
            <div class="bagian-judul">Per vendor — siapa yang masih harus dibayar</div>
            <div class="bagian-garis"></div>
            <div class="bagian-ket">Diurutkan dari yang utangnya paling besar, bukan menurut abjad.</div>
            <table class="biaya">
                <thead><tr>
                    <th style="width:38%">Vendor</th>
                    <th class="kanan" style="width:16%">Tagihan</th>
                    <th class="kanan" style="width:16%">Dibayar</th>
                    <th class="kanan" style="width:16%">Kurang</th>
                    <th style="width:14%">Keadaan</th>
                </tr></thead>
                <tbody>
                    @foreach ($rekap['per_vendor'] as $v)
                        <tr>
                            <td>
                                <div class="nama">{{ $aman($v['label']) }}</div>
                                <div class="vendor">
                                    {{-- Spasi sebelum @if BUKAN kerapian: direktif yang
                                         menempel huruf ("baris@if") tidak dikompilasi sama
                                         sekali, tercetak mentah, dan @endif-nya jadi yatim. --}}
                                    {{ $v['jumlah_baris'] }} baris
                                    @if ($v['kontak']) · {{ $aman($v['kontak']) }} @endif
                                </div>
                            </td>
                            <td class="kanan jelas">{{ $v['tagihan_teks'] }}</td>
                            <td class="kanan jelas">{{ $v['dibayar_teks'] }}</td>
                            <td class="kanan jelas">{{ $v['kurang_bayar'] === 0 ? '-' : $v['kurang_bayar_teks'] }}</td>
                            <td>
                                @if ($v['lunas'])
                                    <span class="tanda t-lunas">LUNAS</span>
                                @elseif ($v['kurang_bayar'] > 0)
                                    <span class="tanda t-kurang">BELUM LUNAS</span>
                                @else
                                    <span class="tanda t-belum">LEBIH BAYAR</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (! empty($rekap['per_kategori']))
        <div class="bagian">
            <div class="bagian-judul">Per kategori — uangnya habis ke mana</div>
            <div class="bagian-garis"></div>
            <table class="biaya">
                <thead><tr>
                    <th style="width:40%">Kategori</th>
                    <th class="kanan" style="width:20%">RAB</th>
                    <th class="kanan" style="width:20%">Tagihan</th>
                    <th class="kanan" style="width:20%">Selisih</th>
                </tr></thead>
                <tbody>
                    @foreach ($rekap['per_kategori'] as $k)
                        <tr>
                            <td>
                                <div class="nama">{{ $k['label'] }}</div>
                                @if ($k['di_luar_rab'] > 0)
                                    <div class="vendor" style="color:#92400e">{{ $k['di_luar_rab'] }} baris di luar RAB</div>
                                @endif
                            </td>
                            <td class="kanan jelas">{{ $k['rab_teks'] }}</td>
                            <td class="kanan jelas">{{ $k['tagihan_teks'] }}</td>
                            <td class="kanan jelas" style="color:{{ $k['hemat'] < 0 ? $merah : ($k['hemat'] > 0 ? $hijau : '#64748b') }}">
                                {{ $k['hemat'] === 0 ? '-' : ($k['hemat'] > 0 ? '+' : '-').$rp(abs($k['hemat'])) }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($masuk->isNotEmpty())
        {{-- Pemasukan lain berdiri SENDIRI, tidak dikurangkan dari tagihan
             vendor. Menurunkan tagihan sebesar fee memang menghasilkan untung
             yang sama, tetapi membuat angka di dokumen ini berbeda dari angka
             di invoice vendor — dan selisih itulah yang paling menyulitkan
             saat catatannya dipersoalkan berbulan kemudian. --}}
        <div class="bagian">
            <div class="bagian-judul">Pemasukan lain — fee, komisi, cashback</div>
            <div class="bagian-garis"></div>
            <div class="bagian-ket">
                Uang yang masuk karena trip ini berjalan. Menaikkan untung nyata;
                tagihan vendor dan harga jual ke pelanggan tidak tersentuh.
            </div>
            <table class="biaya">
                <thead><tr>
                    <th style="width:46%">Pemasukan</th>
                    <th style="width:18%">Tanggal</th>
                    <th style="width:18%">Dicatat</th>
                    <th class="kanan" style="width:18%">Nominal</th>
                </tr></thead>
                <tbody>
                    @foreach ($masuk as $m)
                        <tr>
                            <td>
                                <div class="nama">{{ $aman($m['nama']) }}</div>
                                @if ($m['vendor'])
                                    <div class="vendor">{{ $aman($m['vendor']) }}</div>
                                @endif
                                @if ($m['catatan'])
                                    <div class="vendor" style="color:#92400e">{{ $aman($m['catatan']) }}</div>
                                @endif
                                @if (($m['bukti_jumlah'] ?? 0) < 1)
                                    <div class="bayar"><span class="tanpa-bukti">belum ada bukti terima</span></div>
                                @endif
                            </td>
                            <td class="jelas">{{ $m['tanggal_teks'] ?? '-' }}</td>
                            <td class="jelas">{{ $aman($m['oleh'] ?? '-') }}</td>
                            <td class="kanan jelas">{{ $m['nominal_teks'] }}</td>
                        </tr>
                    @endforeach
                    <tr class="total">
                        <td colspan="3">Total {{ $masuk->count() }} pemasukan</td>
                        <td class="kanan">{{ $rp($rekap['pemasukan_total']) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @endif

    @if ($luar->isNotEmpty())
        {{-- Disebut terpisah karena ia satu-satunya angka di dokumen ini yang
             menurunkan untung TANPA pernah ada di penawaran. Tanpa bagian ini,
             selisih antara untung rencana dan untung nyata terbaca seperti
             kesalahan menghitung. --}}
        <div class="bagian">
            <div class="bagian-judul">Pengeluaran di luar RAB</div>
            <div class="bagian-garis"></div>
            <div class="bagian-ket">
                Tak terduga di jalan, tidak pernah ada di penawaran. Menurunkan untung nyata
                sebesar {{ $rp($luar->sum(fn ($r) => $r['tagihan'] ?? 0)) }}; harga jual dan untung
                rencana tidak bergeser.
            </div>
        </div>
    @endif
</div>

</body>
</html>
