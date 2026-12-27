<?php
defined('BASEPATH') OR exit('No direct script access allowed');

if ( ! function_exists('ts_icon'))
{
	/**
	 * Render a crisp 16/18px inline SVG line icon (stroke-width="1.5", zero emoji).
	 */
	function ts_icon(string $name, int $size = 18, string $class = ''): string
	{
		static $paths = array(
			'ticket' => '<path d="M3 8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4V8Z"/><path d="M14 6v12" stroke-dasharray="2 2"/>',
			'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
			'pin' => '<path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Z"/><circle cx="12" cy="11" r="2"/>',
			'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			'check' => '<path d="m5 12 4.5 4.5L19 7"/>',
			'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>',
			'refresh' => '<path d="M20 11a8 8 0 1 0 2 5.3"/><path d="M20 4v7h-7"/>',
			'shield' => '<path d="M12 3 5 6v5c0 4.5 3 8.5 7 10 4-1.5 7-5.5 7-10V6l-7-3Z"/><path d="m9 12 2 2 4-4"/>',
			'arrow-left' => '<path d="M19 12H5"/><path d="m11 6-6 6 6 6"/>',
			'copy' => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
			'qr' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 20h2M20 14v2"/>',
			'camera' => '<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3Z"/><circle cx="12" cy="13" r="3.5"/>',
			'terminal' => '<path d="m4 17 6-6-6-6"/><path d="M12 19h8"/>',
			'activity' => '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
			'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
			'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
			'plus' => '<path d="M12 5v14M5 12h14"/>',
			'pause' => '<rect x="6" y="4" width="4" height="16" rx="1"/><rect x="14" y="4" width="4" height="16" rx="1"/>',
			'play' => '<path d="m6 4 14 8-14 8V4Z"/>',
			'volume' => '<path d="M11 5 6 9H3v6h3l5 4V5Z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/>',
			'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 12 9 5 9-5"/><path d="m3 16 9 5 9-5"/>',
			'x-circle' => '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/>',
			'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/>',
			'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
			'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16.5 7.5a3 3 0 0 1 0 5.5M18 14.5a5.5 5.5 0 0 1 3.5 5.5"/>',
			'building' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M9 8h2M13 8h2M9 12h2M13 12h2M10 21v-4h4v4"/>',
			'arrow-right' => '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
		);

		$body = isset($paths[$name]) ? $paths[$name] : '';
		$cls = trim('icon' . ($size <= 16 ? ' icon-sm' : '') . ($class !== '' ? ' ' . $class : ''));
		return '<svg class="' . htmlspecialchars($cls, ENT_QUOTES, 'UTF-8') . '" viewBox="0 0 24 24" '
			. 'width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" '
			. 'stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			. $body . '</svg>';
	}
}

if ( ! function_exists('ts_format_datetime_id'))
{
	function ts_format_datetime_id(string $datetime): string
	{
		$ts = strtotime($datetime);
		if ($ts === false)
		{
			return $datetime;
		}
		static $days = array('Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu');
		static $months = array(
			1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
			7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
		);
		return $days[(int) date('w', $ts)] . ', ' . (int) date('j', $ts) . ' ' . $months[(int) date('n', $ts)]
			. ' ' . date('Y', $ts) . ', ' . date('H.i', $ts) . ' WIB';
	}
}

if ( ! function_exists('ts_format_idr'))
{
	function ts_format_idr(int $amount): string
	{
		return 'Rp ' . number_format($amount, 0, ',', '.');
	}
}

if ( ! function_exists('ts_asset_url'))
{
	/**
	 * Append a filemtime cache-buster (?v=...) so deploys immediately bypass Nginx/Cloudflare 7d cache.
	 */
	function ts_asset_url(string $relativePath): string
	{
		$clean = ltrim($relativePath, '/');
		$url = base_url($clean);
		$abs = defined('FCPATH') ? (FCPATH . str_replace('/', DIRECTORY_SEPARATOR, $clean)) : '';
		if ($abs !== '' && is_file($abs))
		{
			$mtime = @filemtime($abs);
			if ($mtime !== false && $mtime > 0)
			{
				return $url . '?v=' . $mtime;
			}
		}
		return $url;
	}
}

$titleText = isset($pageTitle) && $pageTitle !== '' ? (string) $pageTitle : 'Mission Control Karcisa';
$activeNavKey = isset($activeNav) ? (string) $activeNav : '';
$staffData = (isset($staff) && is_array($staff) && ! empty($staff['role'])) ? $staff : null;
$staffRole = $staffData !== null ? (string) $staffData['role'] : '';
$staffLabel = $staffData !== null ? (string) ($staffData['full_name'] ?? $staffData['username'] ?? '') : '';
$staffOrgName = $staffData !== null ? (string) ($staffData['organizer_name'] ?? '') : '';
$brandHref = ($staffRole === 'GATE') ? base_url('gate/scanner') : (in_array($staffRole, array('ADMIN', 'ORGANIZER'), true) ? base_url('admin') : base_url('panel'));
$roleBadgeText = ($staffRole === 'ADMIN')
	? 'Konsol Admin'
	: (($staffRole === 'ORGANIZER')
		? ($staffOrgName !== '' ? $staffOrgName : 'Penyelenggara')
		: (($staffRole === 'GATE') ? 'Petugas Gate' : 'Portal Operasional'));
$scriptList = isset($scripts) && is_array($scripts) ? $scripts : array();
$csrfTokenName = isset($csrf_name) ? (string) $csrf_name : $this->security->get_csrf_token_name();
$csrfTokenHash = isset($csrf_hash) ? (string) $csrf_hash : $this->security->get_csrf_hash();
?><!DOCTYPE html>
<html lang="id" data-surface="mission-control">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo htmlspecialchars($titleText, ENT_QUOTES, 'UTF-8'); ?></title>
	<link rel="icon" type="image/svg+xml" href="<?php echo htmlspecialchars(ts_asset_url('assets/img/karcisa-favicon.svg'), ENT_QUOTES, 'UTF-8'); ?>">
	<link rel="stylesheet" href="<?php echo htmlspecialchars(ts_asset_url('assets/css/tokens.css'), ENT_QUOTES, 'UTF-8'); ?>">
	<link rel="stylesheet" href="<?php echo htmlspecialchars(ts_asset_url('assets/css/app.css'), ENT_QUOTES, 'UTF-8'); ?>">
	<script src="<?php echo htmlspecialchars(ts_asset_url('assets/js/icons.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
	<script src="<?php echo htmlspecialchars(ts_asset_url('assets/js/motion.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
	<?php foreach ($scriptList as $scriptPath): ?>
		<script src="<?php echo htmlspecialchars(ts_asset_url($scriptPath), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
	<?php endforeach; ?>
</head>
<body>
	<a class="skip-link" href="#main-content">Lewati ke konten utama</a>

	<header class="site-header">
		<div class="container<?php echo $staffData !== null ? ' mc-container' : ''; ?> header-inner mc-header-inner">
			<a class="brand-link" href="<?php echo htmlspecialchars($brandHref, ENT_QUOTES, 'UTF-8'); ?>">
				<img class="brand-logo-mark" src="<?php echo htmlspecialchars(base_url('assets/img/karcisa-mark.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="" width="30" height="30">
				<span class="brand-wordmark">Karcisa</span>
				<?php if ($roleBadgeText !== ''): ?>
					<span class="brand-subtitle"><?php echo htmlspecialchars($roleBadgeText, ENT_QUOTES, 'UTF-8'); ?></span>
				<?php endif; ?>
			</a>

			<?php if ($staffData !== null): ?>
				<button type="button" id="mc-menu-toggle" class="mc-menu-toggle" aria-expanded="false" aria-controls="mc-nav-menu">
					<?php echo ts_icon('menu', 18); ?>
					<span data-menu-label>Menu</span>
				</button>
			<?php endif; ?>

			<nav id="mc-nav-menu" class="site-nav<?php echo $staffData !== null ? ' mc-nav-menu' : ''; ?>" aria-label="Navigasi utama">
				<?php if ($staffRole === 'ADMIN'): ?>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('admin'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'admin' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('shield', 16); ?><span>Dasbor</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('admin/events'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'events' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('calendar', 16); ?><span>Acara</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('admin/organizers'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'organizers' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('users', 16); ?><span>Penyelenggara</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('admin/mailbox'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'mailbox' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('mail', 16); ?><span>Kotak masuk</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('syncpay/console'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'syncpay' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('terminal', 16); ?><span>SyncPay</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('gate/scanner'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'scanner' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('camera', 16); ?><span>Pemindai</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('xray'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'xray' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('activity', 16); ?><span>Monitor EAI</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"><?php echo ts_icon('ticket', 16); ?><span>Katalog</span></a>
				<?php elseif ($staffRole === 'ORGANIZER'): ?>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('admin'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'admin' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('shield', 16); ?><span>Dasbor</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('admin/events'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'events' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('calendar', 16); ?><span>Acara saya</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('gate/scanner'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'scanner' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('camera', 16); ?><span>Pemindai</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"><?php echo ts_icon('ticket', 16); ?><span>Katalog</span></a>
				<?php elseif ($staffRole === 'GATE'): ?>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('gate/scanner'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'scanner' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('camera', 16); ?><span>Pemindai</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('xray'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'xray' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('activity', 16); ?><span>Monitor EAI</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"><?php echo ts_icon('ticket', 16); ?><span>Katalog</span></a>
				<?php else: ?>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('xray'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'xray' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('activity', 16); ?><span>Monitor EAI</span></a>
					<a class="mc-nav-link" href="<?php echo htmlspecialchars(base_url('panel'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'login' ? ' aria-current="page"' : ''; ?>><?php echo ts_icon('shield', 16); ?><span>Masuk staf</span></a>
				<?php endif; ?>

				<?php if ($staffData !== null): ?>
					<span class="mc-staff-chip"><?php echo htmlspecialchars($staffLabel . ' · ' . $staffRole, ENT_QUOTES, 'UTF-8'); ?></span>
					<form class="mc-nav-form" method="post" action="<?php echo htmlspecialchars(base_url('auth/logout'), ENT_QUOTES, 'UTF-8'); ?>">
						<input type="hidden" name="<?php echo htmlspecialchars($csrfTokenName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($csrfTokenHash, ENT_QUOTES, 'UTF-8'); ?>">
						<button class="mc-nav-link" type="submit"><?php echo ts_icon('logout', 16); ?><span>Keluar</span></button>
					</form>
				<?php endif; ?>
			</nav>
		</div>
	</header>

	<main id="main-content" class="site-main">
		<div class="container mc-container">
			<?php
			if (isset($renderContent) && is_callable($renderContent))
			{
				echo $renderContent();
			}
			elseif (isset($contentHtml))
			{
				echo $contentHtml;
			}
			?>
		</div>
	</main>

	<footer class="site-footer">
		<div class="container<?php echo $staffData !== null ? ' mc-container' : ''; ?> footer-inner">
			<div class="footer-brand">
				<span class="footer-title brand-wordmark" style="font-size: 1.05rem;">Karcisa</span>
				<span>Portal internal dan monitor integrasi</span>
			</div>
			<div class="footer-links">
				<a href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>">Halaman publik</a>
				<a href="<?php echo htmlspecialchars(base_url('xray'), ENT_QUOTES, 'UTF-8'); ?>">Monitor EAI</a>
			</div>
		</div>
	</footer>
</body>
</html>
