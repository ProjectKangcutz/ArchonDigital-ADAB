/*
 * ArchonDigital AutoBlog — admin script.
 * Handles:
 * - Double-submit protection for plugin POST forms.
 * - Accessible native <dialog> confirmation modal for destructive/risky actions.
 * - Providers custom model toggle.
 * - Generate/Bulk Web Research options toggle.
 * - Bulk keyword live counter (max 50 unique) and real Deduplicate helper.
 * - SEO metadata live character counters (title/description).
 * - Copy-to-clipboard buttons with inline confirmation feedback.
 * - Bulk batch AJAX status polling & single-step execution.
 */
(function () {
	'use strict';

	/* ------------------------------------------------------------------ */
	/* 1. Accessible confirmation modal (no window.alert / window.confirm) */
	/* ------------------------------------------------------------------ */
	var pendingConfirmForm = null;
	var pendingConfirmBtn = null;
	var modalEl = null;
	var modalTitleEl = null;
	var modalBodyEl = null;
	var modalConfirmBtn = null;
	var modalCancelBtn = null;

	function ensureConfirmModal() {
		if (modalEl) {
			return modalEl;
		}
		var wrap = document.querySelector('.adab-wrap') || document.body;
		modalEl = document.createElement('dialog');
		modalEl.className = 'adab-modal';
		modalEl.setAttribute('aria-modal', 'true');

		var card = document.createElement('div');
		card.className = 'adab-modal-card';

		modalTitleEl = document.createElement('h3');
		modalBodyEl = document.createElement('p');

		var actions = document.createElement('div');
		actions.className = 'adab-modal-actions';

		modalCancelBtn = document.createElement('button');
		modalCancelBtn.type = 'button';
		modalCancelBtn.className = 'button button-secondary';
		modalCancelBtn.textContent = 'Cancel';

		modalConfirmBtn = document.createElement('button');
		modalConfirmBtn.type = 'button';
		modalConfirmBtn.className = 'button button-primary';
		modalConfirmBtn.textContent = 'Confirm';

		actions.appendChild(modalCancelBtn);
		actions.appendChild(modalConfirmBtn);
		card.appendChild(modalTitleEl);
		card.appendChild(modalBodyEl);
		card.appendChild(actions);
		modalEl.appendChild(card);
		wrap.appendChild(modalEl);

		modalCancelBtn.addEventListener('click', function () {
			closeConfirmModal();
		});

		modalEl.addEventListener('click', function (event) {
			if (event.target === modalEl) {
				closeConfirmModal();
			}
		});

		modalEl.addEventListener('cancel', function () {
			pendingConfirmForm = null;
			pendingConfirmBtn = null;
		});

		modalConfirmBtn.addEventListener('click', function () {
			var form = pendingConfirmForm;
			var btn = pendingConfirmBtn;
			closeConfirmModal();
			if (!form) {
				return;
			}
			if (btn) {
				btn.setAttribute('data-adab-confirmed', '1');
			}
			if (typeof form.requestSubmit === 'function' && btn) {
				form.requestSubmit(btn);
			} else {
				form.submit();
			}
		});

		return modalEl;
	}

	function closeConfirmModal() {
		pendingConfirmForm = null;
		pendingConfirmBtn = null;
		if (modalEl) {
			if (typeof modalEl.close === 'function' && modalEl.open) {
				modalEl.close();
			} else {
				modalEl.removeAttribute('open');
			}
		}
	}

	function openConfirmModal(btn, form) {
		var dialog = ensureConfirmModal();
		pendingConfirmForm = form;
		pendingConfirmBtn = btn;
		modalTitleEl.textContent = btn.getAttribute('data-adab-confirm-title') || 'Confirm Action';
		modalBodyEl.textContent = btn.getAttribute('data-adab-confirm-body') || 'Are you sure you want to continue?';
		modalConfirmBtn.textContent = btn.getAttribute('data-adab-confirm-label') || 'Confirm';
		if (btn.classList.contains('adab-btn-danger')) {
			modalConfirmBtn.className = 'button adab-btn-danger';
		} else {
			modalConfirmBtn.className = 'button button-primary';
		}

		if (typeof dialog.showModal === 'function') {
			dialog.showModal();
		} else {
			dialog.setAttribute('open', 'open');
		}
		modalCancelBtn.focus();
	}

	/* ------------------------------------------------------------------ */
	/* 2. Double-submit protection + confirm interception                 */
	/* ------------------------------------------------------------------ */
	var diagForm = document.querySelector('.adab-diag-form');
	if (diagForm) {
		diagForm.addEventListener('submit', function () {
			var button = diagForm.querySelector('.adab-diag-btn');
			if (button && !button.disabled) {
				button.disabled = true;
				button.textContent = button.textContent.trim() + ' …';
			}
		});
	}

	var managedForms = document.querySelectorAll('.adab-providers-form, .adab-inline-form, .adab-generate-form, .adab-bulk-create-form, .adab-publishing-form, .adab-publish-now-form, .adab-bulk-schedule-form, .adab-pub-settings-form, .adab-seo-analyze-form, .adab-seo-meta-form, .adab-seo-settings-form, .adab-license-form');
	managedForms.forEach(function (form) {
		form.addEventListener('submit', function (event) {
			var submitter = event.submitter || form.querySelector('.adab-submit-btn');
			if (
				submitter
				&& submitter.hasAttribute('data-adab-confirm-title')
				&& submitter.getAttribute('data-adab-confirmed') !== '1'
			) {
				event.preventDefault();
				openConfirmModal(submitter, form);
				return;
			}
			if (submitter && !submitter.disabled) {
				submitter.disabled = true;
				submitter.textContent = submitter.textContent.trim() + ' …';
			}
		});
	});

	/* ------------------------------------------------------------------ */
	/* 3. Providers custom model toggle                                   */
	/* ------------------------------------------------------------------ */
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

	/* ------------------------------------------------------------------ */
	/* 4. Web Research options visibility toggle                          */
	/* ------------------------------------------------------------------ */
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

	/* ------------------------------------------------------------------ */
	/* 5. Bulk keyword live counter + deduplicate helper (max 50 unique)  */
	/* ------------------------------------------------------------------ */
	var bulkKeywordsEl = document.getElementById('adab-bulk-keywords');
	var bulkCounterEl = document.getElementById('adab-bulk-keyword-counter');
	var bulkDedupeBtn = document.getElementById('adab-bulk-dedupe-btn');

	function analyzeKeywords(raw) {
		var lines = String(raw || '').split(/\r\n|\r|\n/);
		var seen = Object.create(null);
		var unique = [];
		var duplicateCount = 0;
		var invalidCount = 0;

		lines.forEach(function (line) {
			var trimmed = line.replace(/\s+/g, ' ').trim();
			if (trimmed === '') {
				return;
			}
			var key = trimmed.toLowerCase();
			if (Object.prototype.hasOwnProperty.call(seen, key)) {
				duplicateCount++;
				return;
			}
			seen[key] = true;
			unique.push(trimmed);
			if (trimmed.length < 2 || trimmed.length > 120) {
				invalidCount++;
			}
		});

		return {
			unique: unique,
			uniqueCount: unique.length,
			duplicateCount: duplicateCount,
			invalidCount: invalidCount
		};
	}

	if (bulkKeywordsEl && bulkCounterEl) {
		var updateBulkCounter = function () {
			var stats = analyzeKeywords(bulkKeywordsEl.value);
			var parts = [stats.uniqueCount + ' / 50 unique'];
			if (stats.duplicateCount > 0) {
				parts.push(stats.duplicateCount + ' duplicate');
			}
			if (stats.invalidCount > 0) {
				parts.push(stats.invalidCount + ' invalid length (2-120)');
			}
			bulkCounterEl.textContent = parts.join(' · ');
			bulkCounterEl.classList.remove('is-ok', 'is-warn', 'is-error');
			if (stats.uniqueCount > 50 || stats.invalidCount > 0) {
				bulkCounterEl.classList.add('is-error');
			} else if (stats.duplicateCount > 0) {
				bulkCounterEl.classList.add('is-warn');
			} else if (stats.uniqueCount > 0) {
				bulkCounterEl.classList.add('is-ok');
			}
			if (bulkDedupeBtn) {
				bulkDedupeBtn.disabled = stats.duplicateCount === 0;
			}
		};

		updateBulkCounter();
		bulkKeywordsEl.addEventListener('input', updateBulkCounter);

		if (bulkDedupeBtn) {
			bulkDedupeBtn.addEventListener('click', function () {
				var stats = analyzeKeywords(bulkKeywordsEl.value);
				bulkKeywordsEl.value = stats.unique.join('\n');
				updateBulkCounter();
			});
		}
	}

	/* ------------------------------------------------------------------ */
	/* 6. SEO metadata live character counters                            */
	/* ------------------------------------------------------------------ */
	var counters = document.querySelectorAll('[data-adab-count-for]');
	counters.forEach(function (counterEl) {
		var targetId = counterEl.getAttribute('data-adab-count-for');
		var recommended = parseInt(counterEl.getAttribute('data-adab-rec') || '60', 10);
		var maxLen = parseInt(counterEl.getAttribute('data-adab-max') || '160', 10);
		var inputEl = targetId ? document.getElementById(targetId) : null;
		if (!inputEl) {
			return;
		}
		var updateCount = function () {
			var len = inputEl.value.length;
			counterEl.textContent = len + ' / ' + recommended + ' (max ' + maxLen + ')';
			counterEl.classList.remove('is-ok', 'is-warn', 'is-error');
			if (len > maxLen) {
				counterEl.classList.add('is-error');
			} else if (len > recommended) {
				counterEl.classList.add('is-warn');
			} else if (len > 0) {
				counterEl.classList.add('is-ok');
			}
		};
		updateCount();
		inputEl.addEventListener('input', updateCount);
	});

	/* ------------------------------------------------------------------ */
	/* 7. Copy-to-clipboard buttons                                       */
	/* ------------------------------------------------------------------ */
	var copyButtons = document.querySelectorAll('[data-adab-copy]');
	copyButtons.forEach(function (btn) {
		btn.addEventListener('click', function () {
			var text = btn.getAttribute('data-adab-copy') || '';
			if (!text) {
				return;
			}
			var orig = btn.textContent;
			var done = function () {
				btn.textContent = 'Copied';
				window.setTimeout(function () {
					btn.textContent = orig;
				}, 1500);
			};
			if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
				navigator.clipboard.writeText(text).then(done).catch(function () {});
			} else {
				var ta = document.createElement('textarea');
				ta.value = text;
				ta.style.position = 'fixed';
				ta.style.opacity = '0';
				document.body.appendChild(ta);
				ta.select();
				try {
					document.execCommand('copy');
					done();
				} catch (e) {
					// Ignore copy fallback failure.
				}
				document.body.removeChild(ta);
			}
		});
	});

	/* ------------------------------------------------------------------ */
	/* 8. Bulk batch AJAX monitoring & single-step execution              */
	/* ------------------------------------------------------------------ */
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
