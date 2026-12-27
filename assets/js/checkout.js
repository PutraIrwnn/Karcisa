/*
 * Express Checkout client helper (Stage Pass).
 * Pure client-side: quantity stepper (1..4), live total, and "Isi data contoh" form helper.
 * Never mutates server or database state.
 */
(function () {
	'use strict';

	function formatIdr(amount) {
		var num = Math.max(0, Math.round(Number(amount) || 0));
		return 'Rp ' + num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
	}

	function initCheckout() {
		var form = document.querySelector('[data-checkout-form]');
		if (!form) {
			return;
		}

		var qtyInput = form.querySelector('#qty');
		var stepButtons = form.querySelectorAll('[data-qty-step]');
		var tierRadios = form.querySelectorAll('input[name="tier_id"]');
		var totalEl = document.querySelector('[data-summary-total]');
		var qtySummaryEl = document.querySelector('[data-summary-qty]');
		var tierSummaryEl = document.querySelector('[data-summary-tier]');
		var unitSummaryEl = document.querySelector('[data-summary-unit]');
		var sampleBtn = form.querySelector('[data-sample-fill]');

		var minQty = parseInt(qtyInput ? qtyInput.getAttribute('min') : '1', 10) || 1;
		var maxQty = parseInt(qtyInput ? qtyInput.getAttribute('max') : '4', 10) || 4;

		function getSelectedTier() {
			for (var i = 0; i < tierRadios.length; i++) {
				if (tierRadios[i].checked && !tierRadios[i].disabled) {
					return tierRadios[i];
				}
			}
			return null;
		}

		function clampQty(raw) {
			var parsed = parseInt(raw, 10);
			if (isNaN(parsed)) {
				return minQty;
			}
			var tier = getSelectedTier();
			var avail = tier ? parseInt(tier.getAttribute('data-available') || String(maxQty), 10) : maxQty;
			var upper = Math.max(minQty, Math.min(maxQty, isNaN(avail) ? maxQty : avail));
			if (parsed < minQty) {
				return minQty;
			}
			if (parsed > upper) {
				return upper;
			}
			return parsed;
		}

		function syncSummary() {
			if (!qtyInput) {
				return;
			}
			var qty = clampQty(qtyInput.value);
			qtyInput.value = String(qty);

			var tier = getSelectedTier();
			var unitPrice = tier ? parseInt(tier.getAttribute('data-price') || '0', 10) : 0;
			var tierName = tier ? (tier.getAttribute('data-tier-name') || '-') : '-';
			var avail = tier ? parseInt(tier.getAttribute('data-available') || String(maxQty), 10) : maxQty;
			var upper = Math.max(minQty, Math.min(maxQty, isNaN(avail) ? maxQty : avail));

			if (tierSummaryEl) {
				tierSummaryEl.textContent = tierName;
			}
			if (unitSummaryEl) {
				unitSummaryEl.textContent = formatIdr(unitPrice);
			}
			if (qtySummaryEl) {
				qtySummaryEl.textContent = qty + ' tiket';
			}
			if (totalEl) {
				totalEl.textContent = formatIdr(unitPrice * qty);
			}

			for (var i = 0; i < stepButtons.length; i++) {
				var step = parseInt(stepButtons[i].getAttribute('data-qty-step') || '0', 10);
				if (step < 0) {
					stepButtons[i].disabled = qty <= minQty;
				} else if (step > 0) {
					stepButtons[i].disabled = qty >= upper;
				}
			}

			for (var j = 0; j < tierRadios.length; j++) {
				var label = tierRadios[j].closest('.tier-option');
				if (label) {
					label.classList.toggle('is-selected', tierRadios[j].checked && !tierRadios[j].disabled);
				}
			}

			var chRadios = form.querySelectorAll('input[name="channel"]');
			for (var c = 0; c < chRadios.length; c++) {
				var chLabel = chRadios[c].closest('.channel-radio');
				if (chLabel) {
					chLabel.classList.toggle('is-selected', chRadios[c].checked);
				}
			}

			var delRadios = form.querySelectorAll('input[name="delivery_channel"]');
			var phoneInput = form.querySelector('#buyer_phone');
			var waLabel = form.querySelector('[data-wa-required-label]');
			var isWa = false;
			for (var d = 0; d < delRadios.length; d++) {
				var dCard = delRadios[d].closest('.delivery-option');
				if (dCard) {
					dCard.classList.toggle('is-selected', delRadios[d].checked);
				}
				if (delRadios[d].checked && delRadios[d].value === 'WHATSAPP') {
					isWa = true;
				}
			}
			if (phoneInput && !phoneInput.disabled) {
				phoneInput.required = isWa;
			}
			if (waLabel) {
				waLabel.textContent = isWa ? '(wajib)' : '(opsional)';
				waLabel.classList.toggle('is-required', isWa);
			}
		}

		for (var i = 0; i < stepButtons.length; i++) {
			stepButtons[i].addEventListener('click', function (ev) {
				var delta = parseInt(ev.currentTarget.getAttribute('data-qty-step') || '0', 10);
				if (!qtyInput) {
					return;
				}
				var current = parseInt(qtyInput.value, 10) || minQty;
				qtyInput.value = String(clampQty(current + delta));
				syncSummary();
			});
		}

		if (qtyInput) {
			qtyInput.addEventListener('input', function () {
				var val = parseInt(qtyInput.value, 10);
				if (!isNaN(val)) {
					syncSummary();
				}
			});
			qtyInput.addEventListener('change', syncSummary);
		}

		for (var k = 0; k < tierRadios.length; k++) {
			tierRadios[k].addEventListener('change', syncSummary);
		}

		var channelRadios = form.querySelectorAll('input[name="channel"]');
		for (var m = 0; m < channelRadios.length; m++) {
			channelRadios[m].addEventListener('change', syncSummary);
		}

		var deliveryRadios = form.querySelectorAll('input[name="delivery_channel"]');
		for (var r = 0; r < deliveryRadios.length; r++) {
			deliveryRadios[r].addEventListener('change', syncSummary);
		}

		if (sampleBtn) {
			sampleBtn.addEventListener('click', function () {
				var nameEl = form.querySelector('#buyer_name');
				var emailEl = form.querySelector('#buyer_email');
				var phoneEl = form.querySelector('#buyer_phone');
				if (nameEl) {
					nameEl.value = 'Alya Pratama';
				}
				if (emailEl) {
					emailEl.value = 'alya.pratama@kampus.example';
				}
				if (phoneEl) {
					phoneEl.value = '081234567890';
				}
				var note = form.querySelector('[data-sample-note]');
				if (note) {
					note.textContent = 'Data contoh diisi ke formulir. Ubah sesuai kebutuhan sebelum memesan.';
				}
			});
		}

		syncSummary();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initCheckout);
	} else {
		initCheckout();
	}
})();
