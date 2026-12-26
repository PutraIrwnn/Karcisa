<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$eventList = is_array($events ?? null) ? $events : array();
$orgList = is_array($organizers ?? null) ? $organizers : array();
$staffInfo = is_array($staff ?? null) ? $staff : array();
$isOrganizerRole = (($staffInfo['role'] ?? '') === 'ORGANIZER');
$staffOrgName = (string) ($staffInfo['organizer_name'] ?? '');
$okMsg = (string) ($flashSuccess ?? '');
$errMsg = (string) ($flashError ?? '');
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$renderContent = function () use ($eventList, $orgList, $isOrganizerRole, $staffOrgName, $okMsg, $errMsg, $csrfTokenName, $csrfTokenHash) {
	ob_start();
	?>
	<div class="mc-page-head">
		<div>
			<h1 class="page-title">Kelola acara dan kategori</h1>
			<p class="page-lead">Tambah acara baru, atur status tayang, dan tambahkan kategori kuota tiket. Perubahan langsung terbaca oleh katalog pembeli dan pemindai Gate.</p>
		</div>
	</div>

	<?php if ($okMsg !== ''): ?>
		<div class="alert alert-valid" role="status">
			<?php echo ts_icon('check', 18); ?>
			<span><?php echo htmlspecialchars($okMsg, ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
	<?php endif; ?>

	<?php if ($errMsg !== ''): ?>
		<div class="alert alert-error" role="alert">
			<?php echo ts_icon('alert', 18); ?>
			<span><?php echo htmlspecialchars($errMsg, ENT_QUOTES, 'UTF-8'); ?></span>
		</div>
	<?php endif; ?>

	<div class="split-grid">
		<section class="stack" aria-labelledby="heading-event-list">
			<h2 id="heading-event-list" class="section-title">Daftar acara terdaftar</h2>

			<?php if (count($eventList) === 0): ?>
				<div class="empty-state">
					<strong>Belum ada acara</strong>
					<p>Gunakan formulir di samping untuk menambahkan acara pertama.</p>
				</div>
			<?php else: ?>
				<?php foreach ($eventList as $ev): ?>
					<?php
					$evId = (int) $ev['id'];
					$evStatus = (string) $ev['status'];
					$statusCls = ($evStatus === 'PUBLISHED')
						? 'status-valid'
						: (($evStatus === 'PENDING_REVIEW')
							? 'status-pending'
							: (in_array($evStatus, array('CLOSED', 'REJECTED'), true) ? 'status-invalid' : 'status-neutral'));
					$tiers = is_array($ev['tiers'] ?? null) ? $ev['tiers'] : array();
					$permitRef = (string) ($ev['permit_ref'] ?? '');
					$reviewNote = (string) ($ev['review_note'] ?? '');
					?>
					<article class="mc-event-card">
						<div class="mc-event-head">
							<div class="stack-sm">
								<div>
									<h3 class="ticket-event-title"><?php echo htmlspecialchars((string) $ev['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
									<div class="field-hint">
										<span class="mono"><?php echo htmlspecialchars((string) $ev['slug'], ENT_QUOTES, 'UTF-8'); ?></span>
										· <?php echo htmlspecialchars((string) $ev['venue'], ENT_QUOTES, 'UTF-8'); ?>
										· <?php echo htmlspecialchars(ts_format_datetime_id((string) $ev['event_date']), ENT_QUOTES, 'UTF-8'); ?>
									</div>
									<?php if ( ! empty($ev['organizer_name'])): ?>
										<div class="field-hint">Penyelenggara: <?php echo htmlspecialchars((string) $ev['organizer_name'], ENT_QUOTES, 'UTF-8'); ?></div>
									<?php endif; ?>
									<?php if ($permitRef !== ''): ?>
										<div class="field-hint">Nomor izin / referensi: <span class="mono"><?php echo htmlspecialchars($permitRef, ENT_QUOTES, 'UTF-8'); ?></span></div>
									<?php endif; ?>
									<?php if ($reviewNote !== ''): ?>
										<div class="field-hint">Catatan tinjauan: <?php echo htmlspecialchars($reviewNote, ENT_QUOTES, 'UTF-8'); ?></div>
									<?php endif; ?>
								</div>
								<span class="status-label <?php echo $statusCls; ?>" style="width:fit-content"><?php echo htmlspecialchars($evStatus, ENT_QUOTES, 'UTF-8'); ?></span>
							</div>

							<form class="mc-inline-form" method="post" action="<?php echo htmlspecialchars(base_url('admin/events/' . $evId . '/status'), ENT_QUOTES, 'UTF-8'); ?>" style="flex-wrap:wrap;justify-content:flex-end;">
								<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
								<label class="sr-only" for="status-<?php echo $evId; ?>">Status acara <?php echo htmlspecialchars((string) $ev['title'], ENT_QUOTES, 'UTF-8'); ?></label>
								<select class="input mc-select-sm" id="status-<?php echo $evId; ?>" name="status" style="width:auto">
									<?php if ( ! $isOrganizerRole): ?>
										<option value="PENDING_REVIEW"<?php echo $evStatus === 'PENDING_REVIEW' ? ' selected' : ''; ?>>PENDING_REVIEW</option>
										<option value="PUBLISHED"<?php echo $evStatus === 'PUBLISHED' ? ' selected' : ''; ?>>PUBLISHED</option>
										<option value="REJECTED"<?php echo $evStatus === 'REJECTED' ? ' selected' : ''; ?>>REJECTED</option>
										<option value="DRAFT"<?php echo $evStatus === 'DRAFT' ? ' selected' : ''; ?>>DRAFT</option>
										<option value="CLOSED"<?php echo $evStatus === 'CLOSED' ? ' selected' : ''; ?>>CLOSED</option>
									<?php else: ?>
										<option value="PENDING_REVIEW"<?php echo $evStatus === 'PENDING_REVIEW' ? ' selected' : ''; ?>>PENDING_REVIEW</option>
										<option value="DRAFT"<?php echo $evStatus === 'DRAFT' ? ' selected' : ''; ?>>DRAFT</option>
										<option value="CLOSED"<?php echo $evStatus === 'CLOSED' ? ' selected' : ''; ?>>CLOSED</option>
									<?php endif; ?>
								</select>
								<?php if ( ! $isOrganizerRole): ?>
									<label class="sr-only" for="note-<?php echo $evId; ?>">Catatan tinjauan <?php echo htmlspecialchars((string) $ev['title'], ENT_QUOTES, 'UTF-8'); ?></label>
									<input class="input mc-select-sm" id="note-<?php echo $evId; ?>" name="review_note" type="text" maxlength="500" placeholder="Catatan verifikasi atau alasan tolak" value="<?php echo htmlspecialchars($reviewNote, ENT_QUOTES, 'UTF-8'); ?>" style="min-width:210px;">
								<?php endif; ?>
								<button class="btn btn-secondary mc-btn-sm" type="submit"><?php echo $isOrganizerRole ? 'Perbarui status' : 'Simpan tinjauan'; ?></button>
							</form>
						</div>

						<?php if (count($tiers) > 0): ?>
							<div class="mc-table-wrap">
								<table class="mc-table">
									<thead>
										<tr>
											<th>Kategori</th>
											<th>Harga</th>
											<th>Total</th>
											<th>Ditahan</th>
											<th>Terjual</th>
											<th>Tersedia</th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ($tiers as $tr): ?>
											<tr>
												<td><?php echo htmlspecialchars((string) $tr['name'], ENT_QUOTES, 'UTF-8'); ?></td>
												<td class="tabular"><?php echo htmlspecialchars(ts_format_idr((int) $tr['price_idr']), ENT_QUOTES, 'UTF-8'); ?></td>
												<td class="tabular"><?php echo (int) $tr['total_quota']; ?></td>
												<td class="tabular"><?php echo (int) $tr['held_quota']; ?></td>
												<td class="tabular"><?php echo (int) $tr['sold_quota']; ?></td>
												<td class="tabular"><?php echo (int) $tr['available_quota']; ?></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						<?php else: ?>
							<p class="field-hint" style="margin:0">Belum ada kategori tiket untuk acara ini. Tambahkan di bawah.</p>
						<?php endif; ?>

						<form class="mc-tier-form" method="post" action="<?php echo htmlspecialchars(base_url('admin/tiers/create'), ENT_QUOTES, 'UTF-8'); ?>">
							<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
							<input type="hidden" name="event_id" value="<?php echo $evId; ?>">
							<input type="hidden" name="sort_order" value="<?php echo count($tiers) + 1; ?>">

							<div class="field">
								<label class="field-label" for="tier-name-<?php echo $evId; ?>">Nama kategori</label>
								<input class="input" id="tier-name-<?php echo $evId; ?>" name="name" type="text" required placeholder="Misal: Reguler">
							</div>
							<div class="field">
								<label class="field-label" for="tier-price-<?php echo $evId; ?>">Harga (Rp)</label>
								<input class="input tabular" id="tier-price-<?php echo $evId; ?>" name="price_idr" type="number" min="1" step="1" required value="50000">
							</div>
							<div class="field">
								<label class="field-label" for="tier-quota-<?php echo $evId; ?>">Kuota</label>
								<input class="input tabular" id="tier-quota-<?php echo $evId; ?>" name="total_quota" type="number" min="1" required value="30">
							</div>
							<button class="btn btn-secondary" type="submit">
								<?php echo ts_icon('plus', 16); ?>
								<span>Tambah kategori</span>
							</button>
						</form>
					</article>
				<?php endforeach; ?>
			<?php endif; ?>
		</section>

		<aside class="panel sticky-summary" aria-labelledby="heading-create-event">
			<h2 id="heading-create-event" class="section-title">Buat acara baru</h2>
			<form class="stack-sm" method="post" action="<?php echo htmlspecialchars(base_url('admin/events/create'), ENT_QUOTES, 'UTF-8'); ?>">
				<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">

				<div class="field">
					<label class="field-label" for="ev-title">Judul acara</label>
					<input class="input" id="ev-title" name="title" type="text" required minlength="3" maxlength="160" placeholder="Expo Malam IT 2027">
				</div>

				<div class="field">
					<label class="field-label" for="ev-slug">Slug URL <span class="field-optional">(opsional)</span></label>
					<input class="input mono" id="ev-slug" name="slug" type="text" maxlength="64" placeholder="otomatis dari judul">
				</div>

				<div class="field">
					<label class="field-label" for="ev-venue">Lokasi</label>
					<input class="input" id="ev-venue" name="venue" type="text" required maxlength="160" placeholder="Aula Utama Kampus">
				</div>

				<?php if ( ! $isOrganizerRole): ?>
					<div class="field">
						<label class="field-label" for="ev-org">Penyelenggara</label>
						<select class="input" id="ev-org" name="organizer_id">
							<option value="0">Belum ditentukan</option>
							<?php foreach ($orgList as $org): ?>
								<option value="<?php echo (int) $org['id']; ?>"><?php echo htmlspecialchars((string) $org['name'], ENT_QUOTES, 'UTF-8'); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php elseif ($staffOrgName !== ''): ?>
					<p class="field-hint" style="margin:0">Acara baru akan otomatis terhubung ke penyelenggara: <strong><?php echo htmlspecialchars($staffOrgName, ENT_QUOTES, 'UTF-8'); ?></strong></p>
				<?php endif; ?>

				<div class="field">
					<label class="field-label" for="ev-date">Tanggal dan waktu (WIB)</label>
					<input class="input" id="ev-date" name="event_date" type="datetime-local" required value="2027-01-29T19:00">
				</div>

				<div class="mc-form-row">
					<div class="field">
						<label class="field-label" for="ev-theme">Tema</label>
						<select class="input" id="ev-theme" name="banner_theme">
							<option value="cobalt">cobalt</option>
							<option value="slate">slate</option>
							<option value="emerald">emerald</option>
							<option value="amber">amber</option>
						</select>
					</div>
					<div class="field">
						<label class="field-label" for="ev-status">Status</label>
						<?php if ( ! $isOrganizerRole): ?>
							<select class="input" id="ev-status" name="status">
								<option value="PUBLISHED">PUBLISHED</option>
								<option value="PENDING_REVIEW">PENDING_REVIEW</option>
								<option value="DRAFT">DRAFT</option>
								<option value="CLOSED">CLOSED</option>
							</select>
						<?php else: ?>
							<input class="input" id="ev-status" type="text" value="PENDING_REVIEW (menunggu tinjauan admin)" readonly>
						<?php endif; ?>
					</div>
				</div>

				<div class="field">
					<label class="field-label" for="ev-permit">Nomor surat izin / referensi proposal <?php echo $isOrganizerRole ? '' : '<span class="field-optional">(opsional)</span>'; ?></label>
					<input class="input mono" id="ev-permit" name="permit_ref" type="text" maxlength="120"<?php echo $isOrganizerRole ? ' required minlength="3"' : ''; ?> placeholder="Misal: SK-BEM/014/I/2027">
				</div>

				<div class="field">
					<label class="field-label" for="ev-desc">Deskripsi singkat</label>
					<textarea class="input mc-textarea" id="ev-desc" name="description" required placeholder="Jelaskan ringkasan acara dan informasi check-in."></textarea>
				</div>

				<hr class="divider-line">
				<p class="field-hint" style="margin:0">Opsional: buat langsung satu kategori tiket awal bersama acara ini.</p>

				<div class="field">
					<label class="field-label" for="init-tier-name">Nama kategori awal <span class="field-optional">(opsional)</span></label>
					<input class="input" id="init-tier-name" name="tier_name" type="text" maxlength="80" placeholder="Regular">
				</div>

				<div class="mc-form-row">
					<div class="field">
						<label class="field-label" for="init-tier-price">Harga awal (Rp)</label>
						<input class="input tabular" id="init-tier-price" name="tier_price_idr" type="number" min="1" step="1" value="50000">
					</div>
					<div class="field">
						<label class="field-label" for="init-tier-quota">Kuota awal</label>
						<input class="input tabular" id="init-tier-quota" name="tier_total_quota" type="number" min="1" value="50">
					</div>
				</div>

				<button class="btn btn-primary btn-block" type="submit">
					<?php echo ts_icon('plus', 16); ?>
					<span><?php echo $isOrganizerRole ? 'Ajukan acara untuk ditinjau' : 'Simpan acara baru'; ?></span>
				</button>
			</form>
			<?php if ( ! $isOrganizerRole): ?>
				<hr class="divider-line">
				<p class="field-hint" style="margin:0"><strong>Checklist kurasi sebelum tayang:</strong> cek nomor surat izin, kontak penyelenggara, kewajaran kuota terhadap kapasitas lokasi, kejelasan jadwal, serta deskripsi acara tanpa pembayaran di luar SyncPay.</p>
			<?php endif; ?>
		</aside>
	</div>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Kelola Acara · TiketSync Mission Control',
	'activeNav' => 'events',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'renderContent' => $renderContent,
));
