<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$eventList = is_array($events ?? null) ? $events : array();
$auditList = is_array($audits ?? null) ? $audits : array();
$staffName = (string) ($staff['full_name'] ?? $staff['username'] ?? '');
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$renderContent = function () use ($eventList, $auditList, $staffName, $csrfTokenName, $csrfTokenHash) {
	ob_start();
	?>
	<div class="mc-page-head">
		<div>
			<h1 class="page-title">Pemindai gate</h1>
			<p class="page-lead">Petugas aktif: <?php echo htmlspecialchars($staffName, ENT_QUOTES, 'UTF-8'); ?>. Verifikasi tanda tangan HMAC TS1 dan lakukan check-in tunggal secara atomik.</p>
		</div>
	</div>

	<section class="panel" style="margin-bottom: var(--space-5);" aria-label="Pilih acara aktif di gate">
		<div class="mc-form-row" style="align-items: end;">
			<div class="field">
				<label class="field-label" for="event_ref">Acara yang sedang dijaga (berlaku untuk kamera dan manual)</label>
				<select class="input" id="event_ref" name="event_ref" form="scan-form" required>
					<?php if (count($eventList) === 0): ?>
						<option value="">Tidak ada acara tersedia</option>
					<?php else: ?>
						<?php foreach ($eventList as $event): ?>
							<option value="<?php echo htmlspecialchars((string) $event['slug'], ENT_QUOTES, 'UTF-8'); ?>">
								<?php echo htmlspecialchars((string) $event['title'], ENT_QUOTES, 'UTF-8'); ?>
							</option>
						<?php endforeach; ?>
					<?php endif; ?>
				</select>
			</div>
			<p class="field-hint" style="margin: 0; align-self: center;">Pastikan acara yang dipilih sesuai dengan pintu masuk acara yang Anda jaga sebelum memindai.</p>
		</div>
	</section>

	<section id="scan-verdict" class="mc-verdict" role="status" aria-live="assertive">
		<h2 id="scan-verdict-title" class="mc-verdict-title">
			<?php echo ts_icon('qr', 24); ?>
			<span>Siap memindai tiket</span>
		</h2>
		<p id="scan-verdict-msg" class="mc-verdict-msg">Pilih acara aktif di atas, lalu arahkan kamera ke kode QR atau masukkan token melalui pemindai USB.</p>
		<div id="scan-verdict-detail" class="mc-verdict-detail"></div>
	</section>

	<div class="mc-scanner-grid">
		<section class="panel" aria-labelledby="heading-camera">
			<h2 id="heading-camera" class="section-title">Pemindai kamera</h2>
			<div id="qr-reader" class="mc-camera-stage">
				<div class="mc-camera-placeholder">
					<?php echo ts_icon('camera', 28); ?>
					<span>Area pemindaian kamera</span>
				</div>
			</div>
			<p id="camera-status" class="field-hint" role="status" aria-live="polite" style="margin:8px 0 0">Kamera nonaktif. Klik Aktifkan kamera atau gunakan input manual di samping.</p>
			<div class="mc-scanner-controls">
				<button class="btn btn-primary" id="btn-camera-start" type="button">
					<?php echo ts_icon('camera', 16); ?>
					<span>Aktifkan kamera</span>
				</button>
				<button class="btn btn-secondary" id="btn-camera-stop" type="button" disabled>
					<span>Hentikan kamera</span>
				</button>
				<button class="btn btn-secondary" id="btn-sound-toggle" type="button" aria-pressed="true">
					<?php echo ts_icon('volume', 16); ?>
					<span data-sound-label>Suara aktif</span>
				</button>
				<button class="btn btn-secondary" id="btn-mirror-toggle" type="button" aria-pressed="false">
					<?php echo ts_icon('refresh', 16); ?>
					<span data-mirror-label>Cermin kamera</span>
				</button>
			</div>
		</section>

		<section class="panel" aria-labelledby="heading-manual">
			<h2 id="heading-manual" class="section-title">Verifikasi manual dan USB</h2>
			<form id="scan-form" class="stack-sm" method="post" action="<?php echo htmlspecialchars(base_url('gate/api/v1/checkin'), ENT_QUOTES, 'UTF-8'); ?>" data-csrf-name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>">
				<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">

				<div class="field">
					<label class="field-label" for="qr_token">Kode QR tiket</label>
					<input class="input mono" id="qr_token" name="qr_token" type="text" required autocomplete="off" spellcheck="false" placeholder="TS1.xxxxxxxx.yyyyyyyy">
					<span class="field-hint">Selalu aktif sebagai cadangan localhost atau untuk pemindai barcode USB.</span>
				</div>

				<button class="btn btn-primary btn-block" id="scan-submit-btn" type="submit">
					<?php echo ts_icon('check', 16); ?>
					<span>Verifikasi tiket</span>
				</button>
			</form>
		</section>
	</div>

	<section class="mc-section-gap" aria-labelledby="heading-audits">
		<h2 id="heading-audits" class="section-title">Riwayat pemindaian terbaru</h2>
		<div class="mc-table-wrap">
			<table class="mc-table">
				<thead>
					<tr>
						<th>Waktu</th>
						<th>ID tiket</th>
						<th>Acara dipilih</th>
						<th>Hasil</th>
						<th>Pesan</th>
					</tr>
				</thead>
				<tbody id="scan-audit-body">
					<?php foreach ($auditList as $au): ?>
						<?php
						$verdict = (string) ($au['verdict'] ?? '');
						$vCls = ($verdict === 'VALID') ? 'status-valid' : 'status-invalid';
						$pid = (string) ($au['ticket_public_id'] ?? '');
						?>
						<tr>
							<td class="mc-cell-mono"><?php echo htmlspecialchars((string) ($au['scanned_at'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
							<td class="mc-cell-mono" title="<?php echo htmlspecialchars($pid, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $pid !== '' ? htmlspecialchars(substr($pid, 0, 12) . '...', ENT_QUOTES, 'UTF-8') : '-'; ?></td>
							<td><?php echo htmlspecialchars((string) ($au['event_ref_selected'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
							<td><span class="status-label <?php echo $vCls; ?>"><?php echo htmlspecialchars($verdict, ENT_QUOTES, 'UTF-8'); ?></span></td>
							<td class="mc-cell-wrap"><?php echo htmlspecialchars((string) ($au['message'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p id="scan-audit-empty" class="field-hint"<?php echo count($auditList) > 0 ? ' hidden' : ''; ?> style="margin-top:8px">Belum ada pemindaian yang tercatat.</p>
	</section>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Pemindai Gate · TiketSync Mission Control',
	'activeNav' => 'scanner',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'scripts' => array(
		'assets/js/vendor/html5-qrcode.min.js',
		'assets/js/scanner.js',
	),
	'renderContent' => $renderContent,
));
