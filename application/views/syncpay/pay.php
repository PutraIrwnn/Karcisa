<?php
defined('BASEPATH') OR exit('No direct script access allowed');
$channels = array(
	'QRIS' => 'QRIS',
	'VA_BCA' => 'VA BCA',
	'VA_MANDIRI' => 'VA Mandiri',
	'EWALLET' => 'E-Wallet',
);
$chargeUrl = base_url('syncpay/pay/' . rawurlencode((string) $charge['charge_id']) . '/confirm');
?><!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Pembayaran <?php echo htmlspecialchars((string) $charge['external_order_code'], ENT_QUOTES, 'UTF-8'); ?> — SyncPay</title>
</head>
<body>
	<h1>SyncPay Gateway (Sandbox)</h1>
	<p>Nomor pesanan: <strong><?php echo htmlspecialchars((string) $charge['external_order_code'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
	<p>Total tagihan: <strong>Rp <?php echo number_format((int) $charge['amount_idr'], 0, ',', '.'); ?></strong></p>
	<p>Status: <strong><?php echo htmlspecialchars((string) $charge['status'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
	<p>Batas waktu: <?php echo htmlspecialchars((string) $charge['expires_at'], ENT_QUOTES, 'UTF-8'); ?></p>

	<?php if ( ! empty($error)): ?>
		<p role="alert"><?php echo htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8'); ?></p>
	<?php endif; ?>

	<?php if ($charge['status'] === 'PENDING'): ?>
		<form method="post" action="<?php echo htmlspecialchars($chargeUrl, ENT_QUOTES, 'UTF-8'); ?>">
			<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
			<input type="hidden" name="action" value="switch_channel">
			<p>Metode pembayaran:</p>
			<?php foreach ($channels as $code => $label): ?>
				<button type="submit" name="channel" value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>">
					<?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?><?php echo ($charge['channel'] === $code) ? ' (Dipilih)' : ''; ?>
				</button>
			<?php endforeach; ?>
		</form>

		<?php if ( ! empty($charge['qris_payload'])): ?>
			<p>Payload QRIS (simulasi): <code><?php echo htmlspecialchars((string) $charge['qris_payload'], ENT_QUOTES, 'UTF-8'); ?></code></p>
		<?php endif; ?>
		<?php if ( ! empty($charge['va_number'])): ?>
			<p>Nomor VA / akun (simulasi): <code><?php echo htmlspecialchars((string) $charge['va_number'], ENT_QUOTES, 'UTF-8'); ?></code></p>
		<?php endif; ?>

		<form method="post" action="<?php echo htmlspecialchars($chargeUrl, ENT_QUOTES, 'UTF-8'); ?>">
			<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
			<input type="hidden" name="channel" value="<?php echo htmlspecialchars((string) $charge['channel'], ENT_QUOTES, 'UTF-8'); ?>">
			<button type="submit" name="outcome" value="PAID">Simulasikan bayar berhasil</button>
			<button type="submit" name="outcome" value="FAILED">Simulasikan gagal</button>
			<button type="submit" name="outcome" value="EXPIRED">Simulasikan kedaluwarsa</button>
		</form>
	<?php else: ?>
		<p>Tagihan sudah diproses dengan status <?php echo htmlspecialchars((string) $charge['status'], ENT_QUOTES, 'UTF-8'); ?>.</p>
		<p><a href="<?php echo htmlspecialchars((string) $charge['return_url'], ENT_QUOTES, 'UTF-8'); ?>">Kembali ke status pesanan</a></p>
	<?php endif; ?>
</body>
</html>
