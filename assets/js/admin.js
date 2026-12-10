/*
 * ArchonDigital AutoBlog — admin script.
 * Handles double-submit protection for diagnostics/provider forms and
 * toggles custom model input emphasis on the Providers screen.
 */
(function () {
	'use strict';

	var diagForm = document.querySelector('.adab-diag-form');
	if (diagForm) {
		diagForm.addEventListener('submit', function () {
			var button = diagForm.querySelector('.adab-diag-btn');
			if (button) {
				button.disabled = true;
				button.textContent = button.textContent.trim() + ' …';
			}
		});
	}

	var providerForms = document.querySelectorAll('.adab-providers-form, .adab-inline-form, .adab-generate-form');
	providerForms.forEach(function (form) {
		form.addEventListener('submit', function (event) {
			var submitter = event.submitter || form.querySelector('.adab-submit-btn');
			if (submitter && !submitter.disabled) {
				submitter.disabled = true;
				submitter.textContent = submitter.textContent.trim() + ' …';
			}
		});
	});

	var presetSelects = document.querySelectorAll('.adab-model-preset');
	presetSelects.forEach(function (select) {
		var provider = select.getAttribute('data-provider');
		var customInput = provider
			? document.querySelector('.adab-custom-model-input[data-provider="' + provider + '"]')
			: null;

		var sync = function () {
			if (!customInput) {
				return;
			}
			var isCustom = select.value === '__custom__';
			customInput.disabled = !isCustom;
		};

		sync();
		select.addEventListener('change', sync);
	});

	var modeRadios = document.querySelectorAll('.adab-gen-mode-radio');
	var researchOptions = document.getElementById('adab-research-options');
	if (modeRadios.length > 0 && researchOptions) {
		var syncResearchMode = function () {
			var checked = document.querySelector('.adab-gen-mode-radio:checked');
			var isWeb = checked && checked.value === 'web_research';
			if (isWeb) {
				researchOptions.classList.remove('is-hidden');
			} else {
				researchOptions.classList.add('is-hidden');
			}
		};

		syncResearchMode();
		modeRadios.forEach(function (radio) {
			radio.addEventListener('change', syncResearchMode);
		});
	}
})();
