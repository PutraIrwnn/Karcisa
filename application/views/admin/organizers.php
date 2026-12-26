<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$orgList = is_array($organizers ?? null) ? $organizers : array();
$staffList = is_array($staffUsers ?? null) ? $staffUsers : array();
$okMsg = (string) ($flashSuccess ?? '');
$errMsg = (string) ($flashError ?? '');
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$renderContent = function () use ($orgList, $staffList, $okMsg, $errMsg, $csrfTokenName, $csrfTokenHash) {
	ob_start();
	?>
	<div class="mc-page-head">
		<div>
			<h1 class="page-title">Penyelenggara dan akun pengelola</h1>
			<p class="page-lead">Daftarkan organisasi penyelenggara acara serta buat akun pengelola (ORGANIZER) atau petugas pintu (GATE) yang terhubung ke penyelenggara tertentu.</p>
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
		<section class="stack" aria-labelledby="heading-org-list">
			<h2 id="heading-org-list" class="section-title">Daftar penyelenggara terdaftar</h2>

			<?php if (count($orgList) === 0): ?>
				<div class="empty-state">
					<strong>Belum ada penyelenggara</strong>
					<p>Tambahkan penyelenggara pertama melalui formulir di samping.</p>
				</div>
			<?php else: ?>
				<div class="mc-table-wrap">
					<table class="mc-table">
						<thead>
							<tr>
								<th>Penyelenggara</th>
								<th>Kontak</th>
								<th>Acara</th>
								<th>Akun</th>
								<th>Status</th>
								<th>Tindakan</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($orgList as $org): ?>
								<?php
								$orgId = (int) $org['id'];
								$isActive = ((int) $org['is_active'] === 1);
								?>
								<tr>
									<td class="mc-cell-wrap">
										<strong><?php echo htmlspecialchars((string) $org['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
										<div class="field-hint mono"><?php echo htmlspecialchars((string) $org['slug'], ENT_QUOTES, 'UTF-8'); ?></div>
									</td>
									<td class="mc-cell-wrap">
										<div><?php echo htmlspecialchars($org['contact_email'] !== '' ? (string) $org['contact_email'] : '-', ENT_QUOTES, 'UTF-8'); ?></div>
										<div class="field-hint"><?php echo htmlspecialchars($org['phone'] !== '' ? (string) $org['phone'] : '-', ENT_QUOTES, 'UTF-8'); ?></div>
									</td>
									<td class="tabular"><?php echo (int) $org['event_count']; ?></td>
									<td class="tabular"><?php echo (int) $org['staff_count']; ?></td>
									<td>
										<span class="status-label <?php echo $isActive ? 'status-valid' : 'status-neutral'; ?>"><?php echo $isActive ? 'AKTIF' : 'NONAKTIF'; ?></span>
									</td>
									<td>
										<form class="mc-inline-form" method="post" action="<?php echo htmlspecialchars(base_url('admin/organizers/' . $orgId . '/status'), ENT_QUOTES, 'UTF-8'); ?>">
											<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
											<input type="hidden" name="is_active" value="<?php echo $isActive ? '0' : '1'; ?>">
											<button class="btn btn-secondary mc-btn-sm" type="submit"><?php echo $isActive ? 'Nonaktifkan' : 'Aktifkan'; ?></button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<section class="stack-sm" style="margin-top: var(--space-4);" aria-labelledby="heading-staff-list">
				<h2 id="heading-staff-list" class="section-title">Akun pengelola dan petugas</h2>
				<div class="mc-table-wrap">
					<table class="mc-table">
						<thead>
							<tr>
								<th>Pengguna</th>
								<th>Nama</th>
								<th>Peran</th>
								<th>Penyelenggara</th>
								<th>Status</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($staffList as $su): ?>
								<?php
								$suRole = (string) $su['role'];
								$roleCls = ($suRole === 'ADMIN') ? 'status-valid' : (($suRole === 'ORGANIZER') ? 'status-pending' : 'status-neutral');
								?>
								<tr>
									<td class="mc-cell-mono"><?php echo htmlspecialchars((string) $su['username'], ENT_QUOTES, 'UTF-8'); ?></td>
									<td><?php echo htmlspecialchars((string) $su['full_name'], ENT_QUOTES, 'UTF-8'); ?></td>
									<td><span class="status-label <?php echo $roleCls; ?>"><?php echo htmlspecialchars($suRole, ENT_QUOTES, 'UTF-8'); ?></span></td>
									<td><?php echo htmlspecialchars($su['organizer_name'] !== null ? (string) $su['organizer_name'] : 'Seluruh platform', ENT_QUOTES, 'UTF-8'); ?></td>
									<td><?php echo ((int) $su['is_active'] === 1) ? 'Aktif' : 'Nonaktif'; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</section>
		</section>

		<aside class="stack sticky-summary">
			<section class="panel" aria-labelledby="heading-create-org">
				<h2 id="heading-create-org" class="section-title">Tambah penyelenggara</h2>
				<form class="stack-sm" method="post" action="<?php echo htmlspecialchars(base_url('admin/organizers/create'), ENT_QUOTES, 'UTF-8'); ?>">
					<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">

					<div class="field">
						<label class="field-label" for="org-name">Nama penyelenggara</label>
						<input class="input" id="org-name" name="name" type="text" required minlength="2" maxlength="120" placeholder="Misal: UKM Musik Kampus">
					</div>

					<div class="field">
						<label class="field-label" for="org-slug">Slug <span class="field-optional">(opsional)</span></label>
						<input class="input mono" id="org-slug" name="slug" type="text" maxlength="64" placeholder="otomatis dari nama">
					</div>

					<div class="field">
						<label class="field-label" for="org-email">Email kontak</label>
						<input class="input" id="org-email" name="contact_email" type="email" maxlength="160" placeholder="kontak@kampus.local">
					</div>

					<div class="field">
						<label class="field-label" for="org-phone">Nomor telepon</label>
						<input class="input" id="org-phone" name="phone" type="text" maxlength="32" placeholder="0812xxxxxxxx">
					</div>

					<div class="field">
						<label class="field-label" for="org-desc">Deskripsi singkat</label>
						<textarea class="input mc-textarea" id="org-desc" name="description" placeholder="Profil singkat panitia atau organisasi."></textarea>
					</div>

					<button class="btn btn-primary btn-block" type="submit">
						<?php echo ts_icon('plus', 16); ?>
						<span>Simpan penyelenggara</span>
					</button>
				</form>
			</section>

			<section class="panel" aria-labelledby="heading-create-staff">
				<h2 id="heading-create-staff" class="section-title">Tambah akun pengelola</h2>
				<form class="stack-sm" method="post" action="<?php echo htmlspecialchars(base_url('admin/staff/create'), ENT_QUOTES, 'UTF-8'); ?>">
					<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">

					<div class="field">
						<label class="field-label" for="staff-username">Nama pengguna</label>
						<input class="input mono" id="staff-username" name="username" type="text" required minlength="3" maxlength="32" placeholder="eo_ukm_musik">
					</div>

					<div class="field">
						<label class="field-label" for="staff-fullname">Nama lengkap</label>
						<input class="input" id="staff-fullname" name="full_name" type="text" required minlength="2" maxlength="120" placeholder="Panitia UKM Musik">
					</div>

					<div class="field">
						<label class="field-label" for="staff-password">Kata sandi</label>
						<input class="input" id="staff-password" name="password" type="password" required minlength="8" placeholder="Minimal 8 karakter">
					</div>

					<div class="field">
						<label class="field-label" for="staff-role">Peran akun</label>
						<select class="input" id="staff-role" name="role" required>
							<option value="ORGANIZER">ORGANIZER (kelola acara sendiri)</option>
							<option value="GATE">GATE (petugas pemindai QR)</option>
							<option value="ADMIN">ADMIN (seluruh platform)</option>
						</select>
					</div>

					<div class="field">
						<label class="field-label" for="staff-org">Penyelenggara</label>
						<select class="input" id="staff-org" name="organizer_id">
							<option value="0">Seluruh platform (khusus ADMIN atau GATE global)</option>
							<?php foreach ($orgList as $org): ?>
								<option value="<?php echo (int) $org['id']; ?>"><?php echo htmlspecialchars((string) $org['name'], ENT_QUOTES, 'UTF-8'); ?></option>
							<?php endforeach; ?>
						</select>
					</div>

					<button class="btn btn-secondary btn-block" type="submit">
						<?php echo ts_icon('plus', 16); ?>
						<span>Buat akun pengelola</span>
					</button>
				</form>
			</section>
		</aside>
	</div>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Penyelenggara · TiketSync Mission Control',
	'activeNav' => 'organizers',
	'staff' => $staff ?? null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'renderContent' => $renderContent,
));
