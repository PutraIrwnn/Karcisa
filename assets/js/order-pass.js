/*
 * Order Pass & SyncPay client helpers (Stage Pass).
 * - Polls GET /order/{order_code}/status every 1500ms while HELD or PAID_PENDING_FULFILLMENT.
 * - Preserves ?k= token if present in window.location.search (alongside HttpOnly cookie).
 * - Intercepts the manual reconcile form POST so buyers stay in the HTML view.
 * - Drives live hold countdowns ([data-expires-at]) and copy buttons ([data-copy-text]).
 */
(function () {
	'use strict';

	var POLL_INTERVAL_MS = 1500;
	var PENDING_STATES = { HELD: true, PAID_PENDING_FULFILLMENT: true };

	function parseWibTimestamp(raw) {
		if (!raw) {
			return NaN;
		}
		var normalized = String(raw).trim().replace(' ', 'T');
		if (!/[zZ]|[+\-]\d{2}:\d{2}$/.test(normalized)) {
			normalized += '+07:00';
		}
		return Date.parse(normalized);
	}

	function initCountdowns() {
		var nodes = document.querySelectorAll('[data-expires-at]');
		if (!nodes.length) {
			return;
		}

		function updateAll() {
			var now = Date.now();
			for (var i = 0; i < nodes.length; i++) {
				var el = nodes[i];
				var targetMs = parseWibTimestamp(el.getAttribute('data-expires-at'));
				if (isNaN(targetMs)) {
					continue;
				}
				var diffSec = Math.max(0, Math.floor((targetMs - now) / 1000));
				if (diffSec === 0) {
					el.textContent = 'Waktu tahan berakhir';
					continue;
				}
				var mins = Math.floor(diffSec / 60);
				var secs = diffSec % 60;
				el.textContent = String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0');
			}
		}

		updateAll();
		var timer = window.setInterval(updateAll, 1000);
		window.addEventListener('beforeunload', function () {
			window.clearInterval(timer);
		});
	}

	function initCopyButtons() {
		var buttons = document.querySelectorAll('[data-copy-text]');
		for (var i = 0; i < buttons.length; i++) {
			buttons[i].addEventListener('click', function (ev) {
				var btn = ev.currentTarget;
				var text = btn.getAttribute('data-copy-text') || '';
				var labelEl = btn.querySelector('[data-copy-label-text]') || btn;
				var defaultLabel = btn.getAttribute('data-copy-label') || labelEl.textContent;
				if (!text) {
					return;
				}
				var onDone = function () {
					labelEl.textContent = 'Tersalin';
					window.setTimeout(function () {
						labelEl.textContent = defaultLabel;
					}, 2000);
				};
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(text).then(onDone, function () {
						fallbackCopy(text, onDone);
					});
				} else {
					fallbackCopy(text, onDone);
				}
			});
		}
	}

	function fallbackCopy(text, cb) {
		var area = document.createElement('textarea');
		area.value = text;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.left = '-9999px';
		document.body.appendChild(area);
		area.select();
		try {
			document.execCommand('copy');
			cb();
		} catch (e) {
			// Ignore copy failure silently
		}
		document.body.removeChild(area);
	}

	function appendAccessKey(url) {
		var params = new URLSearchParams(window.location.search);
		var k = params.get('k');
		if (!k) {
			return url;
		}
		var sep = url.indexOf('?') === -1 ? '?' : '&';
		return url + sep + 'k=' + encodeURIComponent(k);
	}

	function initOrderPoller() {
		var root = document.querySelector('[data-order-code][data-status-url]');
		if (!root) {
			return;
		}

		var status = root.getAttribute('data-order-status') || '';
		var statusUrl = appendAccessKey(root.getAttribute('data-status-url') || '');
		var liveNote = root.querySelector('[data-poll-note]');
		var reconcileForm = root.querySelector('[data-reconcile-form]');
		var reconcileBtn = reconcileForm ? reconcileForm.querySelector('button[type="submit"]') : null;
		var reconcileBtnLabel = reconcileBtn ? (reconcileBtn.querySelector('[data-btn-label]') || reconcileBtn) : null;
		var pollTimer = null;
		var inFlight = false;
		var stopped = false;

		function stopPolling() {
			stopped = true;
			if (pollTimer !== null) {
				window.clearInterval(pollTimer);
				pollTimer = null;
			}
		}

		function formatCheckedInLabel(raw) {
			if (!raw) {
				return 'Check-in terverifikasi';
			}
			var ms = parseWibTimestamp(raw);
			if (isNaN(ms)) {
				return String(raw);
			}
			var d = new Date(ms);
			var hh = String(d.getHours()).padStart(2, '0');
			var mm = String(d.getMinutes()).padStart(2, '0');
			return 'Masuk pukul ' + hh + '.' + mm + ' WIB';
		}

		function hasActiveIssuedTicket() {
			return root.querySelectorAll('.ticket-card[data-ticket-status="ISSUED"]').length > 0;
		}

		function spawnPaperSpecks(card) {
			var tear = card.querySelector('.ticket-tear');
			if (!tear) {
				return;
			}
			var holder = document.createElement('div');
			holder.className = 'ticket-tear-specks';
			holder.setAttribute('aria-hidden', 'true');
			var count = 10;
			for (var i = 0; i < count; i++) {
				var speck = document.createElement('span');
				speck.className = 'ticket-tear-speck';
				var leftPct = 8 + (i * (84 / (count - 1)));
				var delayMs = Math.round(90 + (i * 28));
				var dx = Math.round((Math.random() - 0.5) * 34);
				var dy = Math.round(22 + Math.random() * 34);
				var rot = Math.round((Math.random() - 0.5) * 320);
				var dur = Math.round(620 + Math.random() * 340);
				speck.style.left = leftPct + '%';
				speck.style.setProperty('--speck-delay', delayMs + 'ms');
				speck.style.setProperty('--speck-dx', dx + 'px');
				speck.style.setProperty('--speck-dy', dy + 'px');
				speck.style.setProperty('--speck-rot', rot + 'deg');
				speck.style.setProperty('--speck-dur', dur + 'ms');
				holder.appendChild(speck);
			}
			tear.appendChild(holder);
			window.setTimeout(function () {
				if (holder.parentNode) {
					holder.parentNode.removeChild(holder);
				}
			}, 1350);
		}

		function tearTicketCard(card, checkedInAt) {
			var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			card.setAttribute('data-ticket-status', 'CHECKED_IN');

			var badge = card.querySelector('[data-ticket-badge]');
			var badgeText = card.querySelector('[data-ticket-badge-text]');
			if (badge) {
				badge.classList.remove('status-valid');
				badge.classList.add('status-neutral');
			}
			if (badgeText) {
				badgeText.textContent = 'Sudah masuk';
			}
			var checkedInEl = card.querySelector('[data-ticket-checked-in]');
			if (checkedInEl) {
				checkedInEl.textContent = formatCheckedInLabel(checkedInAt);
			}

			if (reduced) {
				card.classList.add('is-torn');
				return;
			}
			if (navigator.vibrate) {
				try {
					navigator.vibrate([35, 25, 55]);
				} catch (e) {
					// Ignore unsupported vibrate
				}
			}
			card.classList.add('is-tearing');
			spawnPaperSpecks(card);
			window.setTimeout(function () {
				card.classList.remove('is-tearing');
				card.classList.add('is-torn');
			}, 1320);
		}

		function handleTicketStates(ticketList) {
			if (!Array.isArray(ticketList) || !ticketList.length) {
				return;
			}
			for (var i = 0; i < ticketList.length; i++) {
				var t = ticketList[i];
				if (!t || !t.ticket_public_id) {
					continue;
				}
				var card = root.querySelector('.ticket-card[data-ticket-public-id="' + String(t.ticket_public_id).replace(/"/g, '') + '"]');
				if (!card) {
					continue;
				}
				var prev = card.getAttribute('data-ticket-status') || '';
				var next = String(t.status || '');
				if (prev === 'ISSUED' && next === 'CHECKED_IN') {
					tearTicketCard(card, t.checked_in_at || '');
					if (liveNote) {
						liveNote.textContent = 'Tiket telah dipindai di pintu masuk. Selamat menikmati acara.';
					}
				} else if (prev === 'ISSUED' && next === 'VOIDED') {
					card.setAttribute('data-ticket-status', 'VOIDED');
					var vb = card.querySelector('[data-ticket-badge]');
					var vt = card.querySelector('[data-ticket-badge-text]');
					if (vb) {
						vb.classList.remove('status-valid');
						vb.classList.add('status-invalid');
					}
					if (vt) {
						vt.textContent = 'Dibatalkan';
					}
				}
			}
			if (!PENDING_STATES[status] && !hasActiveIssuedTicket()) {
				stopPolling();
			}
		}

		function handleStatusPayload(data) {
			if (!data || typeof data.status !== 'string') {
				return;
			}
			var nextStatus = data.status;
			if (PENDING_STATES[status] && (nextStatus === 'PAID' || !PENDING_STATES[nextStatus])) {
				stopPolling();
				if (liveNote) {
					liveNote.textContent = nextStatus === 'PAID'
						? 'Pembayaran diterima. Memuat tiket Anda.'
						: 'Status pesanan diperbarui. Memuat ulang halaman.';
				}
				window.location.reload();
				return;
			}
			if (nextStatus === 'PAID' && Array.isArray(data.tickets)) {
				handleTicketStates(data.tickets);
				return;
			}
			if (liveNote && PENDING_STATES[nextStatus]) {
				liveNote.textContent = nextStatus === 'PAID_PENDING_FULFILLMENT'
					? 'Pembayaran terkonfirmasi. Sedang menerbitkan tiket QR.'
					: 'Menunggu konfirmasi pembayaran. Memeriksa status secara berkala.';
			}
		}

		function fetchStatus() {
			if (stopped || inFlight || !statusUrl || document.hidden) {
				return;
			}
			inFlight = true;
			fetch(statusUrl, {
				method: 'GET',
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
				cache: 'no-store'
			})
				.then(function (resp) {
					if (!resp.ok) {
						throw new Error('HTTP ' + resp.status);
					}
					return resp.json();
				})
				.then(handleStatusPayload)
				.catch(function () {
					if (liveNote && PENDING_STATES[status]) {
						liveNote.textContent = 'Gagal memeriksa status otomatis. Gunakan tombol Sinkronkan status.';
					}
				})
				.finally(function () {
					inFlight = false;
				});
		}

		var shouldPollForTear = (status === 'PAID' && hasActiveIssuedTicket());
		if ((PENDING_STATES[status] || shouldPollForTear) && statusUrl) {
			pollTimer = window.setInterval(fetchStatus, shouldPollForTear ? 1800 : POLL_INTERVAL_MS);
			document.addEventListener('visibilitychange', function () {
				if (!document.hidden && !stopped) {
					fetchStatus();
				}
			});
			window.addEventListener('beforeunload', stopPolling);
		}

		if (reconcileForm) {
			reconcileForm.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var actionUrl = appendAccessKey(reconcileForm.getAttribute('action') || '');
				var body = new FormData(reconcileForm);
				var originalLabel = reconcileBtnLabel ? reconcileBtnLabel.textContent : '';
				if (reconcileBtn) {
					reconcileBtn.disabled = true;
				}
				if (reconcileBtnLabel) {
					reconcileBtnLabel.textContent = 'Menyinkronkan...';
				}
				fetch(actionUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
					body: body
				})
					.then(function (resp) {
						return resp.json().then(function (json) {
							return { ok: resp.ok, status: resp.status, json: json };
						});
					})
					.then(function (result) {
						if (result.json && result.json.status) {
							if (result.json.status !== status || result.json.status === 'PAID') {
								stopPolling();
								window.location.reload();
								return;
							}
							if (liveNote) {
								liveNote.textContent = 'Status saat ini masih ' + result.json.status + '.';
							}
						} else if (liveNote) {
							liveNote.textContent = 'Sinkronisasi gagal. Coba beberapa saat lagi.';
						}
					})
					.catch(function () {
						if (liveNote) {
							liveNote.textContent = 'Koneksi ke server gagal saat sinkronisasi.';
						}
					})
					.finally(function () {
						if (reconcileBtn) {
							reconcileBtn.disabled = false;
						}
						if (reconcileBtnLabel) {
							reconcileBtnLabel.textContent = originalLabel || 'Sinkronkan status';
						}
					});
			});
		}
	}

	function initPayStatusPoller() {
		var root = document.querySelector('[data-pay-poll-url][data-pay-status]');
		if (!root) {
			return;
		}

		var status = root.getAttribute('data-pay-status') || '';
		if (status !== 'PENDING') {
			return;
		}

		var pollUrl = root.getAttribute('data-pay-poll-url') || '';
		var processUrl = root.getAttribute('data-pay-process-url') || '';
		var returnUrl = root.getAttribute('data-pay-return-url') || '';
		var csrfName = root.getAttribute('data-csrf-name') || '';
		var csrfHash = root.getAttribute('data-csrf-hash') || '';
		var noteEl = root.querySelector('[data-pay-note]');
		var timer = null;
		var inFlight = false;
		var stopped = false;
		var failCount = 0;

		function stopPayPoll() {
			stopped = true;
			if (timer !== null) {
				window.clearInterval(timer);
				timer = null;
			}
		}

		function showPaymentSuccessOverlay(onComplete) {
			var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			if (reduced || document.querySelector('.ts-pay-overlay')) {
				onComplete();
				return;
			}
			var overlay = document.createElement('div');
			overlay.className = 'ts-pay-overlay';
			overlay.setAttribute('role', 'status');
			overlay.setAttribute('aria-live', 'polite');
			overlay.innerHTML =
				'<div class="ts-pay-overlay-card">'
				+ '<svg class="ts-pay-check" viewBox="0 0 64 64" width="64" height="64" fill="none" aria-hidden="true">'
				+ '<circle class="ts-pay-check-ring" cx="32" cy="32" r="28" stroke="#16A34A" stroke-width="3"/>'
				+ '<path class="ts-pay-check-mark" d="M20 33.5 28.5 42 44.5 24" stroke="#16A34A" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"/>'
				+ '</svg>'
				+ '<p class="ts-pay-overlay-title">Pembayaran terverifikasi</p>'
				+ '<p class="ts-pay-overlay-sub">Menerbitkan e-tiket kode QR Anda...</p>'
				+ '</div>';
			document.body.appendChild(overlay);
			window.requestAnimationFrame(function () {
				overlay.classList.add('is-visible');
			});
			window.setTimeout(onComplete, 1100);
		}

		function finishRedirect(nextStatus, targetUrl) {
			stopPayPoll();
			var dest = targetUrl || returnUrl;
			if (noteEl) {
				noteEl.textContent = nextStatus === 'PAID'
					? 'Pembayaran diterima oleh sistem. Mengalihkan ke halaman e-tiket...'
					: 'Status pembayaran diperbarui (' + nextStatus + '). Mengalihkan...';
			}
			if (nextStatus === 'PAID') {
				showPaymentSuccessOverlay(function () {
					window.location.assign(dest);
				});
				return;
			}
			window.location.assign(dest);
		}

		function triggerProcess() {
			if (!processUrl) {
				return Promise.resolve(null);
			}
			var params = new URLSearchParams();
			if (csrfName && csrfHash) {
				params.set(csrfName, csrfHash);
			}
			return fetch(processUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
				},
				body: params.toString()
			})
				.then(function (resp) {
					if (!resp.ok) {
						throw new Error('HTTP ' + resp.status);
					}
					return resp.json();
				});
		}

		function pollPayment() {
			if (stopped || inFlight || !pollUrl) {
				return;
			}
			inFlight = true;
			fetch(pollUrl, {
				method: 'GET',
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
				cache: 'no-store'
			})
				.then(function (resp) {
					if (!resp.ok) {
						throw new Error('HTTP ' + resp.status);
					}
					return resp.json();
				})
				.then(function (data) {
					failCount = 0;
					if (!data || !data.charge || typeof data.charge.status !== 'string') {
						return null;
					}
					var nextStatus = data.charge.status;
					if (nextStatus !== 'PENDING') {
						finishRedirect(nextStatus, data.redirect_url);
						return null;
					}
					if (data.should_process === true && processUrl) {
						if (noteEl) {
							noteEl.textContent = 'Menyelesaikan verifikasi pembayaran dengan sistem SyncPay...';
						}
						return triggerProcess().then(function (procData) {
							if (procData && procData.charge && procData.charge.status && procData.charge.status !== 'PENDING') {
								finishRedirect(procData.charge.status, procData.redirect_url || data.redirect_url);
							}
							return null;
						});
					}
					var rem = typeof data.remaining_verify_seconds === 'number' ? data.remaining_verify_seconds : 0;
					if (noteEl && rem > 0) {
						noteEl.textContent = 'Sistem SyncPay sedang memverifikasi transaksi Anda (perkiraan ' + rem + ' detik)...';
					}
					return null;
				})
				.catch(function () {
					failCount += 1;
					if (noteEl && failCount >= 3) {
						noteEl.textContent = 'Koneksi ke sistem pembayaran sedang terganggu. Mencoba ulang otomatis, atau muat ulang halaman.';
					}
				})
				.finally(function () {
					inFlight = false;
				});
		}

		timer = window.setInterval(pollPayment, POLL_INTERVAL_MS);
		window.addEventListener('beforeunload', stopPayPoll);
	}

	function init() {
		initCountdowns();
		initCopyButtons();
		initOrderPoller();
		initPayStatusPoller();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
