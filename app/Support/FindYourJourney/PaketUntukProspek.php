<?php

namespace App\Support\FindYourJourney;

use App\Models\Etalase\DestinationPopuler;
use App\Models\FindYourJourney\Peserta;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use Illuminate\Support\Collection;

/**
 * Paket yang cocok dengan destinasi pilihan peserta kuis.
 *
 * Kenapa ini ada: halaman kuis sudah MENYARING destinasinya ke katalog Orcha
 * — itulah gunanya KatalogController, dan komentarnya menyebutnya terang
 * "janji yang tidak bisa ditepati lebih buruk daripada tidak menjanjikan
 * apa-apa". Lalu layar admin menggambar "Labuan Bajo & Komodo · Pulau Padar"
 * sebagai TEKS BIASA: tanpa tautan ke paketnya, tanpa harga, tanpa tanggal
 * berangkat terdekat.
 *
 * Akibatnya staf yang menelepon memegang destinasi impian prospeknya dan
 * tidak punya satu pun tawaran di tangan. Ia membuka tab kedua, mencari
 * paketnya sendiri, dan sementara itu orang di ujung telepon menunggu.
 *
 * Yang dicocokkan NAMA DESTINASI, bukan teks bebas: keduanya berasal dari
 * katalog yang sama, jadi cocoknya pasti — bukan tebakan atas kemiripan
 * kata.
 */
class PaketUntukProspek
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function untuk(Peserta $peserta, int $maksimal = 5): array
    {
        $dicari = self::namaDicari($peserta);

        if ($dicari->isEmpty()) {
            return [];
        }

        $paket = TravelPackage::query()
            ->tayang()
            ->get(['id', 'uuid', 'name', 'category', 'duration', 'price', 'destination_list', 'foto']);

        $cocok = $paket
            ->map(function (TravelPackage $p) use ($dicari) {
                $tempat = collect(self::tempat($p->destination_list))
                    ->map(fn (string $t) => mb_strtolower($t));

                $kena = $dicari->filter(fn (string $n) => $tempat->contains(mb_strtolower($n)))->values();

                return ['paket' => $p, 'kena' => $kena];
            })
            ->filter(fn (array $b) => $b['kena']->isNotEmpty())
            /*
             | Diurutkan dari yang paling banyak cocok, baru dari yang
             | termurah. Paket yang menyentuh DUA tempat yang disebut peserta
             | adalah tawaran yang lebih kuat daripada paket murah yang
             | menyentuh satu — dan staf yang membaca daftar ini membaca
             | barisnya dari atas.
             */
            ->sortBy([
                fn (array $a, array $b) => $b['kena']->count() <=> $a['kena']->count(),
                fn (array $a, array $b) => (int) $a['paket']->price <=> (int) $b['paket']->price,
            ])
            ->take($maksimal);

        $terdekat = self::keberangkatanTerdekat($cocok->pluck('paket.id')->all());

        return $cocok->map(function (array $b) use ($terdekat) {
            /** @var TravelPackage $p */
            $p = $b['paket'];
            $k = $terdekat[$p->id] ?? null;

            return [
                /*
                 | `id` ikut, dan tanpa itu kartunya buntu.
                 |
                 | Borang pendaftaran menerima `paket_id` sejak jalur Daftar
                 | Tunggu dibangun — numerik, bukan uuid (`travel_package_id`
                 | diisi `(int) $paketId`). Selama kartu ini hanya membawa
                 | uuid, satu-satunya yang bisa dilakukan staf sesudah membaca
                 | paket yang cocok adalah mencarinya lagi dengan mengetik
                 | namanya di borang — persis pekerjaan yang kartu ini dibuat
                 | untuk menghapus, dan tiap pengetikan ulang adalah peluang
                 | memilih paket yang harganya lain.
                 */
                'id' => $p->id,
                'uuid' => $p->uuid,
                'nama' => $p->name,
                'kategori' => $p->category,
                'durasi' => $p->duration,
                'harga' => (int) $p->price,
                'foto' => $p->foto,
                'cocok' => $b['kena']->all(),
                /*
                 | Keberangkatan terdekat ikut, dan tanpa itu tawarannya
                 | setengah: "ada paketnya" dijawab pelanggan dengan "kapan
                 | berangkat?", dan staf harus membuka layar lain untuk
                 | menjawab pertanyaan yang sudah pasti ditanyakan.
                 |
                 | null berarti paketnya tayang tetapi belum punya tanggal
                 | yang dibuka — keadaan yang nyata, dan yang WAJIB disebut
                 | apa adanya: menawarkan tanggal yang tidak ada lebih buruk
                 | daripada mengatakan tanggalnya belum dibuka.
                 */
                'berangkat' => $k ? [
                    // Id keberangkatannya ikut dengan alasan yang sama dengan
                    // id paketnya: borang pendaftaran memvalidasi bahwa
                    // tanggal titipan benar-benar MILIK paket itu, dan tanpa
                    // idnya admin memilih ulang tanggal yang barusan dibacanya.
                    'id' => $k->id,
                    'tanggal' => $k->tanggal_berangkat?->toDateString(),
                    'sisa_kursi' => $k->sisa_kursi,
                ] : null,
            ];
        })->values()->all();
    }

    /**
     * Nama tempat yang disebut peserta, plus sesama tempat di wilayahnya.
     *
     * Wilayah ikut karena peserta memilih SATU tempat di wilayah terakhir
     * rutenya, sementara paket Orcha dijual per rangkaian tempat. Orang yang
     * memilih "Pulau Padar" hampir pasti mau paket Labuan Bajo mana pun —
     * dan membatasi pencocokan pada satu nama itu saja akan melaporkan
     * "tidak ada paket" untuk destinasi yang justru paling banyak paketnya.
     */
    private static function namaDicari(Peserta $peserta): Collection
    {
        $nama = collect([$peserta->tempat])
            ->merge($peserta->alternatif ?? [])
            ->filter(fn ($n) => filled($n) && is_string($n));

        if (filled($peserta->wilayah)) {
            $nama = $nama->merge(
                DestinationPopuler::where('wilayah', $peserta->wilayah)
                    ->pluck('destination_name')
            );
        }

        return $nama->map(fn (string $n) => trim($n))->filter()->unique()->values();
    }

    /**
     * Satu keberangkatan terdekat per paket, DALAM SATU KUERI.
     *
     * Dibaca per paket di dalam perulangan, lima paket jadi lima kueri — dan
     * tiap kueri membaca sisa_kursi yang sendirinya membaca kursi terpakai.
     * Pola itu sudah pernah membuat dua belas paket menghasilkan 51 kueri di
     * panel admin; catatannya ada di TravelPackage::getKursiTerpakaiAttribute.
     *
     * @param  array<int, int>  $paketId
     * @return array<int, Keberangkatan>
     */
    private static function keberangkatanTerdekat(array $paketId): array
    {
        if ($paketId === []) {
            return [];
        }

        return Keberangkatan::query()
            ->whereIn('travel_package_id', $paketId)
            ->where('aktif', true)
            ->whereDate('tanggal_berangkat', '>=', today())
            ->orderBy('tanggal_berangkat')
            ->get()
            ->groupBy('travel_package_id')
            ->map(fn ($baris) => $baris->first())
            ->all();
    }

    /** @return array<int, string> */
    private static function tempat(mixed $daftar): array
    {
        if (is_string($daftar)) {
            $daftar = json_decode($daftar, true);
        }

        if (! is_array($daftar)) {
            return [];
        }

        return collect($daftar)
            ->map(fn ($t) => is_array($t) ? ($t['nama'] ?? $t['name'] ?? null) : $t)
            ->filter(fn ($t) => filled($t) && is_string($t))
            ->map(fn (string $t) => trim($t))
            ->unique()
            ->values()
            ->all();
    }
}
