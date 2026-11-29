document.querySelectorAll('.arc-account-bookings').forEach(function (container) {
	const cards = Array.from(container.querySelectorAll('.arc-account-card[data-order-id]:not([data-order-id=""])'));

	async function loadNext() {
		let card;
		while ((card = cards.shift())) {
			const badge = card.querySelector('[data-arc-status]');
			badge.textContent = card.dataset.statusLoading;
			try {
				const response = await fetch(container.dataset.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: new URLSearchParams({
						action: 'arc_account_booking_status',
						nonce: container.dataset.statusNonce,
						order_id: card.dataset.orderId
					})
				});
				const result = await response.json();
				if (!response.ok || !result.success) {
					throw new Error('Booking status unavailable');
				}
				const status = result.data.status;
				badge.textContent = status;
				badge.dataset.state = status.toLowerCase().replace(/[^a-z]/g, '');
				card.querySelectorAll('[data-arc-detail]').forEach(function (detail) {
					const value = result.data.details[detail.dataset.arcDetail];
					if (value !== undefined) {
						detail.textContent = value;
					}
				});
				const cancel = card.querySelector('.arc-account-cancel');
				if (cancel && result.data.canCancel) {
					cancel.hidden = false;
				}
			} catch (error) {
				badge.textContent = card.dataset.statusError;
			}
		}
	}

	const workers = Math.min(cards.length, 3);
	for (let worker = 0; worker < workers; worker++) {
		loadNext();
	}
});
