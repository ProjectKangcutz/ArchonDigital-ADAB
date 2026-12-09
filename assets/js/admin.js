/*
 * ArchonDigital AutoBlog — admin script (Stage 1).
 * Only enhancement: mark the diagnostics submit button busy on submit so
 * a double-click cannot fire the re-check twice.
 */
(function () {
	'use strict';

	var form = document.querySelector('.adab-diag-form');
	if (!form) {
		return;
	}

	form.addEventListener('submit', function () {
		var button = form.querySelector('.adab-diag-btn');
		if (button) {
			button.disabled = true;
			button.textContent = button.textContent.trim() + ' …';
		}
	});
})();
