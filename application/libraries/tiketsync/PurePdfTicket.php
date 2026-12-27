<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('PureSvgQr', false))
{
	require_once __DIR__ . '/PureSvgQr.php';
}

/**
 * Pure-PHP in-memory PDF 1.4 e-ticket & official payment receipt generator.
 * Zero external dependencies, zero disk I/O, razor-sharp native vector QR from PureSvgQr.
 */
class PurePdfTicket
{
	/** A5 portrait in PDF points (148 x 210 mm). */
	private const PAGE_W = 420.0;
	private const PAGE_H = 595.0;

	/**
	 * Render a multi-page PDF binary string (1 page per ticket) strictly in memory.
	 *
	 * @param array $meta    Order & event metadata (order_code, event_title, tier_name, holder_name, venue, event_date, total_amount_idr, paid_at, qty)
	 * @param array $tickets List of ['ticket_public_id' => string, 'qr_token' => string, 'ticket_index' => int]
	 */
	public static function renderOrderPdf(array $meta, array $tickets): string
	{
		if (empty($tickets))
		{
			throw new InvalidArgumentException('At least one ticket is required to render PDF.');
		}

		$orderCode = self::cleanText((string) ($meta['order_code'] ?? ''), 64);
		$eventTitle = self::cleanText((string) ($meta['event_title'] ?? 'Acara Karcisa'), 140);
		$tierName = self::cleanText((string) ($meta['tier_name'] ?? 'Tiket'), 80);
		$holderName = self::cleanText((string) ($meta['holder_name'] ?? 'Pembeli'), 100);
		$venue = self::cleanText((string) ($meta['venue'] ?? '-'), 140);
		$eventDateRaw = trim((string) ($meta['event_date'] ?? ''));
		$paidAtRaw = trim((string) ($meta['paid_at'] ?? ($meta['issued_at'] ?? '')));
		$totalIdr = isset($meta['total_amount_idr']) ? max(0, (int) $meta['total_amount_idr']) : 0;
		$qty = max(count($tickets), (int) ($meta['qty'] ?? count($tickets)));

		$eventDateLabel = self::formatDateTimeId($eventDateRaw);
		$paidAtLabel = self::formatDateTimeId($paidAtRaw);
		$totalLabel = $totalIdr > 0 ? self::formatRupiah($totalIdr) : '-';
		$qtyBreakdown = ($totalIdr > 0 && $qty > 0 && ($totalIdr % $qty) === 0)
			? (self::formatRupiah((int) ($totalIdr / $qty)) . ' x ' . $qty . ' tiket')
			: ($qty . ' tiket');

		$pageStreams = array();
		$totalTickets = count($tickets);

		foreach ($tickets as $i => $ticket)
		{
			$token = trim((string) ($ticket['qr_token'] ?? ''));
			$publicId = strtolower(trim((string) ($ticket['ticket_public_id'] ?? '')));
			$ticketIdx = isset($ticket['ticket_index']) ? (int) $ticket['ticket_index'] : ($i + 1);
			if ($token === '')
			{
				continue;
			}

			$matrix = PureSvgQr::encodeMatrix($token);
			$pageStreams[] = self::buildPageStream(array(
				'order_code' => $orderCode,
				'event_title' => $eventTitle,
				'tier_name' => $tierName,
				'holder_name' => $holderName,
				'venue' => $venue,
				'event_date' => $eventDateLabel,
				'paid_at' => $paidAtLabel,
				'total' => $totalLabel,
				'qty_breakdown' => $qtyBreakdown,
				'qty' => $qty,
				'ticket_idx' => $ticketIdx,
				'ticket_total' => $totalTickets,
				'page_num' => count($pageStreams) + 1,
				'short_id' => $publicId !== '' ? strtoupper(substr($publicId, 0, 8)) : 'N/A',
				'matrix' => $matrix,
			));
		}

		if (empty($pageStreams))
		{
			throw new RuntimeException('No valid signed ticket tokens available for PDF rendering.');
		}

		return self::assemblePdfDocument($pageStreams);
	}

	/**
	 * Build a polite, formal Indonesian receipt summary + thank-you caption shared across WA & email.
	 */
	public static function formatReceiptCaption(array $meta, string $ticketUrl = ''): string
	{
		$orderCode = trim((string) ($meta['order_code'] ?? ''));
		$eventTitle = trim((string) ($meta['event_title'] ?? 'Acara Karcisa'));
		$tierName = trim((string) ($meta['tier_name'] ?? 'Tiket'));
		$holderName = trim((string) ($meta['holder_name'] ?? 'Pembeli'));
		$qty = max(1, (int) ($meta['qty'] ?? 1));
		$venue = trim((string) ($meta['venue'] ?? ''));
		$eventDateLabel = self::formatDateTimeId(trim((string) ($meta['event_date'] ?? '')));
		$totalIdr = isset($meta['total_amount_idr']) ? max(0, (int) $meta['total_amount_idr']) : 0;

		$lines = array(
			'Terima kasih telah membeli tiket di Karcisa.',
			'',
			'Halo ' . $holderName . ', pembayaran Anda telah kami terima dan tiket resmi sudah terbit (LUNAS).',
			'',
			'Ringkasan Pesanan:',
			'- Acara: ' . $eventTitle,
			'- Kategori: ' . $tierName . ' (' . $qty . ' tiket)',
			'- Kode Pesanan: ' . $orderCode,
		);
		if ($totalIdr > 0)
		{
			$lines[] = '- Total Bayar: ' . self::formatRupiah($totalIdr);
		}
		if ($eventDateLabel !== '-')
		{
			$lines[] = '- Jadwal: ' . $eventDateLabel;
		}
		if ($venue !== '')
		{
			$lines[] = '- Lokasi: ' . $venue;
		}

		$lines[] = '';
		$lines[] = 'File PDF di atas adalah bukti pembayaran sekaligus e-tiket QR resmi Anda. Silakan simpan di perangkat agar tetap bisa dibuka offline dan tunjukkan kode QR kepada petugas saat check-in di pintu masuk.';
		$lines[] = 'Satu tiket berlaku untuk satu kali check-in.';

		if ($ticketUrl !== '' && preg_match('#^https?://#i', $ticketUrl) === 1)
		{
			$lines[] = '';
			$lines[] = 'Pantau status tiket secara online: ' . $ticketUrl;
		}

		return implode("\n", $lines);
	}

	public static function safeFileName(string $orderCode): string
	{
		$clean = (string) preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($orderCode));
		$clean = trim($clean, '-');
		if ($clean === '')
		{
			$clean = 'TIKET';
		}
		return 'Karcisa-' . substr($clean, 0, 48) . '.pdf';
	}

	private static function buildPageStream(array $d): string
	{
		$ops = array();
		$w = self::PAGE_W;
		$h = self::PAGE_H;
		$bgR = 0.949;
		$bgG = 0.957;
		$bgB = 0.969;

		$cardX = 18.0;
		$cardY = 18.0;
		$cardW = $w - 36.0;
		$cardH = $h - 36.0;
		$leftX = 34.0;
		$rightX = $w - 34.0;
		$innerW = $rightX - $leftX;

		// Subtle cool-paper backdrop
		$ops[] = self::fillRect(0, 0, $w, $h, $bgR, $bgG, $bgB);

		// Main crisp white ticket sheet with soft drop-line border
		$ops[] = self::fillRect($cardX + 1.5, $cardY - 1.5, $cardW, $cardH, 0.890, 0.906, 0.929);
		$ops[] = self::fillRect($cardX, $cardY, $cardW, $cardH, 1.0, 1.0, 1.0);
		$ops[] = self::strokeRect($cardX, $cardY, $cardW, $cardH, 0.816, 0.843, 0.882, 0.75);

		// ── Official Header Band (Deep Ink Navy + Cobalt Accent Rule) ──
		$hdrH = 78.0;
		$hdrY = $cardY + $cardH - $hdrH;
		$ops[] = self::fillRect($cardX, $hdrY, $cardW, $hdrH, 0.043, 0.071, 0.129);
		$ops[] = self::fillRect($cardX, $cardY + $cardH - 4.0, $cardW, 4.0, 0.114, 0.306, 0.847);

		// Subtle architectural stripe on header right edge (clean, zero clutter)
		$ops[] = self::fillRect($cardX + $cardW - 108.0, $hdrY, 108.0, $hdrH - 4.0, 0.055, 0.090, 0.165);
		$ops[] = self::line($cardX + $cardW - 108.0, $hdrY, $cardX + $cardW - 108.0, $hdrY + $hdrH - 4.0, 0.13, 0.19, 0.31, 0.6);

		// K-Stub logo mark + Karcisa wordmark
		$logoX = $leftX;
		$logoY = $hdrY + 37.0;
		$ops[] = self::roundedRectFill($logoX, $logoY, 24.0, 24.0, 4.0, 0.114, 0.306, 0.847);
		// Small ticket notch circles on left/right of K mark
		$ops[] = self::circleFill($logoX, $logoY + 12.0, 2.3, 0.043, 0.071, 0.129);
		$ops[] = self::circleFill($logoX + 24.0, $logoY + 12.0, 2.3, 0.043, 0.071, 0.129);
		$ops[] = self::centeredText('F2', 13.0, $logoX, $logoX + 24.0, $logoY + 7.4, 'K', 1.0, 1.0, 1.0);
		$ops[] = self::text('F2', 15.5, $logoX + 32.0, $logoY + 6.5, 'Karcisa', 1.0, 1.0, 1.0);
		$ops[] = self::text('F1', 7.3, $logoX, $hdrY + 19.0, 'E-TIKET & BUKTI PEMBAYARAN RESMI', 0.62, 0.70, 0.82);

		// Right header panel: status pill + ticket counter aligned cleanly
		$badgeW = 72.0;
		$badgeH = 20.0;
		$badgeX = $rightX - $badgeW;
		$badgeY = $hdrY + 39.0;
		$ops[] = self::roundedRectFill($badgeX, $badgeY, $badgeW, $badgeH, 3.0, 0.055, 0.451, 0.278);
		$ops[] = self::centeredText('F2', 8.3, $badgeX, $badgeX + $badgeW, $badgeY + 7.0, 'LUNAS', 1.0, 1.0, 1.0);
		$ops[] = self::rightText('F1', 8.0, $rightX, $hdrY + 19.0, 'Tiket ' . $d['ticket_idx'] . ' dari ' . $d['ticket_total'], 0.78, 0.84, 0.92);

		// ── Event Title & Schedule Block ──
		$cursorY = $hdrY - 24.0;
		$ops[] = self::text('F2', 6.6, $leftX, $cursorY + 9.0, 'ACARA RESMI', 0.114, 0.306, 0.847);
		$titleLines = self::wrapText($d['event_title'], 34, 2);
		foreach ($titleLines as $tLine)
		{
			$ops[] = self::text('F2', 15.0, $leftX, $cursorY - 5.5, $tLine, 0.059, 0.090, 0.165);
			$cursorY -= 17.5;
		}
		$cursorY -= 5.0;
		$ops[] = self::text('F2', 8.5, $leftX, $cursorY, $d['event_date'], 0.18, 0.24, 0.33);
		$cursorY -= 12.0;
		$venueLines = self::wrapText($d['venue'], 54, 2);
		foreach ($venueLines as $vLine)
		{
			$ops[] = self::text('F1', 8.4, $leftX, $cursorY, $vLine, 0.33, 0.39, 0.48);
			$cursorY -= 11.0;
		}

		// Thin horizontal rule
		$cursorY -= 4.0;
		$ops[] = self::line($leftX, $cursorY, $rightX, $cursorY, 0.88, 0.90, 0.94, 0.7);
		$cursorY -= 13.0;

		// ── 2x2 Ticket Metadata Grid ──
		$col2X = $leftX + ($innerW * 0.52);
		$ops[] = self::text('F2', 6.6, $leftX, $cursorY, 'NAMA PEMEGANG', 0.46, 0.52, 0.60);
		$ops[] = self::text('F2', 6.6, $col2X, $cursorY, 'KODE PESANAN', 0.46, 0.52, 0.60);
		$cursorY -= 12.0;
		$ops[] = self::text('F2', 9.6, $leftX, $cursorY, self::truncate($d['holder_name'], 26), 0.06, 0.09, 0.16);
		$ops[] = self::text('F2', 9.3, $col2X, $cursorY, self::truncate($d['order_code'], 24), 0.114, 0.306, 0.847);

		$cursorY -= 18.0;
		$ops[] = self::text('F2', 6.6, $leftX, $cursorY, 'KATEGORI TIKET', 0.46, 0.52, 0.60);
		$ops[] = self::text('F2', 6.6, $col2X, $cursorY, 'NOMOR REFERENSI TIKET', 0.46, 0.52, 0.60);
		$cursorY -= 12.0;
		$ops[] = self::text('F2', 9.6, $leftX, $cursorY, self::truncate($d['tier_name'], 26), 0.06, 0.09, 0.16);
		$ops[] = self::text('F2', 9.3, $col2X, $cursorY, 'KRC-' . $d['short_id'], 0.24, 0.30, 0.39);

		// ── Ticket Perforation Tear-Line with Semicircular Side Notches ──
		$tearY = $cursorY - 15.0;
		$ops[] = "q 0.74 0.78 0.84 RG 0.75 w [4 4] 0 d "
			. self::f($cardX + 10.0) . ' ' . self::f($tearY) . ' m '
			. self::f($cardX + $cardW - 10.0) . ' ' . self::f($tearY) . " l S Q\n";
		// Left & right cutout notches matching page backdrop + crisp arc borders
		$notchR = 7.5;
		$ops[] = self::circleFill($cardX, $tearY, $notchR, $bgR, $bgG, $bgB);
		$ops[] = self::circleStroke($cardX, $tearY, $notchR, 0.816, 0.843, 0.882, 0.75);
		$ops[] = self::fillRect($cardX - $notchR - 1.5, $tearY - $notchR - 1.5, $notchR + 1.5, ($notchR * 2) + 3.0, $bgR, $bgG, $bgB);

		$ops[] = self::circleFill($cardX + $cardW, $tearY, $notchR, $bgR, $bgG, $bgB);
		$ops[] = self::circleStroke($cardX + $cardW, $tearY, $notchR, 0.816, 0.843, 0.882, 0.75);
		$ops[] = self::fillRect($cardX + $cardW, $tearY - $notchR - 1.5, $notchR + 2.0, ($notchR * 2) + 3.0, $bgR, $bgG, $bgB);

		// ── Vector QR Code with Scanner Corner Brackets (auto-fits cleanly above receipt box) ──
		$rcpX = $leftX;
		$rcpW = $innerW;
		$rcpH = 84.0;
		$rcpY = 52.0;
		$rcpHeaderH = 20.0;

		$zoneTop = $tearY - 12.0;
		$zoneBottom = $rcpY + $rcpH + 38.0;
		$availableQrH = max(96.0, $zoneTop - $zoneBottom);
		$qrBoxSize = min(134.0, $availableQrH - 12.0);
		$qrBoxX = ($w - $qrBoxSize) / 2.0;
		$qrBoxY = $zoneBottom + (($availableQrH - $qrBoxSize) / 2.0);

		$padQr = 6.0;
		$fx = $qrBoxX - $padQr;
		$fy = $qrBoxY - $padQr;
		$fs = $qrBoxSize + ($padQr * 2);
		$ops[] = self::fillRect($fx, $fy, $fs, $fs, 1.0, 1.0, 1.0);
		$ops[] = self::strokeRect($fx, $fy, $fs, $fs, 0.87, 0.89, 0.93, 0.7);

		// Crisp cobalt corner brackets framing the QR scan area
		$ops[] = self::cornerBrackets($fx - 2.0, $fy - 2.0, $fs + 4.0, $fs + 4.0, 11.0, 0.114, 0.306, 0.847, 1.7);

		$matrix = $d['matrix'];
		$dim = count($matrix);
		$quiet = 3;
		$modSize = $qrBoxSize / ($dim + ($quiet * 2));
		$ops[] = "q 0 0 0 rg\n";
		for ($r = 0; $r < $dim; $r++)
		{
			$c = 0;
			while ($c < $dim)
			{
				if ($matrix[$r][$c] === 1)
				{
					$runStart = $c;
					while ($c < $dim && $matrix[$r][$c] === 1)
					{
						$c++;
					}
					$runLen = $c - $runStart;
					$rx = $qrBoxX + (($runStart + $quiet) * $modSize);
					$ry = $qrBoxY + $qrBoxSize - (($r + $quiet + 1) * $modSize);
					$rw = $runLen * $modSize;
					$rh = $modSize + 0.05;
					$ops[] = self::f($rx) . ' ' . self::f($ry) . ' ' . self::f($rw) . ' ' . self::f($rh) . " re f\n";
				}
				else
				{
					$c++;
				}
			}
		}
		$ops[] = "Q\n";

		// Centered QR guidance text with generous clearance above receipt box
		$ops[] = self::centeredText('F2', 8.3, $leftX, $rightX, $fy - 14.0, 'Tunjukkan kode QR ini kepada petugas di pintu masuk', 0.09, 0.13, 0.21);
		$ops[] = self::centeredText('F1', 6.8, $leftX, $rightX, $fy - 25.0, 'Ditandatangani secara digital (HMAC-SHA256) · Berlaku 1 kali check-in', 0.46, 0.52, 0.60);

		// ── Official Payment Receipt Box (Tabular Layout) ──

		$ops[] = self::roundedRectFill($rcpX, $rcpY, $rcpW, $rcpH, 3.0, 0.976, 0.980, 0.988);
		$ops[] = self::fillRect($rcpX, $rcpY + $rcpH - $rcpHeaderH, $rcpW, $rcpHeaderH, 0.925, 0.941, 0.969);
		$ops[] = self::strokeRect($rcpX, $rcpY, $rcpW, $rcpH, 0.835, 0.863, 0.902, 0.7);
		$ops[] = self::line($rcpX, $rcpY + $rcpH - $rcpHeaderH, $rcpX + $rcpW, $rcpY + $rcpH - $rcpHeaderH, 0.835, 0.863, 0.902, 0.7);

		$ops[] = self::text('F2', 7.3, $rcpX + 12.0, $rcpY + $rcpH - 13.5, 'BUKTI PEMBAYARAN RESMI', 0.114, 0.306, 0.847);
		$ops[] = self::rightText('F2', 7.0, $rcpX + $rcpW - 12.0, $rcpY + $rcpH - 13.5, 'STATUS: LUNAS', 0.055, 0.451, 0.278);

		// Receipt detail rows
		$rowY = $rcpY + $rcpH - $rcpHeaderH - 14.5;
		$ops[] = self::text('F1', 8.0, $rcpX + 12.0, $rowY, 'Rincian Pembelian', 0.36, 0.42, 0.50);
		$ops[] = self::rightText('F1', 8.0, $rcpX + $rcpW - 12.0, $rowY, $d['qty_breakdown'], 0.10, 0.14, 0.20);

		$rowY -= 14.0;
		$ops[] = self::text('F1', 8.0, $rcpX + 12.0, $rowY, 'Waktu Pembayaran', 0.36, 0.42, 0.50);
		$ops[] = self::rightText('F1', 8.0, $rcpX + $rcpW - 12.0, $rowY, $d['paid_at'], 0.10, 0.14, 0.20);

		// Total divider + bold total row
		$divY = $rcpY + 28.0;
		$ops[] = self::line($rcpX + 12.0, $divY, $rcpX + $rcpW - 12.0, $divY, 0.835, 0.863, 0.902, 0.65);
		$ops[] = self::text('F2', 8.4, $rcpX + 12.0, $rcpY + 11.0, 'TOTAL PEMBAYARAN', 0.07, 0.10, 0.16);
		$ops[] = self::rightText('F2', 11.8, $rcpX + $rcpW - 12.0, $rcpY + 10.0, self::truncate($d['total'], 20), 0.055, 0.451, 0.278);

		// ── Official Footer ──
		$ops[] = self::line($leftX, 42.0, $rightX, 42.0, 0.88, 0.90, 0.94, 0.6);
		$ops[] = self::text('F1', 6.8, $leftX, 30.0, 'Karcisa · Dokumen ini sah sebagai bukti pembayaran dan e-tiket resmi.', 0.47, 0.53, 0.61);
		$ops[] = self::rightText('F1', 6.8, $rightX, 30.0, 'Halaman ' . $d['page_num'] . ' dari ' . $d['ticket_total'], 0.47, 0.53, 0.61);

		return implode('', $ops);
	}

	/**
	 * Assemble a valid PDF 1.4 byte stream with accurate xref offsets.
	 *
	 * @param array<int,string> $pageStreams
	 */
	private static function assemblePdfDocument(array $pageStreams): string
	{
		$objects = array();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '';
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

		$kids = array();
		$nextId = 5;
		foreach ($pageStreams as $stream)
		{
			$contentId = $nextId++;
			$pageId = $nextId++;
			$kids[] = $pageId . ' 0 R';

			$objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
			$objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '
				. self::f(self::PAGE_W) . ' ' . self::f(self::PAGE_H) . '] '
				. '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> '
				. '/Contents ' . $contentId . ' 0 R >>';
		}

		$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
		ksort($objects);

		$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array(0 => 0);
		foreach ($objects as $id => $body)
		{
			$offsets[$id] = strlen($pdf);
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}

		$xrefOffset = strlen($pdf);
		$maxObj = max(array_keys($objects));
		$pdf .= "xref\n0 " . ($maxObj + 1) . "\n";
		$pdf .= "0000000000 65535 f \n";
		for ($i = 1; $i <= $maxObj; $i++)
		{
			$off = isset($offsets[$i]) ? $offsets[$i] : 0;
			$pdf .= sprintf("%010d 00000 n \n", $off);
		}

		$pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\n";
		$pdf .= "startxref\n" . $xrefOffset . "\n%%EOF\n";

		return $pdf;
	}

	private static function fillRect(float $x, float $y, float $w, float $h, float $r, float $g, float $b): string
	{
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' rg '
			. self::f($x) . ' ' . self::f($y) . ' ' . self::f($w) . ' ' . self::f($h) . " re f Q\n";
	}

	private static function strokeRect(float $x, float $y, float $w, float $h, float $r, float $g, float $b, float $lw): string
	{
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' RG ' . self::f($lw) . ' w '
			. self::f($x) . ' ' . self::f($y) . ' ' . self::f($w) . ' ' . self::f($h) . " re S Q\n";
	}

	private static function roundedRectFill(float $x, float $y, float $w, float $h, float $rad, float $r, float $g, float $b): string
	{
		$k = 0.5522847498 * $rad;
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' rg '
			. self::f($x + $rad) . ' ' . self::f($y) . ' m '
			. self::f($x + $w - $rad) . ' ' . self::f($y) . ' l '
			. self::f($x + $w - $rad + $k) . ' ' . self::f($y) . ' ' . self::f($x + $w) . ' ' . self::f($y + $rad - $k) . ' ' . self::f($x + $w) . ' ' . self::f($y + $rad) . ' c '
			. self::f($x + $w) . ' ' . self::f($y + $h - $rad) . ' l '
			. self::f($x + $w) . ' ' . self::f($y + $h - $rad + $k) . ' ' . self::f($x + $w - $rad + $k) . ' ' . self::f($y + $h) . ' ' . self::f($x + $w - $rad) . ' ' . self::f($y + $h) . ' c '
			. self::f($x + $rad) . ' ' . self::f($y + $h) . ' l '
			. self::f($x + $rad - $k) . ' ' . self::f($y + $h) . ' ' . self::f($x) . ' ' . self::f($y + $h - $rad + $k) . ' ' . self::f($x) . ' ' . self::f($y + $h - $rad) . ' c '
			. self::f($x) . ' ' . self::f($y + $rad) . ' l '
			. self::f($x) . ' ' . self::f($y + $rad - $k) . ' ' . self::f($x + $rad - $k) . ' ' . self::f($y) . ' ' . self::f($x + $rad) . ' ' . self::f($y) . " c f Q\n";
	}

	private static function circlePath(float $cx, float $cy, float $rad): string
	{
		$k = 0.5522847498 * $rad;
		return self::f($cx + $rad) . ' ' . self::f($cy) . ' m '
			. self::f($cx + $rad) . ' ' . self::f($cy + $k) . ' ' . self::f($cx + $k) . ' ' . self::f($cy + $rad) . ' ' . self::f($cx) . ' ' . self::f($cy + $rad) . ' c '
			. self::f($cx - $k) . ' ' . self::f($cy + $rad) . ' ' . self::f($cx - $rad) . ' ' . self::f($cy + $k) . ' ' . self::f($cx - $rad) . ' ' . self::f($cy) . ' c '
			. self::f($cx - $rad) . ' ' . self::f($cy - $k) . ' ' . self::f($cx - $k) . ' ' . self::f($cy - $rad) . ' ' . self::f($cx) . ' ' . self::f($cy - $rad) . ' c '
			. self::f($cx + $k) . ' ' . self::f($cy - $rad) . ' ' . self::f($cx + $rad) . ' ' . self::f($cy - $k) . ' ' . self::f($cx + $rad) . ' ' . self::f($cy) . ' c ';
	}

	private static function circleFill(float $cx, float $cy, float $rad, float $r, float $g, float $b): string
	{
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' rg ' . self::circlePath($cx, $cy, $rad) . "f Q\n";
	}

	private static function circleStroke(float $cx, float $cy, float $rad, float $r, float $g, float $b, float $lw): string
	{
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' RG ' . self::f($lw) . ' w ' . self::circlePath($cx, $cy, $rad) . "S Q\n";
	}

	private static function cornerBrackets(float $x, float $y, float $w, float $h, float $len, float $r, float $g, float $b, float $lw): string
	{
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' RG ' . self::f($lw) . ' w 1 J '
			// bottom-left
			. self::f($x) . ' ' . self::f($y + $len) . ' m ' . self::f($x) . ' ' . self::f($y) . ' l ' . self::f($x + $len) . ' ' . self::f($y) . ' l '
			// bottom-right
			. self::f($x + $w - $len) . ' ' . self::f($y) . ' m ' . self::f($x + $w) . ' ' . self::f($y) . ' l ' . self::f($x + $w) . ' ' . self::f($y + $len) . ' l '
			// top-left
			. self::f($x) . ' ' . self::f($y + $h - $len) . ' m ' . self::f($x) . ' ' . self::f($y + $h) . ' l ' . self::f($x + $len) . ' ' . self::f($y + $h) . ' l '
			// top-right
			. self::f($x + $w - $len) . ' ' . self::f($y + $h) . ' m ' . self::f($x + $w) . ' ' . self::f($y + $h) . ' l ' . self::f($x + $w) . ' ' . self::f($y + $h - $len) . " l S Q\n";
	}

	private static function line(float $x1, float $y1, float $x2, float $y2, float $r, float $g, float $b, float $lw): string
	{
		return 'q ' . self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' RG ' . self::f($lw) . ' w '
			. self::f($x1) . ' ' . self::f($y1) . ' m ' . self::f($x2) . ' ' . self::f($y2) . " l S Q\n";
	}

	private static function text(string $font, float $size, float $x, float $y, string $str, float $r, float $g, float $b): string
	{
		return 'BT /' . $font . ' ' . self::f($size) . ' Tf '
			. self::f($r) . ' ' . self::f($g) . ' ' . self::f($b) . ' rg '
			. self::f($x) . ' ' . self::f($y) . ' Td (' . self::escapePdfText($str) . ") Tj ET\n";
	}

	private static function rightText(string $font, float $size, float $rightX, float $y, string $str, float $r, float $g, float $b): string
	{
		$w = self::estimateTextWidth($str, $size, $font === 'F2');
		return self::text($font, $size, $rightX - $w, $y, $str, $r, $g, $b);
	}

	private static function centeredText(string $font, float $size, float $x1, float $x2, float $y, string $str, float $r, float $g, float $b): string
	{
		$w = self::estimateTextWidth($str, $size, $font === 'F2');
		$cx = $x1 + (($x2 - $x1 - $w) / 2.0);
		return self::text($font, $size, $cx, $y, $str, $r, $g, $b);
	}

	/**
	 * Estimate PDF Type1 Helvetica / Helvetica-Bold string width accurately in points.
	 */
	private static function estimateTextWidth(string $str, float $size, bool $bold): float
	{
		$ascii = self::toWinAnsi($str);
		$len = strlen($ascii);
		$units = 0.0;
		for ($i = 0; $i < $len; $i++)
		{
			$ch = $ascii[$i];
			if ($ch === ' ' || $ch === 'i' || $ch === 'l' || $ch === 'I' || $ch === '.' || $ch === ',' || $ch === ':' || $ch === '!' || $ch === '|')
			{
				$units += $bold ? 0.28 : 0.25;
			}
			elseif ($ch === 'j' || $ch === 't' || $ch === 'f' || $ch === 'r' || $ch === '-' || $ch === '(' || $ch === ')')
			{
				$units += $bold ? 0.34 : 0.31;
			}
			elseif ($ch === 'm' || $ch === 'w' || $ch === 'M' || $ch === 'W')
			{
				$units += $bold ? 0.88 : 0.82;
			}
			elseif ($ch >= 'A' && $ch <= 'Z')
			{
				$units += $bold ? 0.69 : 0.65;
			}
			elseif ($ch >= '0' && $ch <= '9')
			{
				$units += 0.556;
			}
			else
			{
				$units += $bold ? 0.56 : 0.52;
			}
		}
		return $units * $size;
	}

	private static function escapePdfText(string $str): string
	{
		$safe = self::toWinAnsi($str);
		return str_replace(array('\\', '(', ')'), array('\\\\', '\\(', '\\)'), $safe);
	}

	private static function toWinAnsi(string $str): string
	{
		$clean = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $str);
		if (function_exists('iconv'))
		{
			$conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean);
			if ($conv !== false)
			{
				return $conv;
			}
		}
		return (string) preg_replace('/[^\x20-\x7E]/', '', $clean);
	}

	private static function cleanText(string $str, int $maxLen): string
	{
		$s = trim((string) preg_replace('/\s+/', ' ', $str));
		return self::truncate($s, $maxLen);
	}

	private static function truncate(string $str, int $maxLen): string
	{
		if (function_exists('mb_strlen') && function_exists('mb_substr'))
		{
			if (mb_strlen($str, 'UTF-8') > $maxLen)
			{
				return rtrim(mb_substr($str, 0, max(1, $maxLen - 3), 'UTF-8')) . '...';
			}
			return $str;
		}
		if (strlen($str) > $maxLen)
		{
			return rtrim(substr($str, 0, max(1, $maxLen - 3))) . '...';
		}
		return $str;
	}

	/**
	 * @return array<int,string>
	 */
	private static function wrapText(string $text, int $maxChars, int $maxLines): array
	{
		$wrapped = wordwrap(trim($text), $maxChars, "\n", true);
		$parts = array_values(array_filter(array_map('trim', explode("\n", $wrapped)), 'strlen'));
		if (empty($parts))
		{
			return array('-');
		}
		if (count($parts) > $maxLines)
		{
			$parts = array_slice($parts, 0, $maxLines);
			$parts[$maxLines - 1] = self::truncate($parts[$maxLines - 1], max(6, $maxChars - 1));
		}
		return $parts;
	}

	private static function formatRupiah(int $amount): string
	{
		return 'Rp ' . number_format($amount, 0, ',', '.');
	}

	private static function formatDateTimeId(string $raw): string
	{
		if ($raw === '')
		{
			return '-';
		}
		$ts = strtotime($raw);
		if ($ts === false || $ts <= 0)
		{
			return self::cleanText($raw, 32);
		}
		$months = array(
			1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
			7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
		);
		$m = (int) date('n', $ts);
		return date('d', $ts) . ' ' . ($months[$m] ?? date('M', $ts)) . ' ' . date('Y, H.i', $ts) . ' WIB';
	}

	private static function f(float $num): string
	{
		return rtrim(rtrim(sprintf('%.2F', $num), '0'), '.');
	}
}
