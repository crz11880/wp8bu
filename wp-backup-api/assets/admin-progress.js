(() => {
	const status = document.getElementById('wp-backup-api-progress');
	const error = document.getElementById('wp-backup-api-progress-error');
	if (!status || !error) {
		return;
	}

	const request = new URLSearchParams({
		action: 'wp_backup_api_progress',
		_ajax_nonce: status.dataset.nonce,
	});

	async function refresh() {
		try {
			if (document.hidden) {
				return;
			}

			const response = await fetch(window.ajaxurl, {
				method: 'POST',
				body: request,
			});
			if (!response.ok) {
				throw new Error('Status request failed');
			}

			const result = await response.json();
			if (!result.success || typeof result.data !== 'string') {
				throw new Error('Invalid status response');
			}

			if (status.textContent !== result.data) {
				status.textContent = result.data;
			}
			error.hidden = true;
		} catch {
			error.hidden = false;
		} finally {
			window.setTimeout(refresh, 10000);
		}
	}

	window.setTimeout(refresh, 10000);
})();
