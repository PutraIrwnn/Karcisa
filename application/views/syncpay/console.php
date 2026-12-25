<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$chargeList = is_array($charges ?? null) ? $charges : array();
$deliveryList = is_array($deliveries ?? null) ? $deliveries : array();
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$paidCharges = 0;
$pendingCharges = 0;
foreach ($chargeList as $row)
{
	if (($row['status'] ?? '') === 'PAID')
	{
		$paidCharges++;
	}
	elseif (($row['status'] ?? '') === 'PENDING')
	{
		$pendingCharges++;
	}
}

$renderContent = function () use ($chargeList, $deliveryList, $paidCharges, $pendingCharges, $csrfTokenName, $csrfTokenHash) {
	ob_start();
	?>
	<div class="mc-page-head">
		<div>
			<h1 class="page-title">Konsol sandbox SyncPay</h1>
			<p class="page-lead">Pantau tagihan gateway pembayaran, kirim ulang webhook untuk uji idempotensi, dan kirim tanda tangan rusak untuk uji keamanan HMAC.</p>
		</div>
	</div>

	<section class="mc-kpi-grid" aria-label="Ringkasan tagihan SyncPay">
		<div class="mc-kpi">
			<span class="mc-kpi-label">Total tagihan</span>
			<span class="mc-kpi-value"><?php echo count($chargeList); ?></span>
		</div>
		<div class="mc-kpi mc-kpi-valid">
			<span class="mc-kpi-label">Tagihan lunas</span>
			<span class="mc-kpi-value"><?php echo $paidCharges; ?></span>
		</div>
		<div class="mc-kpi mc-kpi-warn">
			<span class="mc-kpi-label">Menunggu bayar</span>
			<span class="mc-kpi-value"><?php echo $pendingCharges; ?></span>
		</div>
		<div class="mc-kpi">
			<span class="mc-kpi-label">Pengiriman webhook</span>
			<span class="mc-kpi-value"><?php echo count($deliveryList); ?></span>
		</div>
	</section>

	<section aria-labelledby="heading-charges">
		<h2 id="heading-charges" class="section-title">Daftar tagihan</h2>
		<?php if (count($chargeList) === 0): ?>
			<div class="empty-state">
				<strong>Belum ada tagihan SyncPay</strong>
				<p>Buat pesanan melalui katalog pembeli untuk menghasilkan tagihan baru.</p>
			</div>
		<?php else: ?>
			<div class="mc-table-wrap">
				<table class="mc-table">
					<thead>
						<tr>
							<th>Charge ID</th>
							<th>Pesanan</th>
							<th>Nominal</th>
							<th>Kanal</th>
							<th>Status</th>
							<th>Aksi webhook</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($chargeList as $ch): ?>
							<?php
							$cStatus = (string) ($ch['status'] ?? '');
							$cCls = ($cStatus === 'PAID')
								? 'status-valid'
								: (($cStatus === 'PENDING') ? 'status-pending' : 'status-invalid');
							$cid = (string) ($ch['charge_id'] ?? '');
							?>
							<tr>
								<td class="mc-cell-mono" title="<?php echo htmlspecialchars($cid, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($cid, ENT_QUOTES, 'UTF-8'); ?></td>
								<td class="mc-cell-mono"><?php echo htmlspecialchars((string) $ch['external_order_code'], ENT_QUOTES, 'UTF-8'); ?></td>
								<td class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) $ch['amount_idr']), ENT_QUOTES, 'UTF-8'); ?></td>
								<td><?php echo htmlspecialchars((string) $ch['channel'], ENT_QUOTES, 'UTF-8'); ?></td>
								<td><span class="status-label <?php echo $cCls; ?>"><?php echo htmlspecialchars($cStatus, ENT_QUOTES, 'UTF-8'); ?></span></td>
								<td>
									<div class="mc-inline-form">
										<?php if ($cStatus !== 'PENDING'): ?>
											<form class="mc-inline-form" method="post" action="<?php echo htmlspecialchars(base_url('syncpay/console/resend/' . rawurlencode($cid)), ENT_QUOTES, 'UTF-8'); ?>">
												<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
												<button class="btn btn-secondary mc-btn-sm" type="submit">Kirim ulang webhook</button>
											</form>
										<?php endif; ?>
										<form class="mc-inline-form" method="post" action="<?php echo htmlspecialchars(base_url('syncpay/console/tamper/' . rawurlencode($cid)), ENT_QUOTES, 'UTF-8'); ?>">
											<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
											<button class="btn btn-danger-outline mc-btn-sm" type="submit">Uji tanda tangan rusak</button>
										</form>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>

	<section class="mc-section-gap" aria-labelledby="heading-deliveries">
		<h2 id="heading-deliveries" class="section-title">Riwayat pengiriman webhook</h2>
		<?php if (count($deliveryList) === 0): ?>
			<div class="empty-state">
				<strong>Belum ada riwayat webhook</strong>
				<p>Percobaan pengiriman webhook ke layanan Core akan tercatat di sini.</p>
			</div>
		<?php else: ?>
			<div class="mc-table-wrap">
				<table class="mc-table">
					<thead>
						<tr>
							<th>ID</th>
							<th>Charge ID</th>
							<th>Event</th>
							<th>Idempotency key</th>
							<th>HTTP</th>
							<th>Tamper</th>
							<th>Percobaan</th>
							<th>Latensi</th>
							<th>Respons</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($deliveryList as $dl): ?>
							<?php
							$httpCode = $dl['http_status'] !== null ? (int) $dl['http_status'] : 0;
							$hCls = ($httpCode >= 200 && $httpCode < 300)
								? 'status-valid'
								: ($httpCode >= 400 ? 'status-invalid' : 'status-neutral');
							?>
							<tr>
								<td class="tabular"><?php echo (int) $dl['id']; ?></td>
								<td class="mc-cell-mono"><?php echo htmlspecialchars(substr((string) $dl['charge_id'], 0, 12) . '...', ENT_QUOTES, 'UTF-8'); ?></td>
								<td><span class="proto-tag proto-webhook"><?php echo htmlspecialchars((string) $dl['event_type'], ENT_QUOTES, 'UTF-8'); ?></span></td>
								<td class="mc-cell-mono"><?php echo htmlspecialchars((string) $dl['idempotency_key'], ENT_QUOTES, 'UTF-8'); ?></td>
								<td><span class="status-label <?php echo $hCls; ?> tabular"><?php echo $httpCode > 0 ? $httpCode : '-'; ?></span></td>
								<td><?php echo ! empty($dl['is_tampered_test']) ? 'Ya' : 'Tidak'; ?></td>
								<td class="tabular"><?php echo (int) $dl['attempt_number']; ?></td>
								<td class="mc-cell-mono tabular"><?php echo (int) $dl['latency_ms']; ?> ms</td>
								<td class="mc-cell-wrap mc-cell-mono"><?php echo htmlspecialchars((string) ($dl['response_snippet'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Konsol SyncPay · TiketSync Mission Control',
	'activeNav' => 'syncpay',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'renderContent' => $renderContent,
));
