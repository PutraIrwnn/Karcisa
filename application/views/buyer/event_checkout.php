<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?><!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?> — TiketSync</title>
</head>
<body>
	<p><a href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>">Kembali ke katalog</a></p>
	<h1><?php echo htmlspecialchars($event['title'], ENT_QUOTES, 'UTF-8'); ?></h1>
	<p><?php echo htmlspecialchars($event['venue'], ENT_QUOTES, 'UTF-8'); ?> &middot; <?php echo htmlspecialchars($event['event_date'], ENT_QUOTES, 'UTF-8'); ?></p>
	<p><?php echo htmlspecialchars($event['description'], ENT_QUOTES, 'UTF-8'); ?></p>

	<?php if ( ! empty($error)): ?>
		<p role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
	<?php endif; ?>

	<form method="post" action="<?php echo htmlspecialchars(base_url('checkout'), ENT_QUOTES, 'UTF-8'); ?>">
		<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
		<input type="hidden" name="event_id" value="<?php echo (int) $event['id']; ?>">

		<fieldset>
			<legend>Pilih tier tiket</legend>
			<?php foreach ($event['tiers'] as $idx => $tier): ?>
				<label>
					<input type="radio" name="tier_id" value="<?php echo (int) $tier['id']; ?>" <?php echo $idx === 0 ? 'checked' : ''; ?>>
					<?php echo htmlspecialchars($tier['name'], ENT_QUOTES, 'UTF-8'); ?>
					— Rp <?php echo number_format((int) $tier['price_idr'], 0, ',', '.'); ?>
					(Sisa <?php echo (int) $tier['available_quota']; ?>)
				</label><br>
			<?php endforeach; ?>
		</fieldset>

		<p>
			<label for="qty">Jumlah tiket (maks. 4)</label><br>
			<input id="qty" type="number" name="qty" min="1" max="4" value="1" required>
		</p>
		<p>
			<label for="buyer_name">Nama lengkap</label><br>
			<input id="buyer_name" type="text" name="buyer_name" maxlength="120" required>
		</p>
		<p>
			<label for="buyer_email">Email</label><br>
			<input id="buyer_email" type="email" name="buyer_email" maxlength="160" required>
		</p>
		<p>
			<label for="buyer_phone">Nomor WhatsApp (opsional)</label><br>
			<input id="buyer_phone" type="text" name="buyer_phone" maxlength="32">
		</p>
		<button type="submit">Pesan dan tahan kuota</button>
	</form>
</body>
</html>
