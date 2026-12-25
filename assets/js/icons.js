/*
 * Shared inline SVG line icon helpers (stroke-width="1.5", zero emoji, zero CDN).
 * Exposed on window.TiketSyncIcons for Stage Pass and Mission Control scripts.
 */
(function (global) {
	'use strict';

	var PATHS = {
		ticket: '<path d="M3 8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4V8Z"/><path d="M14 6v12" stroke-dasharray="2 2"/>',
		calendar: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
		pin: '<path d="M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Z"/><circle cx="12" cy="11" r="2"/>',
		clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		check: '<path d="m5 12 4.5 4.5L19 7"/>',
		alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>',
		refresh: '<path d="M20 11a8 8 0 1 0 2 5.3"/><path d="M20 4v7h-7"/>',
		shield: '<path d="M12 3 5 6v5c0 4.5 3 8.5 7 10 4-1.5 7-5.5 7-10V6l-7-3Z"/><path d="m9 12 2 2 4-4"/>',
		'arrow-left': '<path d="M19 12H5"/><path d="m11 6-6 6 6 6"/>',
		copy: '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
		qr: '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 20h2M20 14v2"/>',
		camera: '<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3Z"/><circle cx="12" cy="13" r="3.5"/>',
		terminal: '<path d="m4 17 6-6-6-6"/><path d="M12 19h8"/>',
		activity: '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
		mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
		logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
		plus: '<path d="M12 5v14M5 12h14"/>',
		pause: '<rect x="6" y="4" width="4" height="16" rx="1"/><rect x="14" y="4" width="4" height="16" rx="1"/>',
		play: '<path d="m6 4 14 8-14 8V4Z"/>',
		volume: '<path d="M11 5 6 9H3v6h3l5 4V5Z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/>',
		layers: '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 12 9 5 9-5"/><path d="m3 16 9 5 9-5"/>',
		'x-circle': '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/>'
	};

	function svg(name, size, className) {
		var body = PATHS[name] || '';
		var px = parseInt(size, 10) || 18;
		var parts = ['icon'];
		if (px <= 16) {
			parts.push('icon-sm');
		}
		if (className) {
			parts.push(className);
		}
		return '<svg class="' + parts.join(' ') + '" viewBox="0 0 24 24" width="' + px + '" height="' + px + '" '
			+ 'fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" '
			+ 'aria-hidden="true">' + body + '</svg>';
	}

	global.TiketSyncIcons = {
		paths: PATHS,
		svg: svg
	};
})(window);
