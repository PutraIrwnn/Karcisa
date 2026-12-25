<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$msgList = is_array($messages ?? null) ? $messages : array();
$errText = (string) ($apiError ?? '');
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$renderContent = function () use ($msgList, $errText, $csrfTokenName, $csrfTokenHash) {
	ob_start();
	?>
	<div class="mc-page-head">
		<div>
			<h1 class="page-title">Kotak masuk dan outbox</h1>
			<p class="page-lead">Pratinjau e-tiket SVG yang dirakit ulang dari metadata outbox dan tanda tangan segar layanan Gate.</p>
		</div>
		<div class="mc-head-actions">
			<form class="mc-inline-form" method="post" action="<?php echo htmlspecialchars(base_url('gate/outbox/dispatch'), ENT_QUOTES, 'UTF-8'); ?>">
				<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
				<input type="hidden" name="limit" value="10">
				<button class="btn btn-primary" type="submit">
					<?php echo ts_icon('refresh', 16); ?>
					<span>Kirim ulang outbox</span>
				</button>
			</form>
		</div>
	</div>

	<?php if ($errText !== ''): ?>
		<div class="alert alert-error" role="alert">
			<?php echo ts_icon('alert', 18); ?>
			<span><?php echo htmlspecialchars($errText, ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
	<?php endif; ?>

	<?php if (count($msgList) === 0): ?>
		<div class="empty-state">
			<strong>Belum ada pesan outbox</strong>
			<p>Pesan kotak masuk, SMTP, dan WhatsApp akan muncul setelah pesanan lunas dan tiket diterbitkan.</p>
		</div>
	<?php else: ?>
		<div class="mc-mail-list">
			<?php foreach ($msgList as $msg): ?>
				<?php
				$status = (string) ($msg['status'] ?? 'PENDING');
				$statusCls = ($status === 'SENT')
					? 'status-valid'
					: (in_array($status, array('PENDING', 'RETRYING'), true) ? 'status-pending' : 'status-invalid');
				$previews = is_array($msg['qr_previews'] ?? null) ? $msg['qr_previews'] : array();
				$meta = is_array($msg['meta'] ?? null) ? $msg['meta'] : array();
				?>
				<article class="mc-mail-card">
					<div class="mc-mail-head">
						<div>
							<h2 class="section-title" style="margin-bottom:4px"><?php echo htmlspecialchars((string) ($msg['subject'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></h2>
							<div class="field-hint">
								<span class="proto-tag proto-outbox"><?php echo htmlspecialchars((string) ($msg['channel'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
								· Pesanan <span class="mono"><?php echo htmlspecialchars((string) ($msg['order_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
							</div>
						</div>
						<span class="status-label <?php echo $statusCls; ?>"><?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?></span>
					</div>

					<dl class="mc-mail-meta">
						<div>
							<dt>Penerima</dt>
							<dd><?php echo htmlspecialchars((string) ($msg['recipient'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
						<div>
							<dt>Percobaan</dt>
							<dd class="tabular"><?php echo (int) ($msg['attempts'] ?? 0); ?> / <?php echo (int) ($msg['max_attempts'] ?? 3); ?></dd>
						</div>
						<div>
							<dt>Terkirim</dt>
							<dd class="mono"><?php echo htmlspecialchars((string) ($msg['sent_at'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
						<div>
							<dt>Korelasi</dt>
							<dd class="mono"><?php echo htmlspecialchars((string) ($msg['correlation_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
					</dl>

					<?php if ( ! empty($msg['last_error'])): ?>
						<div class="alert alert-error" style="margin-bottom:0">
							<?php echo ts_icon('alert', 16); ?>
							<span><?php echo htmlspecialchars((string) $msg['last_error'], ENT_QUOTES, 'UTF-8'); ?></span>
						</div>
					<?php endif; ?>

					<?php if (count($previews) > 0): ?>
						<div class="mc-mail-qr-grid">
							<?php foreach ($previews as $pv): ?>
								<div class="mc-mail-qr-item">
									<div class="qr-frame"><?php echo $pv['svg']; ?></div>
									<div style="font-size:var(--text-xs)">
										<strong><?php echo htmlspecialchars((string) ($pv['event_title'] !== '' ? $pv['event_title'] : ($meta['event_title'] ?? 'E-Tiket')), ENT_QUOTES, 'UTF-8'); ?></strong>
										<div class="field-hint"><?php echo htmlspecialchars((string) ($pv['tier_name'] !== '' ? $pv['tier_name'] : ($meta['tier_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?> · #<?php echo (int) ($pv['ticket_index'] ?? 0); ?></div>
										<div class="field-hint mono"><?php echo htmlspecialchars(substr((string) $pv['ticket_public_id'], 0, 12) . '...', ENT_QUOTES, 'UTF-8'); ?></div>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</article>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Kotak Masuk Outbox · TiketSync Mission Control',
	'activeNav' => 'mailbox',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'renderContent' => $renderContent,
));
