<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?><!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Konsol SyncPay — TiketSync</title>
</head>
<body>
	<h1>Konsol Sandbox SyncPay</h1>

	<h2>Daftar tagihan</h2>
	<table border="1" cellpadding="6" cellspacing="0">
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
			<?php foreach ($charges as $ch): ?>
				<tr>
					<td><code><?php echo htmlspecialchars((string) $ch['charge_id'], ENT_QUOTES, 'UTF-8'); ?></code></td>
					<td><?php echo htmlspecialchars((string) $ch['external_order_code'], ENT_QUOTES, 'UTF-8'); ?></td>
					<td>Rp <?php echo number_format((int) $ch['amount_idr'], 0, ',', '.'); ?></td>
					<td><?php echo htmlspecialchars((string) $ch['channel'], ENT_QUOTES, 'UTF-8'); ?></td>
					<td><?php echo htmlspecialchars((string) $ch['status'], ENT_QUOTES, 'UTF-8'); ?></td>
					<td>
						<?php if ($ch['status'] !== 'PENDING'): ?>
							<form method="post" action="<?php echo htmlspecialchars(base_url('syncpay/console/resend/' . rawurlencode((string) $ch['charge_id'])), ENT_QUOTES, 'UTF-8'); ?>" style="display:inline">
								<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
								<button type="submit">Kirim ulang webhook</button>
							</form>
						<?php endif; ?>
						<form method="post" action="<?php echo htmlspecialchars(base_url('syncpay/console/tamper/' . rawurlencode((string) $ch['charge_id'])), ENT_QUOTES, 'UTF-8'); ?>" style="display:inline">
							<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
							<button type="submit">Uji tanda tangan rusak</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<h2>Riwayat pengiriman webhook</h2>
	<table border="1" cellpadding="6" cellspacing="0">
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
			<?php foreach ($deliveries as $dl): ?>
				<tr>
					<td><?php echo (int) $dl['id']; ?></td>
					<td><code><?php echo htmlspecialchars((string) $dl['charge_id'], ENT_QUOTES, 'UTF-8'); ?></code></td>
					<td><?php echo htmlspecialchars((string) $dl['event_type'], ENT_QUOTES, 'UTF-8'); ?></td>
					<td><code><?php echo htmlspecialchars((string) $dl['idempotency_key'], ENT_QUOTES, 'UTF-8'); ?></code></td>
					<td><?php echo $dl['http_status'] !== null ? (int) $dl['http_status'] : '-'; ?></td>
					<td><?php echo ! empty($dl['is_tampered_test']) ? 'Ya' : 'Tidak'; ?></td>
					<td><?php echo (int) $dl['attempt_number']; ?></td>
					<td><?php echo (int) $dl['latency_ms']; ?> ms</td>
					<td><?php echo htmlspecialchars((string) ($dl['response_snippet'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</body>
</html>
