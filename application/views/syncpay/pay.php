<?php
defined('BASEPATH') OR exit('No direct script access allowed');

if ( ! class_exists('PureSvgQr', false))
{
	require_once APPPATH . 'libraries/tiketsync/PureSvgQr.php';
}

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => 'Pembayaran ' . (string) $charge['external_order_code'] . ': SyncPay',
	'activeNav' => '',
	'brandTitle' => 'SyncPay',
	'brandSubtitle' => 'Pembayaran online',
	'scripts' => array('assets/js/order-pass.js'),
	'renderContent' => function () use ($charge, $csrf_name, $csrf_hash, $error): string {
		$channels = array(
			'QRIS' => 'QRIS',
			'VA_BCA' => 'VA BCA',
			'VA_MANDIRI' => 'VA Mandiri',
			'EWALLET' => 'E-Wallet',
		);
		$chargeId = (string) $charge['charge_id'];
		$orderCode = (string) $charge['external_order_code'];
		$chargeStatus = (string) $charge['status'];
		$confirmUrl = base_url('syncpay/pay/' . rawurlencode($chargeId) . '/confirm');
		$safeReturnUrl = ts_safe_return_url((string) $charge['return_url'], $orderCode);

		$statusBadge = array(
			'PENDING' => array('label' => 'Menunggu bayar', 'cls' => 'status-pending', 'icon' => 'clock'),
			'PAID' => array('label' => 'Dibayar', 'cls' => 'status-valid', 'icon' => 'check'),
			'FAILED' => array('label' => 'Gagal', 'cls' => 'status-invalid', 'icon' => 'alert'),
			'EXPIRED' => array('label' => 'Kedaluwarsa', 'cls' => 'status-neutral', 'icon' => 'clock'),
		);
		$badge = isset($statusBadge[$chargeStatus]) ? $statusBadge[$chargeStatus] : array(
			'label' => $chargeStatus,
			'cls' => 'status-neutral',
			'icon' => 'alert',
		);

		ob_start();
		?>
		<div class="page-head">
			<div class="order-head-row" style="margin-bottom: 0;">
				<div>
					<h1 class="page-title">Selesaikan pembayaran</h1>
					<p class="page-lead">Pilih metode pembayaran di bawah. Sistem akan memverifikasi pembayaran Anda secara otomatis.</p>
				</div>
				<span class="status-label <?php echo htmlspecialchars($badge['cls'], ENT_QUOTES, 'UTF-8'); ?>">
					<?php echo ts_icon($badge['icon'], 16); ?>
					<span><?php echo htmlspecialchars($badge['label'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($chargeStatus, ENT_QUOTES, 'UTF-8'); ?>)</span>
				</span>
			</div>
		</div>

		<?php if ( ! empty($error)): ?>
			<div class="alert alert-error" role="alert">
				<?php echo ts_icon('alert', 18); ?>
				<span><?php echo htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8'); ?></span>
			</div>
		<?php endif; ?>

		<div
			class="split-grid"
			data-pay-charge-id="<?php echo htmlspecialchars($chargeId, ENT_QUOTES, 'UTF-8'); ?>"
			data-pay-status="<?php echo htmlspecialchars($chargeStatus, ENT_QUOTES, 'UTF-8'); ?>"
			data-pay-poll-url="<?php echo htmlspecialchars(base_url('syncpay/pay/' . rawurlencode($chargeId) . '/status'), ENT_QUOTES, 'UTF-8'); ?>"
			data-pay-process-url="<?php echo htmlspecialchars(base_url('syncpay/pay/' . rawurlencode($chargeId) . '/process'), ENT_QUOTES, 'UTF-8'); ?>"
			data-pay-return-url="<?php echo htmlspecialchars($safeReturnUrl, ENT_QUOTES, 'UTF-8'); ?>"
			data-csrf-name="<?php echo htmlspecialchars((string) $csrf_name, ENT_QUOTES, 'UTF-8'); ?>"
			data-csrf-hash="<?php echo htmlspecialchars((string) $csrf_hash, ENT_QUOTES, 'UTF-8'); ?>"
		>
			<section class="panel stack" aria-label="Metode dan instruksi pembayaran">
				<?php if ($chargeStatus === 'PENDING'): ?>
					<div class="section-header-row" style="margin-bottom: 0;">
						<h2 class="section-title">Metode pembayaran</h2>
						<span class="countdown-box" aria-label="Sisa waktu tahan kuota">
							<?php echo ts_icon('clock', 16); ?>
							<span data-expires-at="<?php echo htmlspecialchars((string) $charge['expires_at'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ts_format_datetime_id((string) $charge['expires_at']), ENT_QUOTES, 'UTF-8'); ?></span>
						</span>
					</div>

					<form method="post" action="<?php echo htmlspecialchars($confirmUrl, ENT_QUOTES, 'UTF-8'); ?>">
						<input type="hidden" name="<?php echo htmlspecialchars((string) $csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string) $csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
						<input type="hidden" name="action" value="switch_channel">
						<div class="channel-tabs" role="group" aria-label="Pilih saluran pembayaran">
							<?php foreach ($channels as $code => $label): ?>
								<?php $isActive = ((string) $charge['channel'] === $code); ?>
								<button
									type="submit"
									name="channel"
									value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>"
									class="channel-tab<?php echo $isActive ? ' is-active' : ''; ?>"
									aria-pressed="<?php echo $isActive ? 'true' : 'false'; ?>"
								><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?><?php echo $isActive ? ' (Dipilih)' : ''; ?></button>
							<?php endforeach; ?>
						</div>
					</form>

					<?php if ( ! empty($charge['qris_payload'])): ?>
						<figure class="qr-figure">
							<div class="qr-frame">
								<?php echo PureSvgQr::render((string) $charge['qris_payload'], 200, 4); ?>
							</div>
							<figcaption class="qr-caption">Pindai kode QRIS untuk menyelesaikan pembayaran</figcaption>
						</figure>

						<details class="payload-details">
							<summary>Lihat payload QRIS</summary>
							<code class="payload-code"><?php echo htmlspecialchars((string) $charge['qris_payload'], ENT_QUOTES, 'UTF-8'); ?></code>
						</details>
					<?php endif; ?>

					<?php if ( ! empty($charge['va_number'])): ?>
						<div class="va-box">
							<div>
								<span class="va-label">Nomor virtual account / akun</span>
								<span class="va-number"><?php echo htmlspecialchars((string) $charge['va_number'], ENT_QUOTES, 'UTF-8'); ?></span>
							</div>
							<button
								type="button"
								class="btn btn-secondary"
								data-copy-text="<?php echo htmlspecialchars((string) $charge['va_number'], ENT_QUOTES, 'UTF-8'); ?>"
								data-copy-label="Salin nomor"
							>
								<?php echo ts_icon('copy', 16); ?>
								<span data-copy-label-text>Salin nomor</span>
							</button>
						</div>
					<?php endif; ?>

					<hr class="divider-line">

					<div class="pay-auto-box" role="status" aria-live="polite">
						<div class="pay-auto-head">
							<span class="pay-pulse-dot" aria-hidden="true"></span>
							<strong>Mode simulasi pembayaran</strong>
						</div>
						<p class="pay-auto-note" data-pay-note>Ini adalah simulasi pembayaran lokal SyncPay untuk keperluan demo dan evaluasi tanpa penarikan dana asli. Pembayaran akan terkonfirmasi otomatis oleh sistem tanpa unggah bukti, lalu halaman ini mengalihkan Anda ke e-tiket.</p>
						<noscript>
							<a class="btn btn-secondary" href="<?php echo htmlspecialchars($safeReturnUrl, ENT_QUOTES, 'UTF-8'); ?>" style="margin-top: var(--space-2);">Periksa status pesanan</a>
						</noscript>
					</div>
				<?php else: ?>
					<div class="stack-sm">
						<h2 class="section-title">Tagihan telah diproses</h2>
						<p class="page-lead">Status tagihan saat ini tercatat sebagai <?php echo htmlspecialchars($chargeStatus, ENT_QUOTES, 'UTF-8'); ?>.</p>
						<div>
							<a class="btn btn-primary" href="<?php echo htmlspecialchars($safeReturnUrl, ENT_QUOTES, 'UTF-8'); ?>">Lihat status pesanan</a>
						</div>
					</div>
				<?php endif; ?>
			</section>

			<aside class="panel sticky-summary" aria-label="Rincian tagihan">
				<h2 class="section-title">Rincian tagihan</h2>
				<dl class="summary-rows">
					<div class="summary-row">
						<dt>Nomor pesanan</dt>
						<dd class="mono"><?php echo htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row">
						<dt>Metode aktif</dt>
						<dd><?php echo htmlspecialchars(isset($channels[$charge['channel']]) ? $channels[$charge['channel']] : (string) $charge['channel'], ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row">
						<dt>Batas waktu</dt>
						<dd><?php echo htmlspecialchars(ts_format_datetime_id((string) $charge['expires_at']), ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row">
						<dt>ID tagihan</dt>
						<dd class="mono"><?php echo htmlspecialchars(substr($chargeId, 0, 12), ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
					<div class="summary-row summary-total">
						<dt>Total tagihan</dt>
						<dd><?php echo htmlspecialchars(ts_format_idr((int) $charge['amount_idr']), ENT_QUOTES, 'UTF-8'); ?></dd>
					</div>
				</dl>
				<p class="hold-note" style="margin-top: var(--space-4);">
					<?php echo ts_icon('shield', 16); ?>
					<span>Setelah pembayaran terverifikasi, sistem otomatis menerbitkan e-tiket kode QR Anda.</span>
				</p>
			</aside>
		</div>
		<?php
		return (string) ob_get_clean();
	},
));
