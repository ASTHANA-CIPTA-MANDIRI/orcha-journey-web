<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akhir KEEMPAT sebuah titipan: dilimpahkan ke orang lain.
 *
 * Keadaan yang memintanya nyata dan sering: Joko punya titipan, saudaranya
 * Biwi punya pesanan sendiri, dan Joko memperbolehkan titipannya dipakai
 * Biwi. Sampai hari ini tidak ada jalur sama sekali — titipan terikat ke
 * NOMOR WHATSAPP (lihat PakaiSaldo::untuk), jadi pesanan atas nomor Biwi
 * dijawab "tidak ada titipan saldo atas nomor WhatsApp pemesan ini".
 *
 * Yang terjadi tanpa kolom-kolom ini bukan "admin tidak bisa", melainkan dua
 * jalan pintas yang keduanya merusak:
 *
 *   1. Nomor JOKO ditulis sebagai kontak pesanan Biwi. Titipannya jalan,
 *      tetapi seluruh pengingat, tagihan, dan kabar keberangkatan Biwi
 *      dikirim ke Joko — dan data kontaknya rusak permanen.
 *   2. Titipan baru dicatat tangan atas nama Biwi TANPA menutup punya Joko.
 *      Uang yang cuma ada sekali tercatat dua kali. Itu cacat uang.
 *
 * KENAPA BUKAN KODE KLAIM, yang jadi usul pertama: kode adalah surat bawa —
 * siapa pun yang membacanya membelanjakan uang Joko, dan kode yang dikirim
 * lewat WhatsApp hidup di screenshot, di grup keluarga, di HP yang dipinjam,
 * dan tidak bisa dicabut setelah terlihat. Pertanyaan yang benar-benar muncul
 * setengah tahun kemudian juga bukan "kodenya benar atau tidak", melainkan
 * "SIAPA yang mengizinkan" — dan kode menjawabnya dengan "siapa pun yang
 * mengetiknya", yaitu tidak menjawab. Yang disimpan di sini jawaban atas
 * pertanyaan itu: nama dan nomor pemberinya, nama dan nomor penerimanya,
 * berkas izinnya, dan admin yang mencatatnya.
 *
 * Barisnya TIDAK dipindah. Sama seperti dipakai dan dikembalikan: baris Joko
 * ditutup apa adanya, baris baru lahir atas nama Biwi, dan kalau yang
 * dilimpahkan cuma sebagian maka sisa Joko berdiri sebagai baris ketiga.
 * Nominal baris lama tidak pernah diubah — justru angka semula itu yang
 * dipersoalkan pelanggan nanti.
 *
 * SATU HAL YANG WAJIB IKUT DAN MUDAH TERLUPA: `scopeTersedia()` sampai hari
 * ini memeriksa DUA kolom (terpakai_pada, dikembalikan_pada). Ini akhir
 * keempat, jadi scope itu harus memeriksa `dilimpahkan_pada` juga. Kalau
 * tidak, baris Joko yang sudah dilimpahkan tetap terhitung tersedia dan
 * uangnya bisa dibelanjakan DUA KALI — tanpa satu pun galat yang melempar.
 * Itu persis cacat yang sudah diperingatkan docblock scope-nya sendiri untuk
 * `dikembalikan_pada`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tbl_saldo_pelanggan', function (Blueprint $tabel) {
            // ——— Sisi PEMBERI: kolom-kolom yang MENUTUP baris Joko.
            $tabel->timestamp('dilimpahkan_pada')->nullable()->after('dikembalikan_oleh')->index();

            // Berapa yang sungguh berpindah. Berdiri sendiri dengan alasan
            // yang sama seperti `dikembalikan_nominal`: pada pelimpahan
            // sebagian, `nominal` baris ini tetap angka semula.
            $tabel->unsignedBigInteger('dilimpahkan_nominal')->nullable()->after('dilimpahkan_pada');

            // Nomor penerimanya, sudah dinormalkan — sama seperti `whatsapp`.
            // Diberi index karena inilah yang dicari saat Biwi bertanya
            // "titipan saya dari Mas Joko mana".
            $tabel->string('dilimpahkan_ke', 32)->nullable()->after('dilimpahkan_nominal')->index();
            $tabel->string('dilimpahkan_ke_nama', 120)->nullable()->after('dilimpahkan_ke');

            /*
             | Bukti izinnya. INILAH pengamannya yang sebenarnya, bukan
             | dialog konfirmasi dan bukan kode.
             |
             | Jalur berkas, bentuknya sama dengan bukti pengembalian
             | pembatalan: '/storage/...' untuk PDF, hasil GambarWebp untuk
             | gambar.
             */
            $tabel->string('dilimpahkan_bukti', 191)->nullable()->after('dilimpahkan_ke_nama');
            $tabel->string('dilimpahkan_oleh', 120)->nullable()->after('dilimpahkan_bukti');

            // ——— Sisi PENERIMA: kolom-kolom pada baris BARU milik Biwi.

            /*
             | Dari baris mana persisnya. Bukan hiasan: pembatalan limpahan
             | harus tahu kepada SIAPA uangnya dipulangkan, dan menerkanya
             | dari nomor saja salah begitu Joko pernah melimpahkan dua kali.
             */
            $tabel->unsignedBigInteger('limpahan_dari_id')->nullable()->after('dilimpahkan_oleh')->index();

            /*
             | Nomor dan nama PEMBERINYA, disalin ke baris penerima.
             |
             | Kelihatan mubazir karena `limpahan_dari_id` sudah menunjuk ke
             | sana — tetapi pertanyaan yang datang berbunyi "uang ini dari
             | siapa", diajukan kepada admin yang sedang menatap satu baris,
             | dan jawaban yang butuh satu kueri lagi adalah jawaban yang
             | tidak diberikan. Nomornya diberi index karena Joko yang
             | bertanya "titipan saya ke mana" dicari lewat nomornya.
             */
            $tabel->string('limpahan_dari', 32)->nullable()->after('limpahan_dari_id')->index();
            $tabel->string('limpahan_dari_nama', 120)->nullable()->after('limpahan_dari');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_saldo_pelanggan', function (Blueprint $tabel) {
            $tabel->dropIndex(['dilimpahkan_pada']);
            $tabel->dropIndex(['dilimpahkan_ke']);
            $tabel->dropIndex(['limpahan_dari_id']);
            $tabel->dropIndex(['limpahan_dari']);

            $tabel->dropColumn([
                'dilimpahkan_pada',
                'dilimpahkan_nominal',
                'dilimpahkan_ke',
                'dilimpahkan_ke_nama',
                'dilimpahkan_bukti',
                'dilimpahkan_oleh',
                'limpahan_dari_id',
                'limpahan_dari',
                'limpahan_dari_nama',
            ]);
        });
    }
};
