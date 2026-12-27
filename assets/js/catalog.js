(function () {
	'use strict';

	var searchWrap = document.getElementById('hero-search-wrap');
	var searchForm = document.getElementById('catalog-search-form');
	var searchInput = document.getElementById('catalog-search');
	var clearBtn = document.getElementById('catalog-search-clear');
	var dropdown = document.getElementById('catalog-search-dropdown');
	var feedbackBar = document.getElementById('catalog-search-feedback');
	var feedbackText = document.getElementById('catalog-search-feedback-text');
	var resetInline = document.getElementById('catalog-search-reset-inline');
	var toastEl = document.getElementById('catalog-toast');

	var chipButtons = Array.prototype.slice.call(document.querySelectorAll('[data-filter-category]'));
	var cards = Array.prototype.slice.call(document.querySelectorAll('.event-grid > .event-card[data-category]'));
	var emptyMsg = document.getElementById('catalog-filter-empty');
	var resetBtn = document.getElementById('catalog-filter-reset');
	var countEl = document.getElementById('catalog-visible-count');

	if (!cards.length) {
		return;
	}

	var eventsData = cards.map(function (card) {
		return {
			card: card,
			cat: String(card.getAttribute('data-category') || 'lainnya'),
			catLabel: String(card.getAttribute('data-category-label') || ''),
			title: String(card.getAttribute('data-title') || ''),
			venue: String(card.getAttribute('data-venue') || ''),
			date: String(card.getAttribute('data-date') || ''),
			price: String(card.getAttribute('data-price') || ''),
			img: String(card.getAttribute('data-img') || ''),
			url: String(card.getAttribute('data-url') || '#'),
			search: String(card.getAttribute('data-search') || '').toLowerCase()
		};
	});

	var activeCat = 'all';
	var ddActiveIdx = -1;
	var toastTimer = null;

	function showToast(message, isError) {
		if (!toastEl) {
			return;
		}
		toastEl.textContent = message;
		toastEl.classList.toggle('is-error', !!isError);
		toastEl.classList.add('is-show');
		if (toastTimer !== null) {
			window.clearTimeout(toastTimer);
		}
		toastTimer = window.setTimeout(function () {
			toastEl.classList.remove('is-show');
		}, 3200);
	}

	function matchEvents(rawQuery, catFilter) {
		var q = String(rawQuery || '').trim().toLowerCase();
		var prefix = [];
		var partial = [];
		eventsData.forEach(function (ev) {
			if (catFilter && catFilter !== 'all' && ev.cat !== catFilter) {
				return;
			}
			if (q === '') {
				prefix.push(ev);
				return;
			}
			if (ev.title.toLowerCase().indexOf(q) === 0 || ev.catLabel.toLowerCase().indexOf(q) === 0) {
				prefix.push(ev);
			} else if (ev.search.indexOf(q) !== -1) {
				partial.push(ev);
			}
		});
		return prefix.concat(partial);
	}

	function appendHighlightedTitle(el, text, query) {
		el.textContent = '';
		var q = String(query || '').trim();
		if (q === '') {
			el.textContent = text;
			return;
		}
		var pos = text.toLowerCase().indexOf(q.toLowerCase());
		if (pos === -1) {
			el.textContent = text;
			return;
		}
		if (pos > 0) {
			el.appendChild(document.createTextNode(text.slice(0, pos)));
		}
		var mark = document.createElement('mark');
		mark.textContent = text.slice(pos, pos + q.length);
		el.appendChild(mark);
		if (pos + q.length < text.length) {
			el.appendChild(document.createTextNode(text.slice(pos + q.length)));
		}
	}

	function closeDropdown() {
		if (!dropdown || !searchInput) {
			return;
		}
		dropdown.hidden = true;
		dropdown.innerHTML = '';
		ddActiveIdx = -1;
		searchInput.setAttribute('aria-expanded', 'false');
	}

	function updateDropdownActive(items) {
		items.forEach(function (item, idx) {
			item.classList.toggle('is-active', idx === ddActiveIdx);
			item.setAttribute('aria-selected', idx === ddActiveIdx ? 'true' : 'false');
		});
	}

	function renderDropdown(rawQuery) {
		if (!dropdown || !searchInput) {
			return;
		}
		var q = String(rawQuery || '').trim();
		var results = matchEvents(q, 'all');

		dropdown.innerHTML = '';
		ddActiveIdx = -1;

		if (!results.length) {
			var empty = document.createElement('div');
			empty.className = 'search-dd-empty';
			var strong = document.createElement('strong');
			strong.textContent = 'Acara "' + q + '" tidak ditemukan';
			var hint = document.createElement('span');
			hint.textContent = 'Coba kata kunci lain seperti konser, seminar, indie, atau workshop.';
			empty.appendChild(strong);
			empty.appendChild(hint);
			dropdown.appendChild(empty);
		} else {
			results.forEach(function (ev) {
				var a = document.createElement('a');
				a.className = 'search-dd-item';
				a.href = ev.url;
				a.setAttribute('role', 'option');
				a.setAttribute('aria-selected', 'false');

				if (ev.img) {
					var img = document.createElement('img');
					img.className = 'search-dd-thumb';
					img.src = ev.img;
					img.alt = '';
					a.appendChild(img);
				}

				var body = document.createElement('div');
				body.className = 'search-dd-body';
				var titleEl = document.createElement('span');
				titleEl.className = 'search-dd-title';
				appendHighlightedTitle(titleEl, ev.title, q);
				var metaEl = document.createElement('span');
				metaEl.className = 'search-dd-meta';
				metaEl.textContent = [ev.date, ev.venue, ev.catLabel].filter(Boolean).join(' · ');
				body.appendChild(titleEl);
				body.appendChild(metaEl);

				a.appendChild(body);
				if (ev.price) {
					var priceEl = document.createElement('span');
					priceEl.className = 'search-dd-price tabular';
					priceEl.textContent = ev.price;
					a.appendChild(priceEl);
				}

				a.addEventListener('pointerdown', function (evMouse) {
					evMouse.preventDefault();
					window.location.href = ev.url;
				});
				dropdown.appendChild(a);
			});
		}

		dropdown.hidden = false;
		searchInput.setAttribute('aria-expanded', 'true');
	}

	function applyFilters(withToast) {
		var query = searchInput ? String(searchInput.value || '').trim() : '';
		var matches = matchEvents(query, activeCat);
		var visibleSet = [];
		matches.forEach(function (ev) {
			visibleSet.push(ev.card);
		});

		cards.forEach(function (card) {
			card.hidden = visibleSet.indexOf(card) === -1;
		});

		if (emptyMsg) {
			emptyMsg.hidden = matches.length > 0;
		}
		if (countEl) {
			countEl.textContent = matches.length + ' acara ditampilkan';
		}
		if (feedbackBar && feedbackText) {
			if (query !== '') {
				feedbackBar.hidden = false;
				if (matches.length > 0) {
					feedbackBar.className = 'search-feedback is-found';
					feedbackText.textContent = 'Menampilkan ' + matches.length + ' acara untuk "' + query + '".';
				} else {
					feedbackBar.className = 'search-feedback is-empty';
					feedbackText.textContent = 'Acara "' + query + '" tidak ditemukan.';
				}
			} else {
				feedbackBar.hidden = true;
			}
		}
		if (withToast && query !== '') {
			if (matches.length > 0) {
				showToast('Ditemukan ' + matches.length + ' acara untuk "' + query + '".', false);
			} else {
				showToast('Acara "' + query + '" tidak ditemukan.', true);
			}
		}
	}

	function resetAllFilters() {
		activeCat = 'all';
		if (searchInput) {
			searchInput.value = '';
		}
		if (clearBtn) {
			clearBtn.hidden = true;
		}
		chipButtons.forEach(function (btn) {
			var isAll = btn.getAttribute('data-filter-category') === 'all';
			btn.classList.toggle('is-active', isAll);
			btn.setAttribute('aria-pressed', isAll ? 'true' : 'false');
		});
		closeDropdown();
		applyFilters(false);
	}

	chipButtons.forEach(function (btn) {
		btn.addEventListener('click', function () {
			activeCat = String(btn.getAttribute('data-filter-category') || 'all');
			chipButtons.forEach(function (other) {
				var isCurrent = other === btn;
				other.classList.toggle('is-active', isCurrent);
				other.setAttribute('aria-pressed', isCurrent ? 'true' : 'false');
			});
			applyFilters(false);
		});
	});

	if (searchInput) {
		searchInput.addEventListener('focus', function () {
			renderDropdown(searchInput.value);
		});
		searchInput.addEventListener('input', function () {
			var val = String(searchInput.value || '');
			if (clearBtn) {
				clearBtn.hidden = val.length === 0;
			}
			renderDropdown(val);
			applyFilters(false);
		});
		searchInput.addEventListener('keydown', function (ev) {
			var items = dropdown ? Array.prototype.slice.call(dropdown.querySelectorAll('.search-dd-item')) : [];
			if (ev.key === 'ArrowDown' && items.length) {
				ev.preventDefault();
				ddActiveIdx = (ddActiveIdx + 1) % items.length;
				updateDropdownActive(items);
			} else if (ev.key === 'ArrowUp' && items.length) {
				ev.preventDefault();
				ddActiveIdx = (ddActiveIdx - 1 + items.length) % items.length;
				updateDropdownActive(items);
			} else if (ev.key === 'Escape') {
				closeDropdown();
			} else if (ev.key === 'Enter' && ddActiveIdx >= 0 && items[ddActiveIdx]) {
				ev.preventDefault();
				window.location.href = items[ddActiveIdx].getAttribute('href');
			}
		});
	}

	if (searchForm) {
		searchForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var q = searchInput ? String(searchInput.value || '').trim() : '';
			if (q !== '') {
				activeCat = 'all';
				chipButtons.forEach(function (btn) {
					var isAll = btn.getAttribute('data-filter-category') === 'all';
					btn.classList.toggle('is-active', isAll);
					btn.setAttribute('aria-pressed', isAll ? 'true' : 'false');
				});
			}
			closeDropdown();
			applyFilters(true);
			var target = document.getElementById('jadwal-acara');
			if (target && typeof target.scrollIntoView === 'function') {
				target.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		});
	}

	if (clearBtn) {
		clearBtn.addEventListener('click', function () {
			resetAllFilters();
			if (searchInput) {
				searchInput.focus();
			}
		});
	}
	if (resetBtn) {
		resetBtn.addEventListener('click', resetAllFilters);
	}
	if (resetInline) {
		resetInline.addEventListener('click', resetAllFilters);
	}

	document.addEventListener('pointerdown', function (ev) {
		if (searchWrap && !searchWrap.contains(ev.target)) {
			closeDropdown();
		}
	});
})();
