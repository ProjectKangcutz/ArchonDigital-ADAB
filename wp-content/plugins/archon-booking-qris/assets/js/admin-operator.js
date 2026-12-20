(function () {
	'use strict';

	var config = window.abqOperatorConfig || {};
	if (!config.restUrl || !config.nonce) {
		return;
	}

	function showLiveNotice(type, message) {
		var box = document.getElementById('abq-operator-live-notice');
		if (!box) {
			return;
		}
		box.className = 'notice ' + (type === 'error' ? 'notice-error' : 'notice-success');
		box.querySelector('p').textContent = message;
		box.style.display = 'block';
	}

	document.addEventListener('click', function (event) {
		var btn = event.target.closest('.js-abq-operator-btn');
		if (!btn) {
			return;
		}

		event.preventDefault();
		btn.disabled = true;

		var action = btn.getAttribute('data-action') || '';
		var bookingId = Number(btn.getAttribute('data-booking-id') || '0');
		var serviceId = Number(btn.getAttribute('data-service-id') || '0');

		window.fetch(config.restUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify({
				action: action,
				booking_id: bookingId,
				service_id: serviceId
			})
		})
			.then(function (res) {
				return res.json().then(function (data) {
					return { ok: res.ok, data: data };
				});
			})
			.then(function (result) {
				if (!result.ok) {
					btn.disabled = false;
					showLiveNotice('error', (result.data && result.data.message) || 'Gagal memproses aksi operator.');
					return;
				}
				window.location.reload();
			})
			.catch(function () {
				btn.disabled = false;
				showLiveNotice('error', 'Koneksi gagal saat memperbarui antrean.');
			});
	});

	document.addEventListener('click', function (event) {
		var refundBtn = event.target.closest('.js-abq-refund-btn');
		if (!refundBtn || !config.refundUrl) {
			return;
		}

		event.preventDefault();
		refundBtn.disabled = true;

		var bookingId = Number(refundBtn.getAttribute('data-booking-id') || '0');
		var refundStatus = refundBtn.getAttribute('data-refund-status') || '';

		window.fetch(config.refundUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify({
				booking_id: bookingId,
				refund_status: refundStatus
			})
		})
			.then(function (res) {
				return res.json().then(function (data) {
					return { ok: res.ok, data: data };
				});
			})
			.then(function (result) {
				if (!result.ok) {
					refundBtn.disabled = false;
					showLiveNotice('error', (result.data && result.data.message) || 'Gagal memperbarui status refund.');
					return;
				}
				window.location.reload();
			})
			.catch(function () {
				refundBtn.disabled = false;
				showLiveNotice('error', 'Koneksi gagal saat memperbarui status refund.');
			});
	});
})();
