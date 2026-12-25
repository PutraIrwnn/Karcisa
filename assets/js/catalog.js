(function () {
	'use strict';

	var searchInput = document.getElementById('catalog-search');
	var chipButtons = Array.prototype.slice.call(document.querySelectorAll('[data-filter-category]'));
	var cards = Array.prototype.slice.call(document.querySelectorAll('.event-grid > .event-card[data-category]'));
	var emptyMsg = document.getElementById('catalog-filter-empty');
	var resetBtn = document.getElementById('catalog-filter-reset');
	var countEl = document.getElementById('catalog-visible-count');

	if (!cards.length) {
		return;
	}

	var activeCat = 'all';

	function applyFilters() {
		var query = searchInput ? String(searchInput.value || '').trim().toLowerCase() : '';
		var visible = 0;

		cards.forEach(function (card) {
			var cat = String(card.getAttribute('data-category') || 'lainnya');
			var haystack = String(card.getAttribute('data-search') || '').toLowerCase();
			var matchCat = (activeCat === 'all') || (cat === activeCat);
			var matchQuery = (query === '') || (haystack.indexOf(query) !== -1);
			var show = matchCat && matchQuery;
			card.hidden = !show;
			if (show) {
				visible += 1;
			}
		});

		if (emptyMsg) {
			emptyMsg.hidden = visible > 0;
		}
		if (countEl) {
			countEl.textContent = visible + ' acara ditampilkan';
		}
	}

	chipButtons.forEach(function (btn) {
		btn.addEventListener('click', function () {
			activeCat = String(btn.getAttribute('data-filter-category') || 'all');
			chipButtons.forEach(function (other) {
				var isCurrent = other === btn;
				other.classList.toggle('is-active', isCurrent);
				other.setAttribute('aria-pressed', isCurrent ? 'true' : 'false');
			});
			applyFilters();
		});
	});

	if (searchInput) {
		searchInput.addEventListener('input', applyFilters);
	}

	if (resetBtn) {
		resetBtn.addEventListener('click', function () {
			activeCat = 'all';
			if (searchInput) {
				searchInput.value = '';
			}
			chipButtons.forEach(function (btn) {
				var isAll = btn.getAttribute('data-filter-category') === 'all';
				btn.classList.toggle('is-active', isAll);
				btn.setAttribute('aria-pressed', isAll ? 'true' : 'false');
			});
			applyFilters();
		});
	}
})();
