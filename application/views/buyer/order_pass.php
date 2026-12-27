<?php
defined('BASEPATH') OR exit('No direct script access allowed');

if ( ! class_exists('PureSvgQr', false))
{
	require_once APPPATH . 'libraries/tiketsync/PureSvgQr.php';
}

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => 'Pesanan ' . (string) $order['order_code'] . ': Karcisa',
	'ogTitle' => 'E-Tiket Karcisa',
	'ogDescription' => 'Halaman e-tiket resmi Karcisa. Simpan kode pesanan dan email pembeli untuk akses lintas perangkat.',
	'ogUrl' => base_url(),
	'ogRobots' => 'noindex, nofollow',
	'activeNav' => '',
	'narrow' => true,
	'scripts' => array('assets/js/order-pass.js'),
	'renderContent' => function () use ($order, $tickets, $csrf_name, $csrf_hash): string {
		$orderCode = (string) $order['order_code'];
		$status = (string) $order['status'];
		$statusUrl = base_url('order/' . rawurlencode($orderCode) . '/status');
		$reconcileUrl = base_url('order/' . rawurlencode($orderCode) . '/reconcile');

		$statusMeta = array(
			'HELD' => array('label' => 'Menunggu pembayaran', 'cls' => 'status-pending', 'alert' => 'alert-pending', 'icon' => 'clock', 'desc' => 'Kuota tiket sedang ditahan. Selesaikan pembayaran sebelum batas waktu berakhir.'),
			'PAID_PENDING_FULFILLMENT' => array('label' => 'Menerbitkan tiket', 'cls' => 'status-pending', 'alert' => 'alert-pending', 'icon' => 'refresh', 'desc' => 'Pembayaran sudah tercatat. Sistem sedang menerbitkan tiket QR Anda.'),
			'PAID' => array('label' => 'Lunas', 'cls' => 'status-valid', 'alert' => 'alert-valid', 'icon' => 'check', 'desc' => 'Tiket QR sudah aktif dan siap di-scan di pintu masuk.'),
			'EXPIRED' => array('label' => 'Kedaluwarsa', 'cls' => 'status-neutral', 'alert' => 'alert-neutral', 'icon' => 'clock', 'desc' => 'Batas waktu pembayaran berakhir dan kuota telah dikembalikan.'),
			'CANCELLED' => array('label' => 'Dibatalkan', 'cls' => 'status-invalid', 'alert' => 'alert-error', 'icon' => 'alert', 'desc' => 'Pesanan dibatalkan dan kuota sudah dikembalikan ke stok acara.'),
			'PAID_LATE_CONFLICT' => array('label' => 'Perlu tindak lanjut', 'cls' => 'status-invalid', 'alert' => 'alert-error', 'icon' => 'alert', 'desc' => 'Pembayaran diterima setelah kuota habis. Hubungi panitia expo dengan menyertakan kode pesanan.'),
		);
		$meta = isset($statusMeta[$status]) ? $statusMeta[$status] : array(
			'label' => $status,
			'cls' => 'status-neutral',
			'alert' => 'alert-neutral',
			'icon' => 'alert',
			'desc' => 'Status pesanan tercatat.',
		);

		$isPending = in_array($status, array('HELD', 'PAID_PENDING_FULFILLMENT'), true);
		$payUrl = ! empty($order['payment_charge_id'])
			? base_url('syncpay/pay/' . rawurlencode((string) $order['payment_charge_id']))
			: '';

		ob_start();
		?>
		<a class="back-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>">
			<?php echo ts_icon('arrow-left', 16); ?>
			<span>Kembali ke katalog</span>
		</a>

		<section
			class="stack"
			data-order-code="<?php echo htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8'); ?>"
			data-order-status="<?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?>"
			data-status-url="<?php echo htmlspecialchars($statusUrl, ENT_QUOTES, 'UTF-8'); ?>"
		>
			<div class="page-head" style="margin-bottom: 0;">
				<div class="order-head-row">
					<div>
						<h1 class="page-title">Tiket dan status pesanan</h1>
						<p class="order-code-display"><?php echo htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8'); ?></p>
					</div>
					<span class="status-label <?php echo htmlspecialchars($meta['cls'], ENT_QUOTES, 'UTF-8'); ?>">
						<?php echo ts_icon($meta['icon'], 16); ?>
						<span><?php echo htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?>)</span>
					</span>
				</div>
			</div>

			<div class="alert <?php echo htmlspecialchars($meta['alert'], ENT_QUOTES, 'UTF-8'); ?>" role="status" aria-live="polite" style="margin-bottom: 0;">
				<?php echo ts_icon($meta['icon'], 18); ?>
				<div class="stack-sm" style="gap: var(--space-1);">
					<span><?php echo htmlspecialchars($meta['desc'], ENT_QUOTES, 'UTF-8'); ?></span>
					<?php if ($isPending): ?>
						<span data-poll-note>Memeriksa status otomatis setiap 1,5 detik.</span>
					<?php else: ?>
						<span data-poll-note></span>
					<?php endif; ?>
				</div>
			</div>

			<section class="panel" aria-label="Ringkasan pesanan">
				<dl class="summary-rows">
					<div class="summary-row">
						<dt>Acara</dt>
						<dd><?php echo htmlspecialchars((string) $order['event_title'], ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row">
						<dt>Kategori dan jumlah</dt>
						<dd><?php echo htmlspecialchars((string) $order['tier_name'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int) $order['qty']; ?> tiket)</dd>
					</div>
					<div class="summary-row">
						<dt>Total pembayaran</dt>
						<dd class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) $order['total_amount_idr']), ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row">
						<dt>Tiket terbit</dt>
						<dd class="tabular"><?php echo (int) $order['issued_ticket_count']; ?> dari <?php echo (int) $order['qty']; ?></dd>
					</div>
					<div class="summary-row">
						<dt>Pengiriman e-tiket</dt>
						<?php
						$delCh = strtoupper((string) ($order['delivery_channel'] ?? 'EMAIL'));
						$delDest = ($delCh === 'WHATSAPP' && ! empty($order['buyer_phone']))
							? ('WhatsApp (' . (string) $order['buyer_phone'] . ')')
							: ('Email (' . (string) ($order['buyer_email'] ?? '') . ')');
						?>
						<dd><?php echo htmlspecialchars($delDest, ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<?php if ($status === 'HELD'): ?>
						<div class="summary-row">
							<dt>Sisa waktu tahan</dt>
							<dd class="tabular">
								<span data-expires-at="<?php echo htmlspecialchars((string) $order['hold_expires_at'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ts_format_datetime_id((string) $order['hold_expires_at']), ENT_QUOTES, 'UTF-8'); ?></span>
							</dd>
						</div>
					<?php endif; ?>
					<div class="summary-row">
						<dt>Batas hold</dt>
						<dd><?php echo htmlspecialchars(ts_format_datetime_id((string) $order['hold_expires_at']), ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row">
						<dt>Referensi transaksi</dt>
						<dd><code><?php echo htmlspecialchars((string) $order['correlation_id'], ENT_QUOTES, 'UTF-8'); ?></code></dd>
					</div>
				</dl>

				<div class="action-row" style="margin-top: var(--space-5);">
					<?php if ($status === 'HELD' && $payUrl !== ''): ?>
						<a class="btn btn-primary" href="<?php echo htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8'); ?>">Lanjut ke pembayaran</a>
					<?php endif; ?>
					<form method="post" action="<?php echo htmlspecialchars($reconcileUrl, ENT_QUOTES, 'UTF-8'); ?>" data-reconcile-form style="flex: 1 1 160px;">
						<input type="hidden" name="<?php echo htmlspecialchars((string) $csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string) $csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
						<button type="submit" class="btn btn-secondary btn-block">
							<?php echo ts_icon('refresh', 16); ?>
							<span data-btn-label>Sinkronkan status</span>
						</button>
					</form>
				</div>
			</section>

			<?php if ( ! empty($tickets) && is_array($tickets)): ?>
				<section aria-label="Tiket QR terbit">
					<h2 class="section-title">E-Ticket Anda</h2>
					<p class="field-hint" style="margin: 0 0 var(--space-4);">Simpan kode pesanan <strong><?php echo htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8'); ?></strong> dan email Anda, atau tangkap layar halaman ini sebagai cadangan saat datang ke lokasi acara.</p>
					<div class="ticket-grid">
						<?php foreach ($tickets as $ticket): ?>
							<?php
							$tStatus = (string) ($ticket['status'] ?? 'ISSUED');
							$tLabel = $tStatus === 'CHECKED_IN' ? 'Sudah masuk' : ($tStatus === 'VOIDED' ? 'Dibatalkan' : 'Aktif');
							$tCls = $tStatus === 'CHECKED_IN' ? 'status-neutral' : ($tStatus === 'VOIDED' ? 'status-invalid' : 'status-valid');
							$tIcon = $tStatus === 'VOIDED' ? 'alert' : 'check';
							$tIndex = (int) ($ticket['ticket_index'] ?? 1);
							$tTier = (string) ($ticket['tier_name_snapshot'] ?? $order['tier_name']);
							$tEvent = (string) ($ticket['event_title_snapshot'] ?? $order['event_title']);
							$tHolder = (string) ($ticket['holder_name'] ?? $order['buyer_name']);
							$tPublicId = (string) ($ticket['ticket_public_id'] ?? '');
							$tCheckedInRaw = isset($ticket['checked_in_at']) ? (string) $ticket['checked_in_at'] : '';
							$tCheckedInText = $tCheckedInRaw !== '' ? ts_format_datetime_id($tCheckedInRaw) : '';
							$isTornClass = $tStatus === 'CHECKED_IN' ? ' is-torn' : '';
							?>
							<article class="ticket-card<?php echo $isTornClass; ?>" data-ticket-status="<?php echo htmlspecialchars($tStatus, ENT_QUOTES, 'UTF-8'); ?>" data-ticket-public-id="<?php echo htmlspecialchars($tPublicId, ENT_QUOTES, 'UTF-8'); ?>">
								<div class="ticket-stub-top">
									<div class="ticket-header-row">
										<span class="ticket-index">Tiket #<?php echo $tIndex; ?></span>
										<span class="status-label <?php echo htmlspecialchars($tCls, ENT_QUOTES, 'UTF-8'); ?>" data-ticket-badge>
											<?php echo ts_icon($tIcon, 16); ?>
											<span data-ticket-badge-text><?php echo htmlspecialchars($tLabel, ENT_QUOTES, 'UTF-8'); ?></span>
										</span>
									</div>
									<h3 class="ticket-event-title"><?php echo htmlspecialchars($tEvent, ENT_QUOTES, 'UTF-8'); ?></h3>
									<p class="ticket-tier-line"><?php echo htmlspecialchars($tTier, ENT_QUOTES, 'UTF-8'); ?></p>
									<dl class="ticket-meta-grid">
										<div>
											<dt>Pemegang</dt>
											<dd><?php echo htmlspecialchars($tHolder, ENT_QUOTES, 'UTF-8'); ?></dd>
										</div>
										<div>
											<dt>Jadwal</dt>
											<dd><?php echo htmlspecialchars(ts_format_datetime_id((string) $order['event_date']), ENT_QUOTES, 'UTF-8'); ?></dd>
										</div>
										<div>
											<dt>Lokasi</dt>
											<dd><?php echo htmlspecialchars((string) $order['event_venue'], ENT_QUOTES, 'UTF-8'); ?></dd>
										</div>
										<div>
											<dt>Kode pesanan</dt>
											<dd class="mono"><?php echo htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8'); ?></dd>
										</div>
									</dl>
								</div>

								<div class="ticket-tear" aria-hidden="true"></div>

								<div class="ticket-stub-qr">
									<?php if ( ! empty($ticket['qr_token'])): ?>
										<div class="qr-frame">
											<?php echo PureSvgQr::render((string) $ticket['qr_token'], 220, 4); ?>
										</div>
									<?php endif; ?>
									<div class="ticket-torn-stamp" aria-hidden="true">
										<span class="ticket-torn-stamp-title">TERPAKAI</span>
										<span class="ticket-torn-stamp-sub" data-ticket-checked-in><?php echo htmlspecialchars($tCheckedInText !== '' ? $tCheckedInText : 'Check-in terverifikasi', ENT_QUOTES, 'UTF-8'); ?></span>
									</div>
									<p class="ticket-id-line">
										<?php if ($tPublicId !== ''): ?>
											ID tiket: <code><?php echo htmlspecialchars(substr($tPublicId, 0, 12), ENT_QUOTES, 'UTF-8'); ?></code>
										<?php endif; ?>
									</p>
								</div>
							</article>
						<?php endforeach; ?>
					</div>
				</section>
			<?php elseif ($status === 'PAID'): ?>
				<div class="empty-state" role="status">
					<h2 class="section-title">Data QR tiket belum dapat dimuat</h2>
					<p>Pesanan sudah berstatus lunas. Gunakan tombol Sinkronkan status atau muat ulang halaman dalam beberapa saat.</p>
				</div>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	},
));
