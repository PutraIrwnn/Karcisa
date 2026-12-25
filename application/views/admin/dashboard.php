<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$core = is_array($coreSummary ?? null) ? $coreSummary : array();
$gate = is_array($gateSummary ?? null) ? $gateSummary : array();
$ticketList = is_array($tickets ?? null) ? $tickets : array();
$ordersList = is_array($recentOrders ?? null) ? $recentOrders : array();
$conflicts = is_array($conflictOrders ?? null) ? $conflictOrders : array();
$errors = is_array($apiErrors ?? null) ? $apiErrors : array();
$okMsg = (string) ($flashSuccess ?? '');
$errMsg = (string) ($flashError ?? '');
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$heldQuota = (int) ($core['held_quota'] ?? 0);
$soldQuota = (int) ($core['sold_quota'] ?? 0);
$totalQuota = (int) ($core['total_quota'] ?? 0);
$revenueIdr = (int) ($core['gross_revenue_idr'] ?? 0);
$lateConflicts = (int) ($core['orders_late_conflict'] ?? count($conflicts));
$pendingFulfill = (int) ($core['orders_pending_fulfillment'] ?? 0);
$checkedInCount = (int) ($gate['checked_in_tickets'] ?? 0);
$issuedCount = (int) ($gate['issued_tickets'] ?? 0);
$outboxFailed = (int) ($gate['outbox_failed'] ?? 0);

$renderContent = function () use (
	$heldQuota, $soldQuota, $totalQuota, $revenueIdr, $lateConflicts, $pendingFulfill,
	$checkedInCount, $issuedCount, $outboxFailed, $ticketList, $ordersList, $conflicts,
	$errors, $okMsg, $errMsg, $csrfTokenName, $csrfTokenHash
) {
	ob_start();
	?>
	<div class="mc-page-head">
		<div>
			<h1 class="page-title">Dasbor operasional</h1>
			<p class="page-lead">Ringkasan kuota Core, transaksi pesanan, serta status tiket dari layanan Gate melalui API internal bertanda tangan.</p>
		</div>
		<div class="mc-head-actions">
			<a class="btn btn-primary" href="<?php echo htmlspecialchars(base_url('admin/events'), ENT_QUOTES, 'UTF-8'); ?>">
				<?php echo ts_icon('plus', 16); ?>
				<span>Kelola acara</span>
			</a>
			<a class="btn btn-secondary" href="<?php echo htmlspecialchars(base_url('admin/mailbox'), ENT_QUOTES, 'UTF-8'); ?>">
				<?php echo ts_icon('mail', 16); ?>
				<span>Buka kotak masuk</span>
			</a>
		</div>
	</div>

	<?php if ($okMsg !== ''): ?>
		<div class="alert alert-valid" role="status">
			<?php echo ts_icon('check', 18); ?>
			<span><?php echo htmlspecialchars($okMsg, ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
	<?php endif; ?>

	<?php if ($errMsg !== ''): ?>
		<div class="alert alert-error" role="alert">
			<?php echo ts_icon('alert', 18); ?>
			<span><?php echo htmlspecialchars($errMsg, ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
	<?php endif; ?>

	<?php if (count($errors) > 0): ?>
		<div class="alert alert-error" role="alert">
			<?php echo ts_icon('alert', 18); ?>
			<span><?php echo htmlspecialchars(implode(' ', $errors), ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
	<?php endif; ?>

	<?php if ($lateConflicts > 0 || count($conflicts) > 0): ?>
		<section class="alert alert-error" aria-label="Peringatan konflik pembayaran terlambat">
			<?php echo ts_icon('alert', 18); ?>
			<div class="stack-sm">
				<strong>Perhatian: <?php echo (int) max($lateConflicts, count($conflicts)); ?> pesanan berstatus PAID_LATE_CONFLICT</strong>
				<span>Pembayaran diterima setelah kuota ditahan habis dan kursi sudah terisi. Tinjau untuk proses pengembalian dana manual.</span>
				<?php if (count($conflicts) > 0): ?>
					<div class="mc-table-wrap">
						<table class="mc-table">
							<thead>
								<tr>
									<th>Pesanan</th>
									<th>Acara</th>
									<th>Pembeli</th>
									<th>Total</th>
									<th>Dibayar</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ($conflicts as $co): ?>
									<tr>
										<td class="mc-cell-mono"><?php echo htmlspecialchars((string) $co['order_code'], ENT_QUOTES, 'UTF-8'); ?></td>
										<td><?php echo htmlspecialchars((string) $co['event_title'], ENT_QUOTES, 'UTF-8'); ?></td>
										<td><?php echo htmlspecialchars((string) $co['buyer_name'], ENT_QUOTES, 'UTF-8'); ?></td>
										<td class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) $co['total_amount_idr']), ENT_QUOTES, 'UTF-8'); ?></td>
										<td class="mc-cell-mono"><?php echo htmlspecialchars((string) ($co['paid_at'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</section>
	<?php endif; ?>

	<?php if ($pendingFulfill > 0 || $outboxFailed > 0): ?>
		<div class="alert alert-pending" role="status">
			<?php echo ts_icon('clock', 18); ?>
			<span>
				<?php if ($pendingFulfill > 0): ?>
					<?php echo (int) $pendingFulfill; ?> pesanan menunggu penerbitan tiket (PAID_PENDING_FULFILLMENT).
				<?php endif; ?>
				<?php if ($outboxFailed > 0): ?>
					<?php echo (int) $outboxFailed; ?> pesan outbox berstatus FAILED. Periksa kotak masuk.
				<?php endif; ?>
			</span>
		</div>
	<?php endif; ?>

	<section class="mc-kpi-grid" aria-label="Ringkasan metrik operasional">
		<div class="mc-kpi">
			<span class="mc-kpi-label">Kuota ditahan</span>
			<span class="mc-kpi-value"><?php echo $heldQuota; ?></span>
			<span class="mc-kpi-sub">Dari <?php echo $totalQuota; ?> kursi total</span>
		</div>
		<div class="mc-kpi mc-kpi-valid">
			<span class="mc-kpi-label">Tiket terjual</span>
			<span class="mc-kpi-value"><?php echo $soldQuota; ?></span>
			<span class="mc-kpi-sub">Pendapatan <?php echo htmlspecialchars(ts_format_idr($revenueIdr), ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
		<div class="mc-kpi">
			<span class="mc-kpi-label">Check-in gate</span>
			<span class="mc-kpi-value"><?php echo $checkedInCount; ?></span>
			<span class="mc-kpi-sub">Dari <?php echo $issuedCount; ?> tiket terbit</span>
		</div>
		<div class="mc-kpi <?php echo $lateConflicts > 0 ? 'mc-kpi-danger' : ''; ?>">
			<span class="mc-kpi-label">PAID_LATE_CONFLICT</span>
			<span class="mc-kpi-value"><?php echo $lateConflicts; ?></span>
			<span class="mc-kpi-sub"><?php echo $lateConflicts > 0 ? 'Perlu tinjauan pengembalian dana' : 'Tidak ada konflik aktif'; ?></span>
		</div>
	</section>

	<section aria-labelledby="heading-tickets">
		<h2 id="heading-tickets" class="section-title">Daftar tiket terbit (Layanan Gate)</h2>
		<?php if (count($ticketList) === 0): ?>
			<div class="empty-state">
				<strong>Belum ada tiket terbit</strong>
				<p>Tiket akan muncul setelah pesanan dibayar melalui SyncPay dan diterbitkan oleh layanan Gate.</p>
			</div>
		<?php else: ?>
			<div class="mc-table-wrap">
				<table class="mc-table">
					<thead>
						<tr>
							<th>ID tiket</th>
							<th>Pesanan</th>
							<th>Acara dan kategori</th>
							<th>Pemegang</th>
							<th>Status</th>
							<th>Waktu check-in</th>
							<th>Tindakan</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($ticketList as $t): ?>
							<?php
							$tid = (string) ($t['ticket_public_id'] ?? '');
							$tStatus = (string) ($t['status'] ?? '');
							$badgeCls = ($tStatus === 'CHECKED_IN')
								? 'status-valid'
								: (($tStatus === 'VOIDED') ? 'status-invalid' : 'status-neutral');
							?>
							<tr>
								<td class="mc-cell-mono" title="<?php echo htmlspecialchars($tid, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(substr($tid, 0, 12) . '...', ENT_QUOTES, 'UTF-8'); ?></td>
								<td class="mc-cell-mono"><?php echo htmlspecialchars((string) ($t['order_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
								<td class="mc-cell-wrap">
									<div><?php echo htmlspecialchars((string) ($t['event_title_snapshot'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
									<div class="field-hint"><?php echo htmlspecialchars((string) ($t['tier_name_snapshot'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> · #<?php echo (int) ($t['ticket_index'] ?? 1); ?></div>
								</td>
								<td><?php echo htmlspecialchars((string) ($t['holder_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
								<td><span class="status-label <?php echo $badgeCls; ?>"><?php echo htmlspecialchars($tStatus, ENT_QUOTES, 'UTF-8'); ?></span></td>
								<td class="mc-cell-mono"><?php echo htmlspecialchars((string) ($t['checked_in_at'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
								<td>
									<?php if ($tStatus === 'ISSUED'): ?>
										<form class="mc-inline-form" method="post" action="<?php echo htmlspecialchars(base_url('admin/tickets/' . rawurlencode($tid) . '/void'), ENT_QUOTES, 'UTF-8'); ?>">
											<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
											<button class="btn btn-danger-outline mc-btn-sm" type="submit">Void tiket</button>
										</form>
									<?php else: ?>
										<span class="field-hint">Terkunci</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>

	<section class="mc-section-gap" aria-labelledby="heading-orders">
		<h2 id="heading-orders" class="section-title">Pesanan terbaru (Layanan Core)</h2>
		<?php if (count($ordersList) === 0): ?>
			<div class="empty-state">
				<strong>Belum ada pesanan masuk</strong>
				<p>Pesanan dari katalog pembeli akan tercatat di sini secara langsung.</p>
			</div>
		<?php else: ?>
			<div class="mc-table-wrap">
				<table class="mc-table">
					<thead>
						<tr>
							<th>Kode pesanan</th>
							<th>Acara dan kategori</th>
							<th>Pembeli</th>
							<th>Jumlah</th>
							<th>Total</th>
							<th>Status</th>
							<th>Dibuat</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($ordersList as $ord): ?>
							<?php
							$oStatus = (string) ($ord['status'] ?? '');
							$oCls = ($oStatus === 'PAID')
								? 'status-valid'
								: (in_array($oStatus, array('HELD', 'PAID_PENDING_FULFILLMENT'), true)
									? 'status-pending'
									: (in_array($oStatus, array('PAID_LATE_CONFLICT', 'CANCELLED'), true) ? 'status-invalid' : 'status-neutral'));
							?>
							<tr>
								<td class="mc-cell-mono"><?php echo htmlspecialchars((string) $ord['order_code'], ENT_QUOTES, 'UTF-8'); ?></td>
								<td class="mc-cell-wrap">
									<div><?php echo htmlspecialchars((string) $ord['event_title'], ENT_QUOTES, 'UTF-8'); ?></div>
									<div class="field-hint"><?php echo htmlspecialchars((string) $ord['tier_name'], ENT_QUOTES, 'UTF-8'); ?></div>
								</td>
								<td><?php echo htmlspecialchars((string) $ord['buyer_name'], ENT_QUOTES, 'UTF-8'); ?></td>
								<td class="tabular"><?php echo (int) $ord['qty']; ?></td>
								<td class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) $ord['total_amount_idr']), ENT_QUOTES, 'UTF-8'); ?></td>
								<td><span class="status-label <?php echo $oCls; ?>"><?php echo htmlspecialchars($oStatus, ENT_QUOTES, 'UTF-8'); ?></span></td>
								<td class="mc-cell-mono"><?php echo htmlspecialchars((string) $ord['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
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
	'pageTitle' => 'Dasbor Admin · TiketSync Mission Control',
	'activeNav' => 'admin',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'renderContent' => $renderContent,
));
