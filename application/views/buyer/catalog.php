<?php
defined('BASEPATH') OR exit('No direct script access allowed');
?><!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>TiketSync — Katalog Event</title>
</head>
<body>
	<h1>TiketSync</h1>
	<p>Pilih event aktif untuk memesan tiket.</p>
	<?php if (empty($events)): ?>
		<p>Belum ada event aktif saat ini.</p>
	<?php else: ?>
		<ul>
			<?php foreach ($events as $ev): ?>
				<li>
					<h2>
						<a href="<?php echo htmlspecialchars(base_url('event/' . rawurlencode($ev['slug'])), ENT_QUOTES, 'UTF-8'); ?>">
							<?php echo htmlspecialchars($ev['title'], ENT_QUOTES, 'UTF-8'); ?>
						</a>
					</h2>
					<p><?php echo htmlspecialchars($ev['venue'], ENT_QUOTES, 'UTF-8'); ?> &middot; <?php echo htmlspecialchars($ev['event_date'], ENT_QUOTES, 'UTF-8'); ?></p>
					<?php if ( ! empty($ev['tiers'])): ?>
						<ul>
							<?php foreach ($ev['tiers'] as $tier): ?>
								<li>
									<?php echo htmlspecialchars($tier['name'], ENT_QUOTES, 'UTF-8'); ?>:
									Rp <?php echo number_format((int) $tier['price_idr'], 0, ',', '.'); ?>
									(Sisa <?php echo (int) $tier['available_quota']; ?>)
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</body>
</html>
