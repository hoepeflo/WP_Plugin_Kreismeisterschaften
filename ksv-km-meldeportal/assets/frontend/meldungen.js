/* KM-Portal: Statusfilter der öffentlichen Meldungsübersicht ([kmm_meldungen]). */
(function () {
	'use strict';
	document.querySelectorAll('.kmm-mue').forEach(function (box) {
		var filter = box.querySelector('.kmm-mue-filter');
		if (!filter) {
			return;
		}
		filter.hidden = false;
		filter.addEventListener('click', function (e) {
			var knopf = e.target.closest('button');
			if (!knopf) {
				return;
			}
			filter.querySelectorAll('button').forEach(function (b) {
				b.setAttribute('aria-pressed', b === knopf ? 'true' : 'false');
			});
			box.querySelectorAll('tbody tr').forEach(function (tr) {
				tr.hidden = knopf.dataset.status !== '' && tr.dataset.status !== knopf.dataset.status;
			});
		});
	});
})();
