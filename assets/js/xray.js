/*
 * TiketSync Live EAI X-Ray telemetry poller.
 * Polls GET /api/xray/stream?after_id={id} every 2000ms, animates SVG pulses
 * along the 3-service architecture pipe (REST cyan, WEBHOOK amber, OUTBOX violet,
 * SCAN emerald), updates KPI counters, and renders PII-masked wire trace rows
 * using textContent only (zero innerHTML with remote payloads).
 */
(function () {
	'use strict';

	var root = document.getElementById('xray-root');
	if (!root) {
		return;
	}

	var streamUrl = root.getAttribute('data-stream-url') || '/api/xray/stream';
	var POLL_MS = 2000;
	var MAX_ROWS = 60;

	var lastId = 0;
	var paused = false;
	var timerId = null;
	var inFlight = false;
	var initialized = false;
	var seenCount = 0;

	var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	var statusTextEl = document.getElementById('xray-status-text');
	var pauseBtn = document.getElementById('btn-xray-pause');
	var pauseLabel = pauseBtn ? pauseBtn.querySelector('[data-pause-label]') : null;
	var errorBanner = document.getElementById('xray-error');
	var tableBody = document.getElementById('xray-log-body');
	var emptyRow = document.getElementById('xray-empty-row');
	var pulseLayer = document.getElementById('xray-pulse-layer');

	var kpiEls = {
		held: document.getElementById('kpi-held'),
		sold: document.getElementById('kpi-sold'),
		checkin: document.getElementById('kpi-checkin'),
		events: document.getElementById('kpi-events')
	};

	var PROTO_META = {
		REST: { color: '#06B6D4', cls: 'proto-rest' },
		WEBHOOK: { color: '#F59E0B', cls: 'proto-webhook' },
		OUTBOX: { color: '#8B5CF6', cls: 'proto-outbox' },
		SCAN: { color: '#10B981', cls: 'proto-scan' }
	};

	function setStatus(text) {
		if (statusTextEl) {
			statusTextEl.textContent = text;
		}
	}

	function setError(message) {
		if (!errorBanner) {
			return;
		}
		if (!message) {
			errorBanner.hidden = true;
			errorBanner.textContent = '';
			return;
		}
		errorBanner.hidden = false;
		errorBanner.textContent = message;
	}

	function updateKpis(kpi) {
		if (!kpi || typeof kpi !== 'object') {
			return;
		}
		if (kpiEls.held) {
			kpiEls.held.textContent = String(parseInt(kpi.held_quota, 10) || 0);
		}
		if (kpiEls.sold) {
			kpiEls.sold.textContent = String(parseInt(kpi.sold_quota, 10) || 0);
		}
		if (kpiEls.checkin) {
			kpiEls.checkin.textContent = String(parseInt(kpi.checked_in_tickets, 10) || 0);
		}
		if (kpiEls.events) {
			kpiEls.events.textContent = String(seenCount);
		}
	}

	function resolvePipePathId(ev) {
		var proto = String(ev.protocol || '').toUpperCase();
		var src = String(ev.source_service || '').toUpperCase();
		var dst = String(ev.target_service || '').toUpperCase();

		if (proto === 'WEBHOOK' || (src === 'SYNCPAY' && dst === 'CORE')) {
			return 'pipe-syncpay-core';
		}
		if (proto === 'OUTBOX' || src === 'OUTBOX') {
			return 'pipe-gate-outbox';
		}
		if (proto === 'SCAN') {
			return 'pipe-gate-scan';
		}
		if (dst === 'SYNCPAY') {
			return 'pipe-core-syncpay';
		}
		if (dst === 'GATE' || src === 'GATE') {
			return 'pipe-core-gate';
		}
		return 'pipe-core-gate';
	}

	function triggerPulse(ev) {
		if (reducedMotion || paused || !pulseLayer) {
			return;
		}
		var pathId = resolvePipePathId(ev);
		var pathEl = document.getElementById(pathId);
		if (!pathEl || typeof pathEl.getTotalLength !== 'function') {
			return;
		}
		var proto = String(ev.protocol || 'REST').toUpperCase();
		var color = (PROTO_META[proto] && PROTO_META[proto].color) ? PROTO_META[proto].color : '#06B6D4';

		var totalLen = pathEl.getTotalLength();
		var dot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
		dot.setAttribute('r', '5');
		dot.setAttribute('fill', color);
		pulseLayer.appendChild(dot);

		var duration = 680;
		var startTime = performance.now();

		function step(now) {
			var t = Math.min(1, (now - startTime) / duration);
			var pt = pathEl.getPointAtLength(totalLen * t);
			dot.setAttribute('cx', String(pt.x));
			dot.setAttribute('cy', String(pt.y));
			if (t < 1 && dot.parentNode) {
				window.requestAnimationFrame(step);
			} else if (dot.parentNode) {
				dot.parentNode.removeChild(dot);
			}
		}

		window.requestAnimationFrame(step);
	}

	function formatSummaryText(summary) {
		if (!summary || typeof summary !== 'object') {
			return '-';
		}
		var parts = [];
		if (summary.verdict) { parts.push('verdict=' + summary.verdict); }
		if (summary.channel) { parts.push('kanal=' + summary.channel); }
		if (summary.transport) { parts.push(summary.transport); }
		if (summary.response_status) { parts.push('status=' + summary.response_status); }
		if (summary.response_error) { parts.push('galat=' + summary.response_error); }
		if (summary.error) { parts.push('galat=' + summary.error); }
		if (parts.length === 0) {
			return JSON.stringify(summary).slice(0, 80);
		}
		return parts.join(' · ');
	}

	function makeCell(text, className, title) {
		var td = document.createElement('td');
		if (className) {
			td.className = className;
		}
		td.textContent = text;
		if (title) {
			td.title = title;
		}
		return td;
	}

	function appendEventRow(ev) {
		if (!tableBody) {
			return;
		}
		if (emptyRow) {
			emptyRow.hidden = true;
		}

		var tr = document.createElement('tr');
		var timeRaw = String(ev.created_at || '');
		var timeShort = timeRaw.length >= 19 ? timeRaw.slice(11, 19) : (timeRaw || '-');
		var corr = String(ev.correlation_id || '-');
		var corrShort = corr.length > 14 ? corr.slice(0, 14) + '...' : corr;
		var routeText = String(ev.source_service || '?') + ' > ' + String(ev.target_service || '?');
		var proto = String(ev.protocol || 'REST').toUpperCase();
		var protoCls = (PROTO_META[proto] && PROTO_META[proto].cls) ? PROTO_META[proto].cls : 'proto-rest';

		tr.appendChild(makeCell(timeShort, 'mc-cell-mono tabular', timeRaw));
		tr.appendChild(makeCell(corrShort, 'mc-cell-mono', corr));
		tr.appendChild(makeCell(routeText, 'mc-cell-mono'));

		var tdProto = document.createElement('td');
		var protoSpan = document.createElement('span');
		protoSpan.className = 'proto-tag ' + protoCls;
		protoSpan.textContent = proto;
		tdProto.appendChild(protoSpan);
		tr.appendChild(tdProto);

		tr.appendChild(makeCell(String(ev.http_method || '') + ' ' + String(ev.endpoint || '/'), 'mc-cell-mono mc-cell-wrap'));

		var statusCode = parseInt(ev.http_status, 10) || 0;
		var tdStatus = document.createElement('td');
		var statusSpan = document.createElement('span');
		var statusCls = (statusCode >= 200 && statusCode < 300)
			? 'status-valid'
			: (statusCode >= 400 ? 'status-invalid' : 'status-neutral');
		statusSpan.className = 'status-label ' + statusCls + ' tabular';
		statusSpan.textContent = statusCode > 0 ? String(statusCode) : '-';
		tdStatus.appendChild(statusSpan);
		tr.appendChild(tdStatus);

		var hmac = String(ev.hmac_status || 'NA');
		var tdHmac = document.createElement('td');
		var hmacSpan = document.createElement('span');
		hmacSpan.className = 'status-label ' + (hmac === 'VALID' ? 'status-valid' : (hmac === 'INVALID' ? 'status-invalid' : 'status-neutral'));
		hmacSpan.textContent = hmac;
		tdHmac.appendChild(hmacSpan);
		tr.appendChild(tdHmac);

		tr.appendChild(makeCell(String(ev.idempotency_status || 'NA'), 'mc-cell-mono'));
		tr.appendChild(makeCell(String(parseInt(ev.latency_ms, 10) || 0) + ' ms', 'mc-cell-mono tabular'));
		tr.appendChild(makeCell(formatSummaryText(ev.payload_summary), 'mc-cell-wrap'));

		if (tableBody.firstChild) {
			tableBody.insertBefore(tr, tableBody.firstChild);
		} else {
			tableBody.appendChild(tr);
		}

		while (tableBody.children.length > MAX_ROWS) {
			tableBody.removeChild(tableBody.lastChild);
		}
	}

	function poll() {
		if (paused || document.hidden || inFlight) {
			return;
		}
		inFlight = true;
		var sep = streamUrl.indexOf('?') === -1 ? '?' : '&';
		var url = streamUrl + sep + 'after_id=' + encodeURIComponent(String(lastId));

		fetch(url, {
			method: 'GET',
			headers: { 'Accept': 'application/json' },
			cache: 'no-store'
		})
			.then(function (resp) {
				if (!resp.ok) {
					throw new Error('HTTP ' + resp.status);
				}
				return resp.json();
			})
			.then(function (data) {
				setError('');
				var events = Array.isArray(data.events) ? data.events : [];
				if (events.length > 0) {
					events.forEach(function (ev, idx) {
						appendEventRow(ev);
						seenCount += 1;
						// Limit pulse burst on initial load to avoid noisy animation storms.
						if (initialized || idx >= events.length - 4) {
							triggerPulse(ev);
						}
					});
				}
				if (typeof data.last_id === 'number' && data.last_id > lastId) {
					lastId = data.last_id;
				}
				initialized = true;
				updateKpis(data.kpi);
				setStatus('Terhubung · ' + (data.server_time ? String(data.server_time).slice(11, 19) : 'aktif'));
			})
			.catch(function () {
				setStatus('Terputus');
				setError('Gagal memuat arus telemetri. Mencoba ulang otomatis setiap 2 detik.');
			})
			.finally(function () {
				inFlight = false;
			});
	}

	function startTimer() {
		if (timerId !== null) {
			return;
		}
		timerId = window.setInterval(poll, POLL_MS);
	}

	function stopTimer() {
		if (timerId !== null) {
			window.clearInterval(timerId);
			timerId = null;
		}
	}

	if (pauseBtn) {
		pauseBtn.addEventListener('click', function () {
			paused = !paused;
			pauseBtn.setAttribute('aria-pressed', paused ? 'true' : 'false');
			if (pauseLabel) {
				pauseLabel.textContent = paused ? 'Lanjutkan pantau' : 'Jeda pantau';
			}
			if (paused) {
				stopTimer();
				setStatus('Dijeda');
			} else {
				setStatus('Memuat...');
				poll();
				startTimer();
			}
		});
	}

	document.addEventListener('visibilitychange', function () {
		if (document.hidden) {
			stopTimer();
		} else if (!paused) {
			poll();
			startTimer();
		}
	});

	setStatus('Memuat...');
	poll();
	startTimer();
})();
