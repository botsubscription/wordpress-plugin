'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const machine = require('../../assets/js/checkout-state.js');

test('supports the documented successful checkout path', () => {
	const states = machine.STATES;
	let current = states.LOADING;

	current = machine.transition(current, states.UNAUTHENTICATED);
	current = machine.transition(current, states.READY);
	current = machine.transition(current, states.SUBMITTING);
	current = machine.transition(current, states.ACTION_REQUIRED);
	current = machine.transition(current, states.PENDING);
	current = machine.transition(current, states.COMPLETED);

	assert.equal(current, states.COMPLETED);
	assert.equal(machine.isTerminal(current), true);
});

test('recognizes authentication failures that return checkout to login', () => {
	assert.equal(machine.isAuthenticationRequired('botsubscription_checkout_authentication_required'), true);
	assert.equal(machine.isAuthenticationRequired('botsubscription_checkout_authentication_invalid'), true);
	assert.equal(machine.isAuthenticationRequired('botsubscription_checkout_unauthorized'), false);
});

test('allows a recovered attempt to replace the ready state', () => {
	const states = machine.STATES;

	assert.equal(machine.transition(states.READY, states.PENDING), states.PENDING);
	assert.equal(machine.transition(states.PENDING, states.ACTION_REQUIRED), states.ACTION_REQUIRED);
});

test('rejects a transition out of completed state', () => {
	const states = machine.STATES;

	assert.throws(
		() => machine.transition(states.COMPLETED, states.READY),
		/Invalid checkout transition/
	);
});

test('maps unknown upstream attempt states to pending', () => {
	assert.equal(machine.fromAttempt({ status: 'future_state' }), machine.STATES.PENDING);
	assert.equal(machine.fromAttempt(null), machine.STATES.PENDING);
});

test('a deliberate new checkout is separate from terminal attempt transitions', () => {
	assert.equal(machine.beginNewCheckout(machine.STATES.COMPLETED), machine.STATES.READY);
	assert.equal(machine.beginNewCheckout(machine.STATES.READY), machine.STATES.READY);
	assert.throws(() => machine.beginNewCheckout(machine.STATES.PENDING), /active checkout/);
	assert.throws(() => machine.beginNewCheckout(machine.STATES.SUBMITTING), /active checkout/);
	assert.throws(() => machine.transition(machine.STATES.COMPLETED, machine.STATES.READY), /Invalid checkout transition/);
});

test('recognizes every terminal state', () => {
	const states = machine.STATES;

	assert.equal(machine.isTerminal(states.COMPLETED), true);
	assert.equal(machine.isTerminal(states.FAILED), true);
	assert.equal(machine.isTerminal(states.CANCELLED), true);
	assert.equal(machine.isTerminal(states.EXPIRED), true);
	assert.equal(machine.isTerminal(states.PENDING), false);
});

test('distinguishes an unavailable owned attempt from retryable refresh errors', () => {
	assert.equal(machine.isAttemptNotFound('botsubscription_checkout_attempt_not_found'), true);
	assert.equal(machine.isAttemptNotFound('botsubscription_checkout_upstream_unavailable'), false);
	assert.equal(machine.isAttemptNotFound('request_failed'), false);
});
