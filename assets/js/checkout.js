(function () {
	'use strict';

	var machine = window.BotSubscriptionCheckoutState;
	var config = window.BotSubscriptionCheckoutConfig || {};
	var storageSuffix = Number.isSafeInteger(config.siteId) && config.siteId > 0 ? '_' + config.siteId : '';
	var IDEMPOTENCY_KEY = 'botsubscription_checkout_idempotency';
	var TOPUP_IDEMPOTENCY_KEY = 'botsubscription_checkout_topup_idempotency';
	var TOPUP_RECOVERY_KEY = 'botsubscription_checkout_topup_recovery';
	var RECEIPT_KEY = 'botsubscription_checkout_received';
	var sharedExchangePromise = null;

	function consumeAuthReturn() {
		if (!window.location.hash) {
			return null;
		}

		var fragment = window.location.hash.slice(1);
		var assigned = new URLSearchParams(fragment.split('&').filter(function (part) { return part.includes('='); }).join('&'));
		var recognized = assigned.has('exchange') || assigned.has('error') || assigned.has('message') || assigned.has('federationHandle') || assigned.has('federationReason');

		if (!recognized) {
			return null;
		}

		var values = new URLSearchParams(fragment);
		var result = {
			exchange: values.get('exchange') || '',
			projectId: values.get('projectId'),
			ambiguous: values.getAll('exchange').length > 1 || values.getAll('projectId').length > 1,
			error: (values.get('error') || '').toUpperCase(),
			federationHandle: values.get('federationHandle') || '',
			federationReason: (values.get('federationReason') || '').toUpperCase()
		};
		window.history.replaceState({}, document.title, window.location.pathname + window.location.search);

		return result;
	}

	var LOGIN_PAGE_KEY = 'botsubscription_checkout_login_page';
	var LOGIN_PAYMENT_KEY = 'botsubscription_checkout_login_payment';
	var pages = config.pages || {};
	var nativePage = config.pageRole || 'checkout';
	storageRemove('botsubscription_checkout_active_attempt');
	storageRemove('botsubscription_checkout_cancel_return');
	var authReturn = consumeAuthReturn();
	var loginPayment = consumeLoginPayment();
	var paymentReturn = consumePaymentReturn() || loginPayment;
	var methodReturn = new URLSearchParams(window.location.search).get('botsubscription_method_return');
	var page = currentPage();
	if (page !== 'checkout' && page !== nativePage && !nativeUrl(page)) { document.title = pages[page] + ' – ' + document.title; }

	function nativeUrl(slug) {
		var permalink = config.pageUrls && config.pageUrls[slug];
		if (!permalink) { return null; }
		try {
			var url = new URL(permalink, window.location.href);
			return url.origin === window.location.origin && !url.username && !url.password ? url : null;
		} catch (error) {
			return null;
		}
	}

	function portalUrl(slug) {
		var destination = nativeUrl(slug);
		if (destination) { return destination.href; }
		var url = new URL(window.location.href);
		var canonical = nativeUrl('checkout') || (config.permalink ? new URL(config.permalink, url) : null);
		var plainId = url.searchParams.get('page_id');
		url.hash = url.search = '';
		if (canonical && canonical.origin === url.origin) {
			url.pathname = canonical.pathname;
			url.search = canonical.search;
		} else if (plainId && /^\d+$/.test(plainId)) {
			url.searchParams.set('page_id', plainId);
		}
		if (slug !== 'checkout') { url.searchParams.set('bs_page', slug); }
		return url.href;
	}

	function currentPage() {
		var slug = nativePage === 'checkout' ? new URLSearchParams(window.location.search).get('bs_page') : nativePage;
		var normalize = false;
		if (authReturn) {
			slug = storageGet(LOGIN_PAGE_KEY) || slug;
			storageRemove(LOGIN_PAGE_KEY);
			normalize = !!slug;
		}
		if (methodReturn === 'success' || methodReturn === 'cancelled') {
			slug = 'payment-methods';
			normalize = true;
		}
		if (paymentReturn && slug) { normalize = true; }
		if (paymentReturn || !Object.prototype.hasOwnProperty.call(pages, slug)) { slug = 'checkout'; }
		if (normalize && (nativePage === slug || !nativeUrl(slug))) { window.history.replaceState({}, document.title, portalUrl(slug)); }
		return slug;
	}

	function pageLink(slug, label, className) {
		var link = text('a', label || pages[slug], className);
		link.href = portalUrl(slug);
		return link;
	}

	function consumePaymentReturn() {
		var url = new URL(window.location.href);
		var attempt = url.searchParams.get('botsubscription_attempt');
		if (!attempt) { return null; }
		var result = url.searchParams.get('botsubscription_result');
		url.searchParams.delete('botsubscription_attempt');
		url.searchParams.delete('botsubscription_result');
		if (validAttemptId(attempt) && (result === 'success' || result === 'cancelled')) {
			url.searchParams.delete('token');
			url.searchParams.delete('PayerID');
		}
		window.history.replaceState({}, document.title, url.toString());
		if (!validAttemptId(attempt)) { return null; }
		return { attempt: attempt, success: result === 'success', cancelled: result === 'cancelled' };
	}

	// Only a login callback resumes the payment. Any other visit discards it and starts at plan selection.
	function consumeLoginPayment() {
		var stored = storageGet(LOGIN_PAYMENT_KEY);
		storageRemove(LOGIN_PAYMENT_KEY);
		if (!authReturn || !stored) { return null; }
		var parts = stored.split('|');
		if (!validAttemptId(parts[0])) { return null; }
		return { attempt: parts[0], success: parts[1] === 'success', cancelled: parts[1] === 'cancelled' };
	}

	function storageGet(key) {
		try {
			return window.sessionStorage.getItem(key + storageSuffix);
		} catch (error) {
			return null;
		}
	}

	function storageSet(key, value) {
		try {
			window.sessionStorage.setItem(key + storageSuffix, value);
		} catch (error) {
			// Recovery remains available through the HttpOnly browser session.
		}
	}

	function storageRemove(key) {
		try {
			window.sessionStorage.removeItem(key + storageSuffix);
		} catch (error) {
			// Storage may be disabled without making the active page unusable.
		}
	}

	function clearTopupKey(expected) {
		if (expected && storageGet(TOPUP_IDEMPOTENCY_KEY) !== expected) { return; }
		storageRemove(TOPUP_RECOVERY_KEY);
		storageRemove(TOPUP_IDEMPOTENCY_KEY);
	}

	// Only a confirmed balance read can retire a key linked by an earlier conflict.
	function releaseRecoveredTopup(data) {
		if (data.request_type !== 'balance' || data.stale || !machine.isTerminal(machine.fromAttempt(data))) { return; }
		var key = storageGet(TOPUP_IDEMPOTENCY_KEY);
		if (validAttemptId(key) && validAttemptId(data.attempt_id) && storageGet(TOPUP_RECOVERY_KEY) === data.attempt_id + '|' + key) {
			clearTopupKey(key);
		}
	}

	function text(tag, value, className) {
		var node = document.createElement(tag);
		node.textContent = value || '';
		if (className) {
			node.className = className;
		}
		return node;
	}

	// aria-busy drives the spinner style; callers manage the disabled state separately.
	function setBusy(control, busy) {
		if (control && typeof control.setAttribute === 'function') {
			control.setAttribute('aria-busy', busy ? 'true' : 'false');
		}
	}

	function uuid() {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
		if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') { throw new Error(config.messages.secureRandomError); }

		var bytes = new Uint8Array(16);
		window.crypto.getRandomValues(bytes);
		bytes[6] = (bytes[6] & 0x0f) | 0x40;
		bytes[8] = (bytes[8] & 0x3f) | 0x80;

		return Array.prototype.map.call(bytes, function (byte, index) {
			var separator = [4, 6, 8, 10].indexOf(index) !== -1 ? '-' : '';
			return separator + byte.toString(16).padStart(2, '0');
		}).join('');
	}

	function errorMessage(payload) {
		if (payload && typeof payload.message === 'string' && payload.message.length <= 500) {
			return payload.message;
		}
		return config.messages.genericError;
	}

	function displayDate(value) {
		return new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
	}

	function staleMessage(attempt) {
		return attempt.last_error_code === 'SUBSCRIPTION_IN_PROGRESS' || attempt.last_error_code === 'IDEMPOTENCY_KEY_IN_PROGRESS'
			? config.messages.paymentPreparing
			: config.messages.statusRefreshDelayed;
	}

	function retryHint(seconds) {
		return seconds < 60
			? config.messages.retryInSeconds.replace('%s', String(Math.ceil(seconds)))
			: config.messages.retryInMinutes.replace('%s', String(Math.ceil(Math.min(seconds, 3600) / 60)));
	}

	function merchantOption(account) {
		var label = account.label || account.provider;
		if (account.environment === 'sandbox') { label += ' (' + config.messages.sandboxMethod + ')'; }
		if (config.localApi && account.environment === 'production') { label += ' (' + config.messages.liveMethod + ')'; }
		return { value: account.id, label: label };
	}

	function merchantChoices(fieldName, accounts) {
		var field = document.createElement('fieldset');
		field.className = 'botsubscription-checkout__merchants';
		field.appendChild(text('legend', config.messages.choosePayment));
		var choices = document.createElement('div');
		field.appendChild(choices);
		function update(accounts, prior) {
			var preferred = accounts.find(function (item) { return item.id === prior; }) || accounts[0];
			choices.replaceChildren();
			accounts.forEach(function (item) {
				var label = document.createElement('label');
				var radio = document.createElement('input');
				radio.type = 'radio';
				radio.name = fieldName;
				radio.value = item.id;
				radio.required = true;
				radio.checked = item === preferred;
				label.setAttribute('data-provider', item.provider);
				label.setAttribute('data-initial', Array.from((item.label || item.provider).trim())[0] || '');
				var name = text('span', item.label || item.provider);
				if (item.environment === 'sandbox' || (config.localApi && item.environment === 'production')) {
					name.appendChild(text('small', item.environment === 'sandbox' ? config.messages.sandboxMethod : config.messages.liveMethod));
				}
				label.append(name, radio);
				choices.appendChild(label);
			});
		}
		function selected() {
			var radio = choices.querySelector('input:checked');
			return radio ? radio.value : '';
		}
		if (accounts) { update(accounts); }
		return { field: field, selected: selected, update: update };
	}

	function validRequirements(data) {
		if (!data || typeof data.email_required !== 'boolean') { return false; }
		var currencies = data.settlement_currencies;
		return currencies === null || (Array.isArray(currencies) && currencies.length > 0
			&& currencies.every(function (value) { return typeof value === 'string' && /^[A-Z0-9]{3,20}$/.test(value); }));
	}

	function rejectedConfiguration(error) {
		if (error.status === 400 && error.code === 'botsubscription_checkout_payment_gateway_unavailable') { return true; }
		return error.status === 422 && (error.code === 'botsubscription_checkout_environment_mismatch'
			|| error.code === 'botsubscription_checkout_payment_return_url_not_allowed');
	}

	function validAttemptView(data, attemptId) {
		return data && data.attempt_id === attemptId && ['submitting', 'pending', 'action_required', 'completed', 'failed', 'cancelled', 'expired'].indexOf(data.status) !== -1
			&& (data.poll_after === null || (Number.isFinite(data.poll_after) && data.poll_after >= 1 && data.poll_after <= 3600));
	}

	function cryptoDeadline(action) {
		if (!action || action.type !== 'crypto') { return 0; }
		var deadlines = [action.expires_at, action.qr_code && action.qr_code.expires_at]
			.filter(function (value) { return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(value); })
			.map(Date.parse).filter(Number.isFinite);
		return deadlines.length ? Math.min.apply(null, deadlines) : 0;
	}

	function validAttemptId(value) {
		return typeof value === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value);
	}

	function httpsUrl(value) {
		if (typeof value !== 'string' || !/^https:\/\//i.test(value) || /[\x00-\x20\x7f\\]/.test(value)) { return null; }
		try {
			var url = new URL(value);
			return url.username || url.password || url.port ? null : url.href;
		} catch (error) {
			return null;
		}
	}

	function failureText(error) {
		var message = error.message || config.messages.genericError;
		return validAttemptId(error.requestId) ? message + ' ' + config.messages.supportReference + ' ' + error.requestId : message;
	}

	function showIssue(target, title, message, error, action) {
		var notice = document.createElement('div');
		notice.className = 'botsubscription-checkout__issue';
		notice.appendChild(text('strong', title));
		notice.appendChild(text('p', message || config.messages.genericError));
		if (action) { notice.appendChild(action); }
		if (validAttemptId(error.requestId)) {
			var details = document.createElement('details');
			details.appendChild(text('summary', config.messages.supportReference.replace(/:$/, '')));
			details.appendChild(text('code', error.requestId));
			if (window.navigator && window.navigator.clipboard && window.navigator.clipboard.writeText) {
				var copy = text('button', config.messages.copyReference, 'botsubscription-checkout__copy');
				copy.type = 'button';
				copy.addEventListener('click', async function () {
					try {
						await window.navigator.clipboard.writeText(error.requestId);
						copy.textContent = config.messages.referenceCopied;
					} catch (failure) {
						copy.replaceWith(text('span', config.messages.copyManually));
					}
				});
				details.appendChild(copy);
			}
			notice.appendChild(details);
		}
		target.replaceChildren(notice);
	}

	function confirmAction(panel, trigger, title, description, label, proceed) {
		var dialog = document.createElement('dialog');
		if (typeof dialog.showModal !== 'function') {
			if (window.confirm(description)) { return proceed(); }
			return;
		}
		if (panel.querySelector('dialog')) { return; }
		dialog.className = 'botsubscription-checkout__dialog';
		var heading = text('h3', title);
		var body = text('p', description);
		heading.id = 'bs-title-' + panel.id;
		body.id = 'bs-description-' + panel.id;
		dialog.setAttribute('aria-labelledby', heading.id);
		dialog.setAttribute('aria-describedby', body.id);
		var actions = document.createElement('div');
		var cancel = text('button', config.messages.cancelDialog, 'botsubscription-checkout__dialog-cancel');
		var confirm = text('button', label, 'wp-element-button');
		cancel.type = confirm.type = 'button';
		cancel.autofocus = true;
		actions.append(cancel, confirm);
		dialog.append(heading, body, actions);
		dialog.addEventListener('close', function () {
			dialog.remove();
			if (!trigger.disabled && trigger.isConnected) { trigger.focus(); }
		});
		cancel.addEventListener('click', function () { dialog.close(); });
		confirm.addEventListener('click', function () {
			if (!dialog.open || !trigger.isConnected || trigger.disabled) { return; }
			dialog.close();
			return proceed();
		});
		panel.appendChild(dialog);
		dialog.showModal();
	}

	function validBootstrap(data) {
		var auth = data && data.authentication;
		return !!auth && typeof auth.authenticated === 'boolean'
			&& Array.isArray(auth.allowed_platforms) && auth.allowed_platforms.length === 1
			&& ['discord', 'telegram'].indexOf(auth.allowed_platforms[0]) !== -1
			&& (!auth.authenticated || auth.platform === auth.allowed_platforms[0])
			&& typeof data.csrf_token === 'string' && data.csrf_token.length > 0
			&& Array.isArray(data.plans) && Array.isArray(data.merchant_accounts)
			&& Number.isFinite(data.polling_timeout_seconds) && data.polling_timeout_seconds > 0;
	}

	function Checkout(root) {
		this.root = root;
		this.statusNode = root.querySelector('[data-checkout-status]');
		this.contentNode = root.querySelector('[data-checkout-content]');
		this.titleNode = root.querySelector('.botsubscription-checkout__title');
		this.backLink = root.querySelector('[data-checkout-back]');
		this.state = machine.STATES.LOADING;
		this.bootstrapData = null;
		this.csrfToken = '';
		this.attempt = null;
		this.pollTimer = null;
		this.pollStartedAt = 0;
		this.requestControllers = new Set();
		this.readControlTimers = new Set();
		this.removalObserver = null;
		this.retryTimer = null;
		this.statusRefreshTimer = null;
		this.refreshInFlight = false;
		this.nextRefreshAt = 0;
		this.viewGeneration = 0;
		this.loginPayment = null;
	}

	Checkout.prototype.start = async function () {
		this.monitorRemoval();
		var generation = this.viewGeneration;
		var active = function () {
			return generation === this.viewGeneration && document.documentElement.contains(this.root);
		}.bind(this);

		if (this.root.getAttribute('data-configured') !== 'true') {
			this.setState(machine.STATES.CONFIGURATION_ERROR, config.messages.configurationError);
			return;
		}

		var loginMessage = '';
		var destination = page !== nativePage && !paymentReturn && nativeUrl(page);
		if (destination && !authReturn) {
			window.location.replace(destination.href);
			return;
		}

		if (authReturn) {
			if (!authReturn.error && !authReturn.ambiguous && /^[A-Za-z0-9_-]{43}$/.test(authReturn.exchange) &&
				(authReturn.projectId === null || validAttemptId(authReturn.projectId))) {
				try {
					await this.completeLogin(authReturn.exchange, authReturn.projectId);
					if (!active()) { return; }
					if (destination) {
						window.location.replace(destination.href);
						return;
					}
				} catch (loginError) {
					if (!active()) { return; }
					loginMessage = failureText(loginError);
				}
			} else {
				loginMessage = this.authReturnMessage(authReturn);
			}
		}

		try {
			var payload = await this.request('/bootstrap', { method: 'GET' });
			if (!active()) { return; }
			if (!validBootstrap(payload && payload.data)) {
				var invalid = new Error(config.messages.invalidBootstrap);
				invalid.code = 'INVALID_BOOTSTRAP';
				throw invalid;
			}
			this.bootstrapData = payload.data;
			this.csrfToken = payload.data.csrf_token;

			var attemptId = this.recoveryAttemptId();
			if (!this.bootstrapData.authentication || !this.bootstrapData.authentication.authenticated) {
				if (attemptId) { this.renderPaymentLogin(attemptId, loginMessage); }
				else { this.renderLogin(loginMessage); }
				return;
			}

			if (attemptId) {
				await this.refreshAttempt(attemptId);
				return;
			}

			this.renderReady();
		} catch (error) {
			if (active()) { this.renderLoadError(error); }
		}
	};

	Checkout.prototype.renderLoadError = function (error) {
		this.stopPolling();
		this.contentNode.replaceChildren();
		this.setState(machine.STATES.CONFIGURATION_ERROR, error.message || config.messages.genericError);
		if (error.requestId) {
			this.contentNode.appendChild(text('p', config.messages.supportReference + ' ' + error.requestId, 'botsubscription-checkout__reference'));
		}
		var retry = document.createElement('button');
		retry.type = 'button';
		retry.className = 'botsubscription-checkout__button wp-element-button';
		retry.textContent = config.messages.retryLoading;
		retry.disabled = Number.isFinite(error.retryAfter) && error.retryAfter > 0;
		if (retry.disabled) {
			var waiting = text('p', config.messages.retryWaiting);
			this.contentNode.appendChild(waiting);
			this.retryTimer = window.setTimeout(function () {
				retry.disabled = false;
				waiting.hidden = true;
				this.retryTimer = null;
			}.bind(this), Math.min(error.retryAfter, 3600) * 1000);
		}
		retry.addEventListener('click', function () {
			retry.disabled = true;
			this.contentNode.replaceChildren();
			this.setState(machine.STATES.LOADING, config.messages.loading);
			this.statusNode.setAttribute('tabindex', '-1');
			this.statusNode.focus();
			this.start();
		}.bind(this));
		this.contentNode.appendChild(retry);
	};

	Checkout.prototype.completeLogin = async function (exchangeKey, projectId) {
		if (!sharedExchangePromise) {
			sharedExchangePromise = (async function () {
				var context = await this.request('/auth/context', { method: 'GET' });
				this.csrfToken = context.data.csrf_token;
				return this.request('/auth/exchange', {
					method: 'POST',
					body: JSON.stringify({ key: exchangeKey, project_id: projectId || undefined })
				});
			}.bind(this)());
		}

		return sharedExchangePromise;
	};

	Checkout.prototype.authReturnMessage = function (result) {
		if (result.error === 'CANCELLED') {
			return config.messages.loginCancelled;
		}

		if (['RATE_LIMITED', 'UNAVAILABLE'].indexOf(result.federationReason) !== -1) {
			return config.messages.loginUnavailable;
		}

		if (result.error === 'CONFLICT' || result.federationHandle) {
			return config.messages.accountLinkRequired;
		}

		return result.exchange ? config.messages.loginExpired : config.messages.loginUnavailable;
	};

	Checkout.prototype.request = async function (path, options, timeoutMs) {
		var controller = new AbortController();
		this.requestControllers.add(controller);
		var timeout = window.setTimeout(function () {
			controller.abort();
		}, timeoutMs || 35000);
		var requestOptions = Object.assign({
			credentials: 'same-origin',
			headers: { 'Accept': 'application/json' },
			signal: controller.signal
		}, options || {});

		if (requestOptions.body) {
			requestOptions.headers = Object.assign({}, requestOptions.headers, {
				'Content-Type': 'application/json',
				'X-BotSubscription-CSRF': this.csrfToken
			});
		}

		try {
			var response = await fetch(config.restUrl.replace(/\/$/, '') + path, requestOptions);
			var payload = await response.json();
			var isError = payload && typeof payload.code === 'string'
				&& payload.code.indexOf('botsubscription_checkout_') === 0
				&& payload.data && payload.data.status >= 400;
			if (!response.ok || isError) {
				var error = new Error(errorMessage(payload));
				error.code = payload && payload.code ? payload.code : 'request_failed';
				error.status = response.ok && isError && Number.isInteger(payload.data.status) && payload.data.status <= 599
					? payload.data.status : response.status;
				error.retryAfter = payload && payload.data ? payload.data.retry_after_seconds : null;
				error.requestId = payload && payload.data && validAttemptId(payload.data.request_id) ? payload.data.request_id : null;
				error.attemptId = payload && payload.data && validAttemptId(payload.data.attempt_id) ? payload.data.attempt_id : null;
				error.methodRejectedBeforeSubmission = !!(payload && payload.data && payload.data.method_rejected_before_submission === true);
				error.optionsRejectedBeforeSubmission = !!(payload && payload.data && payload.data.options_rejected_before_submission === true);
				error.rejectedBeforeSubmission = !!(payload && payload.data && payload.data.rejected_before_submission === true);
				error.hostedPlanRejected = !!(payload && payload.data && payload.data.hosted_plan_rejected === true);
				throw error;
			}
			return payload;
		} catch (error) {
			if (error.code && typeof error.code === 'string') {
				throw error;
			}
			var interrupted = new Error(config.messages.genericError);
			interrupted.interrupted = true;
			throw interrupted;
		} finally {
			window.clearTimeout(timeout);
			this.requestControllers.delete(controller);
		}
	};

	Checkout.prototype.setState = function (next, message) {
		this.state = machine.transition(this.state, next);
		this.updateBackLink();

		this.root.setAttribute('data-checkout-state', this.state);
		if (this.titleNode) {
			var titles = {
				configuration_error: config.messages.errorTitle,
				loading: config.messages.loadingTitle,
				unauthenticated: config.messages.connectTitle,
				ready: this.checkoutHeading(),
				action_required: config.messages.actionTitle,
				pending: config.messages.pendingTitle,
				completed: config.messages.completeTitle
			};
			this.titleNode.textContent = titles[this.state] || config.messages.paymentTitle;
		}
		if (message) {
			this.statusNode.textContent = message;
		}
	};

	Checkout.prototype.renderLogin = function (message) {
		this.paymentPanel = null;
		this.stopPolling();
		this.contentNode.replaceChildren();
		this.setState(machine.STATES.UNAUTHENTICATED, message || config.messages.loginRequired);

		var authentication = this.bootstrapData && this.bootstrapData.authentication
			? this.bootstrapData.authentication
			: {};
		var platforms = authentication.allowed_platforms || [];
		var readiness = this.bootstrapData && this.bootstrapData.login_readiness;
		if (readiness && readiness.message) {
			var readinessMessage = readiness.message;
			if (validAttemptId(readiness.request_id)) {
				readinessMessage += ' ' + config.messages.supportReference + ' ' + readiness.request_id;
			}
			if (readiness.code === 'LOCAL_HTTP_UNVERIFIED' && !readiness.blocked) {
				this.localHint = text('p', config.messages.localMode, 'botsubscription-checkout__hint');
				this.contentNode.appendChild(this.localHint);
			} else if (message) {
				this.contentNode.appendChild(text('p', readinessMessage));
			} else {
				this.statusNode.textContent = readinessMessage;
			}
		}

		platforms.forEach(function (platform) {
			var button = document.createElement('button');
			button.type = 'button';
			button.disabled = !!(readiness && readiness.blocked);
			button.setAttribute('data-login-platform', platform);
			button.className = 'botsubscription-checkout__button wp-element-button';
			button.textContent = platform === 'telegram'
				? config.messages.loginWithTelegram
				: config.messages.loginWithDiscord;
			button.addEventListener('click', function () {
				this.beginLogin(platform, button);
			}.bind(this));
			this.contentNode.appendChild(button);
			if (readiness && readiness.blocked && readiness.code === 'LOGIN_INITIALIZATION_REJECTED') {
				this.allowLoginRetry(button, readiness.retry_after_seconds);
			}
		}.bind(this));

		if (!platforms.length) {
			this.statusNode.textContent = config.messages.loginUnavailable;
		}
	};

	// Payment status is private to the buyer, so an expired login is renewed before checking it.
	Checkout.prototype.renderPaymentLogin = function (attemptId, message) {
		var result = paymentReturn && paymentReturn.attempt === attemptId
			? (paymentReturn.success ? 'success' : paymentReturn.cancelled ? 'cancelled' : '')
			: '';
		this.attempt = null;
		this.renderLogin(message || config.messages.paymentLogin);
		this.loginPayment = attemptId + '|' + result;
	};

	Checkout.prototype.handlePaymentAccessError = function (error, attemptId) {
		var unavailable = machine.isAccountUnavailable(error.code);
		if (!unavailable && !machine.isAuthenticationRequired(error.code)) { return false; }

		this.attempt = null;
		if (this.bootstrapData && this.bootstrapData.authentication) {
			this.bootstrapData.authentication.authenticated = false;
		}
		if (unavailable) {
			this.stopPolling();
			this.paymentPanel = null;
			this.contentNode.replaceChildren();
			this.setState(machine.STATES.UNAUTHENTICATED, failureText(error));
		} else if (attemptId) {
			this.renderPaymentLogin(attemptId);
		} else {
			this.renderLogin(error.message || config.messages.loginRequired);
		}
		return true;
	};

	Checkout.prototype.allowLoginRetry = function (button, seconds) {
		if (!Number.isFinite(seconds) || seconds <= 0) {
			return;
		}
		button.disabled = true;
		if (this.retryTimer) {
			window.clearTimeout(this.retryTimer);
		}
		this.monitorRemoval();
		this.retryTimer = window.setTimeout(function () {
			this.retryTimer = null;
			button.disabled = false;
			this.statusNode.textContent = config.messages.loginRetryReady;
		}.bind(this), Math.min(seconds, 3600) * 1000);
	};

	Checkout.prototype.beginLogin = async function (platform, button) {
		button.disabled = true;
		setBusy(button, true);
		if (this.localHint) { this.localHint.hidden = true; }
		this.statusNode.textContent = config.messages.loginStarting;

		try {
			if (this.loginPayment) {
				// Another tab may have replaced the browser session while this one waited for the payment.
				var context = await this.request('/auth/context', { method: 'GET' });
				this.csrfToken = context.data.csrf_token;
			}
			var payload = await this.request('/auth/login', {
				method: 'POST',
				body: JSON.stringify({ platform: platform })
			});

			var destination = httpsUrl(payload.data && payload.data.authorization_url);
			if (!destination) {
				throw new Error(config.messages.loginUnavailable);
			}

			if (page === 'checkout') { storageRemove(LOGIN_PAGE_KEY); }
			else { storageSet(LOGIN_PAGE_KEY, page); }
			if (this.loginPayment) { storageSet(LOGIN_PAYMENT_KEY, this.loginPayment); }
			window.location.assign(destination);
		} catch (error) {
			this.statusNode.textContent = failureText(error);
			setBusy(button, false);
			button.disabled = error.code === 'botsubscription_checkout_login_initialization_rejected'
				|| error.code === 'botsubscription_checkout_login_return_url_unavailable';
			if (error.code === 'botsubscription_checkout_login_initialization_rejected'
				|| (Number.isFinite(error.retryAfter) && error.retryAfter > 0)) {
				this.allowLoginRetry(button, error.retryAfter);
			}
		}
	};

	Checkout.prototype.checkoutHeading = function () {
		return pages[page] || config.messages.checkoutTitle;
	};

	Checkout.prototype.updateBackLink = function () {
		if (!this.backLink) { return; }
		var account = page !== 'checkout' && this.state === machine.STATES.READY;
		var payment = this.attempt && (machine.isTerminal(this.state) || this.state === machine.STATES.PENDING || this.state === machine.STATES.ACTION_REQUIRED);
		this.backLink.hidden = !account && !payment;
		if (this.backLink.hidden) { return; }
		// Only navigate to canonical portal pages, never to a provider or a callback URL.
		var previous = account && Object.keys(pages).find(function (slug) {
			return slug !== page && portalUrl(slug) === document.referrer;
		});
		var destination = previous || (account && page === 'balance-activity' ? 'balance' : 'checkout');
		this.backLink.href = portalUrl(destination);
		this.backLink.title = config.messages.backTo.replace('%s', pages[destination]);
		this.backLink.setAttribute('aria-label', this.backLink.title);
	};

	Checkout.prototype.renderNavigation = function () {
		var nav = document.createElement('nav');
		nav.className = 'botsubscription-checkout__sidebar';
		nav.setAttribute('aria-label', config.messages.accountMenu);
		var toggle = text('button', config.messages.accountMenu, 'botsubscription-checkout__menu-toggle');
		toggle.type = 'button';
		toggle.setAttribute('aria-expanded', 'false');
		var menu = document.createElement('div');
		menu.id = this.root.id + '-navigation';
		menu.className = 'botsubscription-checkout__menu';
		toggle.setAttribute('aria-controls', menu.id);
		toggle.addEventListener('click', function () {
			toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') !== 'true'));
		});
		nav.appendChild(toggle);
		nav.appendChild(menu);
		var groups = { checkout: config.messages.myAccount, 'payment-methods': config.messages.payments, balance: config.messages.wallet };
		Object.keys(pages).forEach(function (slug) {
			if (['documents', 'billing', 'balance-activity'].includes(slug)) { return; }
			if (groups[slug]) { menu.appendChild(text('span', groups[slug], 'botsubscription-checkout__group')); }
			var link = pageLink(slug);
			link.setAttribute('data-page', slug);
			if (slug === page || (slug === 'balance' && page === 'balance-activity')) { link.setAttribute('aria-current', slug === page ? 'page' : 'location'); }
			if (slug === 'balance') {
				this.balanceBadge = text('span', this.balanceLabel || '', 'botsubscription-checkout__balance-badge');
				link.appendChild(this.balanceBadge);
			}
			menu.appendChild(link);
		}, this);
		this.renderIdentity(menu);
		this.contentNode.appendChild(nav);
		if (page !== 'balance' && !this.balanceLabel) { this.loadMenuBalance(); }
	};

	Checkout.prototype.updateMenuBalance = function (data) {
		var amount = this.accountRows('balance', data, 0)[0];
		this.balanceLabel = amount;
		if (this.balanceBadge) { this.balanceBadge.textContent = amount; }
	};

	Checkout.prototype.loadMenuBalance = async function () {
		var generation = this.viewGeneration;
		if (!this.csrfToken || !this.balanceBadge || this.balanceGeneration === generation) { return; }
		this.balanceGeneration = generation;
		try {
			var response = await this.request('/account/balance', { method: 'POST', body: '{}' });
			if (generation === this.viewGeneration && document.documentElement.contains(this.balanceBadge)) {
				this.updateMenuBalance(response.data);
			}
		} catch (error) {
			// A wallet outage must not block checkout or imply a zero balance.
			if (generation === this.viewGeneration) { this.balanceBadge.textContent = ''; }
		}
	};

	Checkout.prototype.renderReady = function (selection) {
		this.paymentPanel = null;
		if (!this.bootstrapData.authentication || !this.bootstrapData.authentication.authenticated) {
			this.renderLogin();
			return;
		}

		this.stopPolling();
		this.monitorRemoval();
		this.contentNode.replaceChildren();
		this.setState(machine.STATES.READY, '');

		this.statusNode.textContent = '';
		this.renderNavigation();

		var plans = this.bootstrapData.plans || [];
		var accounts = this.bootstrapData.merchant_accounts || [];
		if (page === 'payment-methods') {
			this.statusNode.textContent = config.messages.methodsHelp;
			return this.renderMethodManager(accounts);
		}
		if (page !== 'checkout') {
			var endpoints = { 'payment-history': 'history', 'balance-activity': 'transactions' };
			return this.renderAccountDetails(endpoints[page] || page);
		}

		if (this.bootstrapData.website_pending) {
			this.statusNode.textContent = config.messages.websitePending;
			this.contentNode.appendChild(pageLink('memberships', config.messages.openMemberships));
			return;
		}
		if (!plans.length || !accounts.length) {
			this.contentNode.appendChild(pageLink('memberships', config.messages.openMemberships));
			this.statusNode.textContent = !plans.length
				? (this.bootstrapData.auth_restricted_total > 0 ? config.messages.authRestrictedPlans : config.messages.noPlans)
				: config.messages.noPaymentOptions;
			return;
		}
		return this.loadPlanChoices(plans, accounts, selection);
	};

	Checkout.prototype.loadPlanChoices = async function (plans, accounts, selection) {
		var generation = this.viewGeneration;
		var blocked = new Set();
		var unavailable = false;
		if (this.csrfToken) {
			this.statusNode.textContent = config.messages.checkingPlans;
			try {
				var response = await this.request('/account/plan-availability', { method: 'POST', body: '{}' });
				var data = response.data;
				if (!data || ![data.one_time, data.recurring].every(function (list) {
					return Array.isArray(list) && list.length <= 500 && list.every(validAttemptId);
				})) { throw new Error(config.messages.planCheckUnavailable); }
				plans.forEach(function (plan) {
					var ids = plan.recurring ? data.recurring : data.one_time;
					if (ids.includes(plan.id.toLowerCase())) { blocked.add(plan.id); }
				});
			} catch (error) {
				if (generation !== this.viewGeneration || !document.documentElement.contains(this.root)) { return; }
				if (machine.isAuthenticationRequired(error.code)) {
					this.bootstrapData.authentication.authenticated = false;
					this.renderLogin(config.messages.loginRequired);
					return;
				}
				if (this.handlePaymentAccessError(error)) { return; }
				unavailable = true;
			}
		}
		if (generation !== this.viewGeneration || !document.documentElement.contains(this.root)) { return; }
		this.renderPurchaseForm(plans, accounts, selection, blocked, unavailable);
	};

	Checkout.prototype.renderIdentity = function (parent) {
		var authPanel = document.createElement('div');
		authPanel.className = 'botsubscription-checkout__authentication';
		var platform = this.bootstrapData.authentication.platform;
		var name = this.bootstrapData.authentication.display_name;
		if (typeof name === 'string' && name.trim() && name.trim().toLowerCase() !== 'unknown') {
			var display = text('bdi', name, 'botsubscription-checkout__customer-name');
			display.title = name;
			authPanel.appendChild(display);
		}
		authPanel.appendChild(text(
			'span',
			platform === 'telegram' ? config.messages.loggedInTelegram : config.messages.loggedInDiscord,
			'botsubscription-checkout__authentication-status'
		));
		authPanel.setAttribute('data-platform', platform);
		authPanel.setAttribute('role', 'group');
		authPanel.setAttribute('aria-label', config.messages.connectedAccount);
		var logout = document.createElement('button');
		logout.type = 'button';
		logout.className = 'botsubscription-checkout__logout';
		logout.textContent = config.messages.logout;
		logout.addEventListener('click', this.logout.bind(this));
		authPanel.appendChild(logout);
		(parent || this.contentNode).appendChild(authPanel);
	};

	Checkout.prototype.renderPurchaseForm = function (plans, accounts, selection, blocked, unavailable) {
		var available = plans.filter(function (plan) { return !blocked || !blocked.has(plan.id); });
		if (!available.length) {
			this.statusNode.textContent = config.messages.allPlansActive;
			this.contentNode.appendChild(pageLink('memberships', config.messages.openMemberships, 'wp-element-button'));
			return;
		}
		this.statusNode.textContent = this.bootstrapData.auth_restricted_total > 0
			? config.messages.ready + ' ' + config.messages.authRestrictedPlans
			: config.messages.ready;

		var form = document.createElement('form');
		form.className = 'botsubscription-checkout__form';
		form.noValidate = true;

		var order = document.createElement('section');
		order.className = 'botsubscription-checkout__order';
		if (unavailable) { form.appendChild(text('p', config.messages.planCheckUnavailable, 'botsubscription-checkout__hint')); }
		order.appendChild(text('h3', config.messages.orderOverview, 'screen-reader-text'));
		form.appendChild(order);
		var planFieldset = document.createElement('fieldset');
		planFieldset.className = 'botsubscription-checkout__plans';
		if (plans.length === 1) { planFieldset.setAttribute('data-single', 'true'); }
		planFieldset.appendChild(text('legend', config.messages.choosePlan, plans.length === 1 ? 'screen-reader-text' : 'botsubscription-checkout__legend'));

		var initialPlan = selection && available.find(function (item) { return item.id === selection.plan_id; });
		if (!initialPlan) { selection = null; }
		var owned = plans.filter(function (plan) { return !available.includes(plan); });
		available.concat(owned).forEach(function (plan) {
			if (owned.includes(plan)) {
				var card = document.createElement('div');
				card.className = 'botsubscription-checkout__owned-plan';
				var details = document.createElement('span');
				details.className = 'botsubscription-checkout__plan-body';
				details.appendChild(text('span', plan.name, 'botsubscription-checkout__plan-name'));
				details.appendChild(text('span', config.messages.ownedPlanHint, 'botsubscription-checkout__plan-meta'));
				card.appendChild(details);
				card.appendChild(text('span', config.messages.ownedPlan, 'botsubscription-checkout__owned-badge'));
				planFieldset.appendChild(card);
				return;
			}
			var label = document.createElement('label');
			label.className = 'botsubscription-checkout__plan';
			var input = document.createElement('input');
			input.type = 'radio';
			input.name = 'plan_id';
			input.value = plan.id;
			input.required = true;
			input.checked = plan === (initialPlan || available[0]);
			input.hidden = plans.length === 1;
			label.appendChild(input);

			var body = document.createElement('span');
			body.className = 'botsubscription-checkout__plan-body';
			if (plans.length === 1) { body.appendChild(text('span', config.messages.membershipPass, 'botsubscription-checkout__eyebrow')); }
			body.appendChild(text('span', plan.name, 'botsubscription-checkout__plan-name'));
			if (plan.description) {
				body.appendChild(text('span', plan.description, 'botsubscription-checkout__plan-description'));
			}
			if (plan.trial) {
				body.appendChild(text('span', config.messages.trialPrefix + ' ' + plan.trial, 'botsubscription-checkout__plan-meta'));
			}
			if (plan.duration) {
				body.appendChild(text('span', plan.duration, 'botsubscription-checkout__plan-meta'));
			}
			if (plan.recurring === true) {
				body.appendChild(text('span', config.messages.recurringPlan, 'botsubscription-checkout__plan-meta'));
			}
			label.appendChild(body);
			if (plans.length > 1) {
				var price = text('span', plan.price_formatted, 'botsubscription-checkout__plan-price');
				if (plan.currency && !String(plan.price_formatted).includes(plan.currency)) {
					price.appendChild(text('span', plan.currency, 'botsubscription-checkout__price-unit'));
				}
				label.appendChild(price);
			}
			planFieldset.appendChild(label);
		});

		order.appendChild(planFieldset);
		order.setAttribute('data-layout', plans.length === 1 ? 'single' : 'multiple');
		var summary = document.createElement('section');
		summary.className = 'botsubscription-checkout__summary';
		if (plans.length > 1) { summary.className += ' screen-reader-text'; }
		summary.setAttribute('aria-live', 'polite');
		summary.setAttribute('aria-atomic', 'true');
		order.appendChild(summary);
		var foot = document.createElement('div');
		foot.className = 'botsubscription-checkout__order-foot';
		order.appendChild(foot);
		foot.appendChild(text('p', config.messages.planPriceNotice, 'botsubscription-checkout__hint'));
		if (!config.hideCoupon) { this.renderCouponPreview(form, foot); }

		var payment = document.createElement('section');
		payment.className = 'botsubscription-checkout__payment';
		form.appendChild(payment);
		var merchants = merchantChoices('merchant_account_id');
		payment.appendChild(merchants.field);
		var selectedMerchant = merchants.selected;
		var fields = document.createElement('div');
		fields.className = 'botsubscription-checkout__fields';

		var currencySelect = this.selectField('pay_currency', config.messages.currency, []);
		fields.appendChild(currencySelect.wrapper);
		var fixedCurrency = text('p', '', 'botsubscription-checkout__hint');
		fields.appendChild(fixedCurrency);

		var networkSelect = this.selectField('pay_network', config.messages.network, []);
		networkSelect.wrapper.hidden = true;
		fields.appendChild(networkSelect.wrapper);
		var paymentTypeSelect = this.selectField('payment_type', config.messages.paymentType, []);
		paymentTypeSelect.wrapper.hidden = true;
		paymentTypeSelect.select.disabled = true;
		fields.appendChild(paymentTypeSelect.wrapper);

		var emailField = this.inputField('email', 'email', config.messages.emailRequired, true);
		var emailInput = emailField.querySelector('input');
		fields.appendChild(emailField);
		payment.appendChild(fields);
		this.renderPaymentMethods(form, payment, selectedMerchant);

		var submit = document.createElement('button');
		submit.type = 'submit';
		submit.className = 'botsubscription-checkout__button wp-element-button';
		submit.textContent = config.messages.submit;
		payment.appendChild(submit);
		var retryRequirements = document.createElement('button');
		retryRequirements.type = 'button';
		retryRequirements.className = 'botsubscription-checkout__button wp-element-button';
		retryRequirements.textContent = config.messages.retryLoading;
		retryRequirements.hidden = true;
		payment.appendChild(retryRequirements);

		var requirementsVersion = 0;
		var requirementsRetryAt = 0;
		var formGeneration = this.viewGeneration;
		var paymentTypeAccount = null;
		var displayedPlan = null;
		var updateOptions = async function (rejection) {
			if (this.state === machine.STATES.SUBMITTING) { return; }
			var version = ++requirementsVersion;
			retryRequirements.hidden = true;
			window.clearTimeout(this.retryTimer);
			this.retryTimer = null;
			form.requirementsReady = false;
			submit.disabled = true;
			var selectedPlanInput = form.querySelector('input[name="plan_id"]:checked');
			var plan = plans.find(function (item) { return selectedPlanInput && item.id === selectedPlanInput.value; });
			this.renderPlanSummary(summary, plan, plans.length === 1);
			var availableAccounts = plan && plan.merchant_account_ids && plan.merchant_account_ids.length
				? accounts.filter(function (item) { return plan.merchant_account_ids.indexOf(item.id) !== -1; })
				: accounts;

			if (displayedPlan !== plan) {
				displayedPlan = plan;
				var prior = selectedMerchant() || (initialPlan && selection.merchant_account_id);
				merchants.update(availableAccounts, prior);
			}
			var merchantId = selectedMerchant();
			var account = availableAccounts.find(function (item) { return item.id === merchantId; });
			if (merchantId !== paymentTypeAccount) { emailInput.value = ''; }
			if (!account || account.id !== paymentTypeAccount) { paymentTypeSelect.select.value = ''; }
			paymentTypeAccount = account ? account.id : null;
			paymentTypeSelect.wrapper.hidden = !account || account.provider !== 'razorpay';
			paymentTypeSelect.select.disabled = true;
			if (form.updateSavedMethods) { form.updateSavedMethods(); }
			currencySelect.wrapper.hidden = fixedCurrency.hidden = true;
			networkSelect.wrapper.hidden = true;
			currencySelect.select.disabled = true;
			networkSelect.select.disabled = true;
			emailInput.required = false;
			emailField.hidden = emailInput.disabled = true;
			if (!account) {
				this.statusNode.textContent = config.messages.noPaymentOptions;
				return;
			}
			this.statusNode.textContent = config.messages.loadingRequirements;
			var requirements;
			try {
				var savedChoice = form.querySelector('select[name="payment_method_id"]');
				submit.textContent = savedChoice && savedChoice.value ? config.messages.paySavedMethod : config.messages.submit;
				if (!(savedChoice && savedChoice.value) && requirementsRetryAt > Date.now()) {
					this.statusNode.textContent = config.messages.retryWaiting;
					retryRequirements.hidden = false;
					retryRequirements.disabled = true;
					this.retryTimer = window.setTimeout(function () { retryRequirements.disabled = false; }, requirementsRetryAt - Date.now());
					this.monitorRemoval();
					return;
				}
				var result = savedChoice && savedChoice.value ? { data: { email_required: false, settlement_currencies: null } } : await this.request('/requirements', {
					method: 'POST',
					body: JSON.stringify({ merchant_account_id: account.id })
				});
				if (formGeneration !== this.viewGeneration || version !== requirementsVersion || form.isConnected === false) { return; }
				requirements = result.data;
				if (!validRequirements(requirements)) {
					throw new Error(config.messages.reqUnavailable);
				}
			} catch (error) {
				if (formGeneration !== this.viewGeneration || form.isConnected === false) { return; }
				var delay = Number.isFinite(error.retryAfter) && error.retryAfter > 0 ? Math.min(error.retryAfter, 3600) * 1000 : 0;
				if (error.status === 429 && delay) { requirementsRetryAt = Math.max(requirementsRetryAt, Date.now() + delay); }
				if (version !== requirementsVersion) { return; }
				if (!form.pendingPayment && this.state !== machine.STATES.SUBMITTING && this.handlePaymentAccessError(error)) { return; }
				showIssue(this.statusNode, config.messages.checkoutIssue, error.message || config.messages.reqUnavailable, error);
				retryRequirements.hidden = false;
				retryRequirements.disabled = delay > 0;
				if (delay) {
					this.retryTimer = window.setTimeout(function () { retryRequirements.disabled = false; }, delay);
					this.monitorRemoval();
				}
				return;
			}
			emailField.hidden = emailInput.disabled = !requirements.email_required;
			emailInput.required = requirements.email_required;
			if (emailInput.disabled) { emailInput.value = ''; }
			var additionalCurrencies = account && ['stripe', 'paypal'].indexOf(account.provider) !== -1
				? (plan.additional_currencies || []) : [];
			var currencies = plan ? [plan.currency].concat(additionalCurrencies) : [];

			if (requirements.settlement_currencies !== null) {
				currencies = requirements.settlement_currencies;
			} else if (account && account.supported_currencies && account.supported_currencies.length) {
				currencies = currencies.filter(function (currency) {
					return account.supported_currencies.indexOf(currency) !== -1;
				});
			}

			currencies = currencies.filter(function (value, index, source) { return source.indexOf(value) === index; });
			this.replaceOptions(currencySelect.select, currencies.map(function (currency) { return { value: currency, label: currency }; }));
			currencySelect.wrapper.hidden = currencies.length < 2;
			currencySelect.select.disabled = !currencies.length;
			fixedCurrency.hidden = currencies.length !== 1 || currencies[0] === plan.currency;
			fixedCurrency.textContent = fixedCurrency.hidden ? '' : config.messages.currency + ': ' + currencies[0];

			var networks = account && account.supported_networks ? account.supported_networks : [];
			this.replaceOptions(networkSelect.select, networks.map(function (network) { return { value: network, label: network.toUpperCase() }; }), true);
			networkSelect.wrapper.hidden = !networks.length;
			networkSelect.select.disabled = !networks.length;
			networkSelect.select.required = false;
			this.replaceOptions(paymentTypeSelect.select, account.provider === 'razorpay' ? [
				{ value: 'standard', label: config.messages.paymentTypeStandard },
				{ value: 'upi', label: config.messages.paymentTypeUpi }
			] : [], true);
			paymentTypeSelect.select.required = false;
			paymentTypeSelect.select.disabled = account.provider !== 'razorpay';
			form.requirementsReady = !!availableAccounts.length && !!currencies.length;
			submit.disabled = !form.requirementsReady || form.cooldown === true;
			this.statusNode.textContent = submit.disabled
				? config.messages.noPaymentOptions
				: (this.bootstrapData.auth_restricted_total > 0
					? config.messages.ready + ' ' + config.messages.authRestrictedPlans
					: config.messages.ready);
			if (rejection) { showIssue(this.statusNode, config.messages.checkoutIssue, rejection.message, rejection); }
		}.bind(this);

		form.refreshRequirements = updateOptions;
		form.addEventListener('change', function (event) {
			if (event.target.name === 'payment_method_id') {
				storageRemove(IDEMPOTENCY_KEY);
				updateOptions();
			}
			if (event.target.name === 'plan_id' || event.target.name === 'merchant_account_id') {
				var saved = form.querySelector('select[name="payment_method_id"]');
				if (saved) { saved.value = ''; }
				storageRemove(IDEMPOTENCY_KEY);
				updateOptions();
			}
		});
		form.addEventListener('submit', this.submit.bind(this));
		retryRequirements.addEventListener('click', function () {
			if (!retryRequirements.disabled) { updateOptions(); }
		});
		this.contentNode.appendChild(form);
		updateOptions();
		if (form.loadSavedMethods) { form.loadSavedMethods(); }
	};

	Checkout.prototype.readControl = function (button, blocked) {
		var busy = false;
		var deadline = 0;
		var timer = null;
		var generation = this.viewGeneration;
		var update = function () {
			button.disabled = busy || Date.now() < deadline || !!(blocked && blocked());
			setBusy(button, busy);
			if (timer !== null) { window.clearTimeout(timer); this.readControlTimers.delete(timer); timer = null; }
			if (Date.now() < deadline && generation === this.viewGeneration) {
				timer = window.setTimeout(function () {
					this.readControlTimers.delete(timer);
					timer = null;
					if (generation === this.viewGeneration) { update(); }
				}.bind(this), deadline - Date.now());
				this.readControlTimers.add(timer);
			}
		}.bind(this);
		return {
			begin: function () {
				if (busy || Date.now() < deadline || generation !== this.viewGeneration) { return false; }
				busy = true; update(); return true;
			}.bind(this),
			defer: function (error) {
				if (Number.isFinite(error.retryAfter) && error.retryAfter > 0) {
					deadline = Date.now() + Math.min(3600, Math.max(1, error.retryAfter)) * 1000;
				}
			},
			update: update,
			end: function () { busy = false; update(); }
		};
	};

	function invitationTab() {
		var tab;
		try {
			// Reserve the tab during the click, before the asynchronous access check.
			tab = window.open('about:blank', '_blank');
			if (!tab) { return null; }
			tab.opener = null;
			tab.document.title = config.messages.openingChat;
			tab.document.body.textContent = config.messages.openingChat;
			return tab;
		} catch (error) {
			if (tab) { tab.close(); }
			return null;
		}
	}

	Checkout.prototype.renderAccountDetails = function (section) {
		if (!this.bootstrapData.authentication || !this.bootstrapData.authentication.authenticated) { return; }
		var panel = document.createElement('section');
		panel.className = 'botsubscription-checkout__account';
		panel.setAttribute('data-account-details', section);
		var result = document.createElement('div');
		result.className = 'botsubscription-checkout__account-result';
		result.setAttribute('role', 'status');
		result.setAttribute('aria-live', 'polite');
		var refresh = text('button', config.messages.refreshPage, 'botsubscription-checkout__refresh');
		refresh.type = 'button';
		refresh.setAttribute('aria-label', config.messages.refreshPage + ' ' + this.checkoutHeading());
		var buttons = [refresh];
		var previous = text('button', config.messages.previousPage, 'wp-element-button');
		var next = text('button', config.messages.nextPage, 'wp-element-button');
		previous.type = next.type = 'button';
		previous.setAttribute('data-account-page', 'previous');
		next.setAttribute('data-account-page', 'next');
		var current = null;
		var offset = 0;
		var total = 0;
		var blocked = false;
		var generation = this.viewGeneration;
		var update = function () {
			buttons.forEach(function (button) { button.disabled = blocked; });
			previous.hidden = next.hidden = !current || current === 'balance' || current === 'billing' || (offset === 0 && total <= 10);
			previous.disabled = blocked || offset === 0;
			next.disabled = blocked || offset + 10 >= total || offset + 10 > 1000000;
		};
		var controlState = {};
		Object.defineProperty(controlState, 'disabled', { set: function (value) { blocked = value; update(); } });
		var control = this.readControl(controlState);
		var downloadTimers = new Set();
		var appendDownload = function (row, item) {
			var button = text('button', config.messages.getDocumentLink, 'wp-element-button');
			button.type = 'button';
			button.setAttribute('data-document-download', item.document_id);
			button.setAttribute('aria-label', config.messages.getDocumentLink + ': ' + item.filename);
			var target = document.createElement('div');
			target.setAttribute('role', 'status');
			var expiryTimer = null;
			button.addEventListener('click', async function () {
				if (!document.documentElement.contains(row) || !control.begin()) { return; }
				if (expiryTimer !== null) {
					window.clearTimeout(expiryTimer);
					this.readControlTimers.delete(expiryTimer);
					downloadTimers.delete(expiryTimer);
					expiryTimer = null;
				}
				target.replaceChildren(text('p', config.messages.accountLoading));
				try {
					var response = await this.request('/account/document-download', { method: 'POST', body: JSON.stringify({ document_id: item.document_id }) });
					if (generation !== this.viewGeneration || !document.documentElement.contains(row)) { return; }
					var data = response && response.data;
					if (!data || data.document_id !== item.document_id || (data.download_url !== null && typeof data.download_url !== 'string')) { throw new Error(config.messages.documentUnavailable); }
					if (data.download_url === null) { target.replaceChildren(text('p', config.messages.documentUnavailable)); return; }
					var value = data.download_url;
					if (value.length > 8192 || /[\x00-\x20\x7f\\]/.test(value)) { throw new Error(config.messages.documentUnavailable); }
					var url = new URL(value);
					if (url.protocol !== 'https:' || url.username || url.password || (url.port && url.port !== '443') || !url.hostname || url.hash) { throw new Error(config.messages.documentUnavailable); }
					var link = text('a', config.messages.openDocument, 'wp-element-button');
					link.href = url.href;
					link.rel = 'noopener noreferrer';
					link.referrerPolicy = 'no-referrer';
					target.replaceChildren(link, text('p', config.messages.documentLinkExpiry));
					expiryTimer = window.setTimeout(function () {
						this.readControlTimers.delete(expiryTimer);
						downloadTimers.delete(expiryTimer);
						expiryTimer = null;
						if (generation === this.viewGeneration && document.documentElement.contains(row)) { target.replaceChildren(text('p', config.messages.documentLinkExpired)); }
					}.bind(this), 180000);
					this.readControlTimers.add(expiryTimer);
					downloadTimers.add(expiryTimer);
				} catch (error) {
					if (generation !== this.viewGeneration || !document.documentElement.contains(row)) { return; }
					if (this.handlePaymentAccessError(error)) { return; }
					control.defer(error);
					target.replaceChildren(text('p', config.messages.documentUnavailable + ' ' + failureText(error)));
				} finally {
					if (generation === this.viewGeneration) { control.end(); }
				}
			}.bind(this));
			buttons.push(button);
			row.appendChild(button);
			row.appendChild(target);
		}.bind(this);
		var appendAccess = function (row, membership, multiple) {
			var show = text('button', config.messages.showAccess, 'botsubscription-checkout__chat-toggle');
			show.type = 'button';
			show.setAttribute('data-membership-access', membership.membership_id);
			var output = document.createElement('div');
			output.className = 'botsubscription-checkout__chats';
			output.id = this.root.id + '-chats-' + membership.membership_id;
			show.setAttribute('aria-controls', output.id);
			output.setAttribute('role', 'status');
			var expanded = function (open) {
				output.hidden = !open;
				show.textContent = open ? config.messages.hideChats : config.messages.showAccess;
				show.setAttribute('aria-label', show.textContent + ': ' + (membership.plan_name || config.messages.membershipPlan));
				show.setAttribute('aria-expanded', String(open));
				show.hidden = open && !multiple;
			};
			expanded(false);
			var retryChats = false;
			var revision = 0;
			var invitationButtons = new Set();
			var invitationTimers = new Set();
			var loadChats = async function () {
				if (!document.documentElement.contains(row) || !control.begin()) { return; }
				expanded(true);
				retryChats = false;
				var version = ++revision;
				buttons = buttons.filter(function (button) { return !invitationButtons.has(button); });
				invitationButtons.clear();
				invitationTimers.forEach(function (timer) { window.clearTimeout(timer); this.readControlTimers.delete(timer); downloadTimers.delete(timer); }, this);
				invitationTimers.clear();
				output.replaceChildren(text('p', config.messages.accountLoading));
				try {
					var response = await this.request('/account/targets', { method: 'POST', body: JSON.stringify({ plan_id: membership.plan_id }) });
					if (generation !== this.viewGeneration || !document.documentElement.contains(row)) { return; }
					var data = response && response.data;
					var seen = new Set();
					if (!data || data.plan_id !== membership.plan_id || !Array.isArray(data.targets) || data.targets.length > 1000 || !data.targets.every(function (target) {
						if (!target || !validAttemptId(target.target_id) || typeof target.name !== 'string' || Array.from(target.name).length > 255 || typeof target.kind !== 'string' || !target.kind.length || target.kind.length > 100 || seen.has(target.target_id)) { return false; }
						seen.add(target.target_id); return true;
					})) { throw new Error(config.messages.accessUnavailable); }
					output.replaceChildren();
					if (!data.targets.length) { output.appendChild(text('p', config.messages.noAccessOptions)); }
					data.targets.forEach(function (target) {
						var targetName = target.name.trim() || config.messages.accessDestination;
						var item = document.createElement('div');
						item.className = 'botsubscription-checkout__target';
						var role = target.kind === 'role';
						var channel = target.kind === 'channel';
						var kind = role ? config.messages.discordRole : (channel ? config.messages.channel : config.messages.group);
						var label = role ? config.messages.joinDiscord : (channel ? config.messages.joinChannel : config.messages.joinGroup);
						item.setAttribute('data-kind', role ? 'role' : (channel ? 'channel' : 'group'));
						var details = document.createElement('div');
						details.appendChild(text('strong', targetName));
						details.appendChild(text('small', kind));
						item.appendChild(details);
						var invite = text('button', label, 'wp-element-button');
						invite.type = 'button';
						invite.setAttribute('data-target-invite', target.target_id);
						invite.setAttribute('aria-label', label + ': ' + targetName + '. ' + config.messages.newTab);
						invite.title = config.messages.newTab;
						var invitation = document.createElement('div');
						invitation.className = 'botsubscription-checkout__invite-status';
						invitation.setAttribute('role', 'status');
						var timer = null;
						invite.addEventListener('click', async function () {
							if (invite.hidden || version !== revision || !document.documentElement.contains(item) || !control.begin()) { return; }
							var tab = invitationTab();
							if (timer !== null) { window.clearTimeout(timer); this.readControlTimers.delete(timer); downloadTimers.delete(timer); invitationTimers.delete(timer); timer = null; }
							invite.textContent = config.messages.openingChat;
							invitation.replaceChildren();
							try {
								var response = await this.request('/account/join', { method: 'POST', body: JSON.stringify({ plan_id: membership.plan_id, target_id: target.target_id }) });
								if (generation !== this.viewGeneration || version !== revision || !document.documentElement.contains(item)) { return; }
								var data = response && response.data;
								if (!data || data.plan_id !== membership.plan_id || data.target_id !== target.target_id || typeof data.already_joined !== 'boolean' || (data.link !== null && typeof data.link !== 'string')
									|| (data.expires_at !== null && (typeof data.expires_at !== 'string' || !/^\d{4}-\d{2}-\d{2}T/.test(data.expires_at) || !Number.isFinite(Date.parse(data.expires_at))))) { throw new Error(config.messages.accessUnavailable); }
								if (data.already_joined) {
									invite.hidden = true;
									invitation.replaceChildren(text('span', config.messages.alreadyJoined, 'botsubscription-checkout__joined'));
									return;
								}
								if (data.link === null) { invitation.replaceChildren(text('p', config.messages.accessUnavailable)); return; }
								if (data.link.length > 8192 || /[\x00-\x20\x7f\\]/.test(data.link)) { throw new Error(config.messages.accessUnavailable); }
								var url = new URL(data.link);
								if (url.protocol !== 'https:' || url.username || url.password || (url.port && url.port !== '443') || !url.hostname || url.hash) { throw new Error(config.messages.accessUnavailable); }
								var remaining = data.expires_at === null ? 180000 : Math.min(180000, Date.parse(data.expires_at) - Date.now());
								if (remaining <= 0) { invitation.replaceChildren(text('p', config.messages.invitationExpired)); return; }
								if (tab && !tab.closed) {
									try {
										var open = tab.document.createElement('a');
										open.href = url.href;
										open.rel = 'noopener noreferrer';
										open.referrerPolicy = 'no-referrer';
										tab.document.body.appendChild(open);
										open.click();
										tab = null;
										return;
									} catch (error) {
										// A browser can revoke access to the reserved tab.
									}
								}
								var link = text('a', config.messages.openInvitation, 'wp-element-button');
								link.href = url.href;
								link.target = '_blank';
								link.rel = 'noopener noreferrer';
								link.referrerPolicy = 'no-referrer';
								link.title = config.messages.newTab;
								invite.hidden = true;
								invitation.replaceChildren(link);
								link.focus();
								// Some embedded browsers support ordinary links but cannot reserve a blank tab.
								if (!tab) { link.click(); }
								timer = window.setTimeout(function () {
									this.readControlTimers.delete(timer); downloadTimers.delete(timer); invitationTimers.delete(timer); timer = null;
									if (generation === this.viewGeneration && version === revision && document.documentElement.contains(item)) {
										invite.hidden = false;
										invitation.replaceChildren(text('p', config.messages.invitationExpired));
									}
								}.bind(this), remaining);
								this.readControlTimers.add(timer); downloadTimers.add(timer); invitationTimers.add(timer);
							} catch (error) {
								if (generation !== this.viewGeneration || version !== revision || !document.documentElement.contains(item)) { return; }
								if (this.handlePaymentAccessError(error)) { return; }
								control.defer(error);
								invitation.replaceChildren(text('p', config.messages.accessUnavailable + ' ' + failureText(error)));
							} finally {
								if (tab && !tab.closed) { tab.close(); }
								invite.textContent = label;
								if (generation === this.viewGeneration) { control.end(); }
							}
						}.bind(this));
						buttons.push(invite);
						invitationButtons.add(invite);
						item.appendChild(invite); item.appendChild(invitation); output.appendChild(item);
					}, this);
				} catch (error) {
					if (generation !== this.viewGeneration || !document.documentElement.contains(row)) { return; }
					if (this.handlePaymentAccessError(error)) { return; }
					control.defer(error);
					show.hidden = false;
					retryChats = true;
					show.textContent = config.messages.retryLoading;
					show.setAttribute('aria-label', config.messages.retryLoading + ': ' + (membership.plan_name || config.messages.membershipPlan));
					output.replaceChildren(text('p', config.messages.accessUnavailable + ' ' + failureText(error)));
				} finally {
					if (generation === this.viewGeneration) { control.end(); }
				}
			}.bind(this);
			show.addEventListener('click', function () {
				if (blocked) { return; }
				if (!output.hidden && !retryChats) { expanded(false); return; }
				return loadChats();
			});
			buttons.push(show); row.appendChild(show); row.appendChild(output);
			return loadChats;
		}.bind(this);
		var load = async function (kind, requestedOffset) {
			if (!control.begin()) { return; }
			var firstChat;
			var balanceAmount;
			downloadTimers.forEach(function (timer) { window.clearTimeout(timer); this.readControlTimers.delete(timer); }, this);
			downloadTimers.clear();
			buttons.splice(1);
			result.replaceChildren(text('p', config.messages.accountLoading));
			try {
				var response = await this.request('/account/' + kind, { method: 'POST', body: JSON.stringify(kind === 'balance' || kind === 'billing' ? {} : { offset: requestedOffset }) });
				if (generation !== this.viewGeneration || !document.documentElement.contains(panel)) { return; }
				var data = response && response.data;
				if (kind === 'billing') {
					current = kind; offset = 0; total = 0;
					result.replaceChildren();
					this.renderBilling(result, data, control, function () { return load('billing', 0); }, buttons);
					return;
				}
				var rows = this.accountRows(kind, data, requestedOffset);
				current = kind;
				offset = requestedOffset;
				total = kind === 'balance' ? 0 : data.total;
				result.replaceChildren();
				if (kind === 'memberships') {
					this.statusNode.textContent = rows.length ? config.messages.membershipNotice : '';
					if (!rows.length) {
						var placeholder = document.createElement('div');
						placeholder.className = 'botsubscription-checkout__empty-memberships';
						placeholder.appendChild(text('strong', config.messages.emptyMemberships));
						placeholder.appendChild(text('p', config.messages.membershipEmptyHint));
						result.appendChild(placeholder);
						return;
					}
				}
				if (!rows.length) {
					var empty = { history: config.messages.emptyHistory, documents: config.messages.emptyDocuments, transactions: config.messages.emptyActivity };
					result.appendChild(text('p', empty[kind] || config.messages.accountEmpty, 'botsubscription-checkout__empty'));
					return;
				}
				var list = document.createElement('ul');
				rows.forEach(function (row, index) {
					var entry = document.createElement('li');
					if (kind === 'history' || kind === 'transactions' || kind === 'documents') {
						entry.appendChild(text('strong', row.title));
						entry.appendChild(text('span', row.date, 'botsubscription-checkout__dates'));
						if (row.amount) { entry.appendChild(text('span', row.amount, 'botsubscription-checkout__amount')); }
					} else if (kind === 'balance') {
						this.updateMenuBalance(data);
						entry.appendChild(text('span', config.messages.availableBalance));
						balanceAmount = text('strong', row);
						entry.appendChild(balanceAmount);
						entry.appendChild(pageLink('balance-activity'));
					}
					if (kind === 'documents') { appendDownload(entry, data.items[index]); }
					if (kind === 'memberships') {
						var membership = data.items[index];
						entry.replaceChildren(text('strong', membership.plan_name || config.messages.membershipPlan));
						if (membership.subscription_status) {
							var badge = membership.subscription_status;
							if (badge === 'ACTIVE') { badge = config.messages.subscriptionActive; }
							else if (badge === 'PAUSED') { badge = config.messages.subscriptionPaused; }
							else if (badge === 'CANCELLED') { badge = config.messages.statusCancelled; }
							entry.appendChild(text('span', badge, 'botsubscription-checkout__badge'));
						}
						entry.appendChild(text('p', row, 'botsubscription-checkout__dates'));
						var expand = appendAccess(entry, membership, rows.length > 1);
						if (index === 0) { firstChat = expand; }
					}
					list.appendChild(entry);
				}, this);
				result.appendChild(list);
				if (kind === 'balance') {
					var topup = this.bootstrapData.active_topup_attempt_id;
					if (validAttemptId(topup)) {
						var prior = await this.request('/attempts/' + encodeURIComponent(topup), { method: 'GET' });
						if (generation !== this.viewGeneration || !document.documentElement.contains(panel)) { return; }
						if (!validAttemptView(prior.data, topup) || prior.data.request_type !== 'balance') { throw new Error(config.messages.statusRefreshDelayed); }
						if (!machine.isTerminal(machine.fromAttempt(prior.data))) {
							this.renderTopupRecovery(result, data.currency, control, prior.data);
							return;
						}
						releaseRecoveredTopup(prior.data);
						this.bootstrapData.active_topup_attempt_id = null;
						var completedTopup = prior.data.status === 'completed';
						result.appendChild(text('p', completedTopup ? config.messages.balanceCompleted : this.messageForAttempt(machine.fromAttempt(prior.data))));
						if (completedTopup) {
							this.balanceLabel = '';
							if (this.balanceBadge) { this.balanceBadge.textContent = ''; }
							balanceAmount.textContent = config.messages.accountLoading;
							var updated = await this.request('/account/balance', { method: 'POST', body: '{}' });
							if (generation !== this.viewGeneration || !document.documentElement.contains(panel)) { return; }
							data = updated.data;
							this.updateMenuBalance(data);
							balanceAmount.textContent = this.balanceLabel;
						}
					}
					this.renderBalanceFunding(result, data.currency, control);
				}
			} catch (error) {
				if (generation !== this.viewGeneration || !document.documentElement.contains(panel)) { return; }
				control.defer(error);
				current = kind;
				offset = requestedOffset;
				total = 0;
				if (this.handlePaymentAccessError(error, topup)) { return; }
				result.replaceChildren(text('p', failureText(error)));
				if (completedTopup) { result.appendChild(text('p', config.messages.balanceCompleted)); }
				if (kind === 'billing' || kind === 'balance') { result.appendChild(refresh); }
			} finally {
				if (generation === this.viewGeneration) {
					control.end();
					if (firstChat) { firstChat(); }
				}
			}
		}.bind(this);
		var hints = {
			history: config.messages.historySettledOnly,
			documents: config.messages.documentListNotice, transactions: config.messages.activityHint,
			billing: config.messages.billingHint, balance: config.messages.balanceHint
		};
		this.statusNode.textContent = hints[section] || '';
		if (section === 'memberships') {
			var received = Number(storageGet(RECEIPT_KEY));
			storageRemove(RECEIPT_KEY);
			if (received > Date.now() - 60000 && received <= Date.now()) {
				panel.appendChild(text('p', config.messages.membershipReceipt, 'botsubscription-checkout__receipt'));
			}
		}
		refresh.addEventListener('click', function () { return load(section, offset); });
		if (section !== 'billing' && section !== 'balance') { this.contentNode.appendChild(refresh); }
		previous.addEventListener('click', function () { if (!previous.disabled) { return load(current, Math.max(0, offset - 10)); } });
		next.addEventListener('click', function () { if (!next.disabled) { return load(current, offset + 10); } });
		panel.appendChild(result);
		panel.appendChild(previous);
		panel.appendChild(next);
		update();
		this.contentNode.appendChild(panel);
		return load(section, 0);
	};

	Checkout.prototype.renderBilling = function (parent, data, control, reload, buttons) {
		var fields = ['name', 'email', 'address', 'city', 'region', 'postal', 'country', 'state_code', 'vat_number'];
		var limits = [255, 255, 500, 100, 100, 20, 2, 2, 50];
		var labels = [config.messages.billingName, config.messages.billingEmail, config.messages.billingAddress, config.messages.billingCity, config.messages.billingRegion, config.messages.billingPostal, config.messages.billingCountry, config.messages.billingState, config.messages.billingVat];
		var valid = function (value) {
			return value && typeof value.enabled === 'boolean' && (value.enabled === false || (value.profile && typeof value.profile === 'object' && !Array.isArray(value.profile)
				&& Object.keys(value.profile).length === fields.length && fields.every(function (field, index) {
					var item = value.profile[field];
					return item === null || (typeof item === 'string' && Array.from(item).length <= limits[index] && (field !== 'country' && field !== 'state_code' || /^[A-Z]{2}$/.test(item)));
				})));
		};
		if (!valid(data)) { throw new Error(config.messages.billingUnavailable); }
		if (!data.enabled) {
			this.statusNode.textContent = '';
			parent.appendChild(text('p', config.messages.billingDisabled, 'botsubscription-checkout__empty'));
			return;
		}
		var form = document.createElement('form');
		form.className = 'botsubscription-checkout__form';
		form.setAttribute('data-billing-form', 'true');
		var inputs = {};
		var wrappers = {};
		fields.forEach(function (field, index) {
			var wrapper = document.createElement('div');
			wrapper.className = 'botsubscription-checkout__field';
			var label = text('label', labels[index]);
			var input = document.createElement(field === 'address' ? 'textarea' : 'input');
			input.name = field;
			input.id = this.root.id + '-billing-' + field;
			label.htmlFor = input.id;
			if (field !== 'address') { input.type = field === 'email' ? 'email' : 'text'; }
			input.maxLength = limits[index];
			input.value = data.profile[field] === null ? '' : data.profile[field];
			if (field === 'country' || field === 'state_code') { input.pattern = '[A-Z]{2}'; input.autocomplete = 'off'; }
			wrapper.appendChild(label); wrapper.appendChild(input); form.appendChild(wrapper);
			inputs[field] = input; wrappers[field] = wrapper;
		}, this);
		var updateCountry = function () {
			inputs.country.value = inputs.country.value.toUpperCase();
			wrappers.state_code.hidden = inputs.state_code.disabled = inputs.country.value !== 'US';
		};
		inputs.country.addEventListener('input', updateCountry);
		inputs.state_code.addEventListener('input', function () { inputs.state_code.value = inputs.state_code.value.toUpperCase(); });
		updateCountry();
		var status = text('p', config.messages.billingPrivacyNotice);
		status.setAttribute('role', 'status');
		var save = text('button', config.messages.saveBilling, 'wp-element-button');
		save.type = 'submit';
		var refresh = text('button', config.messages.reloadBilling, 'wp-element-button');
		refresh.type = 'button';
		refresh.addEventListener('click', reload);
		buttons.push(save, refresh);
		form.appendChild(status); form.appendChild(save); form.appendChild(refresh);
		var generation = this.viewGeneration;
		var uncertain = false;
		form.addEventListener('submit', async function (event) {
			event.preventDefault();
			if (uncertain || generation !== this.viewGeneration || !document.documentElement.contains(form) || !form.reportValidity()) { return; }
			var changes = {};
			fields.forEach(function (field) {
				var value = field === 'email' ? inputs[field].value : inputs[field].value.trim();
				if (field === 'state_code' && inputs.country.value !== 'US') {
					value = (inputs.country.value || null) === data.profile.country ? data.profile.state_code : '';
				}
				value = value === '' ? null : value;
				if (value !== data.profile[field]) { changes[field] = value; }
			});
			if (!Object.keys(changes).length) { status.textContent = config.messages.billingUnchanged; return; }
			if (!control.begin()) { return; }
			fields.forEach(function (field) { inputs[field].disabled = true; });
			try {
				var response = await this.request('/account/billing-update', { method: 'POST', body: JSON.stringify({ changes: changes }) });
				if (generation !== this.viewGeneration || !document.documentElement.contains(form)) { return; }
				if (!valid(response && response.data)) { throw new Error(config.messages.billingUnavailable); }
				parent.replaceChildren(text('p', response.data.enabled ? config.messages.billingSaved : config.messages.billingDisabled));
				var retained = buttons.filter(function (button) { return button !== save && button !== refresh; });
				buttons.splice(0, buttons.length);
				Array.prototype.push.apply(buttons, retained);
				this.renderBilling(parent, response.data, control, reload, buttons);
			} catch (error) {
				if (generation !== this.viewGeneration || !document.documentElement.contains(form)) { return; }
				if (this.handlePaymentAccessError(error)) { return; }
				if (error.code === 'botsubscription_checkout_billing_not_available' && error.status === 403) {
					buttons.splice(buttons.indexOf(save), 2);
					parent.replaceChildren();
					this.renderBilling(parent, { enabled: false }, control, reload, buttons);
					return;
				}
				var limited = error.code === 'botsubscription_checkout_rate_limited' && error.status === 429;
				if (limited || (error.code === 'botsubscription_checkout_invalid_billing_input' && error.status === 422)) {
					control.defer(error);
					fields.forEach(function (field) { inputs[field].disabled = false; });
					updateCountry(false);
					status.textContent = limited ? failureText(error) : config.messages.billingInvalid + ' ' + failureText(error);
					return;
				}
				uncertain = true;
				var saveIndex = buttons.indexOf(save);
				if (saveIndex !== -1) { buttons.splice(saveIndex, 1); }
				control.defer(error);
				status.textContent = config.messages.billingUncertain + ' ' + failureText(error);
			} finally {
				if (generation === this.viewGeneration) { control.end(); if (uncertain) { save.disabled = true; } }
			}
		}.bind(this));
		parent.appendChild(form);
	};

	Checkout.prototype.renderTopupRecovery = function (parent, currency, control, prior) {
		var canStart = !prior.stale && prior.can_restart_topup === true && prior.status === 'action_required'
			&& prior.action && prior.action.type === 'redirect' && prior.action.provider === 'paypal';
		parent.appendChild(text('p', canStart ? config.messages.topupWarning : config.messages.topupPending, 'botsubscription-checkout__hint'));
		var recover = text('button', config.messages.viewTopup, 'botsubscription-checkout__button wp-element-button');
		recover.type = 'button';
		recover.setAttribute('data-prior-topup', 'true');
		recover.addEventListener('click', function () {
			if (recover.hidden || this.state !== machine.STATES.READY || this.refreshInFlight) { return; }
			this.stopPolling();
			this.attempt = prior;
			this.showOriginalTopup = true;
			this.renderAttempt();
		}.bind(this));
		parent.appendChild(recover);
		if (canStart) { this.renderBalanceFunding(parent, currency, control, prior.attempt_id, recover); }
	};

	Checkout.prototype.renderBalanceFunding = function (parent, projectCurrency, accountControl, previousTopup, recover) {
		if (this.bootstrapData.website_pending) {
			parent.appendChild(text('p', config.messages.websitePending));
			return;
		}
		var accounts = this.bootstrapData.merchant_accounts || [];
		if (!accounts.length) { parent.appendChild(text('p', config.messages.noPaymentOptions)); return; }
		var open = text('button', previousTopup ? config.messages.newTopup : config.messages.addFunds, 'botsubscription-checkout__button wp-element-button');
		open.type = 'button';
		open.setAttribute('data-balance-funding', 'true');
		open.addEventListener('click', function () {
			if (open.disabled || this.state === machine.STATES.SUBMITTING) { return; }
			if (this.state !== machine.STATES.READY && !machine.isTerminal(this.state)) { return; }
			this.state = machine.beginNewCheckout(this.state);
			this.setState(this.state, config.messages.fundingNotice);
			if (this.attempt && machine.isTerminal(machine.fromAttempt(this.attempt))) {
				this.attempt = null;
			}
			open.hidden = open.disabled = true;
			var form = document.createElement('form');
			form.className = 'botsubscription-checkout__form';
			form.setAttribute('data-balance-form', 'true');
			if (previousTopup) { recover.hidden = true; }
			var amountField = this.inputField('balance_amount', 'text', config.messages.fundingAmount + ' (' + projectCurrency + ')', true);
			var amount = amountField.querySelector('input');
			amount.maxLength = 25;
			amount.pattern = '[0-9]+([.][0-9]{1,18})?';
			form.appendChild(amountField);
			var merchant = merchantChoices('balance_merchant_account_id', accounts);
			var rejectedNetworks = new Map();
			var currency = this.selectField('balance_pay_currency', config.messages.currency, []);
			var unit = text('p', '', 'botsubscription-checkout__hint');
			var network = this.selectField('balance_pay_network', config.messages.network, []);
			form.appendChild(merchant.field);
			var method = this.selectField('balance_payment_method_id', config.messages.savedMethodChoice, [{ value: '', label: config.messages.hostedMethod }]);
			method.select.required = false;
			form.appendChild(method.wrapper);
			var loadMethods = text('button', config.messages.refreshMethods, 'botsubscription-checkout__refresh');
			loadMethods.type = 'button';
			loadMethods.setAttribute('data-funding-methods', 'true');
			form.appendChild(loadMethods);
			var methodStatus = text('p', '', 'botsubscription-checkout__hint');
			methodStatus.setAttribute('role', 'status');
			form.appendChild(methodStatus);
			form.appendChild(currency.wrapper);
			form.appendChild(unit);
			form.appendChild(network.wrapper);
			var consentField = this.inputField('balance_save_method', 'checkbox', config.messages.fundingConsent, false);
			var consent = consentField.querySelector('input');
			consent.checked = true;
			form.appendChild(consentField);
			var status = text('p', config.messages.loadingRequirements);
			status.setAttribute('role', 'status');
			var retry = text('button', config.messages.retryLoading, 'wp-element-button');
			retry.type = 'button';
			retry.hidden = true;
			var submit = text('button', config.messages.addFunds, 'botsubscription-checkout__button wp-element-button');
			submit.type = 'submit';
			submit.disabled = true;
			form.appendChild(status);
			form.appendChild(retry);
			form.appendChild(submit);
			parent.appendChild(form);
			var generation = this.viewGeneration;
			var revision = 0;
			var ready = false;
			var frozenBody = null;
			var retryAt = 0;
			var methods = [];
			var methodsBusy = false;
			var methodsControl = this.readControl(loadMethods, function () { return frozenBody; });
			var replaceMethods = function () {
				method.wrapper.hidden = !this.methodOptions(method.select, methods, merchant.selected());
				method.select.value = '';
			}.bind(this);
			var requirementsControl = this.readControl(retry);
			var loadingRequirements = false;
			var queuedRequirements = false;
			var updateFundingLabel = function () {
				submit.textContent = consentField.hidden ? config.messages.fundSavedMethod
					: (consent.checked ? config.messages.addFundsAndSave : config.messages.addFunds);
			};
			consent.addEventListener('change', updateFundingLabel);
			var loadRequirements = async function () {
				if (frozenBody || methodsBusy) { return; }
				var version = ++revision;
				queuedRequirements = false;
				retry.hidden = true;
				unit.hidden = true;
				currency.wrapper.hidden = network.wrapper.hidden = true;
				currency.select.disabled = network.select.disabled = true;
				ready = false;
				submit.disabled = true;
				var saved = methods.find(function (item) { return item.id === method.select.value && item.usable && item.merchant_account_id === merchant.selected(); });
				consentField.hidden = !!saved;
				consent.disabled = !!saved;
				updateFundingLabel();
				if (saved) {
					status.textContent = config.messages.fundSavedWarning;
					ready = true;
					submit.disabled = false;
					return;
				}
				if (method.select.value) { return; }
				status.textContent = config.messages.loadingRequirements;
				if (loadingRequirements) {
					queuedRequirements = true;
					return;
				}
				if (!requirementsControl.begin()) {
					retry.hidden = false;
					status.textContent = config.messages.reqUnavailable;
					return;
				}
				loadingRequirements = true;
				var account = accounts.find(function (item) { return item.id === merchant.selected(); });
				try {
					if (!account) { throw new Error(config.messages.noPaymentOptions); }
					var response = await this.request('/requirements', { method: 'POST', body: JSON.stringify({ merchant_account_id: account.id }) });
					if (generation !== this.viewGeneration || version !== revision || merchant.selected() !== account.id || !document.documentElement.contains(form)) { return; }
					var data = response && response.data;
					if (!validRequirements(data)) { throw new Error(config.messages.reqUnavailable); }
					this.replaceOptions(currency.select, (data.settlement_currencies || []).map(function (value) { return { value: value, label: value }; }));
					currency.select.disabled = data.settlement_currencies === null;
					currency.wrapper.hidden = currency.select.children.length < 2;
					unit.hidden = currency.select.children.length !== 1;
					unit.textContent = unit.hidden ? '' : config.messages.currency + ': ' + currency.select.value;
					var rejected = rejectedNetworks.get(account.id);
					var networks = (account.supported_networks || []).filter(function (value) { return !rejected || !rejected.has(value); });
					this.replaceOptions(network.select, [{ value: '', label: config.messages.selectOption }].concat(networks.map(function (value) { return { value: value, label: value }; })));
					network.select.required = false;
					network.wrapper.hidden = network.select.disabled = !networks.length;
					if (rejected && !networks.length) { throw new Error(config.messages.reqUnavailable); }
					status.textContent = data.email_required ? config.messages.fundingBillingNotice : '';
					ready = true;
					submit.disabled = methodsBusy;
				} catch (error) {
					if (generation !== this.viewGeneration || !document.documentElement.contains(form)) { return; }
					requirementsControl.defer(error);
					if (version !== revision) { return; }
				if (!frozenBody && this.state !== machine.STATES.SUBMITTING && this.handlePaymentAccessError(error)) { return; }
					retry.hidden = false;
					status.textContent = failureText(error);
				} finally {
					loadingRequirements = false;
					if (generation === this.viewGeneration && document.documentElement.contains(form)) {
						requirementsControl.end();
						if (queuedRequirements && !methodsBusy) { loadRequirements(); }
					}
				}
			}.bind(this);
			merchant.field.addEventListener('change', function () { if (!frozenBody) { replaceMethods(); loadRequirements(); } });
			method.select.addEventListener('change', loadRequirements);
			var refreshFundingMethods = async function (initial) {
				if (frozenBody || methodsBusy || !methodsControl.begin()) { return; }
				methodsBusy = !initial;
				if (methodsBusy) { submit.disabled = merchant.field.disabled = method.select.disabled = true; }
				try {
					var list = await this.savedMethods();
					if (generation !== this.viewGeneration || frozenBody || !document.documentElement.contains(form)) { return; }
					methods = list;
					methodStatus.textContent = '';
				} catch (error) {
					if (generation !== this.viewGeneration || frozenBody || !document.documentElement.contains(form)) { return; }
					if (this.state !== machine.STATES.SUBMITTING && this.handlePaymentAccessError(error)) { return; }
					methods = [];
					methodsControl.defer(error);
					if (!initial) { ready = false; retry.hidden = false; }
					methodStatus.textContent = config.messages.methodsUnavailable;
				} finally {
					methodsBusy = false;
					methodsControl.end();
					if (generation === this.viewGeneration && !frozenBody) {
						var previous = method.select.value;
						method.wrapper.hidden = !this.methodOptions(method.select, methods, merchant.selected());
						merchant.field.disabled = method.select.disabled = false;
						if (queuedRequirements && !loadingRequirements && document.documentElement.contains(form)) { loadRequirements(); }
						if (previous && !method.select.value) {
							ready = false;
							retry.hidden = false;
							status.textContent = config.messages.fundMethodChoose;
						}
						submit.disabled = !ready;
					}
				}
			}.bind(this);
			loadMethods.addEventListener('click', function () { return refreshFundingMethods(false); });
			retry.addEventListener('click', loadRequirements);
			form.addEventListener('submit', async function (event) {
				event.preventDefault();
				if (generation !== this.viewGeneration || !document.documentElement.contains(form) || methodsBusy || !ready || this.state === machine.STATES.SUBMITTING || Date.now() < retryAt || !form.reportValidity()) { return; }
				var candidate = frozenBody;
				var freshSubmission = false;
				if (!frozenBody) {
					if (!currencyReady(currency.select)) { return; }
					if (!/^[0-9]+(?:\.[0-9]{1,18})?$/.test(amount.value) || !/[1-9]/.test(amount.value)) { status.textContent = config.messages.fundingInvalidAmount; return; }
					var parts = amount.value.split('.');
					var integer = parts[0].replace(/^0+/, '') || '0';
					if (integer.length > 5 || (integer.length === 5 && integer > '10000') || (integer === '10000' && /[1-9]/.test(parts[1] || ''))) { status.textContent = config.messages.fundingInvalidAmount; return; }
					var idempotency;
					try {
						idempotency = storageGet(TOPUP_IDEMPOTENCY_KEY);
						freshSubmission = !idempotency;
						if (freshSubmission) { idempotency = uuid(); }
					}
					catch (error) { status.textContent = config.messages.secureRandomError; return; }
					candidate = { amount: amount.value, merchant_account_id: merchant.selected(), save_payment_method: consent.checked === true, idempotency_key: idempotency };
					if (previousTopup) { candidate.replace_attempt_id = previousTopup; }
					if (method.select.value) {
						if (previousTopup) { return; }
						if (!methods.some(function (item) { return item.id === method.select.value && item.usable && item.merchant_account_id === merchant.selected(); })) { status.textContent = config.messages.methodUnavailable; return; }
						candidate.payment_method_id = method.select.value;
						candidate.save_payment_method = false;
					}
					if (!currency.select.disabled && currency.select.value) { candidate.pay_currency = currency.select.value; }
					if (!network.select.disabled && network.select.value) { candidate.pay_network = network.select.value; }
				}
				if (!accountControl.begin()) { return; }
				frozenBody = candidate;
				storageSet(TOPUP_IDEMPOTENCY_KEY, frozenBody.idempotency_key);
				[amount, merchant.field, method.select, loadMethods, currency.select, network.select, consent, retry, submit].forEach(function (input) { input.disabled = true; });
				this.setState(machine.STATES.SUBMITTING, config.messages.submitting);
				try {
					var response = await this.sendPayment('/balance/topup', frozenBody, form);
					if (generation !== this.viewGeneration || !document.documentElement.contains(form)) { return; }
					var data = response && response.data;
					if (!data || !validAttemptId(data.attempt_id) || !validAttemptView(data, data.attempt_id) || data.request_type !== 'balance') { throw new Error(config.messages.fundingUncertain); }
					this.attempt = data;
					clearTopupKey(candidate.idempotency_key);
					this.renderAttempt();
				} catch (error) {
					if (generation !== this.viewGeneration || !document.documentElement.contains(form)) { return; }
					if (this.handlePaymentAccessError(error)) {
						clearTopupKey(candidate.idempotency_key);
						return;
					}
					// The provider can return the same error code after a charge was submitted.
					var methodUnavailable = candidate.payment_method_id && error.status === 422
						&& error.code === 'botsubscription_checkout_payment_method_invalid' && error.methodRejectedBeforeSubmission === true;
					var rejectedMethod = freshSubmission && methodUnavailable;
					var rejectedOptions = freshSubmission && error.status === 422 && error.optionsRejectedBeforeSubmission === true
						&& (error.code === 'botsubscription_checkout_currency_not_supported' || error.code === 'botsubscription_checkout_network_not_supported');
					var ownedConflict = error.status === 409 && validAttemptId(error.attemptId) && validAttemptId(candidate.idempotency_key)
						&& (error.code === 'botsubscription_checkout_idempotency_conflict' || error.code === 'botsubscription_checkout_replay_unverifiable')
						&& storageGet(TOPUP_IDEMPOTENCY_KEY) === candidate.idempotency_key;
					var priorKey = ownedConflict && error.attemptId === previousTopup && candidate.replace_attempt_id === previousTopup;
					if (priorKey || rejectedMethod || rejectedOptions || rejectedConfiguration(error) || error.code === 'botsubscription_checkout_invalid_topup_amount' || error.code === 'botsubscription_checkout_invalid_save_consent') {
						if (priorKey || rejectedMethod || rejectedOptions || rejectedConfiguration(error)) { clearTopupKey(candidate.idempotency_key); }
						frozenBody = null;
						[amount, merchant.field, method.select, retry, submit].forEach(function (input) { input.disabled = false; });
						methodsControl.update();
						consent.disabled = consentField.hidden;
						currency.select.disabled = currency.wrapper.hidden && unit.hidden;
						network.select.disabled = network.wrapper.hidden;
						status.textContent = '';
						if (rejectedMethod) {
							methods = methods.filter(function (item) { return item.id !== candidate.payment_method_id; });
							replaceMethods();
						}
						if (rejectedOptions && candidate.pay_network && error.code === 'botsubscription_checkout_network_not_supported') {
							var rejected = rejectedNetworks.get(candidate.merchant_account_id) || new Set();
							rejected.add(candidate.pay_network);
							rejectedNetworks.set(candidate.merchant_account_id, rejected);
							network.select.value = '';
						}
						if (rejectedMethod || rejectedOptions) { loadRequirements(); }
						this.setState(machine.STATES.FAILED, '');
						showIssue(this.statusNode, config.messages.checkoutIssue, priorKey ? config.messages.topupWarning : error.message, error);
						this.statusNode.setAttribute('tabindex', '-1');
						this.statusNode.focus();
						return;
					}
					if (validAttemptId(error.attemptId)) {
						if (ownedConflict) {
							storageSet(TOPUP_RECOVERY_KEY, error.attemptId + '|' + candidate.idempotency_key);
						}
						await this.refreshAttempt(error.attemptId);
						return;
					}
					accountControl.defer(error);
					var delay = (Number.isFinite(error.retryAfter) ? Math.min(3600, Math.max(1, error.retryAfter)) : 5) * 1000;
					retryAt = Date.now() + delay;
					status.textContent = config.messages.retryWaiting;
					this.setState(machine.STATES.FAILED, '');
					// An earlier uncertain request with this key keeps its warning.
					var notSubmitted = freshSubmission && error.rejectedBeforeSubmission === true && Number.isFinite(error.retryAfter);
					var quoteStale = error.status === 409 && error.code === 'botsubscription_checkout_quote_stale';
					showIssue(this.statusNode, config.messages.checkoutIssue, quoteStale ? error.message : (methodUnavailable ? config.messages.fundingMethodLost : (notSubmitted ? error.message + ' ' + retryHint(error.retryAfter) : config.messages.fundingUncertain)), error);
					this.statusNode.setAttribute('tabindex', '-1');
					this.statusNode.focus();
					var retryTimer = window.setTimeout(function () {
						this.readControlTimers.delete(retryTimer);
						if (generation !== this.viewGeneration || !document.documentElement.contains(form)) { return; }
						status.textContent = '';
						submit.disabled = false;
					}.bind(this), delay);
					this.readControlTimers.add(retryTimer);
				} finally {
					if (generation === this.viewGeneration) { accountControl.end(); }
				}
			}.bind(this));
			method.wrapper.hidden = true;
			if (previousTopup) { loadMethods.hidden = true; }
			else { refreshFundingMethods(true); }
			loadRequirements();
		}.bind(this));
		parent.appendChild(open);
	};

	Checkout.prototype.accountRows = function (kind, data, offset) {
		var decimal = function (value) { return typeof value === 'string' && value.length <= 128 && /^-?[0-9]+(?:\.[0-9]{1,18})?$/.test(value); };
		var currency = function (value) { return typeof value === 'string' && /^[A-Z0-9]{3,9}$/.test(value); };
		var plain = function (value, maximum) { return typeof value === 'string' && value.length > 0 && Array.from(value).length <= maximum; };
		var date = function (value) { return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(value) && Number.isFinite(Date.parse(value)); };
		var invalid = function () { throw new Error(config.messages.accountUnavailable); };
		if (kind === 'balance') {
			if (!data || !decimal(data.balance) || !currency(data.currency)) { return invalid(); }
			return [data.balance + ' ' + data.currency];
		}
		if (!data || !Array.isArray(data.items) || data.items.length > 10 || !Number.isSafeInteger(data.total) || data.total < 0
			|| data.limit !== 10 || data.offset !== offset || (data.items.length > 0 && data.total < offset + data.items.length)) { return invalid(); }
		var seen = new Set();
		return data.items.map(function (item) {
			if (!item || typeof item !== 'object') { return invalid(); }
			if (kind === 'transactions') {
				if (!decimal(item.amount) || !plain(item.kind, 100) || !date(item.created_at)) { return invalid(); }
				var label = item.kind === 'adjustment' ? config.messages.historyAdjustment : config.messages.balanceChange;
				return { title: label, amount: item.amount, date: displayDate(item.created_at) };
			}
			var id = kind === 'history' ? item.id : (kind === 'documents' ? item.document_id : item.membership_id);
			if (!plain(id, 191) || seen.has(id)) { return invalid(); }
			seen.add(id);
			if (kind === 'history') {
				var directions = ['invoice', 'balanceTopUp', 'refund', 'adjustment', 'transfer'];
				var directionLabels = [config.messages.historyInvoice, config.messages.historyTopUp, config.messages.historyRefund, config.messages.historyAdjustment, config.messages.historyTransfer];
				if (['paymentRequest', 'balanceTransaction'].indexOf(item.item_type) === -1 || directions.indexOf(item.direction) === -1 || !decimal(item.amount) || !currency(item.currency) || !date(item.performed_at)
					|| (item.amount[0] === '-' && ['adjustment', 'transfer'].indexOf(item.direction) === -1)) { return invalid(); }
				return { title: directionLabels[directions.indexOf(item.direction)], amount: item.amount + ' ' + item.currency, date: displayDate(item.performed_at) };
			}
			if (kind === 'documents') {
				if (!validAttemptId(id) || !plain(item.kind, 100) || !plain(item.filename, 255) || !Number.isSafeInteger(item.file_size) || item.file_size < 0 || !date(item.created_at)) { return invalid(); }
				var kindLabel = item.kind === 'invoice' ? config.messages.documentInvoice : item.kind;
				return { title: item.filename, date: kindLabel + ' · ' + item.file_size + ' ' + config.messages.documentBytes + ' · ' + displayDate(item.created_at) };
			}
			if (!validAttemptId(id) || !validAttemptId(item.plan_id) || !date(item.membership_start_date) || (item.membership_end_date !== null && !date(item.membership_end_date))
				|| ['plan_name', 'subscription_status'].some(function (key) { return item[key] !== undefined && item[key] !== null && !plain(item[key], key === 'subscription_status' ? 100 : 255); })) { return invalid(); }
			return displayDate(item.membership_start_date) + ' – '
				+ (item.membership_end_date === null ? config.messages.membershipLifetime : displayDate(item.membership_end_date));
		});
	};

	Checkout.prototype.renderCouponPreview = function (form, order) {
		var panel = document.createElement('details');
		panel.className = 'botsubscription-checkout__coupon';
		var toggle = text('summary', config.messages.addCode);
		panel.appendChild(toggle);
		panel.appendChild(this.inputField('coupon_code', 'text', config.messages.coupon, false));
		var button = text('button', config.messages.previewCoupon, 'botsubscription-checkout__button botsubscription-checkout__button--secondary wp-element-button');
		button.type = 'button';
		var result = document.createElement('div');
		result.setAttribute('aria-live', 'polite');
		panel.appendChild(button);
		panel.appendChild(result);
		order.appendChild(panel);
		var revision = 0;
		var generation = this.viewGeneration;
		var coupon = form.querySelector('input[name="coupon_code"]');
		var control = this.readControl(button, function () { return form.pendingPayment; });
		var invalidate = function () {
			revision++;
			result.replaceChildren();
			toggle.textContent = (coupon.value || '').trim() ? config.messages.codeEntered : config.messages.addCode;
		};
		form.invalidateCoupon = invalidate;
		form.updateCouponButton = control.update;
		coupon.addEventListener('input', invalidate);
		coupon.addEventListener('keydown', function (event) {
			if (event.key === 'Enter' && !event.isComposing) {
				event.preventDefault();
				if (!button.disabled) { button.click(); }
			}
		});
		form.addEventListener('change', function (event) {
			if (event.target.name === 'plan_id') { invalidate(); }
		});
		button.addEventListener('click', async function () {
			if (button.disabled || form.pendingPayment || this.state === machine.STATES.SUBMITTING) { return; }
			var selected = form.querySelector('input[name="plan_id"]:checked');
			var code = (coupon.value || '').trim();
			if (!selected || !code) { result.replaceChildren(text('p', config.messages.enterCoupon)); return; }
			if (!control.begin()) { return; }
			var planId = selected.value;
			var version = ++revision;
			var current = function () {
				var plan = form.querySelector('input[name="plan_id"]:checked');
				return !form.pendingPayment && this.state !== machine.STATES.SUBMITTING
					&& generation === this.viewGeneration && version === revision && document.documentElement.contains(form)
					&& plan && plan.value === planId && (coupon.value || '').trim() === code;
			}.bind(this);
			result.replaceChildren(text('p', config.messages.checkingCoupon));
			try {
				var payload = await this.request('/coupon-preview', { method: 'POST', body: JSON.stringify({ plan_id: planId, coupon_code: code }) });
				if (!current()) { return; }
				var data = payload.data;
				if (!data || typeof data.eligible !== 'boolean' || typeof data.final_amount !== 'string' || typeof data.currency !== 'string') {
					throw new Error(config.messages.couponUnavailable);
				}
				result.replaceChildren(text('p', data.eligible ? config.messages.couponEligible : config.messages.couponIneligible));
				if (data.eligible) { result.appendChild(text('p', config.messages.couponEstimate + ' ' + data.currency + ' ' + data.final_amount)); }
				result.appendChild(text('p', config.messages.couponRevalidated));
			} catch (error) {
				control.defer(error);
				if (current()) {
					if (this.handlePaymentAccessError(error)) { return; }
					var rejected = error.status === 404 || error.status === 422;
					result.replaceChildren(text('p', rejected ? config.messages.couponRejected : config.messages.couponUnavailable));
				}
			} finally { control.end(); }
		}.bind(this));
	};

	Checkout.prototype.renderPlanSummary = function (summary, plan, single) {
		summary.replaceChildren();
		if (!plan) { return; }
		summary.appendChild(text('h4', single ? config.messages.planPrice : config.messages.selectedPlan, single ? 'screen-reader-text' : ''));
		if (!single) { summary.appendChild(text('p', plan.name, 'botsubscription-checkout__plan-name')); }
		if (plan.recurring === true) {
			summary.appendChild(text('p', config.messages.recurringPlan, single ? 'screen-reader-text' : 'botsubscription-checkout__plan-meta'));
		}
		summary.appendChild(text('p', plan.price_formatted, 'botsubscription-checkout__plan-price'));
		if (plan.currency && !String(plan.price_formatted).includes(plan.currency)) {
			summary.appendChild(text('span', plan.currency, 'botsubscription-checkout__price-unit'));
		}
	};

	Checkout.prototype.paymentMethodLabel = function (method) {
		if (!Number.isInteger(method.exp_month) || method.exp_month < 1 || method.exp_month > 12
			|| !Number.isInteger(method.exp_year) || method.exp_year < 1000 || method.exp_year > 9999) {
			return method.label;
		}
		var expiry = String(method.exp_month).padStart(2, '0') + '/' + method.exp_year;
		return method.label + ' · ' + config.messages.methodExpiry.replace('%s', expiry);
	};

	Checkout.prototype.logout = async function (event) {
		if (this.state === machine.STATES.SUBMITTING) { return; }
		var button = event.currentTarget;
		button.disabled = true;
		this.statusNode.textContent = config.messages.loggingOut;

		try {
			await this.request('/auth/logout', {
				method: 'POST',
				body: '{}'
			});
			storageRemove(IDEMPOTENCY_KEY);
			clearTopupKey();
			storageRemove(RECEIPT_KEY);
			this.balanceLabel = '';
			this.attempt = null;
			if (machine.isTerminal(this.state)) { this.state = machine.beginNewCheckout(this.state); }
			this.bootstrapData = {
				authentication: { authenticated: false, allowed_platforms: [this.bootstrapData.authentication.platform], platform: null }
			};
			this.renderLogin();
		} catch (error) {
			this.statusNode.textContent = error.message || config.messages.genericError;
			button.disabled = false;
		}
	};

	Checkout.prototype.savedMethods = async function () {
		var response = await this.request('/payment-methods', { method: 'POST', body: '{"operation":"list"}' });
		var list = response && response.data && response.data.methods;
		var seen = new Set();
		if (!Array.isArray(list) || list.length > 1000 || !list.every(function (item) {
			if (!item || !validAttemptId(item.id) || !validAttemptId(item.merchant_account_id) || typeof item.label !== 'string'
				|| !item.label.trim() || Array.from(item.label).length > 160 || typeof item.usable !== 'boolean' || seen.has(item.id)) { return false; }
			seen.add(item.id);
			return true;
		})) { throw new Error(config.messages.methodsUnavailable); }
		return list;
	};

	Checkout.prototype.methodOptions = function (select, methods, merchant) {
		var usable = methods.filter(function (method) { return method.usable && method.merchant_account_id === merchant; });
		this.replaceOptions(select, [{ value: '', label: config.messages.hostedMethod }].concat(usable.map(function (method) {
			return { value: method.id, label: config.messages.savedOption.replace('%s', this.paymentMethodLabel(method)) };
		}, this)));
		select.required = false;
		return usable.length > 0;
	};

	Checkout.prototype.renderPaymentMethods = function (form, payment, selectedMerchant) {
		var choice = this.selectField('payment_method_id', config.messages.savedMethodChoice, []);
		choice.wrapper.appendChild(pageLink('payment-methods', config.messages.manageMethods, 'botsubscription-checkout__manage'));
		var status = text('p', '', 'botsubscription-checkout__hint');
		status.setAttribute('role', 'status');
		var refresh = text('button', config.messages.refreshMethods, 'botsubscription-checkout__refresh');
		refresh.type = 'button';
		refresh.hidden = true;
		payment.append(choice.wrapper, status, refresh);
		var methods = [];
		var generation = this.viewGeneration;
		var control = this.readControl(refresh, function () { return form.pendingPayment; });
		form.updateMethodButton = control.update;
		form.updateSavedMethods = function () {
			choice.wrapper.hidden = !this.methodOptions(choice.select, methods, selectedMerchant());
		}.bind(this);
		form.loadSavedMethods = async function () {
			if (form.pendingPayment || this.state !== machine.STATES.READY || !control.begin()) { return; }
			try {
				var list = await this.savedMethods();
				if (generation !== this.viewGeneration || form.isConnected === false || form.pendingPayment) { return; }
				methods = list;
				form.updateSavedMethods();
				status.textContent = '';
				refresh.hidden = true;
			} catch (error) {
				if (generation !== this.viewGeneration || form.isConnected === false || form.pendingPayment) { return; }
				if (this.state !== machine.STATES.SUBMITTING && this.handlePaymentAccessError(error)) { return; }
				control.defer(error);
				status.textContent = config.messages.methodsUnavailable;
				refresh.hidden = false;
			} finally {
				if (form.pendingPayment) { refresh.hidden = false; }
				control.end();
			}
		}.bind(this);
		refresh.addEventListener('click', form.loadSavedMethods);
	};

	Checkout.prototype.renderMethodManager = function (accounts) {
		var panel = document.createElement('fieldset');
		panel.className = 'botsubscription-checkout__payment-methods';
		panel.id = this.root.id + '-methods';
		panel.appendChild(text('legend', config.messages.savedMethods, 'screen-reader-text'));
		var refresh = text('button', config.messages.refreshMethods, 'botsubscription-checkout__refresh');
		refresh.type = 'button';
		this.contentNode.appendChild(refresh);
		var status = text('div', config.messages.accountLoading, 'botsubscription-checkout__methods-status');
		status.setAttribute('role', 'status');
		panel.appendChild(status);
		var list = document.createElement('ul');
		panel.appendChild(list);
		var eligible = accounts.filter(function (account) { return account.supports_setup === true; });
		var merchant = merchantChoices(this.root.id + '-setup', eligible);
		var setup = text('button', config.messages.saveMethod, 'wp-element-button');
		setup.type = 'button';
		if (eligible.length) {
			var group = document.createElement('div');
			group.className = 'botsubscription-checkout__setup';
			group.appendChild(eligible.length === 1 ? text('strong', merchantOption(eligible[0]).label) : merchant.field);
			group.appendChild(setup);
			group.appendChild(text('p', config.messages.setupHint, 'botsubscription-checkout__hint'));
			panel.appendChild(group);
		}
		this.contentNode.appendChild(panel);
		var methods = [];
		var generation = this.viewGeneration;
		var control = this.readControl({
			set disabled(value) { panel.disabled = refresh.disabled = value; }
		});
		var setupControl = this.readControl(setup);
		var removalBlocked = false;
		var removalControl = this.readControl({
			set disabled(value) {
				removalBlocked = value;
				Array.from(list.children).forEach(function (row) { row.querySelector('button').disabled = value; });
			}
		});
		var draw = function () {
			list.replaceChildren();
			methods.forEach(function (item) {
				var row = document.createElement('li');
				var account = accounts.find(function (provider) { return provider.id === item.merchant_account_id; });
				row.setAttribute('data-provider', account ? account.provider : '');
				row.appendChild(text('strong', this.paymentMethodLabel(item)));
				var label = account ? merchantOption(account).label : config.messages.savedMethod;
				row.appendChild(text('span', item.usable ? label : label + ' · ' + config.messages.methodUnavailable));
				var remove = text('button', config.messages.removeMethod, 'botsubscription-checkout__remove');
				remove.type = 'button';
				remove.disabled = removalBlocked;
				remove.setAttribute('aria-label', config.messages.removeMethod + ': ' + item.label);
				remove.addEventListener('click', function () {
					return confirmAction(panel, remove, config.messages.removeMethod, config.messages.removeMethodWarning, config.messages.removeMethod, function () {
						return run('remove', { payment_method_id: item.id });
					});
				});
				row.appendChild(remove);
				list.appendChild(row);
			}, this);
		}.bind(this);
		var run = async function (operation, extra) {
			if (generation !== this.viewGeneration || this.state !== machine.STATES.READY || !control.begin()) { return; }
			var navigating = false;
			var saving = operation === 'setup';
			var mutation = saving ? setupControl : (operation === 'remove' ? removalControl : null);
			if (mutation && !mutation.begin()) { control.end(); return; }
			status.textContent = saving ? config.messages.openingProvider : config.messages.accountLoading;
			try {
				var result = operation === 'list' ? await this.savedMethods() : await this.request('/payment-methods', {
					method: 'POST', body: JSON.stringify(Object.assign({ operation: operation, confirmed: true }, extra))
				});
				if (generation !== this.viewGeneration || panel.isConnected === false) { return; }
				if (saving) {
					var url = httpsUrl(result.data && result.data.setup_url);
					if (!url) { throw new Error(config.messages.methodsUncertain); }
					window.location.assign(url);
					navigating = true;
					return;
				}
				if (operation === 'remove') {
					if (!result.data || result.data.removed !== true) { throw new Error(config.messages.methodsUncertain); }
					methods = methods.filter(function (item) { return item.id !== extra.payment_method_id; });
				} else { methods = result; }
				draw();
				status.textContent = methods.length ? '' : config.messages.noMethods;
				if (operation === 'remove') {
					status.textContent = config.messages.methodRemoved + (methods.length ? '' : ' ' + config.messages.noMethods);
					if (!document.activeElement || document.activeElement === document.body || panel.contains(document.activeElement)) {
						status.setAttribute('tabindex', '-1');
						status.focus();
					}
				}
				if (methodReturn === 'success') { status.textContent = config.messages.methodPending; }
				if (methodReturn === 'cancelled') { status.textContent = config.messages.methodCancelled; }
				methodReturn = null;
			} catch (error) {
				if (generation !== this.viewGeneration || panel.isConnected === false) { return; }
				if (operation === 'list' && this.handlePaymentAccessError(error)) { return; }
				if (machine.isAuthenticationRequired(error.code)) {
					this.bootstrapData.authentication.authenticated = false;
					this.renderLogin(error.message || config.messages.loginRequired);
					return;
				}
				var refused = error.status >= 400 && error.status < 500 && error.status !== 408;
				if (operation === 'list') {
					control.defer(error);
					showIssue(status, config.messages.methodIssue, config.messages.methodsUnavailable, error);
				} else {
					var delay = refused ? error.retryAfter : Math.max(30, error.retryAfter || 0);
					mutation.defer({ retryAfter: delay });
					showIssue(status, config.messages.methodIssue, refused ? error.message : config.messages.methodsUncertain, error);
				}
			} finally {
				if (!navigating) {
					if (mutation) { mutation.end(); }
					control.end();
				}
			}
		}.bind(this);
		refresh.addEventListener('click', function () { return run('list'); });
		setup.addEventListener('click', function () {
			if (setup.disabled || !eligible.length) { return; }
			var merchantId = merchant.selected();
			return confirmAction(panel, setup, config.messages.saveMethod, config.messages.saveMethodConsent, config.messages.confirmSetup, function () {
				if (merchant.selected() === merchantId) { return run('setup', { merchant_account_id: merchantId }); }
			});
		});
		return run('list');
	};

	Checkout.prototype.selectField = function (name, labelText, options) {
		var id = this.root.id + '-' + name;
		var wrapper = document.createElement('div');
		wrapper.className = 'botsubscription-checkout__field';
		var label = text('label', labelText);
		label.htmlFor = id;
		var select = document.createElement('select');
		select.id = id;
		select.name = name;
		select.required = true;
		wrapper.append(label, select);
		this.replaceOptions(select, options);
		return { wrapper: wrapper, select: select };
	};

	Checkout.prototype.replaceOptions = function (select, options, allowEmpty) {
		var prior = select.value;
		select.replaceChildren();
		if (allowEmpty) {
			var empty = document.createElement('option');
			empty.value = '';
			empty.textContent = config.messages.selectOption;
			select.appendChild(empty);
		}
		options.forEach(function (item) {
			var option = document.createElement('option');
			option.value = item.value;
			option.textContent = item.label;
			option.selected = item.value === prior;
			select.appendChild(option);
		});
		select.required = !allowEmpty || options.length > 0;
		if (select.name === 'pay_currency' || select.name === 'balance_pay_currency') {
			this.renderCurrencies(select, options, prior);
		}
	};

	function currencyReady(select) {
		if (!select || select.disabled || !select.picker || select.value) { return true; }
		var filter = select.picker.querySelector('input');
		if (filter) {
			filter.setCustomValidity(config.messages.chooseCurrency);
			filter.reportValidity();
			filter.setCustomValidity('');
			filter.focus();
		}
		return false;
	}

	Checkout.prototype.renderCurrencies = function (select, options, prior) {
		var wrapper = select.parentNode;
		if (!wrapper) { return; }
		if (select.picker) { select.picker.remove(); }
		select.picker = null;
		wrapper.firstElementChild.htmlFor = select.id;
		select.hidden = options.length > 1;
		if (!select.hidden) { return; }

		// The select remains the sole submitted value, including on frozen retries.
		var picker = document.createElement('div');
		select.picker = picker;
		picker.className = 'botsubscription-checkout__currencies';
		picker.setAttribute('role', 'group');
		picker.setAttribute('aria-label', config.messages.currency);
		var list = document.createElement('div');
		list.setAttribute('role', 'radiogroup');
		list.setAttribute('aria-label', config.messages.currency);
		var selected = text('strong', '');
		selected.setAttribute('role', 'status');
		var choices = options.map(function (item) {
			var button = text('button', item.label);
			button.type = 'button';
			button.setAttribute('role', 'radio');
			button.addEventListener('keydown', function (event) {
				var step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
				if (!step || select.disabled) { return; }
				event.preventDefault();
				var visible = choices.filter(function (choice) { return !choice.hidden; });
				var next = visible[(visible.indexOf(button) + step + visible.length) % visible.length];
				next.focus();
				next.click();
			});
			button.addEventListener('click', function () {
				if (select.disabled || select.picker !== picker) { return; }
				select.value = item.value;
				if (filter) { filter.setCustomValidity(''); }
				sync();
				select.dispatchEvent(new Event('change', { bubbles: true }));
			});
			list.appendChild(button);
			return button;
		});
		function sync() {
			selected.textContent = select.value ? config.messages.selectedCurrency.replace('%s', select.value) : config.messages.chooseCurrency;
			var first = choices.find(function (button) { return !button.hidden; });
			choices.forEach(function (button, index) {
				var checked = options[index].value === select.value;
				button.setAttribute('aria-checked', checked ? 'true' : 'false');
				button.tabIndex = checked || (!select.value && first === button) ? 0 : -1;
			});
		}
		if (options.length > 8) {
			select.required = false;
			select.value = prior;
			var filter = document.createElement('input');
			filter.id = select.id + '-search';
			wrapper.firstElementChild.htmlFor = filter.id;
			filter.type = 'search';
			filter.placeholder = config.messages.searchCurrency;
			filter.setAttribute('aria-label', config.messages.searchCurrency);
			filter.autocomplete = 'off';
			filter.addEventListener('keydown', function (event) {
				if (event.key === 'Enter') { event.preventDefault(); }
			});
			var empty = text('p', config.messages.noCurrencies);
			empty.hidden = true;
			empty.setAttribute('role', 'status');
			filter.addEventListener('input', function () {
				if (select.disabled) { return; }
				filter.setCustomValidity('');
				select.value = '';
				var query = filter.value.trim().toUpperCase();
				choices.forEach(function (button, index) { button.hidden = !options[index].value.includes(query); });
				sync();
				empty.hidden = choices.some(function (button) { return !button.hidden; });
				list.scrollTop = 0;
			});
			picker.append(selected, filter, empty);
		} else {
			var caption = wrapper.firstElementChild;
			caption.removeAttribute('for');
			caption.id = select.id + '-caption';
			list.setAttribute('aria-labelledby', caption.id);
		}
		sync();
		picker.appendChild(list);
		wrapper.appendChild(picker);
	};

	Checkout.prototype.inputField = function (name, type, labelText, required) {
		var wrapper = document.createElement('div');
		wrapper.className = 'botsubscription-checkout__field';
		var id = this.root.id + '-' + name;
		var label = text('label', labelText);
		label.htmlFor = id;
		var input = document.createElement('input');
		input.id = id;
		input.name = name;
		input.type = type;
		input.required = required;
		input.autocomplete = type === 'email' ? 'email' : 'off';
		input.maxLength = type === 'email' ? 254 : 64;
		wrapper.append(label, input);
		return wrapper;
	};

	Checkout.prototype.waitForLookup = function (delay) {
		return new Promise(function (resolve) {
			var timer = window.setTimeout(function () { finish(true); }, delay);
			var finish = function (elapsed) {
				window.clearTimeout(timer);
				this.cancelLookup = null;
				resolve(elapsed);
			}.bind(this);
			this.cancelLookup = function () { finish(false); };
		}.bind(this));
	};

	Checkout.prototype.sendPayment = async function (path, input, form) {
		var generation = this.viewGeneration;
		var current = function () {
			return generation === this.viewGeneration && form.isConnected !== false && document.documentElement.contains(this.root);
		}.bind(this);
		var options = { method: 'POST', body: JSON.stringify(input) };
		var clock = window.performance;
		var started = clock && clock.now();
		try {
			return await this.request(path, options);
		} catch (original) {
			var gateway = [408, 502, 503, 504, 520, 522, 524].indexOf(original.status) !== -1 &&
				!String(original.code || '').startsWith('botsubscription_checkout_');
			var unknown = original.interrupted || gateway || original.status === 408 || original.code === 'botsubscription_checkout_checkout_unavailable';
			if (!current() || !unknown) { throw original; }
			this.statusNode.textContent = config.messages.checkingPayment;
			// Only read the frozen submission. The original PHP request may still be running.
			var deadline = Date.now() + 100000;
			var retry = original.retryAfter || 0;
			for (var i = 0; i < 12 && current(); i++) {
				var delay = Math.max(retry * 1000, i ? Math.min(10000, 1000 * Math.pow(2, i)) : 0);
				if (Date.now() + delay >= deadline) { break; }
				if (delay && !await this.waitForLookup(delay)) { break; }
				if (!current() || Date.now() >= deadline) { break; }
				retry = 0;
				try {
					var result = await this.request('/attempts/lookup', options, Math.min(8000, Math.max(1, deadline - Date.now())));
					if (result && result.data && result.data.waiting === true) { continue; }
					return result;
				} catch (failure) {
					if (machine.isAuthenticationRequired(failure.code)) {
						failure.message = config.messages.paymentLoginLost;
						throw failure;
					}
					if (machine.isAccountUnavailable(failure.code)) { throw failure; }
					if (path === '/attempts' && failure.status === 409 && failure.code === 'botsubscription_checkout_purchase_in_progress') { throw failure; }
					if (failure.status >= 400 && failure.status < 500 && failure.status !== 429 && failure.status !== 408) { break; }
					retry = failure.retryAfter || 0;
				}
			}
			throw original;
		} finally {
			if (clock && clock.measure) {
				try { clock.measure('BotSubscription checkout', { start: started }); } catch (ignored) {}
			}
		}
	};

	Checkout.prototype.submit = async function (event) {
		event.preventDefault();
		var form = event.currentTarget;
		if (form.requirementsReady === false || form.recoveryOnly || form.cooldown || this.state === machine.STATES.SUBMITTING) {
			return;
		}
		if (!form.pendingPayment && !currencyReady(form.querySelector('select[name="pay_currency"]'))) { return; }
		if (!form.reportValidity()) {
			return;
		}

		var submit = form.querySelector('button[type="submit"]');
		submit.disabled = true;
		setBusy(submit, true);
		this.setState(machine.STATES.SUBMITTING, config.messages.submitting);

		var idempotency;
		var freshPlan = false;
		try {
			idempotency = form.pendingPayment ? form.pendingPayment.idempotency_key : storageGet(IDEMPOTENCY_KEY);
			freshPlan = !idempotency;
			if (freshPlan) { idempotency = uuid(); }
		}
		catch (error) {
			this.setState(machine.STATES.FAILED, config.messages.secureRandomError);
			setBusy(submit, false);
			submit.disabled = false;
			return;
		}
		storageSet(IDEMPOTENCY_KEY, idempotency);
		var body = form.pendingPayment || Object.fromEntries(new FormData(form).entries());
		var selectedAccount = (this.bootstrapData && this.bootstrapData.merchant_accounts || []).find(function (account) { return account.id === body.merchant_account_id; });
		if (!selectedAccount || selectedAccount.provider !== 'razorpay') { delete body.payment_type; }
		body.idempotency_key = idempotency;

		Object.keys(body).forEach(function (key) {
			if (body[key] === '') {
				delete body[key];
			}
		});

		var generation = this.viewGeneration;
		if (!form.pendingPayment) {
			form.pendingPayment = body;
			if (form.invalidateCoupon) { form.invalidateCoupon(); }
			form.lockedInputs = Array.from(form.elements || []).filter(function (input) { return !input.disabled; });
			form.lockedInputs.forEach(function (input) { input.disabled = true; });
			form.originalLabel = submit.textContent;
		}
		try {
			var payload = await this.sendPayment('/attempts', body, form);
			if (generation !== this.viewGeneration || form.isConnected === false) { return; }
			var data = payload && payload.data;
			if (!data || !validAttemptId(data.attempt_id) || !validAttemptView(data, data.attempt_id) || data.request_type !== 'plan') {
				throw new Error(config.messages.paymentUncertain);
			}
			this.attempt = payload.data;
			paymentReturn = null;
			storageRemove(IDEMPOTENCY_KEY);
			this.renderAttempt();
			if (data.status === 'action_required' && !data.stale && data.action && data.action.type === 'redirect') {
				var destination = httpsUrl(data.action.url);
				if (destination) {
					this.statusNode.textContent = config.messages.redirecting;
					this.showRedirecting();
					// Keep the rendered link usable if the browser blocks navigation.
					try { window.location.assign(destination); } catch (error) {}
				}
			}
		} catch (error) {
			if (generation !== this.viewGeneration || form.isConnected === false) { return; }
			setBusy(submit, false);
			if (this.handlePaymentAccessError(error)) {
				storageRemove(IDEMPOTENCY_KEY);
				return;
			}

			this.setState(machine.STATES.FAILED, '');
			var message = error.message || config.messages.genericError;
			if (['botsubscription_checkout_idempotency_conflict', 'botsubscription_checkout_replay_unverifiable'].indexOf(error.code) !== -1 && validAttemptId(error.attemptId)) {
				showIssue(this.statusNode, config.messages.checkoutIssue, message, error);
				form.recoveryOnly = true;
				var recover = document.createElement('button');
				recover.type = 'button';
				recover.className = 'botsubscription-checkout__button wp-element-button';
				recover.textContent = config.messages.recoverCheckout;
				recover.addEventListener('click', function () {
					recover.disabled = true;
					setBusy(recover, true);
					storageRemove(IDEMPOTENCY_KEY);
					this.preparePaymentPanel();
					this.setState(machine.STATES.READY, config.messages.loading);
					this.refreshAttempt(error.attemptId);
				}.bind(this));
				form.appendChild(recover);
				return;
			}
			if (error.status >= 400 && error.status < 500 && error.status !== 408) {
				var subscribed = error.code === 'botsubscription_checkout_duplicate_active_subscription' || error.code === 'botsubscription_checkout_duplicate_active_membership';
				var inProgress = error.code === 'botsubscription_checkout_purchase_in_progress';
				var renewing = error.code === 'botsubscription_checkout_renewal_in_progress';
				var freshHostedPlan = freshPlan && !body.payment_method_id && !body.replace_attempt_id && !error.interrupted && !error.attemptId;
				var rejectedPlan = freshHostedPlan && error.hostedPlanRejected === true && (error.status === 400 || error.status === 422);
				if (rejectedPlan || rejectedConfiguration(error) || subscribed || inProgress || renewing) { storageRemove(IDEMPOTENCY_KEY); }
				var action;
				if (subscribed || inProgress || renewing) {
					message = error.message;
					if (subscribed || renewing) {
						action = pageLink('memberships', config.messages.openMemberships);
					} else if (validAttemptId(error.attemptId)) {
						var statusLink = pageLink('checkout', config.messages.checkPaymentStatus);
						var statusUrl = new URL(statusLink.href);
						statusUrl.searchParams.set('botsubscription_attempt', error.attemptId);
						statusLink.href = statusUrl.href;
						action = statusLink;
					} else {
						action = pageLink('memberships', config.messages.openMemberships);
					}
				} else if (body.payment_method_id && error.code !== 'botsubscription_checkout_invalid_coupon_code'
					&& error.code !== 'botsubscription_checkout_coupon_not_applicable') {
					message = config.messages.savedChargeFailed + ' ' + message;
				}
				form.pendingPayment = null;
				form.lockedInputs.forEach(function (input) { input.disabled = false; });
				if (form.updateCouponButton) { form.updateCouponButton(); }
				if (form.updateMethodButton) { form.updateMethodButton(); }
				submit.textContent = form.originalLabel;
				this.setState(machine.STATES.READY, '');
				if (freshHostedPlan && error.status === 422 &&
					error.optionsRejectedBeforeSubmission === true && error.code === 'botsubscription_checkout_currency_not_supported') {
					if (storageGet(IDEMPOTENCY_KEY) === idempotency) { storageRemove(IDEMPOTENCY_KEY); }
					await form.refreshRequirements(error);
					return;
				}
				var title = subscribed ? config.messages.activeMembership : config.messages.checkoutIssue;
				if (inProgress || renewing) { title = renewing ? config.messages.renewingPlan : config.messages.openOrder; }
				if (Number.isFinite(error.retryAfter) && error.retryAfter > 0) { message += ' ' + retryHint(error.retryAfter); }
				showIssue(this.statusNode, title, message, error, action);
			} else {
				showIssue(this.statusNode, config.messages.checkoutIssue, config.messages.paymentUncertain, error);
				submit.textContent = config.messages.retryPayment;
			}
			this.statusNode.setAttribute('tabindex', '-1');
			this.statusNode.focus();
			if (Number.isFinite(error.retryAfter) && error.retryAfter > 0) {
				form.cooldown = true;
				var timer = window.setTimeout(function () {
					this.readControlTimers.delete(timer);
					form.cooldown = false;
					submit.disabled = form.requirementsReady === false;
				}.bind(this), Math.min(error.retryAfter, 3600) * 1000);
				this.readControlTimers.add(timer);
				return;
			}
			submit.disabled = false;
		}
	};

	Checkout.prototype.paymentContent = function () {
		return this.paymentPanel || this.contentNode;
	};

	Checkout.prototype.preparePaymentPanel = function () {
		window.clearTimeout(this.expiryTimer);
		if (this.paymentPanel && this.paymentPanel.isConnected !== false) {
			this.paymentPanel.replaceChildren();
			this.paymentPanel.setAttribute('data-payment-action', '');
			return;
		}
		this.contentNode.replaceChildren();
		if (this.bootstrapData && this.bootstrapData.authentication && this.bootstrapData.authentication.authenticated) {
			this.renderNavigation();
			this.paymentPanel = document.createElement('section');
			this.paymentPanel.className = 'botsubscription-checkout__payment-actions';
			this.contentNode.appendChild(this.paymentPanel);
		}
	};

	Checkout.prototype.renderAttempt = function () {
		if (!this.attempt) {
			return;
		}

		var nextState = machine.fromAttempt(this.attempt);
		var cancelled = paymentReturn && paymentReturn.cancelled && paymentReturn.attempt === this.attempt.attempt_id;
		if (cancelled && this.attempt.request_type === 'plan' && nextState !== machine.STATES.COMPLETED
			&& this.bootstrapData.authentication && this.bootstrapData.authentication.authenticated) {
			var selection = this.attempt.replacement;
			paymentReturn = null;
			this.attempt = null;
			this.renderReady(selection);
			return;
		}
		var confirming = paymentReturn && paymentReturn.success && paymentReturn.attempt === this.attempt.attempt_id
			&& !machine.isTerminal(nextState) && this.attempt.action && this.attempt.action.type !== 'crypto';
		if (confirming) { nextState = machine.STATES.PENDING; }
		var previousState = this.state;
		this.setState(nextState, confirming ? config.messages.confirmingReturn : this.messageForAttempt(nextState));
		if (machine.isTerminal(nextState)) {
			this.stopPolling();
			if (nextState === machine.STATES.COMPLETED && this.attempt.request_type === 'balance') {
				this.balanceLabel = '';
				if (this.balanceBadge) { this.balanceBadge.textContent = ''; }
			}
		}
		this.preparePaymentPanel();
		var displaced = !document.activeElement || document.activeElement === document.body || document.activeElement === this.refreshButton;
		if (previousState === machine.STATES.SUBMITTING || (displaced && previousState !== machine.STATES.LOADING && machine.isTerminal(nextState))) {
			this.statusNode.setAttribute('tabindex', '-1');
			this.statusNode.focus();
		}

		var balancePending = this.attempt.request_type === 'balance' && !machine.isTerminal(nextState) && !confirming;
		var leftTopup = balancePending && cancelled && !this.showOriginalTopup && this.attempt.can_restart_topup;
		if (leftTopup) { this.statusNode.textContent = config.messages.leftTopup; }
		if (nextState === machine.STATES.ACTION_REQUIRED && !leftTopup && !(cancelled && this.attempt.stale)) {
			this.renderAction(this.attempt.action || { type: 'none' });
		}

		if (machine.isTerminal(nextState)) {
			if (!this.balanceLabel && this.bootstrapData.authentication && this.bootstrapData.authentication.authenticated) {
				this.loadMenuBalance();
			}
			var balance = this.attempt.request_type === 'balance';
			if (!balance && nextState !== machine.STATES.COMPLETED) {
				this.renderRestart();
			} else if (this.bootstrapData.authentication && this.bootstrapData.authentication.authenticated) {
				if (!balance) {
					this.paymentContent().appendChild(text('p', config.messages.accessSteps));
				}
				this.paymentContent().appendChild(pageLink(balance ? 'balance' : 'memberships', balance ? config.messages.projectBalance : config.messages.openMemberships, 'wp-element-button'));
				if (this.attempt.request_type === 'plan' && !this.redirecting && typeof window.location.replace === 'function') {
					this.redirecting = true;
					storageSet(RECEIPT_KEY, String(Date.now()));
					try { window.location.replace(portalUrl('memberships')); }
					catch (error) { storageRemove(RECEIPT_KEY); }
				}
			} else {
				this.renderRestart();
			}
			return;
		}

		if (balancePending && this.bootstrapData.authentication && this.bootstrapData.authentication.authenticated) {
			this.paymentContent().appendChild(pageLink('balance', this.attempt.can_restart_topup ? config.messages.reviewTopup : config.messages.projectBalance, leftTopup ? 'wp-element-button' : ''));
		}

		if (this.attempt.poll_after === null) {
			this.statusNode.textContent = config.messages.pollingPaused;
		} else {
			this.schedulePoll(this.attempt.poll_after || 3);
		}
		this.renderStatusRefresh();
	};

	Checkout.prototype.renderStatusRefresh = function () {
		if (!this.attempt || machine.isTerminal(machine.fromAttempt(this.attempt))) { return; }
		var content = this.paymentContent();
		if (this.refreshButton && this.refreshButton.remove) { this.refreshButton.remove(); }
		if (this.countdown && this.countdown.remove) { this.countdown.remove(); }
		if (this.statusRefreshTimer) { window.clearTimeout(this.statusRefreshTimer); }
		var button = text('button', config.messages.checkPaymentStatus, 'botsubscription-checkout__button botsubscription-checkout__button--secondary wp-element-button');
		button.type = 'button';
		button.setAttribute('data-checkout-refresh', 'true');
		this.refreshButton = button;
		var countdown = text('span', '', 'botsubscription-checkout__countdown');
		countdown.setAttribute('data-checkout-countdown', 'true');
		this.countdown = countdown;
		if (this.pollTimer) { content.appendChild(countdown); }
		var tick = function () {
			var wait = Math.ceil((this.nextRefreshAt - Date.now()) / 1000);
			var remaining = Math.ceil((this.pollAt - Date.now()) / 1000);
			button.disabled = wait > 0 || this.refreshInFlight;
			var label = wait > 0 ? config.messages.checkAgain.replace('%s', wait) : config.messages.checkPaymentStatus;
			if (label !== button.textContent) { button.textContent = label; }
			if (this.pollTimer && remaining > 0) {
				countdown.textContent = config.messages.nextAutomaticCheck.replace('%s', remaining);
			}
			if (wait > 0 || (this.pollTimer && remaining > 0)) { this.statusRefreshTimer = window.setTimeout(tick, 1000); }
		}.bind(this);
		tick();
		button.addEventListener('click', function () {
			if (button !== this.refreshButton || button.disabled || this.refreshInFlight || Date.now() < this.nextRefreshAt) { return; }
			this.pollStartedAt = 0;
			this.refreshAttempt(this.attempt.attempt_id, true);
		}.bind(this));
		content.appendChild(button);
	};

	function cryptoValue(parent, label, value, copyLabel, unit) {
		var field = document.createElement('div');
		field.className = 'botsubscription-checkout__transfer';
		field.appendChild(text('span', label));
		var code = text('code', value, 'botsubscription-checkout__address');
		code.dir = 'ltr';
		field.appendChild(code);
		if (unit) { field.appendChild(text('strong', unit)); }
		if (copyLabel && window.navigator && window.navigator.clipboard && window.navigator.clipboard.writeText) {
			var copy = text('button', copyLabel);
			copy.type = 'button';
			copy.setAttribute('aria-live', 'polite');
			copy.addEventListener('click', async function () {
				try {
					await window.navigator.clipboard.writeText(value);
					copy.textContent = config.messages.referenceCopied;
				} catch (error) {
					copy.textContent = config.messages.copyValueManually;
				}
			});
			field.appendChild(copy);
		}
		parent.appendChild(field);
	}

	Checkout.prototype.showRedirecting = function () {
		var link = Array.from(this.paymentContent().children || []).find(function (child) {
			return child.getAttribute && child.getAttribute('data-checkout-continue') === 'true';
		});
		if (!link) { return; }
		setBusy(link, true);
		// The link stays usable, so a blocked navigation must not leave it spinning.
		var timer = window.setTimeout(function () {
			this.readControlTimers.delete(timer);
			setBusy(link, false);
		}.bind(this), 10000);
		this.readControlTimers.add(timer);
	};

	Checkout.prototype.renderAction = function (action) {
		if (action.type === 'redirect' && httpsUrl(action.url)) {
			var content = this.paymentContent();
			var account = this.attemptAccount();
			if (this.paymentPanel) { this.paymentPanel.setAttribute('data-payment-action', 'redirect'); }
			var summary = this.paymentSummary(account);
			if (summary) { content.appendChild(summary); }
			content.appendChild(text('p', config.messages.pending, 'botsubscription-checkout__payment-state'));
			var link = document.createElement('a');
			link.className = 'botsubscription-checkout__button botsubscription-checkout__continue wp-element-button';
			link.href = httpsUrl(action.url);
			link.rel = 'noopener noreferrer';
			link.textContent = config.messages.continuePayment;
			link.setAttribute('data-checkout-continue', 'true');
			link.addEventListener('click', function () { this.showRedirecting(); }.bind(this));
			content.appendChild(link);
			var provider = account ? account.label || account.provider : '';
			content.appendChild(text('p', provider ? config.messages.redirectPrompt.replace('%s', provider) : config.messages.redirectGeneric, 'botsubscription-checkout__hint'));
			return;
		}

		if (action.type === 'crypto') {
			var panel = document.createElement('div');
			panel.className = 'botsubscription-checkout__action';
			this.paymentContent().appendChild(panel);
			var deadline = cryptoDeadline(action);
			var expire = function () {
				panel.replaceChildren(text('p', config.messages.paymentWindowClosed, 'botsubscription-checkout__expired'));
				panel.setAttribute('role', 'status');
			};
			if (deadline && deadline <= Date.now()) { expire(); return; }
			if (deadline && deadline - Date.now() < 2147483647) {
				this.expiryTimer = window.setTimeout(expire, deadline - Date.now());
			}
			var details = document.createElement('div');
			details.className = 'botsubscription-checkout__instructions';
			if (action.crypto_amount) {
				cryptoValue(details, config.messages.cryptoAmount, action.crypto_amount, config.messages.copyAmount, (action.currency || '').toUpperCase());
			}
			if (action.network) {
				details.appendChild(text('p', config.messages.network + ': ' + action.network.toUpperCase(), 'botsubscription-checkout__network'));
			}
			var qrUrl = action.qr_code && httpsUrl(action.qr_code.image_url);
			if (qrUrl) {
				var image = document.createElement('img');
				image.addEventListener('error', function () {
					image.hidden = true;
					if (action.pay_address && action.qr_code.data && action.qr_code.data !== action.pay_address) {
						cryptoValue(details, config.messages.paymentQrData, action.qr_code.data);
					}
				}, { once: true });
				image.src = qrUrl;
				image.alt = config.messages.paymentQrAlt;
				image.loading = 'lazy';
				image.referrerPolicy = 'no-referrer';
				panel.appendChild(image);
			}
			if ((!qrUrl || !action.pay_address) && action.qr_code && action.qr_code.data && action.qr_code.data !== action.pay_address) {
				cryptoValue(details, config.messages.paymentQrData, action.qr_code.data);
			}
			if (action.pay_address) {
				cryptoValue(details, config.messages.paymentAddress, action.pay_address, config.messages.copyAddress);
			}
			if (deadline) {
				var expiry = text('p', config.messages.paymentExpires + ' ', 'botsubscription-checkout__deadline');
				var expiryTime = text('time', displayDate(deadline));
				expiryTime.dateTime = new Date(deadline).toISOString();
				expiry.appendChild(expiryTime);
				details.appendChild(expiry);
				details.appendChild(text('p', config.messages.paymentExpiryNotice, 'botsubscription-checkout__hint'));
			}
			panel.appendChild(details);
		}
	};

	Checkout.prototype.attemptAccount = function () {
		var attempt = this.attempt || {};
		var accounts = (this.bootstrapData && this.bootstrapData.merchant_accounts) || [];
		return accounts.find(function (account) { return attempt.merchant_account_id && account.id === attempt.merchant_account_id; }) || null;
	};

	Checkout.prototype.paymentSummary = function (account) {
		var attempt = this.attempt || {};
		var plans = (this.bootstrapData && this.bootstrapData.plans) || [];
		var plan = attempt.request_type === 'plan' && attempt.plan_id ? plans.find(function (item) { return item.id === attempt.plan_id; }) : null;
		if (!plan && !account) { return null; }
		var summary = document.createElement('div');
		summary.className = 'botsubscription-checkout__payment-summary';
		if (account) { summary.setAttribute('data-provider', account.provider); }
		var details = document.createElement('div');
		details.appendChild(text('p', plan ? plan.name : merchantOption(account).label, 'botsubscription-checkout__plan-name'));
		if (plan && account) { details.appendChild(text('p', merchantOption(account).label, 'botsubscription-checkout__plan-meta')); }
		summary.appendChild(details);
		return summary;
	};

	Checkout.prototype.renderRestart = function () {
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'botsubscription-checkout__button botsubscription-checkout__button--secondary wp-element-button';
		button.textContent = this.bootstrapData.authentication && this.bootstrapData.authentication.authenticated
			? config.messages.tryAgain : config.messages.connectTitle;
		button.addEventListener('click', function () {
			if (!machine.isTerminal(this.state)) { return; }
			this.state = machine.beginNewCheckout(this.state);
			this.attempt = null;
			this.renderReady();
		}.bind(this));
		this.paymentContent().appendChild(button);
	};

	Checkout.prototype.messageForAttempt = function (state) {
		var messages = config.messages;
		if (state === machine.STATES.COMPLETED && this.attempt && this.attempt.request_type === 'balance') { return messages.balanceCompleted; }
		return messages[state] || messages.pending;
	};

	Checkout.prototype.schedulePoll = function (seconds) {
		this.stopPolling(false);
		if (!this.pollStartedAt) {
			this.pollStartedAt = Date.now();
		}
		var timeout = this.bootstrapData.polling_timeout_seconds * 1000;
		var deadline = cryptoDeadline(this.attempt.action);
		if (deadline) {
			timeout = Math.max(timeout, Math.min(3600000, deadline + 60000 - this.pollStartedAt));
		}
		if (Date.now() - this.pollStartedAt >= timeout) {
			this.statusNode.textContent = config.messages.pollingPaused;
			return;
		}
		this.pollAt = Date.now() + Math.max(1, seconds) * 1000;
		this.pollTimer = window.setTimeout(function () {
			if (!document.documentElement.contains(this.root)) {
				this.stopPolling();
				return;
			}
			this.refreshAttempt(this.attempt.attempt_id);
		}.bind(this), Math.max(1, seconds) * 1000);
	};

	Checkout.prototype.refreshAttempt = async function (attemptId, manual) {
		if (!validAttemptId(attemptId) || this.refreshInFlight) {
			return;
		}
		this.refreshInFlight = true;
		var generation = this.viewGeneration;
		if (this.pollTimer) { window.clearTimeout(this.pollTimer); this.pollTimer = null; }
		window.clearTimeout(this.statusRefreshTimer);
		if (this.countdown) { this.countdown.hidden = true; }
		var button = this.refreshButton;
		var restoreFocus = !manual && button && document.activeElement === button;
		if (button) {
			button.disabled = true;
			button.textContent = config.messages.checkingStatus;
			setBusy(button, true);
		}
		var options = { method: 'GET' };
		if (manual) { options.headers = { Accept: 'application/json', 'X-BotSubscription-Refresh': '1' }; }

		try {
			var payload = await this.request('/attempts/' + encodeURIComponent(attemptId), options);
			if (generation !== this.viewGeneration || !document.documentElement.contains(this.root)) { return; }
			var data = payload && payload.data;
			if (!validAttemptView(data, attemptId)) {
				throw new Error(config.messages.statusRefreshDelayed);
			}
			releaseRecoveredTopup(data);
			if (manual) { this.nextRefreshAt = Date.now() + 5000; }
			if (data.stale) { this.nextRefreshAt = Math.max(this.nextRefreshAt, Date.now() + (data.poll_after || 5) * 1000); }
			this.refreshInFlight = false;
			// Preserve keyboard focus and text selection while the payment instructions are unchanged.
			var sameAction = this.attempt && this.attempt.attempt_id === attemptId
				&& !(paymentReturn && paymentReturn.attempt === attemptId && paymentReturn.cancelled)
				&& this.state === machine.STATES.ACTION_REQUIRED && data.status === 'action_required'
				&& data.action && (data.action.type === 'crypto' || data.action.type === 'redirect') && data.poll_after !== null
				&& data.request_type === this.attempt.request_type && data.plan_id === this.attempt.plan_id
				&& data.merchant_account_id === this.attempt.merchant_account_id && data.stale === this.attempt.stale
				&& data.can_restart_topup === this.attempt.can_restart_topup
				&& JSON.stringify(data.replacement) === JSON.stringify(this.attempt.replacement)
				&& JSON.stringify(data.action) === JSON.stringify(this.attempt.action);
			this.attempt = data;
			if (sameAction) {
				this.statusNode.textContent = config.messages.action_required;
				this.schedulePoll(data.poll_after);
				this.renderStatusRefresh();
			} else {
				this.renderAttempt();
			}
			if (restoreFocus && !machine.isTerminal(this.state) && this.refreshButton && !this.refreshButton.disabled &&
				(!document.activeElement || document.activeElement === document.body || document.activeElement === button)) {
				this.refreshButton.focus();
			}
			if (this.pollTimer && (manual || data.stale)) {
				this.statusNode.textContent = data.stale ? staleMessage(data) : config.messages.paymentStillPending;
			}
		} catch (error) {
			if (generation !== this.viewGeneration || !document.documentElement.contains(this.root)) { return; }
			if (this.handlePaymentAccessError(error, attemptId)) { return; }
			if (machine.isAttemptNotFound(error.code)) {
				this.stopPolling();
				this.attempt = null;
				this.preparePaymentPanel();
				this.setState(machine.STATES.FAILED, error.message || config.messages.genericError);
				this.renderRestart();
				return;
			}

			if (!this.attempt) {
				this.preparePaymentPanel();
				this.attempt = {
					attempt_id: attemptId,
					status: 'pending',
					poll_after: 5
				};
			}
			if (this.state === machine.STATES.READY || this.state === machine.STATES.LOADING || this.state === machine.STATES.SUBMITTING) {
				this.setState(machine.STATES.PENDING, config.messages.statusRefreshDelayed);
			} else {
				this.statusNode.textContent = config.messages.statusRefreshDelayed;
			}
			var retry = Number.isFinite(error.retryAfter) ? Math.min(3600, Math.max(1, error.retryAfter)) : 5;
			this.nextRefreshAt = Date.now() + retry * 1000;
			this.refreshInFlight = false;
			this.schedulePoll(retry);
			this.renderStatusRefresh();
		} finally {
			this.refreshInFlight = false;
		}
	};

	Checkout.prototype.recoveryAttemptId = function () {
		return paymentReturn ? paymentReturn.attempt : null;
	};

	Checkout.prototype.stopPolling = function (resetStart) {
		if (this.retryTimer) {
			window.clearTimeout(this.retryTimer);
			this.retryTimer = null;
		}
		if (this.pollTimer) {
			window.clearTimeout(this.pollTimer);
			this.pollTimer = null;
		}
		if (resetStart !== false) {
			this.viewGeneration++;
			window.clearTimeout(this.expiryTimer);
			this.refreshButton = null;
			this.countdown = null;
			this.nextRefreshAt = 0;
			if (this.cancelLookup) { this.cancelLookup(); }
			if (this.statusRefreshTimer) { window.clearTimeout(this.statusRefreshTimer); this.statusRefreshTimer = null; }
			this.requestControllers.forEach(function (controller) { controller.abort(); });
			this.requestControllers.clear();
			this.readControlTimers.forEach(function (timer) { window.clearTimeout(timer); });
			this.readControlTimers.clear();
			this.pollStartedAt = 0;
		}
	};

	Checkout.prototype.monitorRemoval = function () {
		if (this.removalObserver || typeof window.MutationObserver !== 'function') {
			return;
		}

		this.removalObserver = new window.MutationObserver(function () {
			if (!document.documentElement.contains(this.root)) {
				this.stopPolling();
				this.removalObserver.disconnect();
				this.removalObserver = null;
			}
		}.bind(this));
		this.removalObserver.observe(document.documentElement, { childList: true, subtree: true });
	};

	function start() {
		if (!machine || !config.restUrl) {
			return;
		}
		// A restored document can still contain a previous login or disabled provider controls.
		window.addEventListener('pageshow', function (event) {
			if (event.persisted) { window.location.reload(); }
		});
		document.querySelectorAll('[data-botsubscription-checkout]').forEach(function (root) {
			new Checkout(root).start();
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start, { once: true });
	} else {
		start();
	}
}());
