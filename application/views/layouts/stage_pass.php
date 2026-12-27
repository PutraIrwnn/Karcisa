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
			'arrow-right' => '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
			'activity' => '<path d="M22 12h-4l-3 7-4-14-3 7H2"/>',
			'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
			'credit-card' => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
			'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/>',
			'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
			'copy' => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
			'qr' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 20h2M20 14v2"/>',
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
	/**
	 * Format MySQL DATETIME in readable Indonesian WIB without ext-intl.
	 */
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
		$dayName = $days[(int) date('w', $ts)];
		$monthName = $months[(int) date('n', $ts)];
		return $dayName . ', ' . (int) date('j', $ts) . ' ' . $monthName . ' ' . date('Y', $ts)
			. ', ' . date('H.i', $ts) . ' WIB';
	}
}

if ( ! function_exists('ts_format_idr'))
{
	function ts_format_idr(int $amount): string
	{
		return 'Rp ' . number_format($amount, 0, ',', '.');
	}
}

if ( ! function_exists('ts_event_date_parts'))
{
	/**
	 * Extract short Indonesian calendar badge parts (e.g. day=20, month=JAN, year=2027).
	 *
	 * @return array{day:string,month:string,year:string}
	 */
	function ts_event_date_parts(string $datetime): array
	{
		$ts = strtotime($datetime);
		if ($ts === false)
		{
			return array('day' => '--', 'month' => '---', 'year' => '');
		}
		static $months = array(
			1 => 'JAN', 2 => 'FEB', 3 => 'MAR', 4 => 'APR', 5 => 'MEI', 6 => 'JUN',
			7 => 'JUL', 8 => 'AGU', 9 => 'SEP', 10 => 'OKT', 11 => 'NOV', 12 => 'DES',
		);
		return array(
			'day' => date('j', $ts),
			'month' => $months[(int) date('n', $ts)],
			'year' => date('Y', $ts),
		);
	}
}

if ( ! function_exists('ts_event_category'))
{
	/**
	 * Classify an event into a buyer-friendly filter category.
	 *
	 * @return array{key:string,label:string}
	 */
	function ts_event_category(array $event): array
	{
		$slug = strtolower((string) ($event['slug'] ?? ''));
		$title = strtolower((string) ($event['title'] ?? ''));
		$theme = strtolower((string) ($event['banner_theme'] ?? ''));

		if (strpos($slug, 'workshop') !== false || strpos($title, 'workshop') !== false || strpos($theme, 'emerald') !== false)
		{
			return array('key' => 'workshop', 'label' => 'Workshop');
		}
		if (strpos($slug, 'indie') !== false || strpos($title, 'indie') !== false || strpos($title, 'seni') !== false || strpos($title, 'art') !== false || strpos($theme, 'amber') !== false)
		{
			return array('key' => 'seni', 'label' => 'Seni dan Indie');
		}
		if (strpos($slug, 'soundwave') !== false || strpos($title, 'konser') !== false || strpos($title, 'music') !== false || strpos($title, 'fest') !== false || strpos($theme, 'cobalt') !== false)
		{
			return array('key' => 'konser', 'label' => 'Konser Musik');
		}
		return array('key' => 'seminar', 'label' => 'Seminar dan Tech');
	}
}

if ( ! function_exists('ts_event_image_url'))
{
	/**
	 * Resolve a local offline poster image for an event based on slug or banner_theme.
	 */
	function ts_event_image_url(array $event): string
	{
		$slug = strtolower((string) ($event['slug'] ?? ''));
		$theme = strtolower((string) ($event['banner_theme'] ?? ''));
		$title = strtolower((string) ($event['title'] ?? ''));

		if (strpos($slug, 'workshop') !== false || strpos($title, 'workshop') !== false || strpos($theme, 'emerald') !== false)
		{
			if (is_file(FCPATH . 'assets/img/event-workshop-api.jpg'))
			{
				return base_url('assets/img/event-workshop-api.jpg');
			}
			return base_url('assets/img/event-tech-summit.jpg');
		}
		if (strpos($slug, 'indie') !== false || strpos($title, 'indie') !== false || strpos($title, 'seni') !== false || strpos($title, 'art') !== false || strpos($theme, 'amber') !== false)
		{
			return base_url('assets/img/event-indie-fest.jpg');
		}
		if (strpos($slug, 'soundwave') !== false
			|| strpos($title, 'konser') !== false
			|| strpos($title, 'music') !== false
			|| strpos($title, 'fest') !== false
			|| strpos($theme, 'cobalt') !== false
			|| strpos($theme, 'concert') !== false)
		{
			return base_url('assets/img/event-soundwave.jpg');
		}
		if (strpos($slug, 'tech') !== false
			|| strpos($slug, 'summit') !== false
			|| strpos($title, 'seminar') !== false
			|| strpos($title, 'summit') !== false
			|| strpos($theme, 'slate') !== false)
		{
			return base_url('assets/img/event-tech-summit.jpg');
		}
		return base_url('assets/img/hero-concert.jpg');
	}
}

if ( ! function_exists('ts_safe_return_url'))
{
	/**
	 * Restrict return_url links to relative app paths or same-host http(s) URLs.
	 */
	function ts_safe_return_url(string $rawUrl, string $orderCode): string
	{
		$fallback = base_url('order/' . rawurlencode($orderCode));
		$trimmed = trim($rawUrl);
		if ($trimmed === '')
		{
			return $fallback;
		}
		if ($trimmed[0] === '/' && (strlen($trimmed) === 1 || $trimmed[1] !== '/'))
		{
			return base_url(ltrim($trimmed, '/'));
		}
		$parts = parse_url($trimmed);
		$baseParts = parse_url(base_url());
		if (is_array($parts) && is_array($baseParts)
			&& isset($parts['scheme'], $parts['host'], $baseParts['host'])
			&& in_array(strtolower((string) $parts['scheme']), array('http', 'https'), true)
			&& strtolower((string) $parts['host']) === strtolower((string) $baseParts['host']))
		{
			return $trimmed;
		}
		return $fallback;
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

$titleText = isset($pageTitle) && $pageTitle !== '' ? (string) $pageTitle : 'Karcisa';
$metaDescriptionText = isset($ogDescription) && trim((string) $ogDescription) !== ''
	? trim((string) $ogDescription)
	: 'Pesan tiket acara dan konser resmi di Karcisa. Pembayaran otomatis, e-tiket PDF dengan QR anti-duplikat, kirim ke WhatsApp atau Email.';
$ogTitleText = isset($ogTitle) && trim((string) $ogTitle) !== '' ? trim((string) $ogTitle) : $titleText;
$ogImageUrl = isset($ogImage) && trim((string) $ogImage) !== ''
	? trim((string) $ogImage)
	: base_url('assets/img/og-karcisa.jpg');
$ogImageW = isset($ogImageWidth) && (int) $ogImageWidth > 0 ? (int) $ogImageWidth : 1200;
$ogImageH = isset($ogImageHeight) && (int) $ogImageHeight > 0 ? (int) $ogImageHeight : 630;
$ogImageAltText = isset($ogImageAlt) && trim((string) $ogImageAlt) !== '' ? trim((string) $ogImageAlt) : $ogTitleText;
$ogTypeText = isset($ogType) && trim((string) $ogType) !== '' ? trim((string) $ogType) : 'website';
$robotsText = isset($ogRobots) && trim((string) $ogRobots) !== '' ? trim((string) $ogRobots) : '';
if (isset($ogUrl) && trim((string) $ogUrl) !== '')
{
	$ogUrlText = trim((string) $ogUrl);
}
else
{
	$reqPath = isset($_SERVER['REQUEST_URI']) ? (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) : '/';
	$ogUrlText = base_url(ltrim($reqPath, '/'));
}
$activeNavKey = isset($activeNav) ? (string) $activeNav : '';
$brandLabel = isset($brandTitle) && $brandTitle !== '' ? (string) $brandTitle : 'Karcisa';
$subtitleText = isset($brandSubtitle) ? (string) $brandSubtitle : '';
$isNarrow = ! empty($narrow);
$scriptList = isset($scripts) && is_array($scripts) ? $scripts : array();
$cookieOrderCount = 0;
if (isset($_COOKIE) && is_array($_COOKIE))
{
	foreach ($_COOKIE as $ck => $cv)
	{
		if (is_string($ck) && is_string($cv) && $cv !== '' && strpos($ck, 'ts_order_') === 0)
		{
			$cookieOrderCount++;
		}
	}
}
?><!DOCTYPE html>
<html lang="id" data-surface="stage-pass">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo htmlspecialchars($titleText, ENT_QUOTES, 'UTF-8'); ?></title>
	<meta name="description" content="<?php echo htmlspecialchars($metaDescriptionText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta name="theme-color" content="#0B1221">
	<?php if ($robotsText !== ''): ?>
	<meta name="robots" content="<?php echo htmlspecialchars($robotsText, ENT_QUOTES, 'UTF-8'); ?>">
	<?php else: ?>
	<link rel="canonical" href="<?php echo htmlspecialchars($ogUrlText, ENT_QUOTES, 'UTF-8'); ?>">
	<?php endif; ?>
	<meta property="og:type" content="<?php echo htmlspecialchars($ogTypeText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta property="og:site_name" content="Karcisa">
	<meta property="og:locale" content="id_ID">
	<meta property="og:title" content="<?php echo htmlspecialchars($ogTitleText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta property="og:description" content="<?php echo htmlspecialchars($metaDescriptionText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta property="og:url" content="<?php echo htmlspecialchars($ogUrlText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta property="og:image" content="<?php echo htmlspecialchars($ogImageUrl, ENT_QUOTES, 'UTF-8'); ?>">
	<meta property="og:image:type" content="image/jpeg">
	<meta property="og:image:width" content="<?php echo $ogImageW; ?>">
	<meta property="og:image:height" content="<?php echo $ogImageH; ?>">
	<meta property="og:image:alt" content="<?php echo htmlspecialchars($ogImageAltText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta name="twitter:card" content="summary_large_image">
	<meta name="twitter:title" content="<?php echo htmlspecialchars($ogTitleText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta name="twitter:description" content="<?php echo htmlspecialchars($metaDescriptionText, ENT_QUOTES, 'UTF-8'); ?>">
	<meta name="twitter:image" content="<?php echo htmlspecialchars($ogImageUrl, ENT_QUOTES, 'UTF-8'); ?>">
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
	<?php $kMarkUrl = base_url('assets/img/karcisa-mark.svg'); ?>
	<?php if ($activeNavKey === 'catalog'): ?>
		<div id="karcisa-intro" class="karcisa-intro" role="presentation" aria-hidden="true">
			<div class="k-wall" aria-hidden="true"></div>
			<div class="karcisa-intro-core k-wall-core">
				<div class="karcisa-intro-brand">
					<img class="karcisa-intro-mark" src="<?php echo htmlspecialchars($kMarkUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" width="44" height="44">
					<span class="karcisa-intro-word">Karcisa</span>
				</div>
				<div class="karcisa-intro-line"></div>
				<span class="karcisa-intro-sub">Tiket Event &amp; Konser</span>
			</div>
			<button type="button" id="karcisa-intro-skip" class="karcisa-intro-skip">Lewati</button>
		</div>
	<?php endif; ?>

	<div id="page-wipe" class="page-wipe" aria-hidden="true">
		<div class="k-wall" aria-hidden="true"></div>
		<div class="page-wipe-inner k-wall-core">
			<img src="<?php echo htmlspecialchars($kMarkUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" width="32" height="32">
			<span id="page-wipe-label">Karcisa</span>
		</div>
	</div>

	<a class="skip-link" href="#main-content">Lewati ke konten utama</a>

	<header class="site-header">
		<div class="container<?php echo $isNarrow ? ' container-narrow' : ''; ?> header-inner">
			<a class="brand-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey !== 'catalog' ? ' data-page-wipe="Jelajahi acara"' : ''; ?>>
				<img class="brand-logo-mark" src="<?php echo htmlspecialchars(base_url('assets/img/karcisa-mark.svg'), ENT_QUOTES, 'UTF-8'); ?>" alt="" width="30" height="30">
				<span class="brand-wordmark"><?php echo htmlspecialchars($brandLabel, ENT_QUOTES, 'UTF-8'); ?></span>
			</a>

			<nav class="site-nav" aria-label="Navigasi utama">
				<?php if ($subtitleText !== ''): ?>
					<span class="brand-subtitle"><?php echo htmlspecialchars($subtitleText, ENT_QUOTES, 'UTF-8'); ?></span>
				<?php endif; ?>
				<a class="nav-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'catalog' ? ' aria-current="page"' : ' data-page-wipe="Jelajahi acara"'; ?>>Jelajahi acara</a>
				<a class="nav-link nav-link-hide-sm" href="<?php echo htmlspecialchars(base_url('#cara-pesan'), ENT_QUOTES, 'UTF-8'); ?>">Cara pesan</a>
				<a class="nav-link nav-link-tickets" href="<?php echo htmlspecialchars(base_url('tiket-saya'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'my_tickets' ? ' aria-current="page"' : ' data-page-wipe="Tiket saya"'; ?>>
					<?php echo ts_icon('ticket', 16); ?>
					<span>Tiket saya</span>
					<?php if ($cookieOrderCount > 0): ?>
						<span class="nav-count-pill tabular"><?php echo (int) $cookieOrderCount; ?></span>
					<?php endif; ?>
				</a>
			</nav>
		</div>
	</header>

	<main id="main-content" class="site-main">
		<div class="container<?php echo $isNarrow ? ' container-narrow' : ''; ?>">
			<?php
			if (isset($renderContent) && is_callable($renderContent))
			{
				echo $renderContent();
			}
			elseif (isset($contentHtml))
			{
				echo $contentHtml;
			}
			elseif (isset($contentView))
			{
				$this->load->view((string) $contentView, isset($contentData) && is_array($contentData) ? $contentData : array());
			}
			?>
		</div>
	</main>

	<footer class="site-footer">
		<div class="container<?php echo $isNarrow ? ' container-narrow' : ''; ?> footer-inner">
			<div class="footer-brand">
				<span class="footer-title brand-wordmark" style="font-size: 1.05rem;">Karcisa</span>
				<span>Platform pemesanan tiket acara dan konser</span>
			</div>
			<div class="footer-links">
				<a href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey !== 'catalog' ? ' data-page-wipe="Jelajahi acara"' : ''; ?>>Jelajahi acara</a>
				<a href="<?php echo htmlspecialchars(base_url('tiket-saya'), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey !== 'my_tickets' ? ' data-page-wipe="Tiket saya"' : ''; ?>>Tiket saya</a>
				<a href="<?php echo htmlspecialchars(base_url('#cara-pesan'), ENT_QUOTES, 'UTF-8'); ?>">Cara pesan</a>
			</div>
		</div>
	</footer>
</body>
</html>
