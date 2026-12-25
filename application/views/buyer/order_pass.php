<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?><!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Pesanan <?php echo htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8'); ?> — TiketSync</title>
</head>
<body>
	<h1>Pesanan <?php echo htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8'); ?></h1>
	<p>Event: <?php echo htmlspecialchars($order['event_title'], ENT_QUOTES, 'UTF-8'); ?></p>
	<p>Tier: <?php echo htmlspecialchars($order['tier_name'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int) $order['qty']; ?> tiket)</p>
	<p>Total: Rp <?php echo number_format((int) $order['total_amount_idr'], 0, ',', '.'); ?></p>
	<p>Status: <strong><?php echo htmlspecialchars($order['status'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
	<p>Tiket terbit: <?php echo (int) $order['issued_ticket_count']; ?></p>
	<p>Batas hold: <?php echo htmlspecialchars($order['hold_expires_at'], ENT_QUOTES, 'UTF-8'); ?></p>
	<p>Trace ID: <code><?php echo htmlspecialchars($order['correlation_id'], ENT_QUOTES, 'UTF-8'); ?></code></p>

	<form method="post" action="<?php echo htmlspecialchars(base_url('order/' . rawurlencode($order['order_code']) . '/reconcile'), ENT_QUOTES, 'UTF-8'); ?>">
		<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
		<button type="submit">Sinkronkan status pembayaran</button>
	</form>

	<?php if ( ! empty($tickets) && is_array($tickets)): ?>
		<section aria-label="Tiket QR terbit">
			<h2>Tiket Anda</h2>
			<?php foreach ($tickets as $ticket): ?>
				<article style="margin:16px 0;padding:16px;border:1px solid #d1d5db;background:#FFFFFF;max-width:320px;">
					<p><strong>Tiket #<?php echo (int) ($ticket['ticket_index'] ?? 1); ?></strong> — <?php echo htmlspecialchars((string) ($ticket['tier_name_snapshot'] ?? $order['tier_name']), ENT_QUOTES, 'UTF-8'); ?></p>
					<p>Status: <?php echo htmlspecialchars((string) ($ticket['status'] ?? 'ISSUED'), ENT_QUOTES, 'UTF-8'); ?></p>
					<?php if ( ! empty($ticket['qr_token'])): ?>
						<div style="background:#FFFFFF;padding:8px;display:inline-block;">
							<?php echo PureSvgQr::render((string) $ticket['qr_token'], 220, 4); ?>
						</div>
					<?php endif; ?>
				</article>
			<?php endforeach; ?>
		</section>
	<?php endif; ?>
</body>
</html>
