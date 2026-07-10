/**
 * DBest ChatBot — Display Rules admin page.
 *
 * Wires the "Add URL rule" button so the merchant can keep tacking on
 * pattern → chatbot rows without re-saving the page first.
 *
 * Hydration model: wp_localize_script() drops the chatbot dropdown HTML
 * (already rendered + escaped server-side) into window.DBESTWP_RULES.
 * We just append a new <tr> referencing it. Keeps the dropdown options
 * 1:1 with what the PHP rendered on initial pageload — no race where
 * the JS picks up a stale workspace's chatbot list.
 */
(function () {
	if (typeof window.DBESTWP_RULES === 'undefined') return;
	var optionsHtml = window.DBESTWP_RULES.optionsHtml || '';
	var btn  = document.getElementById('dbestwp-add-rule-btn');
	var body = document.querySelector('#dbestwp-url-rules tbody');
	if (!btn || !body) return;

	btn.addEventListener('click', function () {
		var tr = document.createElement('tr');
		tr.innerHTML =
			'<td><input type="text" name="url_rule_pattern[]" value="" placeholder="/checkout*" style="width:100%;"></td>' +
			'<td><select name="url_rule_chatbot[]" style="width:100%;">' + optionsHtml + '</select></td>' +
			'<td><button type="button" class="button" onclick="this.closest(\'tr\').remove();">×</button></td>';
		body.appendChild(tr);
	});
})();
