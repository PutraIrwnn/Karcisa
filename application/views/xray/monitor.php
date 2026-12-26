<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$metrics = is_array($kpi ?? null) ? $kpi : array();
$heldVal = (int) ($metrics['held_quota'] ?? 0);
$soldVal = (int) ($metrics['sold_quota'] ?? 0);
$checkedInVal = (int) ($metrics['checked_in_tickets'] ?? 0);
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$renderContent = function () use ($heldVal, $soldVal, $checkedInVal) {
	ob_start();
	?>
	<div id="xray-root" data-stream-url="<?php echo htmlspecialchars(base_url('api/xray/stream'), ENT_QUOTES, 'UTF-8'); ?>">
		<div class="role-context-bar">
			<div class="role-context-copy">
				<span class="role-pill role-pill-eai">Panel Teknis Internal</span>
				<span>Halaman pemantauan integrasi antarlayanan (Core, SyncPay, Gate) untuk tim teknis dan sesi demo Expo. Terpisah dari area pemesanan pengunjung.</span>
			</div>
			<div class="role-context-actions">
				<a class="btn btn-secondary mc-btn-sm" href="<?php echo htmlspecialchars(base_url('panel'), ENT_QUOTES, 'UTF-8'); ?>">
					<?php echo ts_icon('shield', 16); ?>
					<span>Masuk staf</span>
				</a>
			</div>
		</div>

		<div class="mc-page-head">
			<div>
				<h1 class="page-title">Monitor EAI langsung</h1>
				<p class="page-lead">Aliran telemetri antarlayanan Karcisa (TiketSync) yang disamarkan dari data pribadi dan token rahasia. Halaman ini bersifat baca saja.</p>
			</div>
			<div class="mc-head-actions">
				<span class="mc-xray-status" aria-live="polite">
					<?php echo ts_icon('activity', 16); ?>
					<span id="xray-status-text">Memuat...</span>
				</span>
				<button class="btn btn-secondary" id="btn-xray-pause" type="button" aria-pressed="false">
					<?php echo ts_icon('pause', 16); ?>
					<span data-pause-label>Jeda pantau</span>
				</button>
			</div>
		</div>

		<div id="xray-error" class="alert alert-error" role="alert" hidden></div>

		<section class="mc-kpi-grid" aria-label="Indikator kuota dan pemindaian">
			<div class="mc-kpi">
				<span class="mc-kpi-label">Kuota ditahan</span>
				<span class="mc-kpi-value" id="kpi-held"><?php echo $heldVal; ?></span>
				<span class="mc-kpi-sub">Status HELD</span>
			</div>
			<div class="mc-kpi mc-kpi-valid">
				<span class="mc-kpi-label">Tiket terjual</span>
				<span class="mc-kpi-value" id="kpi-sold"><?php echo $soldVal; ?></span>
				<span class="mc-kpi-sub">Status PAID</span>
			</div>
			<div class="mc-kpi">
				<span class="mc-kpi-label">Check-in gate</span>
				<span class="mc-kpi-value" id="kpi-checkin"><?php echo $checkedInVal; ?></span>
				<span class="mc-kpi-sub">Single-use QR</span>
			</div>
			<div class="mc-kpi">
				<span class="mc-kpi-label">Hop teramati</span>
				<span class="mc-kpi-value" id="kpi-events">0</span>
				<span class="mc-kpi-sub">Interval 2 detik</span>
			</div>
		</section>

		<section class="mc-xray-diagram" aria-label="Diagram alir tiga layanan EAI">
			<svg class="eai-pipe-svg" viewBox="0 0 920 220" role="img" aria-label="Arsitektur integrasi Core, SyncPay, Gate, dan Outbox">
				<!-- Connecting paths (animated pulses follow these exact IDs) -->
				<path id="pipe-core-syncpay" class="mc-pipe-line" d="M 210 72 L 350 72" stroke="#06B6D4" stroke-width="3" fill="none" stroke-opacity="0.85"/>
				<path id="pipe-syncpay-core" class="mc-pipe-line" d="M 350 108 L 210 108" stroke="#F59E0B" stroke-width="3" stroke-dasharray="7 5" fill="none" stroke-opacity="0.9"/>
				<path id="pipe-core-gate" class="mc-pipe-line" d="M 210 148 Q 390 198 570 120" stroke="#06B6D4" stroke-width="3" fill="none" stroke-opacity="0.85"/>
				<path id="pipe-gate-outbox" class="mc-pipe-line" d="M 730 78 L 780 78" stroke="#8B5CF6" stroke-width="3" stroke-dasharray="6 4" fill="none" stroke-opacity="0.9"/>
				<path id="pipe-gate-scan" class="mc-pipe-line" d="M 650 146 L 650 182" stroke="#10B981" stroke-width="3" fill="none" stroke-opacity="0.9"/>

				<!-- Path labels -->
				<text x="280" y="62" text-anchor="middle" fill="#67E8F9" font-size="11" font-family="ui-monospace, Consolas, monospace">REST HMAC</text>
				<text x="280" y="128" text-anchor="middle" fill="#FCD34D" font-size="11" font-family="ui-monospace, Consolas, monospace">WEBHOOK</text>
				<text x="390" y="182" text-anchor="middle" fill="#67E8F9" font-size="11" font-family="ui-monospace, Consolas, monospace">REST /issue dan /void</text>
				<text x="755" y="66" text-anchor="middle" fill="#C4B5FD" font-size="10" font-family="ui-monospace, Consolas, monospace">OUTBOX</text>
				<text x="708" y="170" text-anchor="middle" fill="#6EE7B7" font-size="10" font-family="ui-monospace, Consolas, monospace">SCAN TS1</text>

				<!-- Service 1: Core -->
				<g class="mc-pipe-node" id="node-core">
					<rect x="20" y="42" width="190" height="118" rx="10" fill="#1A2233" stroke="#06B6D4" stroke-width="2"/>
					<text x="115" y="76" text-anchor="middle" fill="#F8FAFC" font-size="15" font-weight="700" font-family="system-ui, sans-serif">Core &amp; Inventory</text>
					<text x="115" y="98" text-anchor="middle" fill="#94A3B8" font-size="12" font-family="ui-monospace, Consolas, monospace">core_*</text>
					<text x="115" y="122" text-anchor="middle" fill="#94A3B8" font-size="11" font-family="system-ui, sans-serif">Kuota hold dan katalog</text>
					<text x="115" y="140" text-anchor="middle" fill="#94A3B8" font-size="11" font-family="system-ui, sans-serif">Penerima webhook</text>
				</g>

				<!-- Service 2: SyncPay -->
				<g class="mc-pipe-node" id="node-syncpay">
					<rect x="350" y="42" width="180" height="104" rx="10" fill="#1A2233" stroke="#F59E0B" stroke-width="2"/>
					<text x="440" y="76" text-anchor="middle" fill="#F8FAFC" font-size="15" font-weight="700" font-family="system-ui, sans-serif">SyncPay Sandbox</text>
					<text x="440" y="98" text-anchor="middle" fill="#94A3B8" font-size="12" font-family="ui-monospace, Consolas, monospace">syncpay_*</text>
					<text x="440" y="122" text-anchor="middle" fill="#94A3B8" font-size="11" font-family="system-ui, sans-serif">QRIS, VA, E-Wallet</text>
				</g>

				<!-- Service 3: Gate -->
				<g class="mc-pipe-node" id="node-gate">
					<rect x="570" y="42" width="160" height="104" rx="10" fill="#1A2233" stroke="#8B5CF6" stroke-width="2"/>
					<text x="650" y="76" text-anchor="middle" fill="#F8FAFC" font-size="15" font-weight="700" font-family="system-ui, sans-serif">Gate &amp; QR Hub</text>
					<text x="650" y="98" text-anchor="middle" fill="#94A3B8" font-size="12" font-family="ui-monospace, Consolas, monospace">gate_*</text>
					<text x="650" y="122" text-anchor="middle" fill="#94A3B8" font-size="11" font-family="system-ui, sans-serif">Tanda tangan TS1</text>
				</g>

				<!-- Outbox target -->
				<g class="mc-pipe-node" id="node-outbox">
					<rect x="780" y="42" width="120" height="76" rx="10" fill="#1A2233" stroke="#8B5CF6" stroke-width="1.5"/>
					<text x="840" y="72" text-anchor="middle" fill="#F8FAFC" font-size="13" font-weight="700" font-family="system-ui, sans-serif">Notifikasi</text>
					<text x="840" y="94" text-anchor="middle" fill="#94A3B8" font-size="11" font-family="system-ui, sans-serif">Mailbox, SMTP, WA</text>
				</g>

				<!-- Gate scanner target -->
				<rect x="575" y="182" width="150" height="30" rx="6" fill="#064E3B" stroke="#10B981" stroke-width="1.5"/>
				<text x="650" y="201" text-anchor="middle" fill="#ECFDF5" font-size="11" font-weight="600" font-family="system-ui, sans-serif">Check-in Gate</text>

				<!-- Dynamic pulse layer -->
				<g id="xray-pulse-layer"></g>
			</svg>

			<div class="mc-pipe-legend" aria-label="Legenda protokol integrasi">
				<span class="mc-legend-item"><span class="mc-legend-swatch" style="background:#06B6D4"></span>REST internal HMAC</span>
				<span class="mc-legend-item"><span class="mc-legend-swatch" style="background:#F59E0B"></span>WEBHOOK pembayaran</span>
				<span class="mc-legend-item"><span class="mc-legend-swatch" style="background:#8B5CF6"></span>OUTBOX notifikasi</span>
				<span class="mc-legend-item"><span class="mc-legend-swatch" style="background:#10B981"></span>SCAN check-in gate</span>
			</div>
		</section>

		<section aria-labelledby="heading-trace">
			<h2 id="heading-trace" class="section-title">Jejak komunikasi antarlayanan</h2>
			<div class="mc-table-wrap">
				<table class="mc-table">
					<thead>
						<tr>
							<th>Waktu</th>
							<th>Korelasi</th>
							<th>Rute</th>
							<th>Protokol</th>
							<th>Endpoint</th>
							<th>HTTP</th>
							<th>HMAC</th>
							<th>Idempotensi</th>
							<th>Latensi</th>
							<th>Ringkasan</th>
						</tr>
					</thead>
					<tbody id="xray-log-body"></tbody>
				</table>
			</div>
			<p id="xray-empty-row" class="field-hint" style="margin-top:8px">Menunggu aliran komunikasi pertama dari transaksi atau pemindaian.</p>
		</section>
	</div>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Monitor EAI X-Ray · Karcisa Mission Control',
	'activeNav' => 'xray',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'scripts' => array('assets/js/xray.js'),
	'renderContent' => $renderContent,
));
