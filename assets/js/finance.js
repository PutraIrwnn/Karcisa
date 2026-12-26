/*
 * Admin Finance & Deduction Simulator (live recalculation without page reload).
 * Updates global totals and per-event net revenue rows as admin tweaks fee/tax rates.
 */
(function () {
	'use strict';

	var root = document.getElementById('finance-simulator');
	if (!root) {
		return;
	}

	var feeInput = document.getElementById('sim_fee_percent');
	var taxInput = document.getElementById('sim_tax_percent');
	var flatInput = document.getElementById('sim_flat_fee_idr');
	var resetBtn = document.getElementById('btn-sim-reset');

	var totalGrossEl = document.getElementById('fin-total-gross');
	var totalFeeEl = document.getElementById('fin-total-fee');
	var totalTaxEl = document.getElementById('fin-total-tax');
	var totalNetEl = document.getElementById('fin-total-net');
	var feeLabelEl = document.getElementById('fin-fee-sub');
	var taxLabelEl = document.getElementById('fin-tax-sub');
	var rows = Array.prototype.slice.call(root.querySelectorAll('[data-rev-row]'));

	var defaults = {
		fee: parseFloat(root.getAttribute('data-default-fee') || '5') || 0,
		tax: parseFloat(root.getAttribute('data-default-tax') || '10') || 0,
		flat: parseInt(root.getAttribute('data-default-flat') || '0', 10) || 0
	};

	function formatIdr(amount) {
		var n = Math.max(0, Math.round(amount));
		return 'Rp ' + n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
	}

	function clampNum(raw, minVal, maxVal) {
		var v = parseFloat(raw);
		if (isNaN(v)) {
			return minVal;
		}
		return Math.min(maxVal, Math.max(minVal, v));
	}

	function computeRow(gross, paidOrders, feePct, taxPct, flatIdr) {
		var pctFee = Math.round(gross * (feePct / 100));
		var flatTotal = (gross > 0 && paidOrders > 0) ? (paidOrders * flatIdr) : 0;
		var fee = pctFee + flatTotal;
		var tax = Math.round(gross * (taxPct / 100));
		var net = Math.max(0, gross - fee - tax);
		return { gross: gross, fee: fee, tax: tax, net: net };
	}

	function recalculate() {
		var feePct = clampNum(feeInput ? feeInput.value : defaults.fee, 0, 50);
		var taxPct = clampNum(taxInput ? taxInput.value : defaults.tax, 0, 50);
		var flatIdr = Math.round(clampNum(flatInput ? flatInput.value : defaults.flat, 0, 50000));

		var totalGross = 0;
		var totalOrders = 0;

		rows.forEach(function (tr) {
			var gross = parseInt(tr.getAttribute('data-gross') || '0', 10) || 0;
			var orders = parseInt(tr.getAttribute('data-orders') || '0', 10) || 0;
			var calc = computeRow(gross, orders, feePct, taxPct, flatIdr);

			totalGross += gross;
			totalOrders += orders;

			var feeCell = tr.querySelector('[data-col-fee]');
			var taxCell = tr.querySelector('[data-col-tax]');
			var netCell = tr.querySelector('[data-col-net]');
			if (feeCell) { feeCell.textContent = formatIdr(calc.fee); }
			if (taxCell) { taxCell.textContent = formatIdr(calc.tax); }
			if (netCell) { netCell.textContent = formatIdr(calc.net); }
		});

		// Match server-side tiketsync_calculate_settlement() by rounding totals once.
		var totals = computeRow(totalGross, totalOrders, feePct, taxPct, flatIdr);
		if (totalGrossEl) { totalGrossEl.textContent = formatIdr(totals.gross); }
		if (totalFeeEl) { totalFeeEl.textContent = formatIdr(totals.fee); }
		if (totalTaxEl) { totalTaxEl.textContent = formatIdr(totals.tax); }
		if (totalNetEl) { totalNetEl.textContent = formatIdr(totals.net); }
		if (feeLabelEl) {
			feeLabelEl.textContent = feePct.toString().replace('.', ',') + '% + ' + formatIdr(flatIdr) + '/pesanan';
		}
		if (taxLabelEl) {
			taxLabelEl.textContent = 'Pajak hiburan ' + taxPct.toString().replace('.', ',') + '%';
		}
	}

	[feeInput, taxInput, flatInput].forEach(function (el) {
		if (el) {
			el.addEventListener('input', recalculate);
		}
	});

	if (resetBtn) {
		resetBtn.addEventListener('click', function () {
			if (feeInput) { feeInput.value = String(defaults.fee); }
			if (taxInput) { taxInput.value = String(defaults.tax); }
			if (flatInput) { flatInput.value = String(defaults.flat); }
			recalculate();
		});
	}
})();
