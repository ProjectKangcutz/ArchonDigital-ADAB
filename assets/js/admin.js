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

	var providerForms = document.querySelectorAll('.adab-providers-form, .adab-inline-form, .adab-generate-form, .adab-bulk-create-form, .adab-publishing-form, .adab-publish-now-form, .adab-bulk-schedule-form, .adab-pub-settings-form, .adab-seo-analyze-form, .adab-seo-meta-form, .adab-seo-settings-form, .adab-license-form');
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

	var monitor = document.getElementById('adab-bulk-monitor');
	if (monitor && typeof window.fetch === 'function') {
		var batchId = parseInt(monitor.getAttribute('data-batch-id') || '0', 10);
		var batchStatus = monitor.getAttribute('data-batch-status') || '';
		var ajaxUrl = monitor.getAttribute('data-ajax-url') || '';
		var ajaxNonce = monitor.getAttribute('data-ajax-nonce') || '';
		var cronDisabled = monitor.getAttribute('data-wp-cron-disabled') === '1';
		var progressFill = document.getElementById('adab-batch-progress-fill');
		var liveStatusEl = document.getElementById('adab-live-status');
		var stepBtn = document.getElementById('adab-process-next-job-btn');

		if (progressFill) {
			var initialPct = parseInt(progressFill.getAttribute('data-progress') || '0', 10);
			progressFill.style.width = Math.max(0, Math.min(100, initialPct)) + '%';
		}

		var isStepping = false;
		var isPolling = false;
		var stopped = false;

		var isRunnableStatus = function (status) {
			return status === 'pending' || status === 'running';
		};

		var isTerminalOrPaused = function (status) {
			return status === 'paused'
				|| status === 'cancelling'
				|| status === 'cancelled'
				|| status === 'completed'
				|| status === 'completed_with_errors';
		};

		var setLiveText = function (text) {
			if (liveStatusEl) {
				liveStatusEl.textContent = text;
			}
		};

		var applyBatchSnapshot = function (data) {
			if (!data || !data.batch) {
				return;
			}
			var b = data.batch;
			var total = parseInt(b.total_jobs || 0, 10);
			var done = parseInt(b.completed_jobs || 0, 10)
				+ parseInt(b.failed_jobs || 0, 10)
				+ parseInt(b.cancelled_jobs || 0, 10);
			var pct = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;

			batchStatus = String(b.status || '');
			monitor.setAttribute('data-batch-status', batchStatus);

			if (progressFill) {
				progressFill.style.width = pct + '%';
			}

			var badge = document.getElementById('adab-batch-status-badge');
			if (badge) {
				badge.textContent = batchStatus.replace(/_/g, ' ').replace(/\b\w/g, function (c) {
					return c.toUpperCase();
				});
			}

			if (isTerminalOrPaused(batchStatus)) {
				stopped = true;
			}
		};

		var pollStatus = function () {
			if (stopped || isPolling || !ajaxUrl || !ajaxNonce || batchId <= 0) {
				return Promise.resolve(null);
			}
			isPolling = true;
			var url = ajaxUrl
				+ '?action=adab_bulk_batch_status'
				+ '&batch_id=' + encodeURIComponent(String(batchId))
				+ '&nonce=' + encodeURIComponent(ajaxNonce);

			return window.fetch(url, { credentials: 'same-origin', method: 'GET' })
				.then(function (resp) { return resp.json(); })
				.then(function (payload) {
					if (payload && payload.success && payload.data) {
						var prevStatus = batchStatus;
						applyBatchSnapshot(payload.data);
						if (prevStatus !== batchStatus && isTerminalOrPaused(batchStatus)) {
							window.location.reload();
						}
						return payload.data;
					}
					return null;
				})
				.catch(function () { return null; })
				.finally(function () { isPolling = false; });
		};

		var runSingleStep = function () {
			if (stopped || isStepping || !ajaxUrl || !ajaxNonce || batchId <= 0) {
				return Promise.resolve(null);
			}
			if (!isRunnableStatus(batchStatus)) {
				return Promise.resolve(null);
			}

			isStepping = true;
			if (stepBtn) {
				stepBtn.disabled = true;
			}
			setLiveText('Processing next queued job …');

			var body = new URLSearchParams();
			body.set('action', 'adab_bulk_process_step');
			body.set('batch_id', String(batchId));
			body.set('nonce', ajaxNonce);

			return window.fetch(ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			})
				.then(function (resp) { return resp.json(); })
				.then(function (payload) {
					if (!payload || !payload.success || !payload.data) {
						stopped = true;
						setLiveText('Step halted cleanly.');
						return null;
					}
					var step = payload.data.step || {};
					if (payload.data.batch) {
						applyBatchSnapshot({ batch: payload.data.batch });
					}
					if (step.shutdown_worker || step.status === 'tx_state_indeterminate') {
						stopped = true;
						setLiveText('Worker paused safely due to indeterminate DB transaction state.');
						return null;
					}
					if (
						step.status === 'blocked_elapsed_unknown'
						|| step.status === 'blocked_insufficient_time'
						|| step.status === 'no_queued_jobs'
						|| isTerminalOrPaused(batchStatus)
					) {
						stopped = true;
					}
					setLiveText('Last step: ' + String(step.status || 'done'));
					return payload.data;
				})
				.catch(function () {
					stopped = true;
					setLiveText('Network error while stepping batch.');
					return null;
				})
				.finally(function () {
					isStepping = false;
					if (stepBtn && !stopped) {
						stepBtn.disabled = false;
					}
				});
		};

		if (stepBtn && stepBtn.form) {
			stepBtn.form.addEventListener('submit', function (event) {
				if (ajaxUrl && ajaxNonce) {
					event.preventDefault();
					runSingleStep().then(function () {
						window.location.reload();
					});
				}
			});
		}

		if (isRunnableStatus(batchStatus) || batchStatus === 'cancelling') {
			window.setInterval(function () {
				if (!stopped) {
					pollStatus();
				}
			}, 6000);

			if (cronDisabled && isRunnableStatus(batchStatus)) {
				var queuedAttr = parseInt(monitor.getAttribute('data-queued-count') || '0', 10);
				if (queuedAttr > 0) {
					window.setTimeout(function () {
						runSingleStep().then(function (res) {
							if (res && !stopped) {
								window.location.reload();
							}
						});
					}, 1200);
				}
			}
		}
	}
})();
