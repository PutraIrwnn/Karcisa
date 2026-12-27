<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => 'Karcisa: Pesan tiket acara dan konser',
	'ogTitle' => 'Karcisa: Tiket acara dan konser resmi',
	'ogDescription' => 'Pilih acara favoritmu, bayar otomatis, dan terima e-tiket PDF resmi dengan QR anti-duplikat langsung di WhatsApp atau Email.',
	'ogImage' => base_url('assets/img/og-karcisa.jpg'),
	'ogImageWidth' => 1200,
	'ogImageHeight' => 630,
	'ogUrl' => base_url(),
	'activeNav' => 'catalog',
	'scripts' => array('assets/js/catalog.js'),
	'renderContent' => function () use ($events, $myOrders): string {
		$holdMinutes = function_exists('tiketsync_config') ? (int) tiketsync_config('HOLD_TTL_MINUTES', 10) : 10;
		$savedOrders = is_array($myOrders ?? null) ? $myOrders : array();
		$primarySaved = null;
		foreach ($savedOrders as $so)
		{
			if (in_array((string) ($so['status'] ?? ''), array('PAID', 'HELD', 'PAID_PENDING_FULFILLMENT'), true))
			{
				$primarySaved = $so;
				break;
			}
		}
		if ($primarySaved === null && count($savedOrders) > 0)
		{
			$primarySaved = $savedOrders[0];
		}
		$totalEvents = count($events);
		$totalSeats = 0;
		$lineupEvents = array();

		foreach ($events as $ev)
		{
			$evTiers = (isset($ev['tiers']) && is_array($ev['tiers'])) ? $ev['tiers'] : array();
			$evMin = null;
			foreach ($evTiers as $t)
			{
				$p = (int) $t['price_idr'];
				$totalSeats += max(0, (int) $t['available_quota']);
				if ($evMin === null || $p < $evMin)
				{
					$evMin = $p;
				}
			}
			$lineupEvents[] = array(
				'event' => $ev,
				'min_price' => $evMin,
			);
		}
		$heroLineup = array_slice($lineupEvents, 0, 4);

		$heroImg = base_url('assets/img/hero-concert.jpg');
		ob_start();
		?>
		<section class="hero-stage hero-stage-live" aria-label="Sorotan acara Karcisa">
			<div class="hero-bg-layer" aria-hidden="true">
				<img class="hero-stage-media" src="<?php echo htmlspecialchars($heroImg, ENT_QUOTES, 'UTF-8'); ?>" alt="Suasana konser malam hari dengan lampu panggung dan penonton" fetchpriority="high" decoding="async">
				<div class="hero-beam hero-beam-1"></div>
				<div class="hero-beam hero-beam-2"></div>
				<div class="hero-stage-scrim"></div>
			</div>
			<div class="hero-stage-inner">
				<div class="hero-stage-copy">
					<h1 class="hero-stage-title">Pesan tiket <span class="word-flip" aria-hidden="true"><span class="word-flip-inner"><span>konser</span><span>seminar</span><span>festival</span><span>workshop</span></span></span><span class="sr-only">event dan konser</span> kampus dalam hitungan detik</h1>
					<p class="hero-stage-lead">Pilih acara favoritmu tanpa perlu daftar akun. Kuota tiket otomatis aman selama <?php echo $holdMinutes; ?> menit saat kamu membayar, lengkap dengan e-tiket kode QR unik siap di-scan di pintu masuk.</p>

					<div class="hero-search-wrap" id="hero-search-wrap">
						<form class="hero-search-bar" id="catalog-search-form" action="#jadwal-acara" method="get" role="search">
							<label class="sr-only" for="catalog-search">Cari acara, konser, atau lokasi</label>
							<span class="hero-search-icon"><?php echo ts_icon('search', 18); ?></span>
							<input id="catalog-search" class="hero-search-input" type="search" placeholder="Cari acara, musik, atau lokasi..." autocomplete="off" aria-autocomplete="list" aria-controls="catalog-search-dropdown" aria-expanded="false">
							<button type="button" id="catalog-search-clear" class="hero-search-clear" aria-label="Hapus pencarian" hidden>&times;</button>
							<button type="submit" class="btn btn-primary hero-search-btn">Cari acara</button>
						</form>
						<div id="catalog-search-dropdown" class="search-dropdown" role="listbox" aria-label="Hasil pencarian acara" hidden></div>
					</div>
				</div>

				<?php if ( ! empty($heroLineup)): ?>
					<div class="hero-lineup" id="hero-lineup" aria-label="Jadwal acara terdekat">
						<div class="hero-lineup-head">
							<span>Jadwal aktif kampus</span>
							<span class="hero-lineup-count tabular"><?php echo $totalEvents; ?> acara</span>
						</div>
						<div class="hero-lineup-list">
							<?php foreach ($heroLineup as $lIdx => $lItem): ?>
								<?php
								$evRow = $lItem['event'];
								$lUrl = base_url('event/' . rawurlencode((string) $evRow['slug']));
								$lDate = ts_event_date_parts((string) $evRow['event_date']);
								$lMin = $lItem['min_price'];
								?>
								<a class="hero-lineup-card<?php echo $lIdx === 0 ? ' is-active' : ''; ?>" href="<?php echo htmlspecialchars($lUrl, ENT_QUOTES, 'UTF-8'); ?>">
									<div class="hero-lineup-date">
										<span class="hero-lineup-day"><?php echo htmlspecialchars($lDate['day'], ENT_QUOTES, 'UTF-8'); ?></span>
										<span class="hero-lineup-month"><?php echo htmlspecialchars($lDate['month'], ENT_QUOTES, 'UTF-8'); ?></span>
									</div>
									<div class="hero-lineup-body">
										<span class="hero-lineup-title"><?php echo htmlspecialchars((string) $evRow['title'], ENT_QUOTES, 'UTF-8'); ?></span>
										<span class="hero-lineup-sub">
											<?php echo htmlspecialchars((string) $evRow['venue'], ENT_QUOTES, 'UTF-8'); ?>
											<?php if ( ! empty($evRow['organizer_name'])): ?>
												&middot; <?php echo htmlspecialchars((string) $evRow['organizer_name'], ENT_QUOTES, 'UTF-8'); ?>
											<?php endif; ?>
										</span>
									</div>
									<?php if ($lMin !== null): ?>
										<span class="hero-lineup-price tabular"><?php echo htmlspecialchars(ts_format_idr($lMin), ENT_QUOTES, 'UTF-8'); ?></span>
									<?php endif; ?>
								</a>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
			</div>
		</section>

		<?php if ( ! empty($lineupEvents)): ?>
			<div class="marquee-shell" aria-label="Jadwal acara berjalan">
				<div class="marquee-track">
					<?php for ($copy = 0; $copy < 2; $copy++): ?>
						<div class="marquee-group"<?php echo $copy === 1 ? ' aria-hidden="true"' : ''; ?>>
							<?php foreach ($lineupEvents as $mItem): ?>
								<?php
								$mEv = $mItem['event'];
								$mUrl = base_url('event/' . rawurlencode((string) $mEv['slug']));
								$mDate = ts_event_date_parts((string) $mEv['event_date']);
								?>
								<a class="marquee-item" href="<?php echo htmlspecialchars($mUrl, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $copy === 1 ? ' tabindex="-1"' : ''; ?>>
									<span><?php echo htmlspecialchars(strtoupper((string) $mEv['title']), ENT_QUOTES, 'UTF-8'); ?></span>
									<span class="marquee-meta"><?php echo htmlspecialchars($mDate['day'] . ' ' . $mDate['month'] . ' · ' . strtoupper((string) $mEv['venue']), ENT_QUOTES, 'UTF-8'); ?></span>
								</a>
								<span class="marquee-sep" aria-hidden="true"></span>
							<?php endforeach; ?>
						</div>
					<?php endfor; ?>
				</div>
			</div>
		<?php endif; ?>

		<section id="jadwal-acara" class="catalog-section" aria-labelledby="catalog-heading">
			<?php if ($primarySaved !== null): ?>
				<?php
				$savedCode = (string) ($primarySaved['order_code'] ?? '');
				$savedStatus = (string) ($primarySaved['status'] ?? '');
				$savedIsPaid = ($savedStatus === 'PAID');
				$savedUrl = base_url('order/' . rawurlencode($savedCode));
				?>
				<div class="my-ticket-banner" role="region" aria-label="Tiket aktif di perangkat ini">
					<div class="my-ticket-banner-copy">
						<span class="status-label <?php echo $savedIsPaid ? 'status-valid' : 'status-pending'; ?>">
							<?php echo ts_icon($savedIsPaid ? 'check' : 'clock', 16); ?>
							<span><?php echo $savedIsPaid ? 'Tiket aktif' : 'Pesanan tersimpan'; ?></span>
						</span>
						<div>
							<strong class="my-ticket-banner-title"><?php echo htmlspecialchars((string) ($primarySaved['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong>
							<span class="my-ticket-banner-sub">
								<?php echo htmlspecialchars((string) ($primarySaved['tier_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> &middot; <?php echo (int) ($primarySaved['qty'] ?? 1); ?> tiket &middot; <span class="mono"><?php echo htmlspecialchars($savedCode, ENT_QUOTES, 'UTF-8'); ?></span>
							</span>
						</div>
					</div>
					<div class="my-ticket-banner-actions">
						<a class="btn btn-primary" href="<?php echo htmlspecialchars($savedUrl, ENT_QUOTES, 'UTF-8'); ?>">
							<?php echo ts_icon('qr', 16); ?>
							<span><?php echo $savedIsPaid ? 'Buka E-Ticket QR' : 'Lihat status pesanan'; ?></span>
						</a>
						<a class="btn btn-secondary" href="<?php echo htmlspecialchars(base_url('tiket-saya'), ENT_QUOTES, 'UTF-8'); ?>">Semua tiket saya</a>
					</div>
				</div>
			<?php endif; ?>

			<div class="catalog-head">
				<div>
					<h2 id="catalog-heading" class="catalog-title">Jelajahi acara tersedia</h2>
					<p class="catalog-lead">Semua harga transparan tanpa biaya tersembunyi. Sisa kuota diperbarui otomatis dari pesanan aktif.</p>
				</div>
				<?php if ($totalEvents > 0): ?>
					<div class="catalog-summary-chip tabular">
						<?php echo ts_icon('ticket', 16); ?>
						<span id="catalog-visible-count"><?php echo $totalEvents; ?> acara tersedia &middot; <?php echo number_format($totalSeats, 0, ',', '.'); ?> kursi</span>
					</div>
				<?php endif; ?>
			</div>

			<?php if ( ! empty($events)): ?>
				<div class="filter-bar" role="group" aria-label="Filter kategori acara">
					<button type="button" class="filter-chip is-active" data-filter-category="all" aria-pressed="true">Semua acara</button>
					<button type="button" class="filter-chip" data-filter-category="konser" aria-pressed="false">Konser musik</button>
					<button type="button" class="filter-chip" data-filter-category="seminar" aria-pressed="false">Seminar dan tech</button>
					<button type="button" class="filter-chip" data-filter-category="seni" aria-pressed="false">Seni dan indie</button>
					<button type="button" class="filter-chip" data-filter-category="workshop" aria-pressed="false">Workshop</button>
				</div>

				<div id="catalog-search-feedback" class="search-feedback" role="status" aria-live="polite" hidden>
					<span id="catalog-search-feedback-text"></span>
					<button type="button" id="catalog-search-reset-inline" class="btn btn-secondary" style="min-height: 36px; padding-inline: 12px;">Reset pencarian</button>
				</div>
			<?php endif; ?>

			<?php if (empty($events)): ?>
				<div class="empty-state" role="status">
					<h3 class="section-title">Belum ada acara yang dibuka</h3>
					<p>Saat ini tidak ada jadwal acara berstatus aktif. Periksa kembali nanti atau hubungi panitia expo.</p>
				</div>
			<?php else: ?>
				<ul class="event-grid">
					<?php foreach ($events as $ev): ?>
						<?php
						$tiers = (isset($ev['tiers']) && is_array($ev['tiers'])) ? $ev['tiers'] : array();
						$minPrice = null;
						$totalAvailable = 0;
						$totalCapacity = 0;
						$tierNames = array();
						foreach ($tiers as $t)
						{
							$p = (int) $t['price_idr'];
							$avail = max(0, (int) $t['available_quota']);
							$cap = max($avail, (int) ($t['total_quota'] ?? $avail));
							$totalAvailable += $avail;
							$totalCapacity += $cap;
							$tierNames[] = (string) $t['name'];
							if ($minPrice === null || $p < $minPrice)
							{
								$minPrice = $p;
							}
						}
						$ratio = $totalCapacity > 0 ? ($totalAvailable / $totalCapacity) : 0;
						if ($totalAvailable <= 0)
						{
							$availLabel = 'Habis';
							$availClass = 'poster-status-soldout';
						}
						elseif ($ratio <= 0.25)
						{
							$availLabel = 'Terbatas';
							$availClass = 'poster-status-low';
						}
						else
						{
							$availLabel = 'Tersedia';
							$availClass = 'poster-status-open';
						}
						$eventUrl = base_url('event/' . rawurlencode((string) $ev['slug']));
						$posterUrl = ts_event_image_url($ev);
						$dateParts = ts_event_date_parts((string) $ev['event_date']);
						$category = ts_event_category($ev);
						$searchBlob = trim(implode(' ', array(
							(string) $ev['title'],
							(string) $ev['venue'],
							(string) ($ev['organizer_name'] ?? ''),
							(string) ($ev['description'] ?? ''),
							$category['label'],
							implode(' ', $tierNames),
						)));
						?>
						<li
							class="event-card"
							data-category="<?php echo htmlspecialchars($category['key'], ENT_QUOTES, 'UTF-8'); ?>"
							data-category-label="<?php echo htmlspecialchars($category['label'], ENT_QUOTES, 'UTF-8'); ?>"
							data-title="<?php echo htmlspecialchars((string) $ev['title'], ENT_QUOTES, 'UTF-8'); ?>"
							data-venue="<?php echo htmlspecialchars((string) $ev['venue'], ENT_QUOTES, 'UTF-8'); ?>"
							data-date="<?php echo htmlspecialchars($dateParts['day'] . ' ' . $dateParts['month'] . ' ' . $dateParts['year'], ENT_QUOTES, 'UTF-8'); ?>"
							data-price="<?php echo htmlspecialchars($minPrice !== null ? ts_format_idr($minPrice) : '', ENT_QUOTES, 'UTF-8'); ?>"
							data-img="<?php echo htmlspecialchars($posterUrl, ENT_QUOTES, 'UTF-8'); ?>"
							data-url="<?php echo htmlspecialchars($eventUrl, ENT_QUOTES, 'UTF-8'); ?>"
							data-search="<?php echo htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8'); ?>"
						>
							<a class="event-poster-wrap" href="<?php echo htmlspecialchars($eventUrl, ENT_QUOTES, 'UTF-8'); ?>" tabindex="-1" aria-hidden="true">
								<img class="event-poster-img" src="<?php echo htmlspecialchars($posterUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" loading="lazy" decoding="async">
								<span class="event-poster-scrim"></span>
								<span class="poster-date-badge">
									<span class="poster-date-day"><?php echo htmlspecialchars($dateParts['day'], ENT_QUOTES, 'UTF-8'); ?></span>
									<span class="poster-date-month"><?php echo htmlspecialchars($dateParts['month'], ENT_QUOTES, 'UTF-8'); ?></span>
								</span>
								<span class="poster-cat-badge"><?php echo htmlspecialchars($category['label'], ENT_QUOTES, 'UTF-8'); ?></span>
								<span class="poster-status-badge <?php echo $availClass; ?>"><?php echo htmlspecialchars($availLabel, ENT_QUOTES, 'UTF-8'); ?></span>
							</a>

							<div class="event-card-top">
								<h3 class="event-card-title">
									<a href="<?php echo htmlspecialchars($eventUrl, ENT_QUOTES, 'UTF-8'); ?>">
										<?php echo htmlspecialchars((string) $ev['title'], ENT_QUOTES, 'UTF-8'); ?>
									</a>
								</h3>
								<ul class="meta-list">
									<li class="meta-item">
										<?php echo ts_icon('calendar', 16); ?>
										<span><?php echo htmlspecialchars(ts_format_datetime_id((string) $ev['event_date']), ENT_QUOTES, 'UTF-8'); ?></span>
									</li>
									<li class="meta-item">
										<?php echo ts_icon('pin', 16); ?>
										<span><?php echo htmlspecialchars((string) $ev['venue'], ENT_QUOTES, 'UTF-8'); ?></span>
									</li>
									<?php if ( ! empty($ev['organizer_name'])): ?>
										<li class="meta-item">
											<?php echo ts_icon('shield', 16); ?>
											<span>Diselenggarakan oleh <?php echo htmlspecialchars((string) $ev['organizer_name'], ENT_QUOTES, 'UTF-8'); ?> (terverifikasi)</span>
										</li>
									<?php endif; ?>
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
											<?php
											$avail = max(0, (int) $tier['available_quota']);
											$cap = max($avail, (int) ($tier['total_quota'] ?? $avail));
											$pct = $cap > 0 ? round(($avail / $cap) * 100) : 0;
											$barState = $avail <= 0 ? 'is-empty' : ($pct <= 25 ? 'is-low' : 'is-open');
											?>
											<li class="tier-summary-row">
												<div class="tier-summary-main">
													<span class="tier-summary-name"><?php echo htmlspecialchars((string) $tier['name'], ENT_QUOTES, 'UTF-8'); ?></span>
													<span class="tier-summary-right">
														<span class="tier-summary-price"><?php echo htmlspecialchars(ts_format_idr((int) $tier['price_idr']), ENT_QUOTES, 'UTF-8'); ?></span>
														<span class="tier-summary-quota<?php echo $avail <= 0 ? ' is-soldout' : ($pct <= 25 ? ' is-low' : ''); ?>"><?php echo $avail > 0 ? ('Sisa ' . $avail) : 'Habis'; ?></span>
													</span>
												</div>
												<div class="quota-track" aria-hidden="true">
													<span class="quota-fill <?php echo $barState; ?>" style="width: <?php echo (int) $pct; ?>%;"></span>
												</div>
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
										<span><?php echo $totalAvailable > 0 ? 'Pilih tiket' : 'Lihat detail'; ?></span>
										<?php echo ts_icon('arrow-right', 16); ?>
									</a>
								</div>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>

				<div id="catalog-filter-empty" class="empty-state" role="status" hidden style="margin-top: var(--space-5);">
					<h3 class="section-title">Acara tidak ditemukan</h3>
					<p>Tidak ada acara yang cocok dengan pencarian atau kategori yang dipilih.</p>
					<button id="catalog-filter-reset" type="button" class="btn btn-secondary" style="margin-top: var(--space-3);">Tampilkan semua acara</button>
				</div>
			<?php endif; ?>
		</section>

		<section id="cara-pesan" class="flow-band flow-band-live" aria-labelledby="flow-heading">
			<div class="flow-marquee" aria-hidden="true">
				<div class="flow-marquee-track">
					<span class="flow-marquee-text">PESAN · BAYAR · QR UNIK · CHECK-IN · TANPA ANTRE ·</span>
					<span class="flow-marquee-text">PESAN · BAYAR · QR UNIK · CHECK-IN · TANPA ANTRE ·</span>
					<span class="flow-marquee-text">PESAN · BAYAR · QR UNIK · CHECK-IN · TANPA ANTRE ·</span>
					<span class="flow-marquee-text">PESAN · BAYAR · QR UNIK · CHECK-IN · TANPA ANTRE ·</span>
				</div>
			</div>
			<div class="flow-band-head">
				<div>
					<h2 id="flow-heading" class="flow-band-title">Cara pesan tiket di Karcisa</h2>
					<p class="flow-band-lead">Empat langkah praktis dari memilih kursi sampai masuk lokasi acara.</p>
				</div>
			</div>

			<ol class="flow-steps">
				<li class="flow-step">
					<span class="flow-step-icon"><?php echo ts_icon('lock', 18); ?></span>
					<div class="flow-step-copy">
						<h3 class="flow-step-title">1. Pilih acara dan kuota</h3>
						<p class="flow-step-desc">Pilih kategori tiket dan isi data singkat tanpa perlu buat akun. Kuota aman selama <?php echo $holdMinutes; ?> menit.</p>
					</div>
				</li>
				<li class="flow-step">
					<span class="flow-step-icon"><?php echo ts_icon('credit-card', 18); ?></span>
					<div class="flow-step-copy">
						<h3 class="flow-step-title">2. Selesaikan pembayaran</h3>
						<p class="flow-step-desc">Bayar dengan QRIS, Virtual Account, atau E-Wallet. Konfirmasi tercatat otomatis tanpa upload bukti.</p>
					</div>
				</li>
				<li class="flow-step">
					<span class="flow-step-icon"><?php echo ts_icon('qr', 18); ?></span>
					<div class="flow-step-copy">
						<h3 class="flow-step-title">3. Terima e-tiket QR unik</h3>
						<p class="flow-step-desc">Setiap tiket langsung terbit dengan kode QR unik di layar untuk ditunjukkan saat datang ke acara.</p>
					</div>
				</li>
				<li class="flow-step">
					<span class="flow-step-icon"><?php echo ts_icon('shield', 18); ?></span>
					<div class="flow-step-copy">
						<h3 class="flow-step-title">4. Pindai di pintu masuk</h3>
						<p class="flow-step-desc">Petugas memindai kode QR di gate dalam hitungan detik. Satu tiket hanya berlaku untuk satu kali masuk.</p>
					</div>
				</li>
			</ol>
		</section>
		<div id="catalog-toast" class="karcisa-toast" role="alert" aria-live="assertive"></div>
		<?php
		return (string) ob_get_clean();
	},
));
