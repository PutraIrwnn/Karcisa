<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?><!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Pemindai Gate — TiketSync</title>
</head>
<body>
	<h1>Pemindai Gate TiketSync</h1>
	<p>Petugas: <?php echo htmlspecialchars((string) ($staff['full_name'] ?? $staff['username'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
	<form method="post" action="<?php echo htmlspecialchars(base_url('gate/api/v1/checkin'), ENT_QUOTES, 'UTF-8'); ?>">
		<input type="hidden" name="<?php echo htmlspecialchars($csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
		<label for="event_ref">Acara</label>
		<select id="event_ref" name="event_ref" required>
			<?php foreach ($events as $event): ?>
				<option value="<?php echo htmlspecialchars((string) $event['slug'], ENT_QUOTES, 'UTF-8'); ?>">
					<?php echo htmlspecialchars((string) $event['title'], ENT_QUOTES, 'UTF-8'); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<label for="qr_token">Kode QR</label>
		<input id="qr_token" name="qr_token" type="text" required placeholder="TS1....">
		<button type="submit">Verifikasi tiket</button>
	</form>
</body>
</html>
