<?php

/*
 | HANYA nama kolom, bukan seluruh pesan validasi.
 |
 | Pesan validasinya sendiri (required, min, max, email) sudah disediakan
 | Laravel dalam Bahasa Inggris dan tidak perlu disalin ke sini — menyalinnya
 | justru berarti harus ikut merawatnya setiap kali Laravel memperbaiki
 | kalimatnya.
 |
 | Yang memang perlu ditimpa cuma nama kolomnya. Tanpa ini pesannya berbunyi
 | "The nama field is required." — setengah Inggris, setengah Indonesia, dan
 | justru di tempat yang paling tidak boleh membingungkan: saat orang sudah
 | salah mengisi dan sedang mencari tahu salahnya di mana.
 */
return [
    'attributes' => [
        'nama' => 'name',
        'whatsapp' => 'WhatsApp number',
        'email' => 'email',
        'keperluan' => 'subject',
        'pesan' => 'message',
    ],
];
