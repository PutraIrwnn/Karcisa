<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => 'TiketSync: Katalog acara aktif',
	'activeNav' => 'catalog',
	'renderContent' => function () use ($events): string {
		$holdMinutes = function_exists('tiketsync_config') ? (int) tiketsync_config('HOLD_TTL_MINUTES', 10) : 10;
		ob_start();
		?>
		<div class="page-head">
			<h1 class="page-title">Jadwal acara aktif</h1>
			<p class="page-lead">Pilih acara dan kategori tiket. Kuota yang Anda pesan ditahan selama <?php echo $holdMinutes; ?> menit selama proses pembayaran.</p>
		</div>

		<?php if (empty($events)): ?>
			<div class="empty-state" role="status">
				<h2 class="section-title">Belum ada acara yang dibuka</h2>
				<p>Saat ini tidak ada jadwal acara berstatus aktif. Periksa kembali nanti atau hubungi panitia expo.</p>
			</div>
		<?php else: ?>
			<ul class="event-grid">
				<?php foreach ($events as $ev): ?>
					<?php
					$tiers = (isset($ev['tiers']) && is_array($ev['tiers'])) ? $ev['tiers'] : array();
					$minPrice = null;
					$totalAvailable = 0;
					foreach ($tiers as $t)
					{
						$p = (int) $t['price_idr'];
						$avail = max(0, (int) $t['available_quota']);
						$totalAvailable += $avail;
						if ($minPrice === null || $p < $minPrice)
						{
							$minPrice = $p;
						}
					}
					$eventUrl = base_url('event/' . rawurlencode((string) $ev['slug']));
					?>
					<li class="event-card">
						<div class="event-card-top">
							<h2 class="event-card-title">
								<a href="<?php echo htmlspecialchars($eventUrl, ENT_QUOTES, 'UTF-8'); ?>">
									<?php echo htmlspecialchars((string) $ev['title'], ENT_QUOTES, 'UTF-8'); ?>
								</a>
							</h2>
							<ul class="meta-list">
								<li class="meta-item">
									<?php echo ts_icon('calendar', 16); ?>
									<span><?php echo htmlspecialchars(ts_format_datetime_id((string) $ev['event_date']), ENT_QUOTES, 'UTF-8'); ?></span>
								</li>
								<li class="meta-item">
									<?php echo ts_icon('pin', 16); ?>
									<span><?php echo htmlspecialchars((string) $ev['venue'], ENT_QUOTES, 'UTF-8'); ?></span>
								</li>
							</ul>
							<?php if ( ! empty($ev['description'])): ?>
								<p class="event-card-desc"><?php echo htmlspecialchars((string) $ev['description'], ENT_QUOTES, 'UTF-8'); ?></p>
							<?php endif; ?>
						</div>

						<div class="ticket-tear" aria-hidden="true"></div>

						<div class="event-card-body">
							<?php if ( ! empty($tiers)): ?>
								<ul class="tier-summary-list" aria-label="Kategori tiket">
									<?php foreach ($tiers as $tier): ?>
										<?php $avail = max(0, (int) $tier['available_quota']); ?>
										<li class="tier-summary-row">
											<span class="tier-summary-name"><?php echo htmlspecialchars((string) $tier['name'], ENT_QUOTES, 'UTF-8'); ?></span>
											<span class="tier-summary-right">
												<span class="tier-summary-price"><?php echo htmlspecialchars(ts_format_idr((int) $tier['price_idr']), ENT_QUOTES, 'UTF-8'); ?></span>
												<span class="tier-summary-quota"><?php echo $avail > 0 ? ('Sisa ' . $avail) : 'Habis'; ?></span>
											</span>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>

							<div class="event-card-foot">
								<div>
									<?php if ($minPrice !== null): ?>
										<span class="starting-price-label">Mulai dari</span>
										<span class="starting-price-val"><?php echo htmlspecialchars(ts_format_idr($minPrice), ENT_QUOTES, 'UTF-8'); ?></span>
									<?php endif; ?>
								</div>
								<a class="btn btn-primary" href="<?php echo htmlspecialchars($eventUrl, ENT_QUOTES, 'UTF-8'); ?>">
									<?php echo $totalAvailable > 0 ? 'Pilih tiket' : 'Lihat detail'; ?>
								</a>
							</div>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	},
));
