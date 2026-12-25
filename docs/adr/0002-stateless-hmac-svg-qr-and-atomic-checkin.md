# 0002: QR SVG Murni Bertanda Tangan HMAC dan Atomic Single-Use Check-In

Hasil pengecekan lingkungan lokal menunjukkan `ext-gd` PHP 7.4 tidak aktif secara default, dan konfigurasi laptop dosen penguji saat membuka `.zip` BOC tidak dapat dipastikan seragam. Selain itu, pintu masuk (*gate*) wajib kebal terhadap pemalsuan tiket maupun pemakaian ulang akibat pemindaian ganda secara serentak. Kami memutuskan menghasilkan gambar QR dalam format **SVG murni tanpa `ext-gd`** yang menyandikan token `TS1.<ticket_public_id>.<hmac_sha256>` (diverifikasi *constant-time* menggunakan `hash_equals()`, tanpa menyimpan token penuh plaintext di database), serta melakukan penguncian check-in dengan satu pernyataan SQL kondisional atomik `UPDATE gate_tickets SET status='CHECKED_IN', checked_in_at=NOW(), checked_in_by_staff_id=? WHERE ticket_public_id=? AND event_ref=? AND status='ISSUED'` dan memeriksa `affected_rows() === 1`.

## Considered Options

- **Generate QR PNG server-side dengan `ext-gd` / `imagick`:** Rawan fatal error ketika dijalankan di instalasi PHP standar tanpa ekstensi gambar aktif.
- **QR berisi ID tiket polos / integer berurutan:** Rentan ditebak (*enumeration*) dan mudah dipalsukan; tidak membuktikan aspek keamanan integrasi di depan praktisi.
- **Check-in dengan pola baca lalu tulis (`SELECT` status → `if` → `UPDATE`):** Memiliki celah *race condition* jika dua perangkat petugas memindai QR yang sama pada milidetik yang sama.

## Consequences

- Render QR di HP pembeli dan tampilan cetak bekerja 100% di VPS maupun `localhost` tanpa ketergantungan ekstensi gambar PHP, sekaligus tetap tajam pada resolusi apa pun.
- Pemalsuan atau pengubahan satu karakter pun pada payload QR langsung ditolak sebagai `INVALID_SIGNATURE` sebelum menyentuh pembaruan status.
- Rahasia penandatangan (`APP_QR_SECRET`) harus stabil di konfigurasi lingkungan; mengubah nilai ini akan membuat seluruh QR yang sudah terbit menjadi tidak valid.
