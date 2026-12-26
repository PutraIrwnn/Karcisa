<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => 'Tiket saya: Karcisa',
	'activeNav' => 'my_tickets',
	'narrow' => true,
	'renderContent' => function () use ($orders, $error, $lastCode, $lastEmail, $csrf_name, $csrf_hash): string {
		$orderList = is_array($orders ?? null) ? $orders : array();
		$statusMap = array(
			'PAID' => array('label' => 'Lunas', 'cls' => 'status-valid', 'icon' => 'check'),
			'HELD' => array('label' => 'Menunggu pembayaran', 'cls' => 'status-pending', 'icon' => 'clock'),
			'PAID_PENDING_FULFILLMENT' => array('label' => 'Menerbitkan tiket', 'cls' => 'status-pending', 'icon' => 'refresh'),
			'EXPIRED' => array('label' => 'Kedaluwarsa', 'cls' => 'status-neutral', 'icon' => 'clock'),
			'CANCELLED' => array('label' => 'Dibatalkan', 'cls' => 'status-invalid', 'icon' => 'alert'),
			'PAID_LATE_CONFLICT' => array('label' => 'Perlu tindak lanjut', 'cls' => 'status-invalid', 'icon' => 'alert'),
		);

		ob_start();
		?>
		<a class="back-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>">
			<?php echo ts_icon('arrow-left', 16); ?>
			<span>Kembali ke katalog</span>
		</a>

		<div class="page-head">
			<h1 class="page-title">Tiket saya</h1>
			<p class="page-lead">Semua e-tiket yang baru dipesan dari browser ini tersimpan otomatis selama 24 jam. Anda juga dapat mencari pesanan menggunakan kode pesanan dan email.</p>
		</div>

		<section class="stack" aria-label="Daftar tiket tersimpan">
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
						$meta = isset($statusMap[$oStatus]) ? $statusMap[$oStatus] : array('label' => $oStatus, 'cls' => 'status-neutral', 'icon' => 'alert');
						$oUrl = base_url('order/' . rawurlencode($oCode));
						?>
						<li class="my-ticket-card">
							<div class="my-ticket-card-top">
								<div>
									<span class="mono my-ticket-code"><?php echo htmlspecialchars($oCode, ENT_QUOTES, 'UTF-8'); ?></span>
									<h2 class="my-ticket-event"><?php echo htmlspecialchars((string) ($ord['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></h2>
								</div>
								<span class="status-label <?php echo htmlspecialchars($meta['cls'], ENT_QUOTES, 'UTF-8'); ?>">
									<?php echo ts_icon($meta['icon'], 16); ?>
									<span><?php echo htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8'); ?></span>
								</span>
							</div>

							<dl class="ticket-meta-grid">
								<div>
									<dt>Kategori dan jumlah</dt>
									<dd><?php echo htmlspecialchars((string) ($ord['tier_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int) ($ord['qty'] ?? 1); ?> tiket)</dd>
								</div>
								<div>
									<dt>Jadwal</dt>
									<dd><?php echo htmlspecialchars(ts_format_datetime_id((string) ($ord['event_date'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></dd>
								</div>
								<div>
									<dt>Lokasi</dt>
									<dd><?php echo htmlspecialchars((string) ($ord['event_venue'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></dd>
								</div>
								<div>
									<dt>Total</dt>
									<dd class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) ($ord['total_amount_idr'] ?? 0)), ENT_QUOTES, 'UTF-8'); ?></dd>
								</div>
							</dl>

							<div class="my-ticket-card-foot">
								<a class="btn btn-primary" href="<?php echo htmlspecialchars($oUrl, ENT_QUOTES, 'UTF-8'); ?>">
									<?php echo ts_icon($oStatus === 'PAID' ? 'qr' : 'ticket', 16); ?>
									<span><?php echo $oStatus === 'PAID' ? 'Buka E-Ticket QR' : 'Lihat detail pesanan'; ?></span>
								</a>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<section class="panel" aria-labelledby="heading-lookup">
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
