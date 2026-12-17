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

	function start() {
		document.querySelectorAll('.botsubscription-checkout-admin [data-bs-copy]').forEach(enableCopy);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start, { once: true });
	} else {
		start();
	}
}());
