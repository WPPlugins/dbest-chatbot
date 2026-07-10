/**
 * DBest ChatBot — Health Check admin panel.
 *
 * Three behaviors:
 *   1. "Phone home" toggle — optimistic AJAX flip of the daily-ping
 *      privacy setting. No spinner; next pageview hydrates from
 *      the saved option value.
 *   2. "Re-run checks" button — re-renders the 5-check health panel
 *      from a JSON payload returned by the dbestwp_run_health AJAX
 *      action.
 *   3. "Purge cache from every detected plugin" button — fires the
 *      dbestwp_purge_caches AJAX action and shows a summary alert.
 *
 * Hydration: wp_localize_script() drops nonce + ajaxUrl into
 * window.DBESTWP_HEALTH on the admin page. The bundle is small
 * enough to inline-render the results rather than fetch a partial.
 */
(function () {
	if (typeof window.DBESTWP_HEALTH === 'undefined') return;
	var nonce   = window.DBESTWP_HEALTH.nonce   || '';
	var ajaxUrl = window.DBESTWP_HEALTH.ajaxUrl || '';
	var panel  = document.getElementById('dbestwp-health-results');
	var recheck = document.getElementById('dbestwp-recheck-btn');
	var purge  = document.getElementById('dbestwp-purge-btn');
	var phoneHomeToggle = document.getElementById('dbestwp-phone-home-toggle');

	if (phoneHomeToggle) {
		phoneHomeToggle.addEventListener('change', function () {
			var fd = new FormData();
			fd.append('action',   'dbestwp_toggle_phone_home');
			fd.append('_wpnonce', nonce);
			// Opt-IN: checked = enabled. (Was 'disabled' under the old
			// opt-out model; flipped for WP.org guidelines 7 & 9.)
			fd.append('enabled',  phoneHomeToggle.checked ? '1' : '0');
			fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd });
		});
	}

	function setBusy(btn, label) {
		btn.disabled = true;
		btn.dataset._originalLabel = btn.dataset._originalLabel || btn.textContent;
		btn.textContent = label;
	}
	function clearBusy(btn) {
		btn.disabled = false;
		if (btn.dataset._originalLabel) btn.textContent = btn.dataset._originalLabel;
	}

	function escapeHtml(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	function renderResults(health) {
		var bd = { pass: '#10b981', warn: '#f59e0b', fail: '#dc2626', skip: '#9ca3af' };
		var ic = { pass: '✓', warn: '⚠', fail: '✕', skip: '–' };
		var html = '';
		(health.checks || []).forEach(function (c) {
			var color = bd[c.status] || bd.skip;
			html += '<div style="display:flex;gap:10px;padding:10px 0;border-bottom:1px solid #f3f4f6;">'
			     +    '<div style="flex:0 0 22px;color:' + color + ';font-weight:700;font-size:16px;line-height:1.2;">' + (ic[c.status] || '–') + '</div>'
			     +    '<div style="flex:1;min-width:0;">'
			     +      '<div style="font-weight:600;color:#111;font-size:13px;">' + escapeHtml(c.label) + '</div>'
			     +      '<div style="color:#555;font-size:12.5px;margin-top:2px;line-height:1.45;">' + escapeHtml(c.message) + '</div>'
			     +    '</div>'
			     +  '</div>';
		});
		if (panel) panel.innerHTML = html;
	}

	if (recheck) {
		recheck.addEventListener('click', function () {
			setBusy(recheck, 'Checking…');
			var fd = new FormData();
			fd.append('action', 'dbestwp_run_health');
			fd.append('_wpnonce', nonce);
			fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (j) { if (j.success) renderResults(j.data); })
				.finally(function () { clearBusy(recheck); });
		});
	}

	if (purge) {
		purge.addEventListener('click', function () {
			if (!confirm('Purge cache from every detected caching plugin?')) return;
			setBusy(purge, 'Purging…');
			var fd = new FormData();
			fd.append('action', 'dbestwp_purge_caches');
			fd.append('_wpnonce', nonce);
			fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					if (j.success) {
						var purged = (j.data.purged || [])
							.filter(function (p) { return p.status === 'purged'; })
							.map(function (p) { return p.name; });
						alert(purged.length ? 'Purged: ' + purged.join(', ') : 'No cache plugins responded — nothing to purge.');
						renderResults(j.data.health);
					}
				})
				.finally(function () { clearBusy(purge); });
		});
	}
})();
