'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const script = fs.readFileSync(path.join(__dirname, '../../assets/js/admin.js'), 'utf8');

test('publishing missing pages ignores double clicks and works again after navigation', () => {
	const handlers = {};
	let now = 1000;
	const form = { addEventListener(name, fn) { handlers[name] = fn; } };
	vm.runInNewContext(script, {
		window: form,
		Date: { now: () => now },
		document: { readyState: 'complete', querySelectorAll: selector => selector === '[data-bs-account-pages]' ? [form] : [] }
	});
	const submitter = { name: 'publish_missing', disabled: false };
	let prevented = 0;
	const event = { submitter, preventDefault() { prevented++; } };
	handlers.submit(event);
	assert.equal(submitter.disabled, false);
	assert.equal(prevented, 0);
	handlers.submit(event);
	assert.equal(prevented, 1);
	handlers.pageshow();
	handlers.submit(event);
	assert.equal(prevented, 1);
	now += 5000;
	handlers.submit({ submitter: { name: 'save_pages' }, preventDefault() { prevented++; } });
	assert.equal(prevented, 1, 'a stopped publish does not block saving');
});

function wizard(scoped = false) {
	const requests = [];
	const events = {};
	const checkboxEvents = {};
	const timers = new Map();
	const notice = { textContent: 'Check status', className: 'bs-website-message' };
	const reference = { textContent: '', hidden: true, dataset: { label: 'Support reference:' } };
	const launch = { hidden: true };
	const replaceBox = { hidden: true };
	const replaceCheckbox = {
		name: 'confirm_replace',
		checked: false,
		disabled: false,
		addEventListener(name, fn) { checkboxEvents[name] = fn; }
	};
	const buttons = ['propose', 'replace', 'verify', 'status'].map(value => ({
		value,
		hidden: value !== 'status',
		disabled: value === 'replace'
	}));
	const checks = ['login', 'payment'].map(check => ({ dataset: { check, ready: 'yes', waiting: 'no' }, textContent: '?' }));
	const form = {
		isConnected: true,
		action: { nodeName: 'INPUT', toString() { return '[object HTMLInputElement]'; } },
		getAttribute: name => name === 'action' ? '/wp-admin/admin-ajax.php' : null,
		dataset: { failure: 'failed', checking: 'checking' },
		closest: () => ({ querySelector: () => launch, querySelectorAll: () => checks }),
		querySelector(selector) {
			if (selector.includes('key')) { return scoped; }
			if (selector.includes('data-bs-reference')) { return reference; }
			if (selector.includes('data-bs-replace')) { return replaceBox; }
			if (selector.includes('confirm_replace')) { return replaceCheckbox; }
			return notice;
		},
		querySelectorAll: () => buttons,
		addEventListener: (name, fn) => { events[name] = fn; },
		reset() { replaceCheckbox.checked = false; }
	};
	vm.runInNewContext(script, {
		window: { addEventListener: (name, fn) => { events[name] = fn; } },
		document: { readyState: 'complete', querySelectorAll: selector => selector === '[data-bs-website]' ? [form] : [] },
		FormData: class { set(key, value) { this[key] = value; } },
		AbortController,
		setTimeout(fn, delay) { timers.set(fn, delay); return fn; },
		clearTimeout(fn) { timers.delete(fn); },
		fetch(url, options) {
			return new Promise(resolve => requests.push({
				url,
				body: options.body,
				async finish(data) {
					resolve({ json: async () => ({ data }) });
					await new Promise(done => setImmediate(done));
				}
			}));
		}
	});
	return {
		requests, timers, launch, checks, buttons, notice, reference, events, replaceBox, replaceCheckbox, checkboxEvents,
		button(value) { return buttons.find(item => item.value === value); },
		submit(value) { events.submit({ preventDefault() {}, submitter: { value } }); },
		poll() { const fn = timers.keys().next().value; timers.delete(fn); fn(); }
	};
}

test('website approval is explicit and polling performs reads only', async () => {
	const w = wizard();
	assert.equal(w.requests[0].url, '/wp-admin/admin-ajax.php');
	assert.equal(w.requests[0].body.step, 'status');
	await w.requests[0].finish({ next: 'propose', operation: 'one', message: 'start' });
	assert.equal(w.button('propose').hidden, false);
	assert.equal(w.replaceBox.hidden, true);
	w.submit('propose');
	w.submit('propose');
	assert.equal(w.requests.length, 2);
	assert.equal(w.requests[1].body.operation, 'one');
	assert.equal(w.requests[1].body.confirm_replace, '');
	assert.equal(w.requests[1].body.replace_host, '');
	await w.requests[1].finish({ message: 'approve', poll: true });
	assert.equal(w.button('propose').hidden, true);
	w.poll();
	assert.equal(w.requests[2].body.step, 'status');
	await w.requests[2].finish({ message: 'waiting', login: false, payment: true, poll: true });
	assert.equal(w.launch.hidden, true);
	assert.deepEqual(w.checks.map(item => item.textContent), ['no', 'yes']);
	w.poll();
	await w.requests[3].finish({ message: 'ready', login: true, payment: true });
	assert.equal(w.launch.hidden, false);
	assert.equal(w.timers.size, 0);
});

test('scoped setup requires input and ignores stale status after editing credentials', async () => {
	const w = wizard(true);
	assert.equal(w.requests.length, 0);
	w.submit('status');
	w.events.input();
	assert.equal(w.notice.textContent, 'Check status');
	await w.requests[0].finish({ message: 'ready', login: true, payment: true });
	assert.equal(w.launch.hidden, true);
	w.submit('status');
	await w.requests[1].finish({ message: 'busy', poll: true, retry: 30 });
	assert.deepEqual([...w.timers.values()], [30000]);
	w.events.pagehide();
	assert.equal(w.timers.size, 0);
});

test('domain replacement requires explicit confirmation and clears cleanly on transition or edit', async () => {
	const w = wizard();
	await w.requests[0].finish({
		next: 'replace',
		operation: 'op-replace-1',
		replace_host: 'portal.example.com',
		login: false,
		payment: false,
		message: 'This project already uses portal.example.com.'
	});
	assert.equal(w.replaceBox.hidden, false);
	assert.equal(w.replaceCheckbox.checked, false);
	assert.equal(w.button('replace').hidden, false);
	assert.equal(w.button('replace').disabled, true);
	assert.equal(w.notice.className, 'bs-website-message is-warning');

	w.submit('replace');
	assert.equal(w.requests.length, 1);

	w.replaceCheckbox.checked = true;
	w.events.input({ target: w.replaceCheckbox });
	assert.equal(w.replaceBox.hidden, false);
	assert.equal(w.button('replace').disabled, false);

	w.submit('replace');
	assert.equal(w.requests.length, 2);
	assert.equal(w.requests[1].body.step, 'replace');
	assert.equal(w.requests[1].body.operation, 'op-replace-1');
	assert.equal(w.requests[1].body.confirm_replace, '1');
	assert.equal(w.requests[1].body.replace_host, 'portal.example.com');
	assert.equal(w.replaceCheckbox.disabled, true);
	assert.equal(w.button('replace').disabled, true);

	await w.requests[1].finish({ message: 'Replacement requested.', poll: true });
	assert.equal(w.replaceBox.hidden, true);
	assert.equal(w.replaceCheckbox.checked, false);
	assert.equal(w.button('replace').hidden, true);
	w.poll();
	assert.equal(w.requests[2].body.step, 'status');
	assert.equal(w.requests[2].body.confirm_replace, '');
	assert.equal(w.requests[2].body.replace_host, '');

	await w.requests[2].finish({
		next: 'replace',
		operation: 'op-replace-2',
		replace_host: 'portal.example.com',
		message: 'Confirm again'
	});
	assert.equal(w.replaceBox.hidden, false);
	w.events.input({ target: { name: 'key' } });
	assert.equal(w.replaceBox.hidden, true);
	assert.equal(w.button('replace').hidden, true);
	assert.equal(w.notice.textContent, 'Check status');

	w.submit('status');
	await w.requests[3].finish({ next: 'replace', operation: 'op-missing-host', message: 'Invalid prompt' });
	assert.equal(w.replaceBox.hidden, true);
	assert.equal(w.button('replace').hidden, true);

	w.submit('status');
	await w.requests[4].finish({ error: true, message: 'Failed', reference: 'ref-123', status: 500, code: 'SERVER_ERROR' });
	assert.equal(w.reference.hidden, false);
	assert.equal(w.reference.textContent, 'Support reference: ref-123 (HTTP 500, SERVER_ERROR)');
	w.submit('status');
	await w.requests[5].finish({ message: 'OK', login: true, payment: true });
	assert.equal(w.reference.hidden, true);
	assert.equal(w.reference.textContent, '');
});
