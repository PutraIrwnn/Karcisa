<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$errText = isset($error) ? (string) $error : '';
$userVal = isset($username) ? (string) $username : '';
$nextVal = isset($next) ? (string) $next : '';
$csrfTokenName = (string) ($csrf_name ?? '');
$csrfTokenHash = (string) ($csrf_hash ?? '');

$renderContent = function () use ($errText, $userVal, $nextVal, $csrfTokenName, $csrfTokenHash) {
	ob_start();
	?>
	<div class="mc-login-wrap">
		<div class="panel">
			<div class="page-head">
				<span class="role-pill role-pill-staff" style="margin-bottom: var(--space-3);">Portal Panitia dan Gate</span>
				<h1 class="page-title">Masuk staf</h1>
				<p class="page-lead">Gunakan akun admin atau petugas gate untuk mengakses konsol operasional dan pemindai QR.</p>
			</div>

			<?php if ($errText !== ''): ?>
				<div class="alert alert-error" role="alert">
					<?php echo ts_icon('alert', 18); ?>
					<span><?php echo htmlspecialchars($errText, ENT_QUOTES, 'UTF-8'); ?></span>
				</div>
			<?php endif; ?>

			<form class="stack" method="post" action="<?php echo htmlspecialchars(base_url('auth/login'), ENT_QUOTES, 'UTF-8'); ?>">
				<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
				<?php if ($nextVal !== ''): ?>
					<input type="hidden" name="next" value="<?php echo htmlspecialchars($nextVal, ENT_QUOTES, 'UTF-8'); ?>">
				<?php endif; ?>

				<div class="field">
					<label class="field-label" for="username">Nama pengguna</label>
					<input class="input" id="username" name="username" type="text" autocomplete="username" required value="<?php echo htmlspecialchars($userVal, ENT_QUOTES, 'UTF-8'); ?>" placeholder="admin atau gate">
				</div>

				<div class="field">
					<label class="field-label" for="password">Kata sandi</label>
					<input class="input" id="password" name="password" type="password" autocomplete="current-password" required placeholder="Masukkan kata sandi">
				</div>

				<button class="btn btn-primary btn-block" type="submit">
					<?php echo ts_icon('shield', 18); ?>
					<span>Masuk ke konsol</span>
				</button>
			</form>
		</div>

		<div class="mc-login-roles">
			<div class="mc-login-role-row">
				<strong>admin</strong>
				<span>Kelola penyelenggara, semua acara, transaksi SyncPay, kotak masuk, dan monitor EAI</span>
			</div>
			<div class="mc-login-role-row">
				<strong>eo_bem / eo_hmti</strong>
				<span>Kelola acara, kuota, pendapatan, dan pemindai khusus milik penyelenggara sendiri</span>
			</div>
			<div class="mc-login-role-row">
				<strong>gate</strong>
				<span>Buka pemindai QR check-in pintu masuk dan lihat riwayat pemindaian</span>
			</div>
		</div>

		<p class="mc-login-note">Area khusus panitia dan administrator melalui jalur internal. Monitor integrasi tersedia di menu atas.</p>
	</div>
	<?php
	return (string) ob_get_clean();
};

$this->load->view('layouts/mission_control', array(
	'pageTitle' => 'Masuk Staf · TiketSync Mission Control',
	'activeNav' => 'login',
	'staff' => null,
	'csrf_name' => $csrfTokenName,
	'csrf_hash' => $csrfTokenHash,
	'renderContent' => $renderContent,
));
