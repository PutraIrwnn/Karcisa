# Karcisa (platform web TiketSync)

Konteks bisnis Karcisa (judul resmi UAS: *TiketSync*) mencakup pemesanan tiket event dan konser secara otomatis mulai dari pengamanan kuota, konfirmasi pembayaran simulasi, penerbitan kode QR unik, pengiriman notifikasi e-tiket, hingga validasi kehadiran di pintu masuk. Dokumen ini menjadi acuan istilah resmi lintas layanan agar komunikasi bisnis, dokumentasi UAS, dan implementasi teknis tetap seragam.

## Language

### Peran & Organisasi (Core & Inventory)

**Organizer**:
Penyelenggara acara resmi (misalnya BEM atau HMTI) yang memiliki profil sendiri pada sistem, dibatasi hanya dapat melihat dan mengelola **Event**, kuota, pendapatan, dan pemindaian miliknya.
_Avoid_: Vendor, EO bebas, partner, admin cabang

**Event Review**:
Proses kurasi wajib oleh Administrator platform sebelum **Event** pengajuan **Organizer** berubah dari `PENDING_REVIEW` menjadi `PUBLISHED` atau `REJECTED` (disertai catatan tinjauan).
_Avoid_: Approval bebas, auto-publish, moderasi manual

### Pemesanan & Kuota (Core & Inventory)

**Event**:
Acara atau konser terjadwal yang dibuka untuk publik dan memiliki satu atau lebih **Ticket Tier**.
_Avoid_: Acara, konser, jadwal, program

**Ticket Tier**:
Kategori tiket pada sebuah **Event** (misalnya Reguler atau VIP) yang memiliki harga, nama, serta batas kuota tersendiri.
_Avoid_: Jenis tiket, kelas tiket, paket, kategori

**Quota Hold**:
Penguncian sementara sejumlah kuota pada suatu **Ticket Tier** untuk sebuah **Order** selama tenggat waktu pembayaran agar tidak diambil ganda oleh **Buyer** lain.
_Avoid_: Booking sementara, lock stok, keranjang, reservasi

**Order**:
Catatan transaksi pembelian oleh satu **Buyer** untuk satu **Ticket Tier** dalam jumlah satu sampai empat unit yang terhubung ke satu **Payment Charge**.
_Avoid_: Transaksi, pembelian, invoice, checkout

**Buyer**:
Pengunjung yang membuat **Order** tanpa wajib memiliki akun untuk memperoleh satu atau lebih **E-Ticket**.
_Avoid_: Pelanggan, customer, user, akun

### Pembayaran Simulasi (SyncPay Gateway)

**Payment Charge**:
Tagihan pembayaran pada layanan pembayaran simulasi yang mewakili tepat satu **Order** beserta nominal, kanal pembayaran pilihan, tenggat kedaluwarsa, dan status pelunasannya.
_Avoid_: Bill, tagihan, transaksi bank, nota

**Payment Notification**:
Pesan otomatis yang dikirim oleh layanan pembayaran menuju layanan pemesanan setiap kali status sebuah **Payment Charge** berubah menjadi lunas, gagal, atau kedaluwarsa.
_Avoid_: Callback, sinyal bayar, konfirmasi manual, notif bank

**Idempotency Key**:
Penanda unik pada sebuah **Payment Notification** atau permintaan sensitif yang memastikan pengiriman ulang pesan yang sama hanya diproses tepat satu kali tanpa menggandakan **E-Ticket**.
_Avoid_: Token unik, nomor resi, kode transaksi

### Penerbitan Tiket, Notifikasi & Gate (Fulfillment & Gate)

**E-Ticket**:
Hak masuk sah untuk satu pengunjung pada satu **Event** yang diterbitkan otomatis setelah **Order** dinyatakan lunas dan diwakili oleh tepat satu **Signed QR Code**.
_Avoid_: Tiket digital, voucher, pass, karcis

**Signed QR Code**:
Kode QR unik bersegel kriptografis untuk satu **E-Ticket** yang keasliannya dapat dibuktikan terhadap pemalsuan tanpa menyimpan nilai rahasia kode secara terbuka.
_Avoid_: Barcode, kode tiket biasa, QR gambar

**Outbox Message**:
Antrean pesan terjamin yang menyimpan tugas pengiriman **E-Ticket** ke kanal notifikasi tujuan agar kegagalan pengiriman sesaat dapat diulang secara otomatis tanpa kehilangan data.
_Avoid_: Email pending, log pesan, queue sementara

**Gate Check-In**:
Proses pemindaian dan penguncian satu kali atas sebuah **E-Ticket** di pintu masuk **Event** sehingga tiket yang sudah digunakan tidak dapat dipakai ulang.
_Avoid_: Absensi, verifikasi manual, tap masuk, redeem

**Scan Audit**:
Rekam jejak permanen atas setiap percobaan **Gate Check-In**, baik yang berhasil maupun yang ditolak karena pemakaian ulang, kode tidak sah, atau salah **Event**.
_Avoid_: Log kamera, riwayat error, catatan satpam

### Jejak Integrasi (EAI Observability)

**Correlation ID**:
Penanda pelacakan tunggal yang ikut terbawa dari awal pembuatan **Order** hingga **Outbox Message** terkirim sehingga seluruh rantai pertukaran data antar-layanan dapat dirunut utuh.
_Avoid_: Trace number, ID sesi, log ID

**Integration Hop**:
Satu perpindahan pesan terukur dari satu layanan ke layanan lain dalam ekosistem TiketSync beserta protokol, hasil validasi, dan waktu tempuhnya.
_Avoid_: Step, API call, log sistem
