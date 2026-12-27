<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$eventPosterOg = base_url('assets/img/og-karcisa.jpg');
if (function_exists('ts_event_image_url'))
{
	$eventPosterOg = ts_event_image_url($event);
}
else
{
	$slugOg = strtolower((string) ($event['slug'] ?? ''));
	$themeOg = strtolower((string) ($event['banner_theme'] ?? ''));
	if (strpos($slugOg, 'workshop') !== false || strpos($themeOg, 'emerald') !== false)
	{
		$eventPosterOg = base_url('assets/img/event-workshop-api.jpg');
	}
	elseif (strpos($slugOg, 'indie') !== false || strpos($themeOg, 'amber') !== false)
	{
		$eventPosterOg = base_url('assets/img/event-indie-fest.jpg');
	}
	elseif (strpos($slugOg, 'soundwave') !== false || strpos($themeOg, 'cobalt') !== false)
	{
		$eventPosterOg = base_url('assets/img/event-soundwave.jpg');
	}
	elseif (strpos($slugOg, 'tech') !== false || strpos($slugOg, 'summit') !== false || strpos($themeOg, 'slate') !== false)
	{
		$eventPosterOg = base_url('assets/img/event-tech-summit.jpg');
	}
}
$eventPosterW = 1040;
$eventPosterH = (strpos($eventPosterOg, 'event-workshop-api.jpg') !== false) ? 650 : 585;
$eventDescOg = 'Pesan tiket ' . (string) $event['title'] . ' di ' . (string) $event['venue'] . '. E-tiket PDF resmi dengan QR anti-duplikat.';

$this->load->view('layouts/stage_pass', array(
	'pageTitle' => (string) $event['title'] . ': Karcisa',
	'ogTitle' => (string) $event['title'] . ' | Karcisa',
	'ogDescription' => $eventDescOg,
	'ogImage' => $eventPosterOg,
	'ogImageWidth' => $eventPosterW,
	'ogImageHeight' => $eventPosterH,
	'ogImageAlt' => 'Poster acara ' . (string) $event['title'],
	'ogUrl' => base_url('event/' . rawurlencode((string) $event['slug'])),
	'activeNav' => '',
	'scripts' => array('assets/js/checkout.js'),
	'renderContent' => function () use ($event, $csrf_name, $csrf_hash, $error): string {
		$tiers = (isset($event['tiers']) && is_array($event['tiers'])) ? $event['tiers'] : array();
		$selectedTier = null;
		foreach ($tiers as $t)
		{
			if ((int) $t['available_quota'] > 0)
			{
				$selectedTier = $t;
				break;
			}
		}
		$hasAvailable = ($selectedTier !== null);
		$initialPrice = $hasAvailable ? (int) $selectedTier['price_idr'] : 0;
		$initialTierName = $hasAvailable ? (string) $selectedTier['name'] : 'Habis';
		$holdMinutes = function_exists('tiketsync_config') ? (int) tiketsync_config('HOLD_TTL_MINUTES', 10) : 10;
		$posterUrl = ts_event_image_url($event);
		$dateParts = ts_event_date_parts((string) $event['event_date']);
		$channels = array(
			'QRIS' => 'QRIS',
			'VA_BCA' => 'VA BCA',
			'VA_MANDIRI' => 'VA Mandiri',
			'EWALLET' => 'E-Wallet',
		);
		ob_start();
		?>
		<a class="back-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>">
			<?php echo ts_icon('arrow-left', 16); ?>
			<span>Kembali ke katalog</span>
		</a>

		<header class="event-hero-banner">
			<img class="event-hero-banner-img" src="<?php echo htmlspecialchars($posterUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="">
			<div class="event-hero-banner-scrim" aria-hidden="true"></div>
			<div class="event-hero-banner-inner">
				<div class="poster-date-badge event-hero-date">
					<span class="poster-date-day"><?php echo htmlspecialchars($dateParts['day'], ENT_QUOTES, 'UTF-8'); ?></span>
					<span class="poster-date-month"><?php echo htmlspecialchars($dateParts['month'], ENT_QUOTES, 'UTF-8'); ?></span>
				</div>
				<div class="event-hero-copy">
					<h1 class="event-hero-title"><?php echo htmlspecialchars((string) $event['title'], ENT_QUOTES, 'UTF-8'); ?></h1>
					<ul class="event-hero-meta">
						<li class="meta-item">
							<?php echo ts_icon('calendar', 16); ?>
							<span><?php echo htmlspecialchars(ts_format_datetime_id((string) $event['event_date']), ENT_QUOTES, 'UTF-8'); ?></span>
						</li>
						<li class="meta-item">
							<?php echo ts_icon('pin', 16); ?>
							<span><?php echo htmlspecialchars((string) $event['venue'], ENT_QUOTES, 'UTF-8'); ?></span>
						</li>
						<?php if ( ! empty($event['organizer_name'])): ?>
							<li class="meta-item">
								<?php echo ts_icon('shield', 16); ?>
								<span>Diselenggarakan oleh <?php echo htmlspecialchars((string) $event['organizer_name'], ENT_QUOTES, 'UTF-8'); ?> (terverifikasi)</span>
							</li>
						<?php endif; ?>
					</ul>
					<?php if ( ! empty($event['description'])): ?>
						<p class="event-hero-desc"><?php echo htmlspecialchars((string) $event['description'], ENT_QUOTES, 'UTF-8'); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</header>

		<?php if ( ! empty($error)): ?>
			<div class="alert alert-error" role="alert">
				<?php echo ts_icon('alert', 18); ?>
				<span><?php echo htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8'); ?></span>
			</div>
		<?php endif; ?>

		<?php if ( ! $hasAvailable): ?>
			<div class="alert alert-neutral" role="status">
				<?php echo ts_icon('alert', 18); ?>
				<span>Semua kategori tiket untuk acara ini telah habis. Anda dapat kembali ke katalog untuk melihat acara lain.</span>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo htmlspecialchars(base_url('checkout'), ENT_QUOTES, 'UTF-8'); ?>" data-checkout-form>
			<input type="hidden" name="<?php echo htmlspecialchars((string) $csrf_name, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string) $csrf_hash, ENT_QUOTES, 'UTF-8'); ?>">
			<input type="hidden" name="event_id" value="<?php echo (int) $event['id']; ?>">

			<div class="split-grid">
				<div class="stack">
					<section class="panel">
						<fieldset class="form-fieldset">
							<legend class="form-legend">Pilih kategori tiket</legend>
							<div class="tier-options">
								<?php foreach ($tiers as $tier): ?>
									<?php
									$avail = max(0, (int) $tier['available_quota']);
									$isDisabled = ($avail <= 0);
									$isChecked = ($hasAvailable && (int) $selectedTier['id'] === (int) $tier['id']);
									?>
									<label class="tier-option<?php echo $isDisabled ? ' is-disabled' : ''; ?><?php echo $isChecked ? ' is-selected' : ''; ?>">
										<input
											type="radio"
											name="tier_id"
											value="<?php echo (int) $tier['id']; ?>"
											data-price="<?php echo (int) $tier['price_idr']; ?>"
											data-available="<?php echo $avail; ?>"
											data-tier-name="<?php echo htmlspecialchars((string) $tier['name'], ENT_QUOTES, 'UTF-8'); ?>"
											<?php echo $isChecked ? 'checked' : ''; ?>
											<?php echo $isDisabled ? 'disabled' : ''; ?>
										>
										<span class="tier-option-body">
											<span class="tier-option-name"><?php echo htmlspecialchars((string) $tier['name'], ENT_QUOTES, 'UTF-8'); ?></span>
											<span class="tier-option-meta">
												<span class="tier-option-price"><?php echo htmlspecialchars(ts_format_idr((int) $tier['price_idr']), ENT_QUOTES, 'UTF-8'); ?></span>
												<span class="tier-option-quota"><?php echo $isDisabled ? 'Habis' : ('Sisa ' . $avail); ?></span>
											</span>
										</span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>

						<hr class="divider-line" style="margin-block: var(--space-5);">

						<div class="field">
							<label class="field-label" for="qty">Jumlah tiket</label>
							<div class="qty-row">
								<div class="qty-stepper" role="group" aria-label="Pengatur jumlah tiket">
									<button type="button" class="qty-btn" data-qty-step="-1" aria-label="Kurangi jumlah tiket">-</button>
									<input id="qty" class="qty-input" type="number" name="qty" min="1" max="4" value="1" inputmode="numeric" required<?php echo $hasAvailable ? '' : ' disabled'; ?>>
									<button type="button" class="qty-btn" data-qty-step="1" aria-label="Tambah jumlah tiket">+</button>
								</div>
								<span class="qty-limit-note">Maks. 4 tiket per pesanan</span>
							</div>
						</div>
					</section>

					<section class="panel">
						<div class="section-header-row">
							<h2 class="section-title">Data pembeli</h2>
							<button type="button" class="btn btn-quiet" data-sample-fill>Isi data contoh</button>
						</div>

						<div class="stack-sm">
							<div class="field">
								<label class="field-label" for="buyer_name">Nama lengkap</label>
								<input id="buyer_name" class="input" type="text" name="buyer_name" maxlength="120" autocomplete="name" placeholder="Nama lengkap sesuai identitas" required<?php echo $hasAvailable ? '' : ' disabled'; ?>>
							</div>
							<div class="field">
								<label class="field-label" for="buyer_email">Email</label>
								<input id="buyer_email" class="input" type="email" name="buyer_email" maxlength="160" autocomplete="email" data-email-suggest autocapitalize="none" autocorrect="off" spellcheck="false" inputmode="email" placeholder="nama@gmail.com" required<?php echo $hasAvailable ? '' : ' disabled'; ?>>
							</div>
							<div class="field">
								<label class="field-label" for="buyer_phone">Nomor WhatsApp <span class="field-optional" data-wa-required-label>(opsional)</span></label>
								<input id="buyer_phone" class="input" type="tel" name="buyer_phone" maxlength="32" autocomplete="tel" placeholder="08xxxxxxxxxx"<?php echo $hasAvailable ? '' : ' disabled'; ?>>
							</div>

							<fieldset class="form-fieldset" style="margin-top: var(--space-2);">
								<legend class="form-legend">Kirim e-tiket lewat</legend>
								<div class="delivery-grid">
									<label class="delivery-option is-selected">
										<input type="radio" name="delivery_channel" value="EMAIL" checked required<?php echo $hasAvailable ? '' : ' disabled'; ?>>
										<span class="delivery-option-body">
											<strong>Email</strong>
											<span>E-tiket dan QR dikirim ke alamat email Anda.</span>
										</span>
									</label>
									<label class="delivery-option">
										<input type="radio" name="delivery_channel" value="WHATSAPP" required<?php echo $hasAvailable ? '' : ' disabled'; ?>>
										<span class="delivery-option-body">
											<strong>WhatsApp</strong>
											<span>Notifikasi dan tautan e-tiket dikirim ke nomor WA Anda.</span>
										</span>
									</label>
								</div>
								<p class="field-hint" style="margin: var(--space-2) 0 0;">Wajib pilih salah satu. Tiket juga otomatis tersimpan di web pada menu Tiket saya.</p>
							</fieldset>
							<p class="field-hint" data-sample-note aria-live="polite" style="margin: 0;"></p>
						</div>

						<hr class="divider-line" style="margin-block: var(--space-5);">

						<fieldset class="form-fieldset">
							<legend class="form-legend">Metode pembayaran awal</legend>
							<div class="channel-radio-grid">
								<?php $chIdx = 0; foreach ($channels as $chCode => $chLabel): ?>
									<label class="channel-radio<?php echo $chIdx === 0 ? ' is-selected' : ''; ?>">
										<input type="radio" name="channel" value="<?php echo htmlspecialchars($chCode, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $chIdx === 0 ? ' checked' : ''; ?>>
										<span><?php echo htmlspecialchars($chLabel, ENT_QUOTES, 'UTF-8'); ?></span>
									</label>
								<?php $chIdx++; endforeach; ?>
							</div>
						</fieldset>
					</section>
				</div>

				<aside class="panel sticky-summary" aria-label="Ringkasan pesanan">
					<h2 class="section-title">Ringkasan pesanan</h2>
					<dl class="summary-rows">
						<div class="summary-row">
							<dt>Acara</dt>
							<dd><?php echo htmlspecialchars((string) $event['title'], ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
						<div class="summary-row">
							<dt>Kategori</dt>
							<dd data-summary-tier><?php echo htmlspecialchars($initialTierName, ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
						<div class="summary-row">
							<dt>Harga satuan</dt>
							<dd class="tabular" data-summary-unit><?php echo htmlspecialchars(ts_format_idr($initialPrice), ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
						<div class="summary-row">
							<dt>Jumlah</dt>
							<dd class="tabular" data-summary-qty>1 tiket</dd>
						</div>
						<div class="summary-row summary-total">
							<dt>Total bayar</dt>
							<dd data-summary-total><?php echo htmlspecialchars(ts_format_idr($initialPrice), ENT_QUOTES, 'UTF-8'); ?></dd>
						</div>
					</dl>
					<p class="field-hint" style="margin: var(--space-2) 0 0;">Harga tiket sudah termasuk komponen biaya layanan dan pajak hiburan simulasi.</p>

					<div class="stack-sm" style="margin-top: var(--space-5);">
						<button type="submit" class="btn btn-primary btn-block"<?php echo $hasAvailable ? '' : ' disabled'; ?>>Pesan dan tahan kuota</button>
						<p class="hold-note">
							<?php echo ts_icon('clock', 16); ?>
							<span>Kuota ditahan selama <?php echo $holdMinutes; ?> menit setelah Anda menekan tombol di atas. Bila waktu habis, kuota kembali ke stok acara.</span>
						</p>
					</div>
				</aside>
			</div>
		</form>
		<?php
		return (string) ob_get_clean();
	},
));
