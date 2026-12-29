(function (root, factory) {
	'use strict';

	var api = factory();

	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	}

	if (root) {
		root.BotSubscriptionCheckoutState = api;
	}
}(typeof window !== 'undefined' ? window : globalThis, function () {
	'use strict';

	var STATES = Object.freeze({
		CONFIGURATION_ERROR: 'configuration_error',
		LOADING: 'loading',
		UNAUTHENTICATED: 'unauthenticated',
		READY: 'ready',
		SUBMITTING: 'submitting',
		ACTION_REQUIRED: 'action_required',
		PENDING: 'pending',
		COMPLETED: 'completed',
		FAILED: 'failed',
		CANCELLED: 'cancelled',
		EXPIRED: 'expired'
	});

	var terminal = [STATES.COMPLETED, STATES.FAILED, STATES.CANCELLED, STATES.EXPIRED];

	var allowed = {};
	allowed[STATES.LOADING] = [STATES.CONFIGURATION_ERROR, STATES.UNAUTHENTICATED, STATES.READY, STATES.ACTION_REQUIRED, STATES.PENDING].concat(terminal);
	allowed[STATES.UNAUTHENTICATED] = [STATES.READY, STATES.CONFIGURATION_ERROR, STATES.ACTION_REQUIRED, STATES.PENDING].concat(terminal);
	allowed[STATES.READY] = [STATES.UNAUTHENTICATED, STATES.SUBMITTING, STATES.CONFIGURATION_ERROR, STATES.ACTION_REQUIRED, STATES.PENDING].concat(terminal);
	allowed[STATES.SUBMITTING] = [STATES.UNAUTHENTICATED, STATES.ACTION_REQUIRED, STATES.PENDING].concat(terminal);
	allowed[STATES.ACTION_REQUIRED] = [STATES.PENDING, STATES.READY, STATES.UNAUTHENTICATED].concat(terminal);
	allowed[STATES.PENDING] = [STATES.ACTION_REQUIRED, STATES.READY, STATES.UNAUTHENTICATED].concat(terminal);
	allowed[STATES.CONFIGURATION_ERROR] = [STATES.LOADING];
	allowed[STATES.FAILED] = [STATES.UNAUTHENTICATED, STATES.READY, STATES.SUBMITTING];
	allowed[STATES.CANCELLED] = [STATES.READY];
	allowed[STATES.EXPIRED] = [STATES.READY];
	allowed[STATES.COMPLETED] = [];

	function transition(current, next) {
		if (current === next) {
			return current;
		}

		if (!allowed[current] || allowed[current].indexOf(next) === -1) {
			throw new Error('Invalid checkout transition: ' + current + ' -> ' + next);
		}

		return next;
	}

	function fromAttempt(attempt) {
		if (!attempt || typeof attempt.status !== 'string') {
			return STATES.PENDING;
		}

		if (attempt.status === 'action_required') {
			return STATES.ACTION_REQUIRED;
		}
		if (attempt.status === 'submitting') {
			return STATES.PENDING;
		}

		if (Object.values(STATES).indexOf(attempt.status) !== -1) {
			return attempt.status;
		}

		return STATES.PENDING;
	}

	function isTerminal(state) {
		return terminal.indexOf(state) !== -1;
	}

	function beginNewCheckout(current) {
		if (current !== STATES.READY && !isTerminal(current)) {
			throw new Error('An active checkout must be resolved before starting another.');
		}
		return STATES.READY;
	}

	function isAttemptNotFound(code) {
		return code === 'botsubscription_checkout_attempt_not_found';
	}

	function isAuthenticationRequired(code) {
		return code === 'botsubscription_checkout_authentication_required'
			|| code === 'botsubscription_checkout_authentication_invalid';
	}

	function isAccountUnavailable(code) {
		return code === 'botsubscription_checkout_account_unavailable';
	}

	return Object.freeze({
		STATES: STATES,
		transition: transition,
		fromAttempt: fromAttempt,
		isTerminal: isTerminal,
		beginNewCheckout: beginNewCheckout,
		isAttemptNotFound: isAttemptNotFound,
		isAuthenticationRequired: isAuthenticationRequired,
		isAccountUnavailable: isAccountUnavailable
	});
}));
