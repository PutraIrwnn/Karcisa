/*
 * TiketSync Gate Scanner client logic.
 * Uses bundled offline html5-qrcode.min.js with facingMode="environment",
 * Web Audio API tones (pleasant chord for VALID, low double-buzz for rejected),
 * 2-second duplicate debounce, giant accessible verdict banner, and persistent
 * manual/USB barcode input fallback.
 */
(function () {
	'use strict';

	var form = document.getElementById('scan-form');
	if (!form) {
		return;
	}

	var eventSelect = document.getElementById('event_ref');
	var tokenInput = document.getElementById('qr_token');
	var submitBtn = document.getElementById('scan-submit-btn');
	var verdictBox = document.getElementById('scan-verdict');
	var verdictTitle = document.getElementById('scan-verdict-title');
	var verdictMsg = document.getElementById('scan-verdict-msg');
	var verdictDetail = document.getElementById('scan-verdict-detail');
	var auditBody = document.getElementById('scan-audit-body');
	var auditEmpty = document.getElementById('scan-audit-empty');
	var startCamBtn = document.getElementById('btn-camera-start');
	var stopCamBtn = document.getElementById('btn-camera-stop');
	var soundToggleBtn = document.getElementById('btn-sound-toggle');
	var mirrorToggleBtn = document.getElementById('btn-mirror-toggle');
	var readerEl = document.getElementById('qr-reader');
	var camStatusEl = document.getElementById('camera-status');

	var actionUrl = form.getAttribute('action') || '/gate/api/v1/checkin';
	var csrfName = form.getAttribute('data-csrf-name') || '';
	var csrfInput = null;
	if (csrfName) {
		var hiddenInputs = form.querySelectorAll('input[type="hidden"]');
		for (var i = 0; i < hiddenInputs.length; i++) {
			if (hiddenInputs[i].getAttribute('name') === csrfName) {
				csrfInput = hiddenInputs[i];
				break;
			}
		}
	}
	var csrfVal = csrfInput ? csrfInput.value : '';

	var scanner = null;
	var cameraRunning = false;
	var startPending = false;
	var stopRequested = false;
	var busy = false;
	var selectingEvent = false;
	var soundEnabled = true;
	var isMobileTouch = (navigator.maxTouchPoints > 1) && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent || '');
	var mirrorEnabled = !isMobileTouch;
	var audioCtx = null;
	var lastDecodedText = '';
	var lastDecodedAt = 0;
	var DEBOUNCE_MS = 2000;

	var icons = window.TiketSyncIcons || { svg: function () { return ''; } };

	function getAudioContext() {
		if (!soundEnabled) {
			return null;
		}
		var Ctx = window.AudioContext || window.webkitAudioContext;
		if (!Ctx) {
			return null;
		}
		if (!audioCtx) {
			audioCtx = new Ctx();
		}
		if (audioCtx.state === 'suspended' && typeof audioCtx.resume === 'function') {
			audioCtx.resume().catch(function () {});
		}
		return audioCtx;
	}

	function playTone(isValid) {
		var ctx = getAudioContext();
		if (!ctx) {
			return;
		}
		var now = ctx.currentTime;
		if (isValid) {
			// Pleasant ascending triad (C5 - E5 - G5)
			[523.25, 659.25, 783.99].forEach(function (freq, idx) {
				var osc = ctx.createOscillator();
				var gain = ctx.createGain();
				osc.type = 'triangle';
				osc.frequency.setValueAtTime(freq, now + idx * 0.06);
				gain.gain.setValueAtTime(0.001, now + idx * 0.06);
				gain.gain.exponentialRampToValueAtTime(0.14, now + idx * 0.06 + 0.02);
				gain.gain.exponentialRampToValueAtTime(0.001, now + idx * 0.06 + 0.24);
				osc.connect(gain);
				gain.connect(ctx.destination);
				osc.start(now + idx * 0.06);
				osc.stop(now + idx * 0.06 + 0.26);
			});
		} else {
			// Low double-buzz for DUPLICATE / INVALID / WRONG_EVENT / VOIDED
			[0, 0.16].forEach(function (offset) {
				var osc = ctx.createOscillator();
				var gain = ctx.createGain();
				osc.type = 'sawtooth';
				osc.frequency.setValueAtTime(165, now + offset);
				gain.gain.setValueAtTime(0.001, now + offset);
				gain.gain.exponentialRampToValueAtTime(0.12, now + offset + 0.015);
				gain.gain.exponentialRampToValueAtTime(0.001, now + offset + 0.12);
				osc.connect(gain);
				gain.connect(ctx.destination);
				osc.start(now + offset);
				osc.stop(now + offset + 0.13);
			});
		}
	}

	function setVerdict(kind, title, message, details) {
		if (!verdictBox || !verdictTitle || !verdictMsg || !verdictDetail) {
			return;
		}
		verdictBox.className = 'mc-verdict';
		if (kind === 'valid') {
			verdictBox.classList.add('is-valid');
			void verdictBox.offsetWidth;
			verdictBox.classList.add('is-pop');
		} else if (kind === 'rejected') {
			verdictBox.classList.add('is-rejected');
			void verdictBox.offsetWidth;
			verdictBox.classList.add('is-shake');
		}

		var iconName = kind === 'valid' ? 'check' : (kind === 'rejected' ? 'x-circle' : 'qr');
		verdictTitle.innerHTML = icons.svg(iconName, 24) + ' ';
		var titleSpan = document.createElement('span');
		titleSpan.textContent = title;
		verdictTitle.appendChild(titleSpan);

		verdictMsg.textContent = message;
		verdictDetail.textContent = '';

		if (Array.isArray(details)) {
			details.forEach(function (text) {
				if (!text) {
					return;
				}
				var span = document.createElement('span');
				span.textContent = text;
				verdictDetail.appendChild(span);
			});
		}
	}

	function verdictLabel(code) {
		var map = {
			VALID: 'VALID',
			DUPLICATE: 'DUPLIKAT',
			INVALID_SIGNATURE: 'TANDA TANGAN TIDAK VALID',
			WRONG_EVENT: 'SALAH ACARA',
			VOIDED: 'TIKET DIBATALKAN',
			NOT_FOUND: 'TIDAK DITEMUKAN'
		};
		return map[code] || String(code || 'DITOLAK');
	}

	function appendAuditRow(data, eventRefSelected) {
		if (!auditBody) {
			return;
		}
		if (auditEmpty) {
			auditEmpty.hidden = true;
		}
		var tr = document.createElement('tr');
		var now = new Date();
		var pad = function (n) { return n < 10 ? '0' + n : String(n); };
		var timeStr = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate())
			+ ' ' + pad(now.getHours()) + ':' + pad(now.getMinutes()) + ':' + pad(now.getSeconds());

		var tdTime = document.createElement('td');
		tdTime.className = 'mc-cell-mono';
		tdTime.textContent = timeStr;

		var tdTicket = document.createElement('td');
		tdTicket.className = 'mc-cell-mono';
		var pid = data.ticket && data.ticket.ticket_public_id ? String(data.ticket.ticket_public_id) : '-';
		tdTicket.textContent = pid.length > 12 ? pid.slice(0, 12) + '...' : pid;
		if (pid !== '-') {
			tdTicket.title = pid;
		}

		var tdEvent = document.createElement('td');
		tdEvent.textContent = eventRefSelected || '-';

		var tdVerdict = document.createElement('td');
		var badge = document.createElement('span');
		badge.className = 'status-label ' + (data.verdict === 'VALID' ? 'status-valid' : 'status-invalid');
		badge.textContent = String(data.verdict || 'ERROR');
		tdVerdict.appendChild(badge);

		var tdMsg = document.createElement('td');
		tdMsg.className = 'mc-cell-wrap';
		tdMsg.textContent = String(data.message || '-');

		tr.appendChild(tdTime);
		tr.appendChild(tdTicket);
		tr.appendChild(tdEvent);
		tr.appendChild(tdVerdict);
		tr.appendChild(tdMsg);

		if (auditBody.firstChild) {
			auditBody.insertBefore(tr, auditBody.firstChild);
		} else {
			auditBody.appendChild(tr);
		}
		while (auditBody.children.length > 25) {
			auditBody.removeChild(auditBody.lastChild);
		}
	}

	function submitToken(rawToken, source) {
		var cleanToken = String(rawToken || '').trim();
		var selectedEvent = eventSelect ? String(eventSelect.value || '').trim() : '';

		if (!cleanToken) {
			setVerdict('rejected', 'INPUT KOSONG', 'Masukkan atau pindai kode QR terlebih dahulu.', []);
			return;
		}
		if (!selectedEvent) {
			setVerdict('rejected', 'ACARA BELUM DIPILIH', 'Pilih acara aktif sebelum memverifikasi tiket.', []);
			return;
		}
		if (busy) {
			return;
		}

		busy = true;
		if (submitBtn) {
			submitBtn.disabled = true;
		}
		setVerdict('idle', 'MEMERIKSA TIKET', 'Memverifikasi tanda tangan HMAC dan status check-in.', []);

		var params = new URLSearchParams();
		params.set('qr_token', cleanToken);
		params.set('event_ref', selectedEvent);
		if (csrfName && csrfVal) {
			params.set(csrfName, csrfVal);
		}

		fetch(actionUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Accept': 'application/json',
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: params.toString()
		})
			.then(function (resp) {
				return resp.text().then(function (text) {
					var json = null;
					try {
						json = JSON.parse(text);
					} catch (e) {
						json = null;
					}
					return { status: resp.status, json: json };
				});
			})
			.then(function (res) {
				if (!res.json || typeof res.json.verdict === 'undefined') {
					playTone(false);
					if (res.status === 401 || res.status === 403) {
						setVerdict('rejected', 'SESI BERAKHIR ATAU DITOLAK', 'Silakan masuk kembali ke halaman staf untuk melanjutkan pemindaian (HTTP ' + res.status + ').', []);
						return false;
					}
					setVerdict('rejected', 'KESALAHAN SISTEM', 'Respons layanan gate tidak dapat dibaca (HTTP ' + res.status + ').', []);
					return false;
				}
				var data = res.json;
				var isValid = data.verdict === 'VALID' && data.ok === true;
				var details = [];
				if (data.ticket) {
					if (data.ticket.event_title_snapshot) {
						details.push('Acara tiket: ' + data.ticket.event_title_snapshot);
					}
					if (data.ticket.holder_name) {
						details.push('Pemegang: ' + data.ticket.holder_name);
					}
					if (data.ticket.tier_name_snapshot) {
						details.push('Kategori: ' + data.ticket.tier_name_snapshot);
					}
					if (data.ticket.order_code) {
						details.push('Pesanan: ' + data.ticket.order_code);
					}
					if (data.verdict === 'DUPLICATE' && data.ticket.checked_in_at) {
						details.push('Check-in pertama: ' + data.ticket.checked_in_at);
					}
				}
				playTone(isValid);
				setVerdict(
					isValid ? 'valid' : 'rejected',
					verdictLabel(data.verdict),
					String(data.message || ''),
					details
				);
				appendAuditRow(data, selectedEvent);
				return true;
			})
			.catch(function () {
				playTone(false);
				setVerdict('rejected', 'KONEKSI TERPUTUS', 'Tidak dapat menghubungi layanan check-in. Periksa jaringan lalu coba lagi.', []);
				return false;
			})
			.then(function (resolved) {
				busy = false;
				if (submitBtn) {
					submitBtn.disabled = false;
				}
				if (resolved && source === 'manual' && tokenInput) {
					tokenInput.value = '';
					tokenInput.focus();
				}
			});
	}

	function setCameraStatus(text) {
		if (camStatusEl) {
			camStatusEl.textContent = text;
		}
	}

	function restoreCameraPlaceholder() {
		if (!readerEl) {
			return;
		}
		readerEl.innerHTML = '';
		var wrap = document.createElement('div');
		wrap.className = 'mc-camera-placeholder';
		wrap.innerHTML = icons.svg('camera', 28);
		var label = document.createElement('span');
		label.textContent = 'Area pemindaian kamera';
		wrap.appendChild(label);
		readerEl.appendChild(wrap);
	}

	function stopCamera() {
		if (startPending) {
			stopRequested = true;
			setCameraStatus('Menghentikan kamera...');
			if (stopCamBtn) { stopCamBtn.disabled = true; }
			return;
		}
		if (!scanner || !cameraRunning) {
			if (startCamBtn) { startCamBtn.disabled = false; }
			if (stopCamBtn) { stopCamBtn.disabled = true; }
			restoreCameraPlaceholder();
			return;
		}
		scanner.stop()
			.catch(function () {})
			.finally(function () {
				cameraRunning = false;
				stopRequested = false;
				if (readerEl) { readerEl.classList.remove('is-scanning'); }
				if (startCamBtn) { startCamBtn.disabled = false; }
				if (stopCamBtn) { stopCamBtn.disabled = true; }
				restoreCameraPlaceholder();
				setCameraStatus('Kamera nonaktif. Input manual dan pemindai USB tetap aktif.');
			});
	}

	function startCamera() {
		if (cameraRunning || startPending) {
			return;
		}
		if (typeof window.Html5Qrcode !== 'function') {
			setCameraStatus('Pustaka pemindai kamera belum dimuat. Gunakan input manual atau USB.');
			return;
		}
		if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
			setCameraStatus('Kamera memerlukan HTTPS atau localhost. Gunakan input manual atau USB di bawah.');
			return;
		}
		if (!readerEl) {
			return;
		}

		// Prime audio context on user gesture so beep tones play reliably on mobile browsers.
		getAudioContext();

		// Clear placeholder DOM before html5-qrcode mounts <video> so Android flex layout never collapses it.
		readerEl.innerHTML = '';
		if (scanner) {
			try { scanner.clear(); } catch (e) {}
		}
		scanner = new window.Html5Qrcode('qr-reader');

		startPending = true;
		stopRequested = false;
		if (startCamBtn) { startCamBtn.disabled = true; }
		if (stopCamBtn) { stopCamBtn.disabled = false; }
		setCameraStatus('Meminta akses kamera belakang...');

		var scanConfig = {
			fps: 10,
			qrbox: function (viewfinderWidth, viewfinderHeight) {
				var minEdge = Math.min(viewfinderWidth || 240, viewfinderHeight || 240);
				var size = Math.max(140, Math.min(240, Math.floor(minEdge * 0.72)));
				return { width: size, height: size };
			}
		};

		var onDecode = function (decodedText) {
			if (selectingEvent || stopRequested) {
				return;
			}
			var now = Date.now();
			if (decodedText === lastDecodedText && (now - lastDecodedAt) < DEBOUNCE_MS) {
				return;
			}
			lastDecodedText = decodedText;
			lastDecodedAt = now;
			submitToken(decodedText, 'camera');
		};

		var onFrameMiss = function () {
			// Ignore frame-by-frame decode misses.
		};

		var ensureInlinePlayback = function () {
			if (!readerEl) { return; }
			var vid = readerEl.querySelector('video');
			if (!vid) { return; }
			vid.setAttribute('playsinline', '');
			vid.setAttribute('webkit-playsinline', '');
			vid.setAttribute('autoplay', '');
			vid.muted = true;
			if (typeof vid.play === 'function') {
				vid.play().catch(function () {});
			}
		};

		var onStarted = function () {
			startPending = false;
			cameraRunning = true;
			if (stopRequested) {
				stopCamera();
				return;
			}
			if (readerEl) { readerEl.classList.add('is-scanning'); }
			ensureInlinePlayback();
			window.setTimeout(ensureInlinePlayback, 250);
			if (stopCamBtn) { stopCamBtn.disabled = false; }
			setCameraStatus('Kamera aktif. Arahkan kode QR tiket ke bingkai pemindaian.');
		};

		var onStartFailed = function (err) {
			startPending = false;
			stopRequested = false;
			cameraRunning = false;
			if (startCamBtn) { startCamBtn.disabled = false; }
			if (stopCamBtn) { stopCamBtn.disabled = true; }
			restoreCameraPlaceholder();
			var errText = '';
			if (err) {
				errText = typeof err === 'string' ? err : (err.name || err.message || '');
			}
			setCameraStatus('Gagal membuka kamera' + (errText ? ' (' + errText + ')' : '') + '. Gunakan input manual atau USB.');
		};

		scanner.start({ facingMode: 'environment' }, scanConfig, onDecode, onFrameMiss)
			.then(onStarted)
			.catch(function (firstErr) {
				// Fallback for Android devices with virtual/depth cameras: enumerate and pick rear camera by ID.
				if (!window.Html5Qrcode || typeof window.Html5Qrcode.getCameras !== 'function') {
					onStartFailed(firstErr);
					return;
				}
				window.Html5Qrcode.getCameras()
					.then(function (devices) {
						if (!Array.isArray(devices) || devices.length === 0) {
							onStartFailed(firstErr);
							return;
						}
						var picked = devices[0];
						for (var idx = 0; idx < devices.length; idx++) {
							var lbl = String(devices[idx].label || '');
							if (/back|rear|environment|belakang/i.test(lbl)) {
								picked = devices[idx];
								break;
							}
						}
						scanner = new window.Html5Qrcode('qr-reader');
						return scanner.start(picked.id, scanConfig, onDecode, onFrameMiss).then(onStarted);
					})
					.catch(function (secondErr) {
						onStartFailed(secondErr || firstErr);
					});
			});
	}

	if (eventSelect) {
		var selectGuardTimer = null;
		var clearSelectGuard = function () {
			selectingEvent = false;
			if (selectGuardTimer !== null) {
				window.clearTimeout(selectGuardTimer);
				selectGuardTimer = null;
			}
		};
		var armSelectGuard = function () {
			selectingEvent = true;
			if (selectGuardTimer !== null) {
				window.clearTimeout(selectGuardTimer);
			}
			selectGuardTimer = window.setTimeout(clearSelectGuard, 3000);
		};
		eventSelect.addEventListener('pointerdown', armSelectGuard);
		eventSelect.addEventListener('focus', armSelectGuard);
		eventSelect.addEventListener('keydown', armSelectGuard);
		eventSelect.addEventListener('blur', clearSelectGuard);
		eventSelect.addEventListener('change', function () {
			clearSelectGuard();
			lastDecodedText = '';
			lastDecodedAt = 0;
		});
	}

	form.addEventListener('submit', function (ev) {
		ev.preventDefault();
		getAudioContext();
		submitToken(tokenInput ? tokenInput.value : '', 'manual');
	});

	if (startCamBtn) {
		startCamBtn.addEventListener('click', startCamera);
	}
	if (stopCamBtn) {
		stopCamBtn.addEventListener('click', stopCamera);
	}
	if (soundToggleBtn) {
		soundToggleBtn.addEventListener('click', function () {
			soundEnabled = !soundEnabled;
			soundToggleBtn.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
			var label = soundToggleBtn.querySelector('[data-sound-label]');
			if (label) {
				label.textContent = soundEnabled ? 'Suara aktif' : 'Suara senyap';
			}
		});
	}

	function syncMirrorUi() {
		if (readerEl) {
			readerEl.classList.toggle('is-mirrored', mirrorEnabled);
		}
		if (mirrorToggleBtn) {
			mirrorToggleBtn.setAttribute('aria-pressed', mirrorEnabled ? 'true' : 'false');
			var mLabel = mirrorToggleBtn.querySelector('[data-mirror-label]');
			if (mLabel) {
				mLabel.textContent = mirrorEnabled ? 'Cermin aktif' : 'Cermin mati';
			}
		}
	}

	syncMirrorUi();
	if (mirrorToggleBtn) {
		mirrorToggleBtn.addEventListener('click', function () {
			mirrorEnabled = !mirrorEnabled;
			syncMirrorUi();
		});
	}

	window.addEventListener('beforeunload', function () {
		if (scanner && cameraRunning) {
			try { scanner.stop(); } catch (e) {}
		}
	});
})();
