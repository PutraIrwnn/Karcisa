# 0001: Federated Multi-Service di Atas Satu CodeIgniter 3

Mata kuliah Integrasi Aplikasi Perusahaan (EAI) dan pameran Expo menuntut bukti nyata arsitektur integrasi antar-layanan yang otomatis, tahan kegagalan, dan terukur. Di sisi lain, aturan dosen mewajibkan **CodeIgniter 3** (Aturan #4) serta pengumpulan 1 paket `.zip` berisi *sourcecode*, database `.sql`, dan PPT ke BOC pada H-5 sebelum Expo (Aturan #7 & #9). Kami memutuskan membangun **tiga layanan terisolasi secara logis di dalam satu repo/deployment CI3** (`Core & Inventory`, `SyncPay Gateway`, dan `Gate, Ticket & Notification Hub`) dengan kepemilikan tabel terpisah (`core_*`, `syncpay_*`, `gate_*`, `eai_*`), melarang `JOIN` atau tulis silang antar-layanan, dan mewajibkan seluruh komunikasi lewat **REST API**, **HMAC-SHA256 Signed Webhook** ber-`Idempotency-Key`, serta **Transactional Outbox**.

## Considered Options

- **Monolith CRUD CI3 tunggal:** Mudah dikumpulkan di BOC, tetapi gagal membuktikan konsep Integrasi Aplikasi Perusahaan di depan dosen dan praktisi Expo karena tidak ada batas layanan, kontrak pesan, ataupun verifikasi webhook.
- **CI3 + layanan cloud pihak ketiga asli (Midtrans Sandbox + Fonnte + SMTP):** Terlihat terhubung ke dunia luar, tetapi rapuh saat Expo karena bergantung pada kestabilan API eksternal, memerlukan banyak langkah salin-tempel VA yang merusak target demo 30–60 detik, dan tidak bisa dijalankan offline oleh dosen saat memeriksa `.zip` BOC.
- **Microservices polyglot (CI3 + Go/Node + Redis + RabbitMQ + Docker):** Paling mendekati skala industri besar, tetapi berisiko tinggi gagal dijalankan dosen di `localhost` XAMPP/Laragon saat menilai `.zip` BOC dan membebani waktu pengembangan menuju H-5 (15 Januari).

## Consequences

- Satu paket `.zip` yang sama berjalan penuh baik di **VPS HTTPS Expo** maupun di `localhost` dosen tanpa Docker, Redis, atau proses daemon tambahan.
- Setiap perpindahan data lintas layanan menghasilkan *wire log* nyata di `eai_*` yang divisualisasikan langsung di layar monitor stan Expo dan selaras dengan X-Banner cetak.
- Disiplin tim menjadi kunci: controller/model suatu layanan hanya boleh menyentuh prefiks tabel miliknya sendiri; seluruh integrasi lintas batas harus melewati modul seam/adapter dan endpoint HTTP internal yang ditandatangani.
