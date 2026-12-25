# 0003: Pessimistic Lock InnoDB dengan Reklamasi Hold Inline (Tanpa Redis/Cron Wajib)

Masalah utama pemesanan tiket event adalah *overselling* ketika beberapa pembeli memperebutkan sisa kuota terakhir secara bersamaan, serta kuota yang menggantung selamanya ketika pesanan tidak dibayar. Karena paket pengumpulan BOC (Aturan #9) harus berjalan mulus di tumpukan standar PHP + MySQL (`InnoDB`) tanpa Redis ataupun cron Linux, kami memutuskan mengamankan kuota di dalam transaksi InnoDB menggunakan **pessimistic row lock (`SELECT ... FOR UPDATE`)** pada baris `core_ticket_tiers` **terlebih dahulu**, lalu mengunci dan mereklamasi pesanan `HELD` milik tier tersebut yang telah melewati `hold_expires_at` (`SELECT ... FOR UPDATE` pada `core_orders`, dijumlahkan `qty`-nya dan dikurangi dengan guard `WHERE held_quota >= ?`) di dalam **satu transaksi dan urutan lock global yang seragam** (`core_ticket_tiers` → `core_orders` untuk semua writer guna mencegah AB-BA deadlock / Error 1213 dan *double-reclaim* oversell). Pada VPS Expo, sebuah perintah CLI/cron opsional tetap dapat dijalankan berkala untuk menjaga kebersihan tabel.

## Considered Options

- **Redis distributed lock / Lua script + worker antrean:** Sangat cepat untuk skala puluhan ribu TPS, tetapi menambah komponen eksternal yang gagal berjalan saat dosen mengekstrak `.zip` BOC di XAMPP/Laragon.
- **Validasi stok aplikasi tanpa lock (`SELECT` kuota → `if >= qty` → `UPDATE`):** Rawan *overselling* dan stok menjadi minus saat *request* masuk paralel.
- **Pembersihan hold kadaluarsa yang hanya mengandalkan Linux cronjob:** Tidak berjalan di lingkungan lokal Windows dosen tanpa penjadwalan manual, sehingga kuota berisiko terkunci permanen saat penilaian.

## Consequences

- Setiap transaksi pemesanan pada `Ticket Tier` yang sama di-serialisasi rapi di tingkat baris InnoDB sehingga kuota tidak pernah minus dan tetap konsisten saat pengujian beban paralel di Expo.
- Reklamasi *inline* menjamin kuota yang kadaluarsa langsung kembali tersedia begitu ada akses katalog atau pemesanan baru, bahkan tanpa proses latar belakang.
- Beban tulis berpusat pada baris `core_ticket_tiers`; sangat memadai untuk skala expo kampus dan ratusan *request* konkuren, sekaligus sangat jelas untuk dijelaskan kepada juri.
