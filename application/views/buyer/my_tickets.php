<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => 'Tiket saya: Karcisa',
	'ogRobots' => 'noindex, nofollow',
	'ogDescription' => 'Akses kembali e-tiket resmi Karcisa Anda menggunakan kode pesanan dan email pembeli.',
	'activeNav' => 'my_tickets',
	'narrow' => true,
	'renderContent' => function () use ($orders, $error, $lastCode, $lastEmail, $csrf_name, $csrf_hash): string {
		$orderList = is_array($orders ?? null) ? $orders : array();
		$paidCount = 0;
		foreach ($orderList as $ordItem)
		{
			if ((string) ($ordItem['status'] ?? '') === 'PAID')
			{
				$paidCount++;
			}
		}

		$statusMap = array(
			'PAID' => array('label' => 'Aktif', 'cls' => 'pass-badge-ok', 'kicker' => 'E-Ticket Aktif'),
			'HELD' => array('label' => 'Menunggu bayar', 'cls' => 'pass-badge-wait', 'kicker' => 'Menunggu Pembayaran'),
			'PAID_PENDING_FULFILLMENT' => array('label' => 'Diproses', 'cls' => 'pass-badge-wait', 'kicker' => 'Menerbitkan Tiket'),
			'EXPIRED' => array('label' => 'Kedaluwarsa', 'cls' => 'pass-badge-muted', 'kicker' => 'Batas Waktu Habis'),
			'CANCELLED' => array('label' => 'Dibatalkan', 'cls' => 'pass-badge-bad', 'kicker' => 'Pesanan Dibatalkan'),
			'PAID_LATE_CONFLICT' => array('label' => 'Perlu tindak lanjut', 'cls' => 'pass-badge-bad', 'kicker' => 'Konflik Kuota'),
		);

		ob_start();
		?>
		<a class="back-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>" data-page-wipe="Jelajahi acara">
			<?php echo ts_icon('arrow-left', 16); ?>
			<span>Kembali ke katalog</span>
		</a>

		<section class="wallet-hero" aria-label="Ringkasan tiket saya">
			<div class="wallet-hero-beam" aria-hidden="true"></div>
			<div class="wallet-hero-inner">
				<div class="wallet-hero-copy">
					<h1 class="wallet-title">Tiket saya</h1>
					<p class="wallet-lead">Semua e-tiket yang baru dipesan dari browser ini tersimpan otomatis selama 30 hari. Tunjukkan QR dari tombol Buka E-Ticket QR di pintu masuk.</p>
				</div>
				<div class="wallet-stats">
					<div class="wallet-stat">
						<strong class="tabular"><?php echo count($orderList); ?></strong>
						<span>Pesanan</span>
					</div>
					<div class="wallet-stat">
						<strong class="tabular"><?php echo $paidCount; ?></strong>
						<span>Aktif</span>
					</div>
				</div>
			</div>
		</section>

		<div class="wallet-ticker" aria-hidden="true">
			<div class="wallet-ticker-track">
				<?php for ($copy = 0; $copy < 2; $copy++): ?>
					<div class="wallet-ticker-group">
						<span>Tunjukkan QR di pintu masuk</span><span class="wt-dot"></span>
						<span>Satu tiket berlaku satu kali check-in</span><span class="wt-dot"></span>
						<span>Simpan kode pesanan untuk akses lintas HP</span><span class="wt-dot"></span>
					</div>
				<?php endfor; ?>
			</div>
		</div>

		<section class="stack" style="margin-top: var(--space-6);" aria-label="Daftar tiket tersimpan">
			<?php if (count($orderList) === 0): ?>
				<div class="empty-state" role="status">
					<h2 class="section-title">Belum ada tiket tersimpan di browser ini</h2>
					<p>Jika Anda memesan dari perangkat lain atau menghapus riwayat browser, masukkan kode pesanan dan email Anda di formulir pencarian di bawah.</p>
				</div>
			<?php else: ?>
				<ul class="my-ticket-list">
					<?php foreach ($orderList as $ord): ?>
						<?php
						$oCode = (string) ($ord['order_code'] ?? '');
						$oStatus = (string) ($ord['status'] ?? '');
						$isPaid = ($oStatus === 'PAID');
						$meta = isset($statusMap[$oStatus]) ? $statusMap[$oStatus] : array('label' => $oStatus, 'cls' => 'pass-badge-muted', 'kicker' => 'Pesanan');
						$oUrl = base_url('order/' . rawurlencode($oCode));
						?>
						<li class="my-ticket-card live-pass">
							<div class="live-pass-foil" aria-hidden="true"></div>
							<div class="live-pass-top">
								<div class="live-pass-info">
									<span class="pass-kicker"><?php echo htmlspecialchars($meta['kicker'], ENT_QUOTES, 'UTF-8'); ?></span>
									<h2 class="live-pass-title"><?php echo htmlspecialchars((string) ($ord['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></h2>
									<p class="live-pass-meta">
										<?php echo htmlspecialchars((string) ($ord['tier_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int) ($ord['qty'] ?? 1); ?> tiket) &middot; <?php echo htmlspecialchars(ts_format_datetime_id((string) ($ord['event_date'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>
									</p>
									<p class="live-pass-meta">
										<?php echo htmlspecialchars((string) ($ord['event_venue'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> &middot; <span class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) ($ord['total_amount_idr'] ?? 0)), ENT_QUOTES, 'UTF-8'); ?></span>
									</p>
								</div>
								<?php if ($isPaid): ?>
									<div class="pass-qr-mini" aria-hidden="true">
										<svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="#111318" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
											<rect x="3" y="3" width="7" height="7"/>
											<rect x="14" y="3" width="7" height="7"/>
											<rect x="3" y="14" width="7" height="7"/>
											<path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 20h2M20 14v2"/>
										</svg>
										<span class="pass-qr-scanline"></span>
									</div>
								<?php endif; ?>
							</div>

							<div class="live-pass-tear" aria-hidden="true"></div>

							<div class="live-pass-bottom">
								<span class="mono live-pass-code"><?php echo htmlspecialchars($oCode, ENT_QUOTES, 'UTF-8'); ?></span>
								<div class="live-pass-actions">
									<span class="pass-pill <?php echo htmlspecialchars($meta['cls'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8'); ?></span>
									<a class="btn btn-primary live-pass-btn" href="<?php echo htmlspecialchars($oUrl, ENT_QUOTES, 'UTF-8'); ?>">
										<?php echo ts_icon($isPaid ? 'qr' : 'ticket', 16); ?>
										<span><?php echo $isPaid ? 'Buka E-Ticket QR' : 'Lihat detail pesanan'; ?></span>
									</a>
								</div>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<section class="panel lookup-card-live" aria-labelledby="heading-lookup">
				<h2 id="heading-lookup" class="section-title">Cari pesanan dengan kode dan email</h2>
				<p class="page-lead" style="margin-bottom: var(--space-4);">Gunakan formulir ini bila membuka e-tiket dari HP lain atau setelah membersihkan cookie browser.</p>

				<?php if ( ! empty($error)): ?>
					<div class="alert alert-error" role="alert">
						<?php echo ts_icon('alert', 18); ?>
						<span><?php echo htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8'); ?></span>
					</div>
				<?php endif; ?>

				<form class="stack-sm" method="post" action="<?php echo htmlspecialchars(base_url('tiket-saya'), ENT_QUOTES, 'UTF-8'); ?>">
					<input type="hidden" name="<?php echo htmlspecialchars((string) $csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string) $csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">

					<div class="mc-form-row">
						<div class="field">
							<label class="field-label" for="lookup_order_code">Kode pesanan</label>
							<input id="lookup_order_code" class="input mono" type="text" name="order_code" data-auto-uppercase autocapitalize="characters" autocorrect="off" spellcheck="false" required value="<?php echo htmlspecialchars((string) $lastCode, ENT_QUOTES, 'UTF-8'); ?>" placeholder="ORD-20261226-XXXXXXXX">
						</div>
						<div class="field">
							<label class="field-label" for="lookup_buyer_email">Email saat memesan</label>
							<input id="lookup_buyer_email" class="input" type="email" name="buyer_email" data-email-suggest autocapitalize="none" autocorrect="off" spellcheck="false" inputmode="email" required value="<?php echo htmlspecialchars((string) $lastEmail, ENT_QUOTES, 'UTF-8'); ?>" placeholder="nama@gmail.com">
						</div>
					</div>

					<button type="submit" class="btn btn-secondary">
						<?php echo ts_icon('search', 16); ?>
						<span>Buka e-tiket saya</span>
					</button>
				</form>
			</section>
		</section>
		<?php
		return (string) ob_get_clean();
	},
));
