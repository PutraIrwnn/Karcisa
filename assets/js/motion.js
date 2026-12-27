/*
 * TiketSync Signature Motion Engine (100% offline, zero dependencies).
 * - Hero stage spotlight parallax & editorial arrival
 * - 3D holographic foil tilt + printed stamp + one-shot confetti on PAID E-Tickets
 * - Cursor-tracked subtle specular sheen on event posters
 * - One-shot scroll-reveal & quota bar sweep (fails open if JS is disabled)
 * Respects prefers-reduced-motion: reduce.
 */
(function () {
	'use strict';

	// Mobile drawer toggle for Mission Control (always active, even under reduced motion)
	function initMobileNav() {
		var toggle = document.getElementById('mc-menu-toggle');
		var menu = document.getElementById('mc-nav-menu');
		if (!toggle || !menu) {
			return;
		}
		var labelEl = toggle.querySelector('[data-menu-label]');
		function setOpen(open) {
			menu.classList.toggle('is-open', open);
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (labelEl) {
				labelEl.textContent = open ? 'Tutup' : 'Menu';
			}
		}
		toggle.addEventListener('click', function () {
			setOpen(!menu.classList.contains('is-open'));
		});
		document.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape' && menu.classList.contains('is-open')) {
				setOpen(false);
				toggle.focus();
			}
		});
		window.addEventListener('resize', function () {
			if (window.innerWidth >= 1024 && menu.classList.contains('is-open')) {
				setOpen(false);
			}
		});
	}

	initMobileNav();

	// Auto-uppercase helper for order code inputs (preserves cursor & works with paste)
	function initAutoUppercase() {
		var inputs = Array.prototype.slice.call(document.querySelectorAll('[data-auto-uppercase]'));
		inputs.forEach(function (input) {
			input.addEventListener('input', function () {
				var raw = input.value;
				var upper = raw.toUpperCase();
				if (raw !== upper) {
					var start = input.selectionStart;
					var end = input.selectionEnd;
					input.value = upper;
					if (typeof start === 'number' && typeof end === 'number') {
						try { input.setSelectionRange(start, end); } catch (e) {}
					}
				}
			});
		});
	}

	// Smart @ domain suggestions for email inputs (touch & keyboard friendly)
	function initEmailSuggestions() {
		var DOMAINS = ['gmail.com', 'yahoo.com', 'outlook.com', 'icloud.com', 'hotmail.com'];
		var inputs = Array.prototype.slice.call(document.querySelectorAll('input[data-email-suggest]'));
		inputs.forEach(function (input) {
			var field = input.parentElement;
			if (!field) {
				return;
			}
			field.classList.add('has-email-suggest');

			var list = document.createElement('div');
			list.className = 'email-suggest-list';
			list.setAttribute('role', 'listbox');
			list.setAttribute('aria-label', 'Saran domain email');
			list.hidden = true;
			field.appendChild(list);

			var activeIdx = -1;
			var blurTimer = null;

			function cancelBlurClose() {
				if (blurTimer !== null) {
					window.clearTimeout(blurTimer);
					blurTimer = null;
				}
			}

			function closeList() {
				cancelBlurClose();
				list.hidden = true;
				list.innerHTML = '';
				activeIdx = -1;
			}

			function applyValue(fullEmail) {
				input.value = fullEmail;
				closeList();
				input.dispatchEvent(new Event('input', { bubbles: true }));
				input.dispatchEvent(new Event('change', { bubbles: true }));
				input.focus();
			}

			function updateHighlight(items) {
				items.forEach(function (btn, idx) {
					btn.classList.toggle('is-active', idx === activeIdx);
					btn.setAttribute('aria-selected', idx === activeIdx ? 'true' : 'false');
				});
			}

			function renderSuggestions() {
				var val = String(input.value || '').trim();
				var atPos = val.indexOf('@');
				if (atPos === -1 || val.indexOf('@', atPos + 1) !== -1) {
					closeList();
					return;
				}
				var local = val.slice(0, atPos);
				var typedDomain = val.slice(atPos + 1).toLowerCase();
				if (local === '') {
					closeList();
					return;
				}
				var matches = DOMAINS.filter(function (d) {
					return typedDomain === '' || (d.indexOf(typedDomain) === 0 && d !== typedDomain);
				});
				if (!matches.length) {
					closeList();
					return;
				}

				list.innerHTML = '';
				activeIdx = -1;
				matches.forEach(function (domain) {
					var full = local + '@' + domain;
					var btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'email-suggest-item';
					btn.setAttribute('role', 'option');
					btn.setAttribute('aria-selected', 'false');

					var spanLocal = document.createElement('span');
					spanLocal.className = 'email-suggest-local';
					spanLocal.textContent = local + '@';
					var spanDom = document.createElement('strong');
					spanDom.textContent = domain;
					btn.appendChild(spanLocal);
					btn.appendChild(spanDom);

					btn.addEventListener('pointerdown', function (ev) {
						ev.preventDefault();
						applyValue(full);
					});
					list.appendChild(btn);
				});
				list.hidden = false;
			}

			input.addEventListener('input', renderSuggestions);
			input.addEventListener('focus', function () {
				cancelBlurClose();
				renderSuggestions();
			});
			input.addEventListener('blur', function () {
				cancelBlurClose();
				blurTimer = window.setTimeout(closeList, 120);
			});
			input.addEventListener('keydown', function (ev) {
				if (list.hidden) {
					return;
				}
				var items = Array.prototype.slice.call(list.querySelectorAll('.email-suggest-item'));
				if (!items.length) {
					return;
				}
				if (ev.key === 'ArrowDown') {
					ev.preventDefault();
					activeIdx = (activeIdx + 1) % items.length;
					updateHighlight(items);
				} else if (ev.key === 'ArrowUp') {
					ev.preventDefault();
					activeIdx = (activeIdx - 1 + items.length) % items.length;
					updateHighlight(items);
				} else if (ev.key === 'Enter' && activeIdx >= 0) {
					ev.preventDefault();
					applyValue(items[activeIdx].textContent);
				} else if (ev.key === 'Escape') {
					closeList();
				}
			});
		});
	}

	initAutoUppercase();
	initEmailSuggestions();

	var prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	if (prefersReduced) {
		return;
	}

	document.documentElement.classList.add('motion-ready');

	var finePointer = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;

	// 1. Hero stage pointer parallax & spotlight drift
	function initHeroParallax() {
		var hero = document.querySelector('.hero-stage');
		if (!hero) {
			return;
		}
		var media = hero.querySelector('.hero-stage-media');
		var spotlight = hero.querySelector('.hero-spotlight');
		if (!finePointer) {
			return;
		}

		var rafId = 0;
		var tx = 0;
		var ty = 0;

		function render() {
			rafId = 0;
			hero.style.setProperty('--spot-x', (50 + tx * 28).toFixed(1) + '%');
			hero.style.setProperty('--spot-y', (45 + ty * 20).toFixed(1) + '%');
			if (media) {
				media.style.transform = 'scale(1.06) translate3d(' + (-tx * 12).toFixed(1) + 'px, ' + (-ty * 8).toFixed(1) + 'px, 0)';
			}
			if (spotlight) {
				spotlight.style.transform = 'perspective(800px) rotateX(' + (-ty * 5).toFixed(2) + 'deg) rotateY(' + (tx * 5).toFixed(2) + 'deg)';
			}
		}

		hero.addEventListener('pointermove', function (e) {
			var rect = hero.getBoundingClientRect();
			if (rect.width <= 0 || rect.height <= 0) {
				return;
			}
			tx = ((e.clientX - rect.left) / rect.width) - 0.5;
			ty = ((e.clientY - rect.top) / rect.height) - 0.5;
			if (!rafId) {
				rafId = window.requestAnimationFrame(render);
			}
		});

		hero.addEventListener('pointerleave', function () {
			tx = 0;
			ty = 0;
			if (!rafId) {
				rafId = window.requestAnimationFrame(render);
			}
		});
	}

	// 2. One-shot scroll reveal for catalog cards, saved tickets, and dashboard KPIs
	function initScrollReveal() {
		var targets = Array.prototype.slice.call(
			document.querySelectorAll('.event-grid > .event-card, .my-ticket-card, .mc-kpi')
		);
		if (!targets.length) {
			return;
		}

		if (typeof window.IntersectionObserver !== 'function') {
			targets.forEach(function (el) {
				el.classList.add('is-revealed');
			});
			return;
		}

		var io = new window.IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (!entry.isIntersecting) {
					return;
				}
				entry.target.classList.add('is-revealed');
				io.unobserve(entry.target);
			});
		}, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });

		targets.forEach(function (el, idx) {
			var delay = Math.min(idx % 4, 3) * 65;
			el.style.setProperty('--reveal-delay', delay + 'ms');
			el.classList.add('will-reveal');
			io.observe(el);
		});
	}

	// 3. One-shot celebratory confetti burst on newly opened PAID E-Ticket page
	function launchConfettiOnce(orderCode) {
		var key = 'ts_confetti_' + orderCode;
		try {
			if (window.sessionStorage && window.sessionStorage.getItem(key) === '1') {
				return;
			}
			if (window.sessionStorage) {
				window.sessionStorage.setItem(key, '1');
			}
		} catch (e) {
			// Ignore storage restrictions
		}

		var canvas = document.createElement('canvas');
		canvas.className = 'ts-confetti-canvas';
		canvas.setAttribute('aria-hidden', 'true');
		canvas.width = window.innerWidth;
		canvas.height = window.innerHeight;
		document.body.appendChild(canvas);

		var ctx = canvas.getContext('2d');
		if (!ctx) {
			canvas.remove();
			return;
		}

		var palette = ['#2563EB', '#38BDF8', '#16A34A', '#F59E0B', '#E2E8F0'];
		var particles = [];
		var count = 56;
		for (var i = 0; i < count; i++) {
			var fromLeft = i % 2 === 0;
			particles.push({
				x: fromLeft ? canvas.width * 0.2 : canvas.width * 0.8,
				y: canvas.height * 0.22,
				vx: (fromLeft ? 1 : -1) * (2.2 + Math.random() * 6.4) + (Math.random() - 0.5) * 2.5,
				vy: -(4.2 + Math.random() * 5.8),
				w: 5 + Math.random() * 6,
				h: 3 + Math.random() * 4,
				rot: Math.random() * Math.PI * 2,
				vrot: (Math.random() - 0.5) * 0.25,
				color: palette[i % palette.length],
				life: 1
			});
		}

		var start = null;
		var duration = 1800;

		function tick(now) {
			if (start === null) {
				start = now;
			}
			var elapsed = now - start;
			ctx.clearRect(0, 0, canvas.width, canvas.height);

			var alive = false;
			for (var i = 0; i < particles.length; i++) {
				var p = particles[i];
				p.vy += 0.22;
				p.vx *= 0.99;
				p.x += p.vx;
				p.y += p.vy;
				p.rot += p.vrot;
				p.life = Math.max(0, 1 - (elapsed / duration));
				if (p.life > 0.02 && p.y < canvas.height + 24) {
					alive = true;
					ctx.save();
					ctx.globalAlpha = Math.min(1, p.life * 1.4);
					ctx.translate(p.x, p.y);
					ctx.rotate(p.rot);
					ctx.fillStyle = p.color;
					ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h);
					ctx.restore();
				}
			}

			if (alive && elapsed < duration + 200) {
				window.requestAnimationFrame(tick);
			} else if (canvas.parentNode) {
				canvas.parentNode.removeChild(canvas);
			}
		}

		window.requestAnimationFrame(tick);
	}

	// 4. 3D Holographic Foil E-Ticket Pass + Printed Stamp
	function initTicketFoil() {
		var orderRoot = document.querySelector('[data-order-code][data-order-status]');
		var orderStatus = orderRoot ? String(orderRoot.getAttribute('data-order-status') || '') : '';
		var orderCode = orderRoot ? String(orderRoot.getAttribute('data-order-code') || '') : '';

		var tickets = Array.prototype.slice.call(document.querySelectorAll('.ticket-card'));
		if (!tickets.length) {
			return;
		}

		if (orderStatus === 'PAID' && orderCode !== '') {
			launchConfettiOnce(orderCode);
		}

		tickets.forEach(function (card, idx) {
			card.style.setProperty('--ticket-delay', (idx * 130) + 'ms');
			card.classList.add('is-ticket-entering');

			if (!card.querySelector('.ticket-foil-layer')) {
				var foil = document.createElement('div');
				foil.className = 'ticket-foil-layer';
				foil.setAttribute('aria-hidden', 'true');
				card.insertBefore(foil, card.firstChild);
			}

			// Add subtle verified ink stamp for active PAID tickets
			var topStub = card.querySelector('.ticket-stub-top');
			var isIssued = card.getAttribute('data-ticket-status') === 'ISSUED';
			if (orderStatus === 'PAID' && isIssued && topStub && !topStub.querySelector('.ticket-stamp')) {
				var stamp = document.createElement('span');
				stamp.className = 'ticket-stamp';
				stamp.setAttribute('aria-hidden', 'true');
				stamp.textContent = 'TERVERIFIKASI';
				topStub.appendChild(stamp);
			}

			window.setTimeout(function () {
				card.classList.add('is-foil-swept');
			}, 320 + idx * 160);

			if (!finePointer) {
				return;
			}

			var rafId = 0;
			var lastEvent = null;

			function applyTilt() {
				rafId = 0;
				if (!lastEvent) {
					return;
				}
				var rect = card.getBoundingClientRect();
				if (rect.width <= 0 || rect.height <= 0) {
					return;
				}
				var x = lastEvent.clientX - rect.left;
				var y = lastEvent.clientY - rect.top;
				var px = Math.max(0, Math.min(1, x / rect.width));
				var py = Math.max(0, Math.min(1, y / rect.height));
				// Keep tilt subtle (±5.5deg) so QR code remains crisp and scannable
				var rx = (0.5 - py) * 11;
				var ry = (px - 0.5) * 11;

				card.style.setProperty('--foil-x', (px * 100).toFixed(1) + '%');
				card.style.setProperty('--foil-y', (py * 100).toFixed(1) + '%');
				card.style.setProperty('--foil-angle', (110 + (px - 0.5) * 70).toFixed(1) + 'deg');
				card.style.transform = 'perspective(960px) rotateX(' + rx.toFixed(2) + 'deg) rotateY(' + ry.toFixed(2) + 'deg)';
				card.classList.add('is-tilting');
			}

			card.addEventListener('pointermove', function (e) {
				lastEvent = e;
				if (!rafId) {
					rafId = window.requestAnimationFrame(applyTilt);
				}
			});

			card.addEventListener('pointerleave', function () {
				lastEvent = null;
				if (rafId) {
					window.cancelAnimationFrame(rafId);
					rafId = 0;
				}
				card.classList.remove('is-tilting');
				card.style.transform = '';
			});
		});
	}

	// 5. Subtle cursor-tracked light sheen on event catalog posters
	function initPosterSheen() {
		if (!finePointer) {
			return;
		}
		var posters = Array.prototype.slice.call(document.querySelectorAll('.event-poster-wrap'));
		posters.forEach(function (wrap) {
			wrap.addEventListener('pointermove', function (e) {
				var rect = wrap.getBoundingClientRect();
				if (rect.width <= 0 || rect.height <= 0) {
					return;
				}
				var px = ((e.clientX - rect.left) / rect.width) * 100;
				var py = ((e.clientY - rect.top) / rect.height) * 100;
				wrap.style.setProperty('--sheen-x', px.toFixed(1) + '%');
				wrap.style.setProperty('--sheen-y', py.toFixed(1) + '%');
			});
		});
	}

	// 6. Filter chip transition feedback on catalog
	function initCatalogFilterPulse() {
		var chips = Array.prototype.slice.call(document.querySelectorAll('[data-filter-category]'));
		if (!chips.length) {
			return;
		}
		chips.forEach(function (chip) {
			chip.addEventListener('click', function () {
				var cards = Array.prototype.slice.call(document.querySelectorAll('.event-grid > .event-card:not([hidden])'));
				cards.forEach(function (card, idx) {
					card.classList.remove('is-filter-enter');
					void card.offsetWidth;
					card.style.setProperty('--reveal-delay', Math.min(idx, 4) * 45 + 'ms');
					card.classList.add('is-filter-enter');
				});
			});
		});
	}

	initHeroParallax();
	initScrollReveal();
	initTicketFoil();
	initPosterSheen();
	initCatalogFilterPulse();

	// 7. Branded Curtain Intro (1x per session on catalog landing, skippable)
	function initCurtainIntro() {
		var introEl = document.getElementById('karcisa-intro');
		if (!introEl) {
			return;
		}
		var seen = false;
		var wipedIn = false;
		try {
			seen = window.sessionStorage && window.sessionStorage.getItem('karcisa_intro_seen') === '1';
			wipedIn = window.sessionStorage && window.sessionStorage.getItem('karcisa_wipe_in') === '1';
		} catch (e) {}
		if (seen || wipedIn) {
			introEl.classList.add('is-done');
			return;
		}
		try {
			if (window.sessionStorage) {
				window.sessionStorage.setItem('karcisa_intro_seen', '1');
			}
		} catch (e) {}

		var dismissed = false;
		var timer = null;
		function dismiss() {
			if (dismissed) {
				return;
			}
			dismissed = true;
			if (timer !== null) {
				window.clearTimeout(timer);
				timer = null;
			}
			introEl.classList.add('is-leaving');
			window.setTimeout(function () {
				introEl.classList.add('is-done');
			}, 640);
		}
		var skipBtn = document.getElementById('karcisa-intro-skip');
		if (skipBtn) {
			skipBtn.addEventListener('click', dismiss);
		}
		introEl.addEventListener('click', function (ev) {
			if (ev.target === introEl) {
				dismiss();
			}
		});
		timer = window.setTimeout(dismiss, 880);
	}

	// 8. Cross-page horizontal ticket-wipe transition (Jelajahi acara <-> Tiket saya)
	function initPageWipe() {
		var wipeEl = document.getElementById('page-wipe');
		var wipeLabel = document.getElementById('page-wipe-label');
		if (!wipeEl) {
			return;
		}
		var arriving = false;
		try {
			arriving = window.sessionStorage && window.sessionStorage.getItem('karcisa_wipe_in') === '1';
			if (arriving) {
				window.sessionStorage.removeItem('karcisa_wipe_in');
			}
		} catch (e) {}
		if (arriving) {
			wipeEl.classList.add('is-instant-hold');
			window.requestAnimationFrame(function () {
				window.setTimeout(function () {
					wipeEl.classList.remove('is-instant-hold');
					wipeEl.classList.add('is-cleared');
				}, 50);
			});
		}

		var links = Array.prototype.slice.call(document.querySelectorAll('[data-page-wipe]'));
		links.forEach(function (link) {
			link.addEventListener('click', function (ev) {
				var href = link.getAttribute('href');
				if (!href || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button !== 0) {
					return;
				}
				ev.preventDefault();
				if (wipeLabel) {
					wipeLabel.textContent = link.getAttribute('data-page-wipe') || 'Karcisa';
				}
				try {
					if (window.sessionStorage) {
						window.sessionStorage.setItem('karcisa_wipe_in', '1');
					}
				} catch (e) {}
				wipeEl.classList.remove('is-cleared');
				wipeEl.classList.add('is-entering');
				window.setTimeout(function () {
					window.location.href = href;
				}, 180);
			});
		});
	}

	// 9. Hero 4-event vertical lineup auto-cycle
	function initHeroLineup() {
		var box = document.getElementById('hero-lineup');
		if (!box) {
			return;
		}
		var items = Array.prototype.slice.call(box.querySelectorAll('.hero-lineup-card'));
		if (items.length < 2) {
			return;
		}
		var idx = 0;
		var paused = false;
		box.addEventListener('mouseenter', function () { paused = true; });
		box.addEventListener('mouseleave', function () { paused = false; });
		items.forEach(function (item, i) {
			item.addEventListener('mouseenter', function () {
				idx = i;
				items.forEach(function (el, j) {
					el.classList.toggle('is-active', j === i);
				});
			});
		});
		window.setInterval(function () {
			if (paused || document.hidden) {
				return;
			}
			idx = (idx + 1) % items.length;
			items.forEach(function (el, j) {
				el.classList.toggle('is-active', j === idx);
			});
		}, 3600);
	}

	initCurtainIntro();
	initPageWipe();
	initHeroLineup();
})();
