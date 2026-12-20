(function () {
	'use strict';

	var config = window.abqFrontendConfig || {};
	var restBase = config.restBase || '/wp-json/archon-bq/v1';

	function formatRupiah(amount) {
		return 'Rp ' + Number(amount || 0).toLocaleString('id-ID');
	}

	function parseMysqlUtcMs(mysqlDatetime) {
		if (!mysqlDatetime) {
			return NaN;
		}
		return Date.parse(String(mysqlDatetime).replace(' ', 'T') + 'Z');
	}

	function initBookingWidget(widget) {
		var form = widget.querySelector('.js-abq-booking-form');
		var serviceSelect = widget.querySelector('.js-abq-service');
		var dateInput = widget.querySelector('.js-abq-date');
		var modeWrap = widget.querySelector('.js-abq-mode-wrap');
		var modeRadios = widget.querySelectorAll('.js-abq-mode-radio');
		var walkinBanner = widget.querySelector('.js-abq-walkin-banner');
		var slotsWrap = widget.querySelector('.js-abq-slots-wrap');
		var slotInput = widget.querySelector('.js-abq-slot-input');
		var slotsGrid = widget.querySelector('.js-abq-slots-grid');
		var errorBox = widget.querySelector('.js-abq-error');
		var submitBtn = widget.querySelector('.js-abq-submit');

		var paymentPanel = widget.querySelector('.js-abq-payment-panel');
		var queueEl = widget.querySelector('.js-abq-queue-number');
		var codeEl = widget.querySelector('.js-abq-booking-code');
		var countdownEl = widget.querySelector('.js-abq-countdown');
		var qrisBox = widget.querySelector('.js-abq-qris-box');
		var qrMedia = widget.querySelector('.js-abq-qr-media');
		var amountEl = widget.querySelector('.js-abq-amount');
		var digitalTicket = widget.querySelector('.js-abq-digital-ticket');
		var ticketServiceEl = widget.querySelector('.js-abq-ticket-service');
		var ticketModeEl = widget.querySelector('.js-abq-ticket-mode');
		var ticketScheduleEl = widget.querySelector('.js-abq-ticket-schedule');
		var ticketCustomerEl = widget.querySelector('.js-abq-ticket-customer');
		var ticketTotalEl = widget.querySelector('.js-abq-ticket-total');
		var ticketTokenEl = widget.querySelector('.js-abq-ticket-token');
		var statusBanner = widget.querySelector('.js-abq-status-banner');
		var resetBtn = widget.querySelector('.js-abq-reset');

		if (!form || !serviceSelect || !dateInput || !slotsGrid) {
			return;
		}

		var today = widget.getAttribute('data-today') || '';
		var pollTimer = null;
		var countdownTimer = null;

		function clearTimers() {
			if (pollTimer) {
				window.clearInterval(pollTimer);
				pollTimer = null;
			}
			if (countdownTimer) {
				window.clearInterval(countdownTimer);
				countdownTimer = null;
			}
		}

		function showError(message) {
			if (!errorBox) {
				return;
			}
			if (!message) {
				errorBox.style.display = 'none';
				errorBox.textContent = '';
				return;
			}
			errorBox.textContent = message;
			errorBox.style.display = 'block';
		}

		function setSlotsMessage(text) {
			slotsGrid.innerHTML = '';
			var p = document.createElement('p');
			p.className = 'abq-muted';
			p.textContent = text;
			slotsGrid.appendChild(p);
		}

		function getSelectedServiceOption() {
			if (serviceSelect.selectedIndex < 0) {
				return null;
			}
			return serviceSelect.options[serviceSelect.selectedIndex] || null;
		}

		function getServiceBookingMode() {
			var opt = getSelectedServiceOption();
			return opt ? (opt.getAttribute('data-booking-mode') || 'scheduled') : 'scheduled';
		}

		function getEffectiveBookingMode() {
			var serviceMode = getServiceBookingMode();
			if (serviceMode === 'walk_in') {
				return 'walk_in';
			}
			if (serviceMode === 'both') {
				var checked = form.querySelector('.js-abq-mode-radio:checked');
				return checked && checked.value === 'walk_in' ? 'walk_in' : 'scheduled';
			}
			return 'scheduled';
		}

		function syncModeUI() {
			var serviceMode = getServiceBookingMode();
			var opt = getSelectedServiceOption();
			var price = opt ? Number(opt.getAttribute('data-price') || '0') : 0;

			if (modeWrap) {
				modeWrap.style.display = serviceMode === 'both' ? 'flex' : 'none';
			}

			var effectiveMode = getEffectiveBookingMode();
			var isWalkIn = effectiveMode === 'walk_in';

			if (walkinBanner) {
				walkinBanner.style.display = isWalkIn && serviceSelect.value ? 'block' : 'none';
			}
			if (slotsWrap) {
				slotsWrap.style.display = isWalkIn ? 'none' : 'flex';
			}

			if (isWalkIn) {
				dateInput.value = today;
				dateInput.readOnly = true;
				slotInput.value = '';
			} else {
				dateInput.readOnly = false;
			}

			if (submitBtn) {
				if (isWalkIn) {
					submitBtn.textContent = price > 0 ? 'Ambil Antrean & Bayar QRIS' : 'Ambil Antrean Sekarang';
				} else {
					submitBtn.textContent = price > 0 ? 'Buat Booking & Bayar QRIS' : 'Buat Booking Sekarang';
				}
			}
		}

		function loadSlots() {
			syncModeUI();

			var serviceId = serviceSelect.value;
			var date = dateInput.value;
			slotInput.value = '';
			showError('');

			if (getEffectiveBookingMode() === 'walk_in') {
				return;
			}

			if (!serviceId || !date) {
				setSlotsMessage('Pilih layanan dan tanggal untuk melihat slot tersedia.');
				return;
			}

			setSlotsMessage('Memuat slot tersedia...');

			var url = restBase + '/slots?service_id=' + encodeURIComponent(serviceId) + '&date=' + encodeURIComponent(date);
			window.fetch(url)
				.then(function (res) {
					return res.json().then(function (data) {
						return { ok: res.ok, data: data };
					});
				})
				.then(function (result) {
					if (!result.ok) {
						setSlotsMessage((result.data && result.data.message) || 'Gagal memuat slot.');
						return;
					}

					var payload = result.data || {};
					if (payload.is_closed) {
						setSlotsMessage(payload.reason || 'Layanan tutup pada tanggal ini.');
						return;
					}

					var slots = Array.isArray(payload.slots) ? payload.slots : [];
					if (slots.length === 0) {
						setSlotsMessage('Tidak ada slot tersedia untuk tanggal ini.');
						return;
					}

					slotsGrid.innerHTML = '';
					slots.forEach(function (slot) {
						var btn = document.createElement('button');
						btn.type = 'button';
						btn.className = 'abq-slot-btn';
						btn.disabled = !slot.is_available;

						var timeSpan = document.createElement('span');
						timeSpan.className = 'abq-slot-time';
						timeSpan.textContent = slot.time;

						var quotaSpan = document.createElement('span');
						quotaSpan.className = 'abq-slot-quota';
						quotaSpan.textContent = slot.is_available ? 'Sisa ' + slot.sisa_kuota : 'Penuh';

						btn.appendChild(timeSpan);
						btn.appendChild(quotaSpan);

						if (slot.is_available) {
							btn.addEventListener('click', function () {
								var prev = slotsGrid.querySelector('.abq-slot-btn.is-selected');
								if (prev) {
									prev.classList.remove('is-selected');
								}
								btn.classList.add('is-selected');
								slotInput.value = slot.time;
								showError('');
							});
						}

						slotsGrid.appendChild(btn);
					});
				})
				.catch(function () {
					setSlotsMessage('Koneksi gagal saat memuat slot.');
				});
		}

		function renderQrMedia(tx) {
			qrMedia.innerHTML = '';
			if (!tx) {
				return;
			}
			if (tx.qr_url) {
				var img = document.createElement('img');
				img.src = tx.qr_url;
				img.alt = 'QRIS Payment Code';
				qrMedia.appendChild(img);
			} else if (tx.qr_string) {
				var code = document.createElement('code');
				code.className = 'abq-qr-string-fallback';
				code.textContent = tx.qr_string;
				qrMedia.appendChild(code);
			}
		}

		function fillTicketDetails(booking) {
			if (!booking) {
				return;
			}
			if (ticketServiceEl) {
				ticketServiceEl.textContent = booking.service_name || '-';
			}
			if (ticketModeEl) {
				ticketModeEl.textContent = booking.booking_mode === 'walk_in' ? 'Walk-In (Antrean Langsung)' : 'Terjadwal';
			}
			if (ticketScheduleEl) {
				ticketScheduleEl.textContent = booking.booking_mode === 'walk_in'
					? (booking.booking_date || '-') + ' · Walk-In (' + (booking.slot_time || '-') + ')'
					: (booking.booking_date || '-') + ' · ' + (booking.slot_time || '-');
			}
			if (ticketCustomerEl) {
				ticketCustomerEl.textContent = booking.customer_name || '-';
			}
			if (ticketTotalEl) {
				var price = Number(booking.price || (booking.payment && booking.payment.gross_amount) || 0);
				ticketTotalEl.textContent = price > 0 ? formatRupiah(price) : 'Gratis';
			}
			if (ticketTokenEl) {
				ticketTokenEl.textContent = booking.ticket_token || '-';
			}
		}

		function startCountdown(expiresAt, createdAt) {
			var expiresMs = parseMysqlUtcMs(expiresAt);
			var createdMs = parseMysqlUtcMs(createdAt);
			var durationMs = (!isNaN(expiresMs) && !isNaN(createdMs)) ? Math.max(0, expiresMs - createdMs) : 15 * 60 * 1000;
			var deadline = Date.now() + durationMs;

			function tick() {
				var diffSec = Math.max(0, Math.floor((deadline - Date.now()) / 1000));
				var mins = String(Math.floor(diffSec / 60)).padStart(2, '0');
				var secs = String(diffSec % 60).padStart(2, '0');
				countdownEl.textContent = mins + ':' + secs;
				if (diffSec <= 0 && countdownTimer) {
					window.clearInterval(countdownTimer);
					countdownTimer = null;
				}
			}

			tick();
			countdownTimer = window.setInterval(tick, 1000);
		}

		function applyTerminalState(status, bookingData) {
			clearTimers();
			if (bookingData) {
				fillTicketDetails(bookingData);
			}
			if (status === 'confirmed') {
				statusBanner.className = 'abq-status-banner is-confirmed';
				statusBanner.textContent = 'Booking terkonfirmasi! Nomor antrean Anda telah aktif.';
				countdownEl.textContent = 'TERKONFIRMASI';
				if (digitalTicket) {
					digitalTicket.style.display = 'block';
				}
			} else {
				statusBanner.className = 'abq-status-banner is-expired';
				statusBanner.textContent = 'Waktu pembayaran telah habis atau dibatalkan.';
				countdownEl.textContent = '00:00';
				if (digitalTicket) {
					digitalTicket.style.display = 'none';
				}
			}
			qrisBox.style.display = 'none';
			resetBtn.style.display = 'inline-flex';
		}

		function startPolling(bookingCode, ticketToken) {
			pollTimer = window.setInterval(function () {
				var url = restBase + '/bookings/' + encodeURIComponent(bookingCode) + '/status?token=' + encodeURIComponent(ticketToken || '');
				window.fetch(url)
					.then(function (res) {
						return res.ok ? res.json() : null;
					})
					.then(function (data) {
						if (!data || !data.status) {
							return;
						}
						if (data.status === 'confirmed' || data.status === 'expired' || data.status === 'cancelled') {
							applyTerminalState(data.status, data);
						}
					})
					.catch(function () {});
			}, 5000);
		}

		serviceSelect.addEventListener('change', loadSlots);
		dateInput.addEventListener('change', loadSlots);
		modeRadios.forEach(function (radio) {
			radio.addEventListener('change', loadSlots);
		});

		syncModeUI();
		if (serviceSelect.value && dateInput.value) {
			loadSlots();
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			showError('');

			if (!serviceSelect.value) {
				showError('Silakan pilih layanan terlebih dahulu.');
				return;
			}

			var effectiveMode = getEffectiveBookingMode();
			if (effectiveMode === 'scheduled' && !slotInput.value) {
				showError('Silakan pilih salah satu slot waktu yang tersedia.');
				return;
			}

			var nameVal = (form.elements.customer_name.value || '').trim();
			var phoneVal = (form.elements.customer_phone.value || '').trim();
			var emailVal = (form.elements.customer_email.value || '').trim();

			if (!nameVal || !phoneVal) {
				showError('Nama lengkap dan nomor WhatsApp wajib diisi.');
				return;
			}

			submitBtn.disabled = true;

			window.fetch(restBase + '/bookings', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					service_id: Number(serviceSelect.value),
					booking_mode: effectiveMode,
					booking_date: effectiveMode === 'walk_in' ? today : dateInput.value,
					slot_time: effectiveMode === 'walk_in' ? '' : slotInput.value,
					customer_name: nameVal,
					customer_phone: phoneVal,
					customer_email: emailVal
				})
			})
				.then(function (res) {
					return res.json().then(function (data) {
						return { ok: res.ok, data: data };
					});
				})
				.then(function (result) {
					submitBtn.disabled = false;
					if (!result.ok) {
						showError((result.data && result.data.message) || 'Gagal membuat booking.');
						loadSlots();
						return;
					}

					var booking = result.data;
					form.style.display = 'none';
					paymentPanel.style.display = 'flex';
					queueEl.textContent = booking.queue_number || '-';
					codeEl.textContent = booking.booking_code || '-';
					fillTicketDetails(booking);

					if (booking.status === 'confirmed') {
						applyTerminalState('confirmed', booking);
						return;
					}

					if (digitalTicket) {
						digitalTicket.style.display = 'none';
					}
					qrisBox.style.display = 'block';
					resetBtn.style.display = 'none';
					statusBanner.className = 'abq-status-banner';
					statusBanner.textContent = 'Menunggu pembayaran QRIS...';
					amountEl.textContent = 'Total: ' + formatRupiah(booking.price);
					renderQrMedia(booking.transaction);
					startCountdown(booking.expires_at, booking.created_at);
					startPolling(booking.booking_code, booking.ticket_token);
				})
				.catch(function () {
					submitBtn.disabled = false;
					showError('Terjadi kesalahan jaringan. Silakan coba lagi.');
				});
		});

		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				clearTimers();
				form.reset();
				dateInput.value = today;
				if (digitalTicket) {
					digitalTicket.style.display = 'none';
				}
				paymentPanel.style.display = 'none';
				form.style.display = 'flex';
				loadSlots();
			});
		}
	}

	function initQueueDisplay(board) {
		var serviceId = Number(board.getAttribute('data-service-id') || '0');
		var refreshSec = Math.max(3, Number(board.getAttribute('data-refresh') || '5'));
		var dateEl = board.querySelector('.js-abq-display-date');
		var servingList = board.querySelector('.js-abq-serving-list');
		var waitingList = board.querySelector('.js-abq-waiting-list');

		if (!servingList || !waitingList) {
			return;
		}

		function refreshDisplay() {
			var url = restBase + '/queue/display' + (serviceId > 0 ? '?service_id=' + encodeURIComponent(serviceId) : '');
			window.fetch(url)
				.then(function (res) {
					return res.ok ? res.json() : null;
				})
				.then(function (data) {
					if (!data) {
						return;
					}
					if (dateEl && data.date) {
						dateEl.textContent = data.date;
					}

					servingList.innerHTML = '';
					var serving = Array.isArray(data.now_serving) ? data.now_serving : [];
					if (serving.length === 0) {
						var emptyDiv = document.createElement('div');
						emptyDiv.className = 'abq-serving-empty';
						emptyDiv.textContent = 'Belum ada panggilan aktif';
						servingList.appendChild(emptyDiv);
					} else {
						serving.forEach(function (item) {
							var row = document.createElement('div');
							row.className = 'abq-serving-item';
							var num = document.createElement('span');
							num.className = 'abq-serving-number';
							num.textContent = item.queue_number;
							var svc = document.createElement('span');
							svc.className = 'abq-serving-service';
							svc.textContent = item.service_name;
							row.appendChild(num);
							row.appendChild(svc);
							servingList.appendChild(row);
						});
					}

					waitingList.innerHTML = '';
					var waiting = Array.isArray(data.waiting) ? data.waiting : [];
					if (waiting.length === 0) {
						var emptyLi = document.createElement('li');
						emptyLi.className = 'abq-waiting-empty';
						emptyLi.textContent = 'Tidak ada antrean menunggu.';
						waitingList.appendChild(emptyLi);
					} else {
						waiting.forEach(function (item) {
							var li = document.createElement('li');
							li.className = 'abq-waiting-item';

							var num = document.createElement('strong');
							num.className = 'abq-waiting-number';
							num.textContent = item.queue_number;

							var meta = document.createElement('span');
							meta.className = 'abq-waiting-meta';
							meta.textContent = item.booking_mode === 'walk_in'
								? item.service_name + ' · Walk-In (' + item.slot_time + ')'
								: item.service_name + ' · ' + item.slot_time;

							var pill = document.createElement('span');
							pill.className = 'abq-status-pill abq-status-pill--' + item.status;
							pill.textContent = item.status === 'checked_in' ? 'Check-In' : 'Siap';

							li.appendChild(num);
							li.appendChild(meta);
							li.appendChild(pill);
							waitingList.appendChild(li);
						});
					}
				})
				.catch(function () {});
		}

		window.setInterval(refreshDisplay, refreshSec * 1000);
	}

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.abq-booking-widget').forEach(initBookingWidget);
		document.querySelectorAll('.js-abq-queue-display').forEach(initQueueDisplay);
	});
})();
