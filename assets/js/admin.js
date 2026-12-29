(function () {
	'use strict';

	var RESET_DELAY = 2500;

	function selectContents(node) {
		var range = document.createRange();
		range.selectNodeContents(node);
		var selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange(range);
	}

	// The asynchronous Clipboard API needs a secure context; plain HTTP admin areas use the selection fallback.
	function copyText(source) {
		var text = source.textContent;
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			selectContents(source);
			var copied = false;
			try { copied = document.execCommand('copy'); } catch (error) {}
			if (copied) {
				window.getSelection().removeAllRanges();
				resolve();
			} else {
				reject(new Error('copy unavailable'));
			}
		});
	}

	function enableCopy(button) {
		var source = document.getElementById(button.getAttribute('data-bs-copy'));
		var status = button.parentNode.querySelector('[role="status"]');
		if (!source || !status) {
			return;
		}
		var timer = null;
		button.hidden = false;
		button.addEventListener('click', function () {
			window.clearTimeout(timer);
			copyText(source).then(function () {
				button.classList.add('is-copied');
				status.textContent = button.getAttribute('data-copied');
				timer = window.setTimeout(function () {
					button.classList.remove('is-copied');
					status.textContent = '';
				}, RESET_DELAY);
			}, function () {
				// The selection stays in place so a keyboard copy still works.
				selectContents(source);
				status.textContent = button.getAttribute('data-copy-failed');
			});
		});
	}

	function enableWebsite(form) {
		var panel = form.closest('.bs-website');
		var notice = form.querySelector('[role="status"]');
		var reference = form.querySelector('[data-bs-reference]');
		var replaceBox = form.querySelector('[data-bs-replace]');
		var replaceCheckbox = form.querySelector('[name="confirm_replace"]');
		var buttons = Array.from(form.querySelectorAll('button'));
		var launch = panel.querySelector('[data-bs-launch]');
		var checks = Array.from(panel.querySelectorAll('[data-check]'));
		var timer;
		var activeController = null;
		var busy = false;
		var generation = 0;
		var remaining = 0;
		var operation = '';
		var replaceHost = '';
		var initialMessage = notice.textContent;
		checks.forEach(function (item) { item.dataset.unknown = item.textContent; });

		function syncControls() {
			var canReplace = !!(replaceHost && replaceCheckbox && replaceCheckbox.checked);
			buttons.forEach(function (button) {
				button.disabled = busy || (button.value === 'replace' && !canReplace);
			});
			if (replaceCheckbox) {
				replaceCheckbox.disabled = busy;
			}
		}

		function render(data) {
			var replacing = data.next === 'replace' && typeof data.replace_host === 'string' && data.replace_host !== '';
			var nextAction = data.next === 'replace' ? (replacing ? 'replace' : '') : data.next;
			operation = data.operation || '';
			replaceHost = replacing ? data.replace_host : '';
			notice.textContent = data.message;
			notice.className = 'bs-website-message' + (data.error ? ' is-error' : replacing ? ' is-warning' : data.login && data.payment ? ' is-ok' : '');
			if (reference) {
				var details = [];
				if (typeof data.status === 'number' && data.status > 0) { details.push('HTTP ' + data.status); }
				if (typeof data.code === 'string' && data.code !== '') { details.push(data.code); }
				var hasReference = typeof data.reference === 'string' && data.reference !== '';
				reference.hidden = !hasReference && details.length === 0;
				reference.textContent = reference.hidden ? '' : (hasReference ? reference.dataset.label + ' ' + data.reference : '') + (details.length ? (hasReference ? ' (' : '') + details.join(', ') + (hasReference ? ')' : '') : '');
			}
			checks.forEach(function (item) {
				var value = data[item.dataset.check];
				item.className = typeof value !== 'boolean' ? 'is-plain' : value ? 'is-ok' : 'is-attention';
				item.textContent = typeof value !== 'boolean' ? item.dataset.unknown : value ? item.dataset.ready : item.dataset.waiting;
			});
			if (replaceBox) {
				replaceBox.hidden = !replacing;
			}
			if (replaceCheckbox) {
				replaceCheckbox.checked = false;
			}
			buttons.forEach(function (button) {
				button.hidden = button.value !== 'status' && button.value !== nextAction;
			});
			if (launch) { launch.hidden = data.login !== true || data.payment !== true; }
			syncControls();
		}

		async function request(action) {
			if (busy || !form.isConnected) { return; }
			if (action === 'replace' && (!replaceHost || !replaceCheckbox || !replaceCheckbox.checked)) { return; }
			clearTimeout(timer);
			busy = true;
			var current = generation;
			var body = new FormData(form);
			body.set('step', action);
			body.set('operation', operation);
			body.set('confirm_replace', action === 'replace' ? '1' : '');
			body.set('replace_host', action === 'replace' ? replaceHost : '');
			syncControls();
			var controller = new AbortController();
			activeController = controller;
			var timeout = setTimeout(function () { controller.abort(); }, 50000);
			try {
				var response = await fetch(form.getAttribute('action'), {
					method: 'POST', credentials: 'same-origin', redirect: 'error', body: body, signal: controller.signal
				});
				var payload = await response.json();
				if (current !== generation || !form.isConnected) { return; }
				if (!payload || !payload.data || typeof payload.data.message !== 'string') { throw new Error(); }
				render(payload.data);
				if (payload.data.poll && remaining-- > 0) {
					timer = setTimeout(function () { request('status'); }, Math.max(10000, (payload.data.retry || 0) * 1000));
				}
			} catch (error) {
				if (current === generation) { render({ error: true, message: form.dataset.failure }); }
			} finally {
				clearTimeout(timeout);
				if (activeController === controller) {
					activeController = null;
					busy = false;
					syncControls();
				}
			}
		}
		if (replaceCheckbox && typeof replaceCheckbox.addEventListener === 'function') {
			replaceCheckbox.addEventListener('change', syncControls);
		}
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (busy) { return; }
			var action = event.submitter ? event.submitter.value : 'status';
			if (action === 'replace' && (!replaceHost || !replaceCheckbox || !replaceCheckbox.checked)) { return; }
			remaining = 30;
			notice.textContent = form.dataset.checking;
			request(action);
		});
		form.addEventListener('input', function (event) {
			if (event && event.target && replaceCheckbox && event.target === replaceCheckbox) {
				syncControls();
				return;
			}
			generation++;
			clearTimeout(timer);
			if (activeController) {
				activeController.abort();
				activeController = null;
			}
			busy = false;
			render({ message: initialMessage });
		});
		window.addEventListener('pagehide', function () {
			generation++;
			clearTimeout(timer);
			if (activeController) {
				activeController.abort();
				activeController = null;
			}
			busy = false;
			form.reset();
			render({ message: initialMessage });
		});
		if (!form.querySelector('[name="key"]')) {
			remaining = 30;
			request('status');
		}
	}

	function start() {
		document.querySelectorAll('[data-bs-account-pages]').forEach(function (form) {
			var blockedUntil = 0;
			form.addEventListener('submit', function (event) {
				if (Date.now() < blockedUntil) { event.preventDefault(); return; }
				// Keep the submitter enabled so WordPress receives publish_missing. A stopped page load must not block later saves.
				blockedUntil = !event.defaultPrevented && event.submitter && event.submitter.name === 'publish_missing' ? Date.now() + 5000 : 0;
			});
			window.addEventListener('pageshow', function () { blockedUntil = 0; });
		});
		document.querySelectorAll('[data-bs-website]').forEach(enableWebsite);
		document.querySelectorAll('.botsubscription-checkout-admin [data-bs-copy]').forEach(enableCopy);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start, { once: true });
	} else {
		start();
	}
}());
