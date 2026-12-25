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

$titleText = isset($pageTitle) && $pageTitle !== '' ? (string) $pageTitle : 'TiketSync';
$activeNavKey = isset($activeNav) ? (string) $activeNav : '';
$brandLabel = isset($brandTitle) && $brandTitle !== '' ? (string) $brandTitle : 'TiketSync';
$subtitleText = isset($brandSubtitle) ? (string) $brandSubtitle : '';
$isNarrow = ! empty($narrow);
$scriptList = isset($scripts) && is_array($scripts) ? $scripts : array();
?><!DOCTYPE html>
<html lang="id" data-surface="stage-pass">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo htmlspecialchars($titleText, ENT_QUOTES, 'UTF-8'); ?></title>
	<link rel="stylesheet" href="<?php echo htmlspecialchars(base_url('assets/css/tokens.css'), ENT_QUOTES, 'UTF-8'); ?>">
	<link rel="stylesheet" href="<?php echo htmlspecialchars(base_url('assets/css/app.css'), ENT_QUOTES, 'UTF-8'); ?>">
	<script src="<?php echo htmlspecialchars(base_url('assets/js/icons.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
	<?php foreach ($scriptList as $scriptPath): ?>
		<script src="<?php echo htmlspecialchars(base_url($scriptPath), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
	<?php endforeach; ?>
</head>
<body>
	<a class="skip-link" href="#main-content">Lewati ke konten utama</a>

	<header class="site-header">
		<div class="container<?php echo $isNarrow ? ' container-narrow' : ''; ?> header-inner">
			<a class="brand-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>">
				<span class="brand-mark"><?php echo ts_icon('ticket', 16); ?></span>
				<span><?php echo htmlspecialchars($brandLabel, ENT_QUOTES, 'UTF-8'); ?></span>
			</a>

			<nav class="site-nav" aria-label="Navigasi utama">
				<?php if ($subtitleText !== ''): ?>
					<span class="brand-subtitle"><?php echo htmlspecialchars($subtitleText, ENT_QUOTES, 'UTF-8'); ?></span>
				<?php endif; ?>
				<a class="nav-link" href="<?php echo htmlspecialchars(base_url(), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $activeNavKey === 'catalog' ? ' aria-current="page"' : ''; ?>>Katalog</a>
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
			<span>TiketSync · Sistem tiket lintas layanan</span>
			<span>Pembayaran lokal dan kode QR terverifikasi</span>
		</div>
	</footer>
</body>
</html>
