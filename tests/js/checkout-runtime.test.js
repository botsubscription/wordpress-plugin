'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const test = require('node:test');
const machine = require('../../assets/js/checkout-state.js');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/checkout.js'), 'utf8');
const id = '40000000-0000-4000-8000-000000000001';

const pages = { checkout: 'Checkout', memberships: 'Memberships', 'payment-history': 'Payment history', 'payment-methods': 'Payment methods', billing: 'Billing', balance: 'Balance', 'balance-activity': 'Balance activity', documents: 'Documents' };

function node(tag) {
	return {
		tag, children: [], attributes: {}, textContent: '', disabled: false,
		appendChild(child) { this.children.push(child); },
		replaceChildren(...children) { this.children = children; },
		getAttribute(key) { return this.attributes[key]; },
		setAttribute(key, value) { this.attributes[key] = value; },
		removeAttribute(key) { delete this.attributes[key]; if (key === 'for') { this.htmlFor = ''; } },
		addEventListener(event, callback) { this[event] = callback; },
		click() { this.clicked = true; },
		focus() { this.focused = true; }
	};
}

function harness(url = 'https://example.test/checkout', initialStorage = [], portal = {}, sharedStorage) {
	const timers = new Map();
	const storage = sharedStorage || new Map(initialStorage);
	let timerId = 0;
	const location = new URL(url);
	const window = {
		crypto: webcrypto,
		BotSubscriptionCheckoutState: machine,
		BotSubscriptionCheckoutConfig: { ...portal, restUrl: '/api', pages, messages: {
			paymentPreparing: 'Preparing payment', statusRefreshDelayed: 'Refresh delayed', checkingCoupon: 'Checking code',
			retryInSeconds: 'Try again in %s s', retryInMinutes: 'Try again in %s min',
			genericError: 'Unavailable', invalidBootstrap: 'Incomplete login settings', backTo: 'Back to %s',
			configurationError: 'Not configured', loading: 'Loading', retryLoading: 'Retry',
			loginRequired: 'Login required', paymentLogin: 'Log in to check your payment', loginWithDiscord: 'Discord', supportReference: 'Reference',
			addFunds: 'Add funds', addFundsAndSave: 'Add funds and save method', activeMembership: 'Membership already active',
			copyReference: 'Copy reference', referenceCopied: 'Copied', checkoutIssue: 'Checkout needs attention',
			loginCancelled: 'Login cancelled', loginExpired: 'Link expired', loginUnavailable: 'Try again later',
			sandboxMethod: 'Sandbox', liveMethod: 'Live payments',
			confirmingReturn: 'Checking payment',
			checkingPayment: 'Checking original payment',
			nextAutomaticCheck: 'Next automatic check in %s s', checkAgain: 'Check again in %s s',
			checkPaymentStatus: 'Check payment status', paymentWindowClosed: 'Window closed', copyAmount: 'Copy amount', copyAddress: 'Copy address',
			selectedCurrency: 'Pay in %s', chooseCurrency: 'Choose a currency', loggedInTelegram: 'Signed in with Telegram',
			pendingTitle: 'Payment pending', membershipReceipt: 'Payment received',
			showAccess: 'Show chats', hideChats: 'Hide chats', joinChannel: 'Join channel', channel: 'Channel',
			accountLinkRequired: 'Review account',
			loginRetryReady: 'You can retry login now', methodExpiry: 'Expires %s',
			selectedPlan: 'Your selected plan', recurringPlan: 'Recurring plan', trialPrefix: 'Trial:',
			ownedPlan: 'Active', ownedPlanHint: 'You already have this plan', savedOption: 'Saved · %s',
			fundingNotice: 'Funds are added to this project balance.',
			retryWaiting: 'Please wait before retrying.',
			fundingMethodLost: 'Check Balance before paying again.',
			planPriceNotice: 'The payment service determines the final amount.'
		} },
		location, history: { replaceState(state, title, url) { location.href = new URL(url, location).href; } },
		sessionStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) },
		setTimeout(callback) { timers.set(++timerId, callback); return timerId; },
		clearTimeout(key) { timers.delete(key); }
	};
	const context = vm.createContext({ window, document: {
		readyState: 'loading', addEventListener() {}, createElement: node,
		documentElement: { contains: () => true }
	}, URL, URLSearchParams, AbortController, fetch: async () => { throw new Error('Unexpected request'); } });
	vm.runInContext(source.replace(/\}\(\)\);\s*$/, 'window.TestCheckout = Checkout; }());'), context);
	const status = node();
	const content = node();
	const title = node();
	const back = node('a');
	const root = Object.assign(node(), { id: 'test', getAttribute: () => 'true', querySelector: selector => selector.includes('status') ? status : selector.includes('title') ? title : selector.includes('back') ? back : content });
	return { checkout: new window.TestCheckout(root), context, window, status, title, back, content, timers, storage };
}

function bootstrap() {
	return { data: { csrf_token: 'synthetic-csrf', authentication: { authenticated: false, allowed_platforms: ['discord'], platform: null }, plans: [], merchant_accounts: [], polling_timeout_seconds: 600, active_attempt_id: null } };
}

function signedInBootstrap() {
	return { data: { ...bootstrap().data, authentication: { authenticated: true, allowed_platforms: ['discord'], platform: 'discord' } } };
}

function section(parent, name) {
	return parent.children.find(child => child.className === 'botsubscription-checkout__' + name);
}

function hostedPaymentLinks(content) {
	return content.children.filter(item => item.attributes['data-checkout-continue'] === 'true').map(item => item.href);
}

function merchantRows(form) {
	return section(section(form, 'payment'), 'merchants').children[1].children;
}

function chooseMerchant(form, id) {
	const radios = merchantRows(form).map(row => row.children[1]);
	radios.forEach(radio => { radio.checked = radio.value === id; });
	const target = radios.find(radio => radio.checked);
	assert.ok(target);
	form.change({ target });
}

function formHarness(accounts, hideCoupon = false, slug = '', captureMethods = false) {
	const h = harness('https://example.test/checkout' + (slug ? '?bs_page=' + slug : ''));
	h.window.BotSubscriptionCheckoutConfig.hideCoupon = hideCoupon;
	function element(tag) {
		const el = Object.assign(node(), { tag, append(...children) { this.children.push(...children); } });
		el.querySelector = selector => {
			const name = /name="([^"]+)"/.exec(selector);
			const matches = child => selector === 'button[type="submit"]' ? child.type === 'submit' : (!name || child.name === name[1]) && (!selector.includes(':checked') || child.checked)
				&& (name || child.tag === selector.replace(':checked', ''));
			const walk = parent => {
				for (const child of parent.children) {
					if (matches(child)) { return child; }
					const nested = walk(child);
					if (nested) { return nested; }
				}
				return null;
			};
			return walk(el);
		};
		if (tag === 'select') {
			Object.defineProperty(el, 'value', {
				get() { const selected = this.children.find(option => option.selected) || this.children[0]; return selected ? selected.value : ''; },
				set(value) { this.children.forEach(option => { option.selected = option.value === value; }); }
			});
		}
		return el;
	}
	h.context.document.createElement = element;
	h.checkout.bootstrapData = {
		authentication: { authenticated: true, platform: 'discord' },
		plans: [{ id: 'plan', currency: 'USD', additional_currencies: ['EUR'], name: 'Plan' }],
		merchant_accounts: accounts || [{ id: 'crypto', provider: 'nowpayments' }, { id: 'card', provider: 'paddle' }]
	};
	h.requests = [];
	h.autoLists = 0;
	h.checkout.request = (path, options) => {
		if (!captureMethods && path === '/payment-methods' && JSON.parse(options.body).operation === 'list' && h.autoLists === 0) {
			h.autoLists++;
			return Promise.resolve({ data: { methods: [] } });
		}
		return new Promise((resolve, reject) => h.requests.push({ path, options, resolve, reject }));
	};
	h.ready = h.checkout.renderReady();
	h.form = h.content.children.find(child => child.tag === 'form');
	return h;
}

function accountHarness() {
	const h = harness();
	h.checkout.bootstrapData = { authentication: { authenticated: true }, plans: [], merchant_accounts: [] };
	h.open = kind => {
		h.content.replaceChildren();
		const pending = h.checkout.renderAccountDetails(kind);
		h.panel = section(h.content, 'account');
		h.refresh = section(h.content, 'refresh');
		h.accountResult = section(h.panel, 'account-result');
		return pending;
	};
	h.pageButton = direction => h.panel.children.find(item => item.attributes['data-account-page'] === direction);
	h.requests = [];
	h.checkout.request = (path, options) => new Promise((resolve, reject) => h.requests.push({ path, options, resolve, reject }));
	return h;
}

function historyPage(offset, total, count) {
	return { data: { offset, total, limit: 10, items: Array.from({ length: count }, (_, index) => ({ id: 'row-' + (offset + index), item_type: 'paymentRequest', direction: 'invoice', amount: '12.123456789012345678', currency: 'USD', performed_at: '2026-01-01T12:00:00Z' })) } };
}

test('account reads are deliberate, bounded pages with no checkout mutation or browser storage', async () => {
	const h = accountHarness();
	assert.equal(h.requests.length, 0);
	const pending = h.open('history');
	await h.refresh.click();
	assert.equal(h.requests.length, 1);
	assert.equal(h.requests[0].path, '/account/history');
	assert.deepEqual(JSON.parse(h.requests[0].options.body), { offset: 0 });
	h.requests[0].resolve(historyPage(0, 11, 10));
	await pending;
	assert.equal(h.pageButton('previous').disabled, true);
	assert.equal(h.pageButton('next').disabled, false);
	assert.match(h.accountResult.children[0].children[0].children[2].textContent, /12\.123456789012345678 USD/);
	const next = h.pageButton('next').click();
	assert.deepEqual(JSON.parse(h.requests[1].options.body), { offset: 10 });
	h.requests[1].resolve(historyPage(10, 11, 1));
	await next;
	assert.equal(h.pageButton('next').disabled, true);
	assert.equal(h.pageButton('previous').disabled, false);
	const previous = h.pageButton('previous').click();
	assert.deepEqual(JSON.parse(h.requests[2].options.body), { offset: 0 });
	h.requests[2].resolve(historyPage(0, 11, 10));
	await previous;
	assert.equal(h.storage.size, 0);
	assert.equal(h.requests.every(request => request.path === '/account/history'), true);
});

test('account rendering uses text only for documents, memberships and decimal balances', async () => {
	const h = accountHarness();
	const documents = h.open('documents');
	h.requests[0].resolve({ data: { offset: 0, total: 1, limit: 10, items: [{ document_id: id, kind: 'receipt', filename: '<img src=x onerror=alert(1)>', file_size: 50, created_at: '2026-01-01T00:00:00Z', download_url: 'https://untrusted.example/file' }] } });
	await documents;
	const document = h.accountResult.children[0].children[0];
	assert.match(document.children[0].textContent, /<img src=x onerror=alert\(1\)>/);
	assert.equal(document.children.length, 4);
	assert.equal(document.href, undefined);
	const memberships = h.open('memberships');
	h.requests[1].resolve({ data: { offset: 0, total: 1, limit: 10, items: [{ membership_id: id, plan_id: id, plan_name: 'Example plan', membership_start_date: '2026-01-01T00:00:00Z', membership_end_date: null }] } });
	await memberships;
	assert.match(h.accountResult.children[0].children[0].children[0].textContent, /Example plan/);
	assert.equal(h.requests[2].path, '/account/targets');
	h.requests[2].resolve({ data: { plan_id: id, targets: [] } });
	await new Promise(setImmediate);
	const balance = h.open('balance');
	assert.deepEqual(JSON.parse(h.requests[3].options.body), {});
	h.requests[3].resolve({ data: { balance: '-0.123456789012345678', currency: 'USD' } });
	await balance;
	assert.equal(h.accountResult.children[0].children[0].children[1].textContent, '-0.123456789012345678 USD');
	assert.equal(h.pageButton('next').hidden, true);
	assert.equal(h.storage.size, 0);
});

test('balance activity is paged on demand and never infers currency or displays raw metadata', async () => {
	const h = accountHarness();
	h.window.BotSubscriptionCheckoutConfig.messages.historyAdjustment = 'Adjustment';
	const request = h.open('transactions');
	assert.equal(h.requests[0].path, '/account/transactions');
	assert.deepEqual(JSON.parse(h.requests[0].options.body), { offset: 0 });
	const row = { amount: '-2.000000000000000001', kind: 'adjustment', created_at: '2026-05-28T20:26:40.002Z', metadata: 'private' };
	const data = { total: 11, limit: 10, offset: 0, items: [row] };
	h.requests[0].resolve({ data });
	await request;
	const label = h.accountResult.children[0].children[0].children.map(item => item.textContent).join(' · ');
	assert.match(label, /Adjustment · .* · -2\.000000000000000001/);
	assert.doesNotMatch(label, /private|USD/);
	assert.equal(h.pageButton('next').disabled, false);
	row.amount = 2;
	assert.throws(() => h.checkout.accountRows('transactions', data, 0));
	assert.equal(h.storage.size, 0);
});

test('known document and membership codes use translated labels and unknown values survive', async () => {
	const h = accountHarness();
	Object.assign(h.window.BotSubscriptionCheckoutConfig.messages, {
		subscriptionActive: 'Aktiv', subscriptionPaused: 'Pausiert', statusCancelled: 'Storniert', documentInvoice: 'Rechnung'
	});
	const pending = h.open('memberships');
	const items = ['ACTIVE', 'PAUSED', 'CANCELLED', 'OTHER'].map((status, i) => ({
		membership_id: id.slice(0, -1) + (i + 1), plan_id: id, plan_name: 'Pass', subscription_status: status,
		membership_start_date: '2026-01-01T00:00:00Z', membership_end_date: null
	}));
	h.requests[0].resolve({ data: { offset: 0, total: 4, limit: 10, items } });
	await pending;
	assert.deepEqual(h.accountResult.children[0].children.map(row => row.children[1].textContent), ['Aktiv', 'Pausiert', 'Storniert', 'OTHER']);
	for (const kind of ['invoice', 'other']) {
		const rows = h.checkout.accountRows('documents', { offset: 0, total: 1, limit: 10, items: [{ document_id: id, kind, filename: 'file.pdf', file_size: 1, created_at: '2026-01-01T00:00:00Z' }] }, 0);
		assert.equal(rows[0].date.split(' · ')[0], kind === 'invoice' ? 'Rechnung' : kind);
	}
});

test('account text limits count Unicode characters rather than UTF-16 code units', () => {
	const h = harness();
	const filename = '📄'.repeat(200) + '.pdf';
	const rows = h.checkout.accountRows('documents', { offset: 0, total: 1, limit: 10, items: [{ document_id: id, kind: 'receipt', filename, file_size: 1, created_at: '2026-01-01T00:00:00Z' }] }, 0);
	assert.equal(rows[0].title.startsWith(filename), true);
});

async function documentHarness() {
	const h = accountHarness();
	const pending = h.open('documents');
	h.requests[0].resolve({ data: { offset: 0, total: 1, limit: 10, items: [{ document_id: id, kind: 'receipt', filename: '<receipt>.pdf', file_size: 50, created_at: '2026-01-01T00:00:00Z' }] } });
	await pending;
	h.documentRow = h.accountResult.children[0].children[0];
	h.downloadButton = h.documentRow.children[2];
	h.downloadResult = h.documentRow.children[3];
	return h;
}

async function accessHarness() {
	const h = accountHarness();
	const pending = h.open('memberships');
	h.requests[0].resolve({ data: { offset: 0, total: 1, limit: 10, items: [{ membership_id: id, plan_id: id, plan_name: 'Example membership', membership_start_date: '2026-01-01T00:00:00Z', membership_end_date: null }] } });
	await pending;
	h.membershipRow = h.accountResult.children[0].children[0];
	h.accessButton = h.membershipRow.children.at(-2);
	h.accessResult = h.membershipRow.children.at(-1);
	return h;
}

function billingProfile() {
	return { name: 'Example buyer', email: 'buyer@example.test', address: 'Example street', city: null, region: null, postal: null, country: 'US', state_code: 'CA', vat_number: null };
}

async function billingHarness(data = { enabled: true, profile: billingProfile() }) {
	const h = formHarness(undefined, false, 'billing');
	h.billingResult = section(section(h.content, 'account'), 'account-result');
	const pending = h.ready;
	h.requests[h.requests.length - 1].resolve({ data });
	await pending;
	h.billingForm = h.billingResult.children.find(item => item.attributes['data-billing-form']);
	if (h.billingForm) { h.billingForm.reportValidity = () => true; }
	return h;
}

test('retyping the US country code preserves the existing state', async () => {
	const h = await billingHarness();
	const form = h.billingForm;
	const country = form.querySelector('input[name="country"]');
	for (const value of ['', 'u', 'us']) { country.value = value; country.input(); }
	assert.equal(form.querySelector('input[name="state_code"]').value, 'CA');
	form.querySelector('input[name="name"]').value = 'New name';
	const pending = form.submit({ preventDefault() {} });
	assert.deepEqual(JSON.parse(h.requests.at(-1).options.body), { changes: { name: 'New name' } });
	h.requests.at(-1).resolve({ data: { enabled: true, profile: { ...billingProfile(), name: 'New name' } } });
	await pending;
});

test('billing saves only changed fields with null clears and no inferred consent', async () => {
	const h = await billingHarness();
	const form = h.billingForm;
	const name = form.querySelector('input[name="name"]');
	name.value = '';
	const country = form.querySelector('input[name="country"]');
	country.value = 'gb'; country.input();
	assert.equal(form.querySelector('input[name="state_code"]').disabled, true);
	const pending = form.submit({ preventDefault() {} });
	await form.submit({ preventDefault() {} });
	const writes = h.requests.filter(item => item.path === '/account/billing-update');
	assert.equal(writes.length, 1);
	assert.deepEqual(JSON.parse(writes[0].options.body), { changes: { name: null, country: 'GB', state_code: null } });
	writes[0].resolve({ data: { enabled: true, profile: Object.assign(billingProfile(), { name: null, country: 'GB', state_code: null }) } });
	await pending;
	assert.equal(h.storage.size, 0);
	assert.equal(h.billingResult.children.some(item => item.attributes['data-billing-form']), true);
});

test('billing disabled and malformed profiles never render editable fields', async () => {
	for (const data of [{ enabled: false }, { enabled: 'true', profile: billingProfile() }, { enabled: true, profile: Object.assign(billingProfile(), { injected: 'value' }) }, { enabled: true, profile: { name: 'Incomplete' } }]) {
		const h = await billingHarness(data);
		assert.equal(h.billingForm, undefined);
		assert.equal(h.requests.some(item => item.path === '/account/billing-update'), false);
	}
});

test('billing unrelated edits preserve an authoritative state value for a non-US country', async () => {
	const profile = Object.assign(billingProfile(), { country: 'BG', state_code: 'CA' });
	const h = await billingHarness({ enabled: true, profile });
	const state = h.billingForm.querySelector('input[name="state_code"]');
	assert.equal(state.disabled, true);
	assert.equal(state.value, 'CA');
	h.billingForm.querySelector('input[name="email"]').value = 'updated@example.test';
	const pending = h.billingForm.submit({ preventDefault() {} });
	const request = h.requests[h.requests.length - 1];
	assert.deepEqual(JSON.parse(request.options.body), { changes: { email: 'updated@example.test' } });
	request.resolve({ data: { enabled: true, profile: Object.assign({}, profile, { email: 'updated@example.test' }) } });
	await pending;
	const saved = h.billingResult.children.find(item => item.attributes['data-billing-form']);
	assert.equal(saved.children.find(item => item.type === 'submit').disabled, false);
	assert.equal(saved.children.find(item => item.type === 'button').disabled, false);
});

test('a blank billing country preserves the stored state on unchanged and unrelated saves', async () => {
	const profile = { ...billingProfile(), country: null, state_code: 'CA' };
	const h = await billingHarness({ enabled: true, profile });
	const before = h.requests.length;
	await h.billingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.length, before);
	h.billingForm.querySelector('input[name="city"]').value = 'New';
	const pending = h.billingForm.submit({ preventDefault() {} });
	assert.deepEqual(JSON.parse(h.requests.at(-1).options.body), { changes: { city: 'New' } });
	h.requests.at(-1).resolve({ data: { enabled: true, profile: { ...profile, city: 'New' } } });
	await pending;
});

test('switching back to the original country discards a temporary US state', async () => {
	const profile = Object.assign(billingProfile(), { country: 'BG', state_code: null });
	const h = await billingHarness({ enabled: true, profile });
	const country = h.billingForm.querySelector('input[name="country"]');
	country.value = 'US';
	country.input();
	h.billingForm.querySelector('input[name="state_code"]').value = 'CA';
	country.value = 'BG';
	country.input();
	h.billingForm.querySelector('input[name="name"]').value = 'Updated';
	const pending = h.billingForm.submit({ preventDefault() {} });
	const request = h.requests.at(-1);
	assert.deepEqual(JSON.parse(request.options.body), { changes: { name: 'Updated' } });
	request.resolve({ data: { enabled: true, profile: { ...profile, name: 'Updated' } } });
	await pending;
});

test('uncertain billing save never retries until a deliberate authoritative reload', async () => {
	const h = await billingHarness();
	h.billingForm.querySelector('input[name="name"]').value = 'Changed';
	const pending = h.billingForm.submit({ preventDefault() {} });
	h.requests[h.requests.length - 1].reject(Object.assign(new Error('Timed out'), { retryAfter: 30 }));
	await pending;
	const save = h.billingForm.children.find(item => item.type === 'submit');
	assert.equal(save.disabled, true);
	await h.billingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.filter(item => item.path === '/account/billing-update').length, 1);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	h.timers.get(timer)();
	assert.equal(save.disabled, true);
	const reloaded = h.billingForm.children.find(item => item.type === 'button').click();
	assert.equal(h.requests[h.requests.length - 1].path, '/account/billing');
	h.requests[h.requests.length - 1].resolve({ data: { enabled: true, profile: billingProfile() } });
	await reloaded;
	assert.equal(h.billingResult.children.some(item => item.attributes['data-billing-form']), true);
	assert.equal(h.storage.size, 0);
});

test('definitive billing validation rejection keeps entered values editable for a deliberate corrected save', async () => {
	const h = await billingHarness({ enabled: true, profile: Object.assign(billingProfile(), { country: 'BG', state_code: 'CA' }) });
	const input = h.billingForm.querySelector('input[name="name"]');
	input.value = 'Rejected value';
	const pending = h.billingForm.submit({ preventDefault() {} });
	h.requests[h.requests.length - 1].reject(Object.assign(new Error('Check name'), { code: 'botsubscription_checkout_invalid_billing_input', status: 422, retryAfter: 30 }));
	await pending;
	assert.equal(input.disabled, false);
	assert.equal(input.value, 'Rejected value');
	assert.equal(h.billingForm.querySelector('input[name="state_code"]').disabled, true);
	assert.equal(h.billingForm.querySelector('input[name="state_code"]').value, 'CA');
	assert.equal(h.billingForm.children.find(item => item.type === 'submit').disabled, true);
	input.value = 'Corrected value';
	await h.billingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.filter(item => item.path === '/account/billing-update').length, 1);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	h.timers.get(timer)();
	const corrected = h.billingForm.submit({ preventDefault() {} });
	const request = h.requests[h.requests.length - 1];
	assert.deepEqual(JSON.parse(request.options.body), { changes: { name: 'Corrected value' } });
	request.resolve({ data: { enabled: true, profile: Object.assign(billingProfile(), { country: 'BG', state_code: 'CA', name: 'Corrected value' }) } });
	await corrected;
	assert.equal(h.requests.filter(item => item.path === '/account/billing-update').length, 2);
});

test('only a confirmed local billing cooldown allows an edited retry after the timer', async () => {
	for (const local of [true, false]) {
		const h = await billingHarness({ enabled: true, profile: billingProfile() });
		const input = h.billingForm.querySelector('input[name="name"]');
		input.value = 'Corrected name';
		const pending = h.billingForm.submit({ preventDefault() {} });
		const code = local ? 'botsubscription_checkout_rate_limited' : 'botsubscription_checkout_billing_update_unconfirmed';
		h.requests.at(-1).reject(Object.assign(new Error('Wait'), { code, status: 429, retryAfter: 10 }));
		await pending;
		assert.equal(input.disabled, !local);
		assert.equal(input.value, 'Corrected name');
		const save = h.billingForm.children.find(item => item.type === 'submit');
		assert.equal(save.disabled, true);
		vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
		Array.from(h.checkout.readControlTimers).forEach(timer => h.timers.get(timer)());
		assert.equal(save.disabled, !local);
	}
});

test('billing authentication errors and late saves cannot enable or repopulate the editor', async () => {
	const h = await billingHarness();
	h.billingForm.querySelector('input[name="name"]').value = 'Changed';
	const pending = h.billingForm.submit({ preventDefault() {} });
	h.requests[h.requests.length - 1].reject(Object.assign(new Error('Sign in again'), { code: 'botsubscription_checkout_authentication_required' }));
	await pending;
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.billingForm.children.find(item => item.type === 'submit').disabled, true);
	const other = await billingHarness();
	other.billingForm.querySelector('input[name="name"]').value = 'Changed';
	const stale = other.billingForm.submit({ preventDefault() {} });
	const old = other.billingForm;
	other.checkout.stopPolling();
	other.requests[other.requests.length - 1].resolve({ data: { enabled: true, profile: billingProfile() } });
	await stale;
	assert.equal(other.billingResult.children.includes(old), true);
});

test('only the first membership loads chats automatically and every other list opens on demand', async () => {
	const h = accountHarness();
	const other = '40000000-0000-4000-8000-000000000002';
	const pending = h.open('memberships');
	const items = [id, other].map(key => ({ membership_id: key, plan_id: key, plan_name: 'Pass', membership_start_date: '2026-01-01T00:00:00Z', membership_end_date: null }));
	h.requests[0].resolve({ data: { offset: 0, total: 2, limit: 10, items } });
	await pending;
	const [first, second] = h.accountResult.children[0].children.map(row => row.children.at(-2));
	assert.equal(first.textContent, 'Hide chats');
	assert.equal(first.hidden, false);
	assert.equal(second.textContent, 'Show chats');
	assert.equal(second.attributes['aria-expanded'], 'false');
	assert.deepEqual(h.requests.map(r => r.path), ['/account/memberships', '/account/targets']);
	assert.equal(JSON.parse(h.requests[1].options.body).plan_id, id);
	h.requests[1].resolve({ data: { plan_id: id, targets: [] } });
	await new Promise(setImmediate);
	await first.click();
	assert.equal(first.attributes['aria-expanded'], 'false');
	const opened = second.click();
	assert.equal(JSON.parse(h.requests[2].options.body).plan_id, other);
	h.requests[2].resolve({ data: { plan_id: other, targets: [] } });
	await opened;
	assert.equal(second.attributes['aria-expanded'], 'true');
	assert.equal(h.requests.length, 3);
});

test('one click opens a validated invitation in an isolated tab and closes it on denial', async () => {
	for (const allowed of [true, false]) {
		const h = await accessHarness();
		h.requests[1].resolve({ data: { plan_id: id, targets: [{ target_id: id, name: 'News', kind: 'channel' }] } });
		await new Promise(setImmediate);
		const tab = { opener: {}, document: { body: node(), createElement: node }, close() { this.closed = true; } };
		h.window.open = (url, target) => {
			assert.equal(url, 'about:blank');
			assert.equal(target, '_blank');
			return tab;
		};
		const target = h.accessResult.children[0];
		const join = target.children[1].click();
		assert.equal(tab.opener, null);
		assert.equal(tab.document.body.children.length, 0);
		const link = 'https://chat.example/invite';
		if (allowed) {
			h.requests[2].resolve({ data: { plan_id: id, target_id: id, already_joined: false, link, expires_at: null } });
		} else {
			h.requests[2].reject(new Error('Unavailable'));
		}
		await join;
		assert.equal(Boolean(tab.closed), !allowed);
		if (allowed) {
			const [anchor] = tab.document.body.children;
			assert.equal(anchor.href, link);
			assert.equal(anchor.clicked, true);
			assert.equal(anchor.rel, 'noopener noreferrer');
			assert.equal(anchor.referrerPolicy, 'no-referrer');
			assert.equal(target.children[2].children.length, 0);
		} else {
			assert.equal(tab.document.body.children.length, 0);
		}
		assert.equal(h.storage.size, 0);
		assert.equal(h.window.location.href, 'https://example.test/checkout');
	}
});

test('the first chat list opens automatically and a blocked popup gives one expiring fallback', async () => {
	const h = await accessHarness();
	const targetId = '40000000-0000-4000-8000-000000000002';
	assert.equal(h.requests.length, 2);
	assert.equal(h.accessButton.hidden, true);
	assert.equal(h.requests[1].path, '/account/targets');
	assert.deepEqual(JSON.parse(h.requests[1].options.body), { plan_id: id });
	h.requests[1].resolve({ data: { plan_id: id, targets: [{ target_id: targetId, name: '<Community>', kind: 'channel' }] } });
	await new Promise(setImmediate);
	const target = h.accessResult.children[0];
	assert.equal(target.children[0].children[0].textContent, '<Community>');
	assert.equal(target.children[0].children[1].textContent, 'Channel');
	assert.equal(h.requests.length, 2);
	h.window.open = () => null;
	const invitation = target.children[1].click();
	await target.children[1].click();
	assert.equal(h.requests.length, 3);
	assert.equal(h.requests[2].path, '/account/join');
	assert.deepEqual(JSON.parse(h.requests[2].options.body), { plan_id: id, target_id: targetId });
	h.requests[2].resolve({ data: { plan_id: id, target_id: targetId, already_joined: false, link: 'https://chat.example/invite/synthetic', expires_at: null } });
	await invitation;
	const result = target.children[2];
	assert.equal(target.children[1].hidden, true);
	assert.equal(result.children[0].clicked, true);
	assert.equal(result.children[0].target, '_blank');
	assert.equal(result.children[0].href, 'https://chat.example/invite/synthetic');
	assert.equal(result.children[0].rel, 'noopener noreferrer');
	assert.equal(result.children[0].referrerPolicy, 'no-referrer');
	assert.equal(h.window.location.href, 'https://example.test/checkout');
	assert.equal(h.storage.size, 0);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	h.timers.get(timer)();
	assert.equal(result.children.some(item => item.href), false);
	assert.equal(h.requests.length, 3);
	assert.equal(target.children[1].hidden, false);
	const renewed = target.children[1].click();
	h.requests[3].resolve({ data: { plan_id: id, target_id: targetId, already_joined: false, link: 'https://chat.example/renewed', expires_at: null } });
	await renewed;
	assert.equal(h.checkout.readControlTimers.size, 1);
	const refreshed = h.refresh.click();
	assert.equal(h.checkout.readControlTimers.size, 0);
	h.requests[4].resolve({ data: { items: [], total: 0, offset: 0, limit: 10 } });
	await refreshed;
	assert.equal(h.requests.length, 5);
});

test('membership invitations reject unsafe or mismatched replies and do not infer access from dates', async () => {
	for (const change of [
		{ plan_id: '40000000-0000-4000-8000-000000000002' },
		{ target_id: '40000000-0000-4000-8000-000000000002' },
		{ already_joined: 'true' },
		{ link: 'https://user:password@chat.example/invite' },
		{ link: 'http://chat.example/invite' },
		{ link: null },
		{ already_joined: true, link: null },
		{ expires_at: '2000-01-01T00:00:00Z' }
	]) {
		const h = await accessHarness();
		h.requests[1].resolve({ data: { plan_id: id, targets: [{ target_id: id, name: 'Community', kind: 'discord' }] } });
		await new Promise(setImmediate);
		const target = h.accessResult.children[0];
		let closed = false;
		h.window.open = () => ({ document: { body: node() }, close() { closed = true; } });
		const invitation = target.children[1].click();
		h.requests[2].resolve({ data: Object.assign({ plan_id: id, target_id: id, already_joined: false, link: 'https://chat.example/invite', expires_at: null }, change) });
		await invitation;
		assert.equal(closed, true);
		assert.equal(target.children[2].children.some(item => item.href), false);
		assert.equal(h.accountResult.children[0].children[0], h.membershipRow);
		assert.equal(h.storage.size, 0);
	}
});

test('membership targets support unnamed destinations and the server catalog bound', async () => {
	const h = await accessHarness();
	h.window.BotSubscriptionCheckoutConfig.messages.accessDestination = 'Chat destination';
	const targets = Array.from({ length: 101 }, (_, index) => ({ target_id: '40000000-0000-4000-8000-' + String(index + 1).padStart(12, '0'), name: index === 0 ? '' : '   ', kind: 'telegram' }));
	h.requests[1].resolve({ data: { plan_id: id, targets } });
	await new Promise(setImmediate);
	assert.equal(h.accessResult.children.length, 101);
	assert.equal(h.accessResult.children[0].children[0].children[0].textContent, 'Chat destination');
	assert.equal(h.accessResult.children[1].children[0].children[0].textContent, 'Chat destination');
	assert.match(h.accessResult.children[0].children[1].attributes['aria-label'], /Chat destination/);
});

test('membership access handles unavailable targets, Retry-After and stale cleanup without charging', async () => {
	const h = await accessHarness();
	h.requests[1].reject(Object.assign(new Error('Forbidden'), { status: 403, retryAfter: 30 }));
	await new Promise(setImmediate);
	assert.equal(h.accessButton.disabled, true);
	assert.equal(h.refresh.disabled, true);
	await h.accessButton.click();
	assert.equal(h.requests.length, 2);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	h.timers.get(timer)();
	const retry = h.accessButton.click();
	h.requests[2].resolve({ data: { plan_id: '40000000-0000-4000-8000-000000000002', targets: [] } });
	await retry;
	assert.equal(h.accessResult.children.some(item => item.children.length > 0), false);
	const empty = h.accessButton.click();
	h.requests[3].resolve({ data: { plan_id: id, targets: [] } });
	await empty;
	assert.equal(h.accessResult.children.length, 1);
	h.accessButton.click();
	const stale = h.accessButton.click();
	h.checkout.stopPolling();
	h.requests[4].resolve({ data: { plan_id: id, targets: [{ target_id: id, name: 'Late', kind: 'telegram' }] } });
	await stale;
	assert.equal(h.accessResult.children.some(item => item.children.length > 0), false);
	assert.equal(h.requests.some(request => request.path === '/balance/topup' || request.path === '/attempts'), false);
	assert.equal(h.checkout.readControlTimers.size, 0);
});

test('expired document and chat requests return to login and close the invitation tab', async () => {
	for (const kind of ['document', 'targets', 'invite']) {
		const h = kind === 'document' ? await documentHarness() : await accessHarness();
		const tab = { opener: {}, document: { body: node(), createElement: node }, close() { this.closed = true; } };
		h.window.open = () => tab;
		if (kind === 'document') { h.downloadButton.click(); }
		if (kind === 'invite') {
			h.requests[1].resolve({ data: { plan_id: id, targets: [{ target_id: id, name: 'News', kind: 'channel' }] } });
			await new Promise(setImmediate);
			h.accessResult.children[0].children[1].click();
		}
		h.requests.at(-1).reject(Object.assign(new Error('Expired'), { code: 'botsubscription_checkout_authentication_required' }));
		await new Promise(setImmediate);
		assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
		if (kind === 'invite') { assert.equal(tab.closed, true); }
	}
});

test('document download requests only a temporary URL and opens nothing automatically', async () => {
	const h = await documentHarness();
	assert.equal(h.requests.length, 1);
	const pending = h.downloadButton.click();
	await h.downloadButton.click();
	assert.equal(h.requests.length, 2);
	assert.equal(h.requests[1].path, '/account/document-download');
	assert.deepEqual(JSON.parse(h.requests[1].options.body), { document_id: id });
	const signed = 'https://documents.example/receipt.pdf?token=synthetic-signature';
	h.requests[1].resolve({ data: { document_id: id, download_url: signed } });
	await pending;
	const link = h.downloadResult.children[0];
	assert.equal(link.href, signed);
	assert.equal(link.rel, 'noopener noreferrer');
	assert.equal(link.referrerPolicy, 'no-referrer');
	assert.equal(link.children.length, 0);
	assert.equal(h.storage.size, 0);
	assert.equal(h.window.location.href, 'https://example.test/checkout');
	assert.equal(h.requests.length, 2);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	h.timers.get(timer)();
	assert.equal(h.downloadResult.children.some(item => item.href), false);
	assert.equal(h.requests.length, 2);
	const refresh = h.downloadButton.click();
	h.requests[2].resolve({ data: { document_id: id, download_url: null } });
	await refresh;
	assert.equal(h.downloadResult.children.some(item => item.href), false);
});

test('document links reject identity mismatch, unsafe destinations and unavailable URLs without discarding the list', async () => {
	for (const data of [
		{ document_id: '40000000-0000-4000-8000-000000000002', download_url: 'https://documents.example/file' },
		{ document_id: id, download_url: null },
		{ document_id: id, download_url: 'javascript:alert(1)' },
		{ document_id: id, download_url: 'https://user:password@documents.example/file' },
		{ document_id: id, download_url: 'https://documents.example:444/file' },
		{ document_id: id, download_url: 'https://documents.example/file\n' }
	]) {
		const h = await documentHarness();
		const pending = h.downloadButton.click();
		h.requests[1].resolve({ data });
		await pending;
		assert.equal(h.downloadResult.children.some(item => item.href), false);
		assert.equal(h.accountResult.children[0].children[0], h.documentRow);
		assert.equal(h.documentRow.children[0].textContent.startsWith('<receipt>.pdf'), true);
		assert.equal(h.storage.size, 0);
	}
});

test('document download retry delay applies across account controls and cleanup ignores late links', async () => {
	const h = await documentHarness();
	const failed = h.downloadButton.click();
	h.requests[1].reject(Object.assign(new Error('Rate limited'), { retryAfter: 30 }));
	await failed;
	assert.equal(h.downloadButton.disabled, true);
	assert.equal(h.refresh.disabled, true);
	await h.downloadButton.click();
	assert.equal(h.requests.length, 2);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	h.timers.get(timer)();
	const retry = h.downloadButton.click();
	h.checkout.stopPolling();
	h.requests[2].resolve({ data: { document_id: id, download_url: 'https://documents.example/file' } });
	await retry;
	assert.equal(h.downloadResult.children.some(item => item.href), false);
	assert.equal(h.checkout.readControlTimers.size, 0);
});

test('account history preserves leading-zero decimals and permits returning from a now-empty page', async () => {
	const h = accountHarness();
	const initial = h.open('history');
	const first = historyPage(0, 11, 10);
	first.data.items[0].amount = '00012.50';
	h.requests[0].resolve(first);
	await initial;
	assert.match(h.accountResult.children[0].children[0].children[2].textContent, /00012\.50 USD/);
	const next = h.pageButton('next').click();
	h.requests[1].resolve(historyPage(10, 0, 0));
	await next;
	assert.equal(h.pageButton('previous').disabled, false);
	assert.equal(h.pageButton('next').disabled, true);
	const previous = h.pageButton('previous').click();
	assert.deepEqual(JSON.parse(h.requests[2].options.body), { offset: 0 });
	h.requests[2].resolve(historyPage(0, 0, 0));
	await previous;
	assert.equal(h.pageButton('previous').disabled, true);
});

async function fundingHarness(provider = 'stripe', requirements = { email_required: false, settlement_currencies: null }, accounts, captureMethods = false) {
	const h = formHarness(accounts || [{ id, provider, label: 'Test payment option', supported_networks: provider === 'nowpayments' ? ['TRC20'] : [] }], false, 'balance', captureMethods);
	const panel = h.content.children.find(item => item.attributes['data-account-details']);
	const result = panel.children.find(item => item.attributes.role === 'status');
	const pending = h.ready;
	h.requests[h.requests.length - 1].resolve({ data: { balance: '0', currency: 'USD' } });
	await pending;
	result.children.find(item => item.attributes['data-balance-funding']).click();
	h.fundingForm = result.children.find(item => item.attributes['data-balance-form']);
	h.fundingForm.reportValidity = () => true;
	h.requests[h.requests.length - 1].resolve({ data: requirements });
	await new Promise(setImmediate);
	h.fundingInput = name => h.fundingForm.querySelector('input[name="balance_' + name + '"]');
	h.fundingSelect = name => name === 'merchant_account_id' ? section(h.fundingForm, 'merchants') : h.fundingForm.querySelector('select[name="balance_' + name + '"]');
	return h;
}

test('an unfinished top-up is independent of membership checkout and a cancel return offers both destinations', () => {
	const h = harness('https://example.test/checkout', [['botsubscription_checkout_active_attempt', id]]);
	h.checkout.bootstrapData = { active_topup_attempt_id: id, active_plan_attempt_id: null, active_attempt_id: id };
	assert.equal(h.checkout.recoveryAttemptId(), null);
	h.checkout.bootstrapData.active_plan_attempt_id = '20202020-2020-4020-8020-202020202020';
	assert.equal(h.checkout.recoveryAttemptId(), null);
	const back = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=cancelled');
	back.checkout.bootstrapData = { authentication: { authenticated: true }, polling_timeout_seconds: 600 };
	back.checkout.attempt = { attempt_id: id, request_type: 'balance', status: 'action_required', can_restart_topup: true, poll_after: 5, action: { type: 'redirect', provider: 'paypal', url: 'https://payments.example/order' } };
	back.checkout.renderAttempt();
	const panel = section(back.content, 'payment-actions');
	assert.deepEqual(panel.children.filter(c => c.href).map(c => c.href), ['https://example.test/checkout?bs_page=balance']);
	assert.equal(back.back.href, 'https://example.test/checkout');
	assert.ok(section(back.content, 'sidebar'));
	back.checkout.stopPolling();
});

test('completed top-up recovery refreshes the amount and badge or leaves only confirmation and retry', async () => {
	for (const failed of [false, true]) {
		const h = formHarness([{ id, provider: 'paypal' }], false, 'balance', true);
		h.window.BotSubscriptionCheckoutConfig.messages.balanceCompleted = 'Funds added';
		h.checkout.bootstrapData.active_topup_attempt_id = id;
		const key = '40000000-0000-4000-8000-000000000003';
		h.storage.set('botsubscription_checkout_topup_idempotency', key);
		h.storage.set('botsubscription_checkout_topup_recovery', id + '|' + key);
		h.requests[0].resolve({ data: { balance: '0', currency: 'USD' } });
		await new Promise(setImmediate);
		h.requests[1].resolve({ data: { attempt_id: id, request_type: 'balance', status: 'completed', poll_after: null } });
		await new Promise(setImmediate);
		assert.deepEqual(h.requests.map(r => r.path), ['/account/balance', '/attempts/' + id, '/account/balance']);
		if (failed) { h.requests[2].reject(new Error('Unavailable')); }
		else { h.requests[2].resolve({ data: { balance: '25', currency: 'USD' } }); }
		await h.ready;
		const result = section(section(h.content, 'account'), 'account-result');
		assert.ok(result.children.some(c => c.textContent === 'Funds added'));
		assert.equal(h.checkout.balanceBadge.textContent, failed ? '' : '25 USD');
		assert.equal(result.querySelector('strong')?.textContent, failed ? undefined : '25 USD');
		assert.equal(h.checkout.bootstrapData.active_topup_attempt_id, null);
		assert.equal(h.storage.has('botsubscription_checkout_topup_idempotency'), false);
		assert.equal(h.storage.has('botsubscription_checkout_topup_recovery'), false);
	}
});

test('top-up review keeps the previous order accessible and requires an explicit new hosted submission', async () => {
	for (const scenario of ['normal', 'stale', 'prior-key', 'different-key']) {
		const stale = scenario === 'stale';
		const h = formHarness([{ id, provider: 'paypal' }], false, 'balance', true);
		h.checkout.bootstrapData.active_topup_attempt_id = id;
		h.requests[0].resolve({ data: { balance: '0', currency: 'USD' } });
		await new Promise(setImmediate);
		assert.equal(h.requests[1].path, '/attempts/' + id);
		h.requests[1].resolve({ data: { attempt_id: id, request_type: 'balance', status: 'action_required', can_restart_topup: true, stale, poll_after: 5, action: { type: 'redirect', provider: 'paypal', url: 'https://payments.example/order' } } });
		await h.ready;
		const result = section(section(h.content, 'account'), 'account-result');
		const prior = result.children.find(c => c.attributes['data-prior-topup']);
		const open = result.children.find(c => c.attributes['data-balance-funding']);
		assert.ok(prior);
		assert.equal(!!open, !stale);
		if (stale) { continue; }
		open.click();
		assert.ok(prior.hidden);
		assert.deepEqual(h.requests.map(r => r.path), ['/account/balance', '/attempts/' + id, '/requirements']);
		h.requests[2].resolve({ data: { email_required: false, settlement_currencies: null } });
		await new Promise(setImmediate);
		const form = result.children.find(c => c.attributes['data-balance-form']);
		form.reportValidity = () => true;
		form.querySelector('input[name="balance_amount"]').value = '5';
		const key = 'botsubscription_checkout_topup_idempotency';
		const originalKey = '40000000-0000-4000-8000-000000000003';
		if (scenario.endsWith('-key')) { h.storage.set(key, originalKey); }
		const submitted = form.submit({ preventDefault() {} });
		const body = JSON.parse(h.requests[3].options.body);
		assert.equal(body.replace_attempt_id, id);
		assert.equal(body.payment_method_id, undefined);
		assert.ok(body.idempotency_key);
		if (scenario.endsWith('-key')) {
			const attemptId = scenario === 'prior-key' ? id : '40000000-0000-4000-8000-000000000004';
			assert.equal(body.idempotency_key, originalKey);
			h.requests[3].reject(Object.assign(new Error('Conflict'), { status: 409, code: 'botsubscription_checkout_idempotency_conflict', attemptId }));
			await new Promise(setImmediate);
			if (scenario === 'different-key') {
				assert.equal(h.requests[4].path, '/attempts/' + attemptId);
				h.requests[4].resolve({ data: { attempt_id: attemptId, request_type: 'balance', status: 'pending', poll_after: 5 } });
				await submitted;
				assert.equal(h.storage.get(key), originalKey);
				h.checkout.stopPolling();
				continue;
			}
			await submitted;
			assert.equal(h.requests.length, 4);
			assert.equal(h.storage.has(key), false);
			const replacement = form.submit({ preventDefault() {} });
			await form.submit({ preventDefault() {} });
			assert.equal(h.requests.length, 5);
			const next = JSON.parse(h.requests[4].options.body);
			assert.notEqual(next.idempotency_key, originalKey);
			assert.equal(next.replace_attempt_id, id);
			h.requests[4].reject(new Error('Timeout'));
			await replacement;
			assert.equal(h.storage.get(key), next.idempotency_key);
			vm.runInContext('Date.now = () => 9999999999999', h.context);
			const retry = form.submit({ preventDefault() {} });
			assert.equal(h.requests[5].options.body, h.requests[4].options.body);
			h.requests[5].resolve({ data: { attempt_id: '40000000-0000-4000-8000-000000000005', request_type: 'balance', status: 'completed', poll_after: null } });
			await retry;
			assert.equal(h.storage.has(key), false);
			continue;
		}
		h.requests[3].resolve({ data: { attempt_id: id, request_type: 'balance', status: 'completed', poll_after: null } });
		await submitted;
		assert.equal(h.checkout.state, machine.STATES.COMPLETED);
	}
});

test('the local API labels live payment options without changing the catalog', () => {
	const accounts = [
		{ id: 'live', provider: 'stripe', label: 'Card', environment: 'production' },
		{ id: 'test', provider: 'paystack', label: 'Paystack', environment: 'sandbox' }
	];
	const h = formHarness(accounts);
	assert.equal(h.form.querySelector('input[name="merchant_account_id"]:checked').value, 'live');
	h.window.BotSubscriptionCheckoutConfig.localApi = true;
	h.checkout.renderReady();
	const form = h.content.children.find(child => child.tag === 'form');
	assert.equal(form.querySelector('input[name="merchant_account_id"]:checked').value, 'live');
	assert.deepEqual(merchantRows(form).map(row => row.children[0].children[0].textContent), ['Live payments', 'Sandbox']);
	assert.equal(accounts[0].id, 'live');
});

test('checkout and funding label sandbox options and allow full network settlement codes', async () => {
	const accounts = [
		{ id, provider: 'nowpayments', label: 'Crypto', environment: 'sandbox' },
		{ id: 'card', provider: 'stripe', label: 'Card', environment: 'production' }
	];
	const requirements = { email_required: false, settlement_currencies: ['USDTARBITRUM'] };
	const h = await fundingHarness('nowpayments', requirements, accounts);
	const shop = formHarness(accounts);
	shop.requests[0].resolve({ data: requirements });
	await new Promise(setImmediate);
	assert.deepEqual(merchantRows(shop.form).map(row => row.children[0].textContent), ['Crypto', 'Card']);
	assert.equal(merchantRows(shop.form)[0].children[0].children[0].textContent, 'Sandbox');
	assert.equal(shop.form.querySelector('input[name="merchant_account_id"]:checked').value, id);
	const funding = h.fundingSelect('merchant_account_id').children[1].children;
	assert.deepEqual(funding.map(row => row.children[0].textContent), ['Crypto', 'Card']);
	assert.equal(funding[0].children[0].children[0].textContent, 'Sandbox');
	assert.equal(funding[0].children[1].checked, true);
	assert.equal(shop.form.querySelector('select[name="pay_currency"]').value, 'USDTARBITRUM');
	assert.equal(h.fundingSelect('pay_currency').value, 'USDTARBITRUM');
});

test('a short currency list labels the group without making the caption select its first option', () => {
	const h = formHarness();
	const select = h.context.document.createElement('select');
	const wrapper = h.context.document.createElement('div');
	wrapper.firstElementChild = node('label');
	Object.assign(select, { parentNode: wrapper, id: 'currency', name: 'pay_currency' });
	h.context.Event = class {};
	select.dispatchEvent = () => {};
	h.checkout.replaceOptions(select, ['USD', 'EUR'].map(value => ({ value, label: value })));
	const list = select.picker.children.at(-1);
	list.children[1].click();
	assert.equal(wrapper.firstElementChild.htmlFor, '');
	assert.equal(list.attributes['aria-labelledby'], wrapper.firstElementChild.id);
	assert.equal(select.value, 'EUR');
	assert.equal(list.children[0].textContent, 'USD');
});

test('a currency search resets the choice and keeps a single keyboard stop in matching results', () => {
	const h = formHarness();
	const select = h.context.document.createElement('input');
	const wrapper = h.context.document.createElement('div');
	wrapper.firstElementChild = node('label');
	Object.assign(select, { parentNode: wrapper, name: 'pay_currency', value: '' });
	h.context.Event = class { constructor(type) { this.type = type; } };
	select.dispatchEvent = event => assert.equal(event.type, 'change');
	const codes = ['ADA', 'BTC', 'ETH', 'LTC', 'SOL', 'TRX', 'USDT', 'USDTBSC', 'USDTTRC20'];
	h.checkout.replaceOptions(select, codes.map(value => ({ value, label: value })));
	const picker = select.picker;
	const search = picker.querySelector('input');
	search.setCustomValidity = () => {};
	search.value = 'usdt';
	search.input();
	const buttons = picker.children.at(-1).children.filter(b => !b.hidden);
	assert.deepEqual(buttons.map(b => b.textContent), codes.slice(-3));
	assert.deepEqual(buttons.map(b => b.tabIndex), [0, -1, -1]);
	buttons[0].keydown({ key: 'ArrowLeft', preventDefault() {} });
	assert.equal(select.value, 'USDTTRC20');
	assert.equal(buttons[2].attributes['aria-checked'], 'true');
	search.value = 'xyz';
	search.input();
	assert.equal(select.value, '');
	assert.equal(picker.querySelector('p').hidden, false);
	select.disabled = true;
	buttons[1].click();
	assert.equal(select.value, '');
});

test('a rejected return address unlocks funding without retrying a failed attempt', async () => {
	const h = await fundingHarness();
	h.fundingInput('amount').value = '10';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	h.requests.at(-1).reject(Object.assign(new Error('Return address rejected'), { code: 'botsubscription_checkout_payment_return_url_not_allowed', status: 422 }));
	await pending;
	assert.equal(h.storage.has('botsubscription_checkout_topup_idempotency'), false);
	assert.equal(h.fundingInput('amount').disabled, false);
	assert.equal(section(h.status, 'issue').children[1].textContent, 'Return address rejected');
});

test('only a confirmed gateway rejection releases the funding request for a different payment option', async () => {
	for (const confirmed of [false, true]) {
		const h = await fundingHarness();
		h.fundingInput('amount').value = '10';
		const pending = h.fundingForm.submit({ preventDefault() {} });
		const code = confirmed ? 'botsubscription_checkout_payment_gateway_unavailable' : 'botsubscription_checkout_bad_request';
		h.requests.at(-1).reject(Object.assign(new Error('Unavailable'), { code, status: 400 }));
		await pending;
		assert.equal(h.storage.has('botsubscription_checkout_topup_idempotency'), !confirmed);
		assert.equal(h.fundingSelect('merchant_account_id').disabled, !confirmed);
	}
});

test('a top-up blocked before submission is not described as uncertain', async () => {
	for (const [rejectedBeforeSubmission, earlierKey, message] of [[true, false, 'Busy. Try again in 2 min'], [false, false, 'Uncertain'], [true, true, 'Uncertain']]) {
		const h = await fundingHarness();
		h.window.BotSubscriptionCheckoutConfig.messages.fundingUncertain = 'Uncertain';
		if (earlierKey) { h.storage.set('botsubscription_checkout_topup_idempotency', id); }
		h.fundingInput('amount').value = '10';
		const pending = h.fundingForm.submit({ preventDefault() {} });
		h.requests.at(-1).reject(Object.assign(new Error('Busy.'), { code: 'botsubscription_checkout_rate_limited', status: 429, retryAfter: 90, rejectedBeforeSubmission }));
		await pending;
		assert.equal(section(h.status, 'issue').children[1].textContent, message);
	}
});

test('project funding defaults to saving and honors an unchecked box with a separate idempotency key', async () => {
	const h = await fundingHarness();
	const consent = h.fundingInput('save_method');
	assert.equal(consent.checked, true);
	assert.equal(h.fundingForm.querySelector('button[type="submit"]').textContent, 'Add funds and save method');
	consent.checked = false;
	consent.change();
	assert.equal(h.fundingForm.querySelector('button[type="submit"]').textContent, 'Add funds');
	h.storage.set('botsubscription_checkout_idempotency', 'existing-plan-key');
	h.fundingInput('amount').value = '12.123456789012345678';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	await h.fundingForm.submit({ preventDefault() {} });
	const requests = h.requests.filter(request => request.path === '/balance/topup');
	assert.equal(requests.length, 1);
	const body = JSON.parse(requests[0].options.body);
	assert.equal(body.amount, '12.123456789012345678');
	assert.equal(body.save_payment_method, false);
	assert.equal(body.merchant_account_id, id);
	assert.deepEqual(Object.keys(body).sort(), ['amount', 'idempotency_key', 'merchant_account_id', 'save_payment_method']);
	assert.equal(h.storage.get('botsubscription_checkout_idempotency'), 'existing-plan-key');
	requests[0].resolve({ data: { attempt_id: id, status: 'pending', request_type: 'balance', poll_after: 5, action: { type: 'none' } } });
	await pending;
	assert.equal(h.checkout.attempt.request_type, 'balance');
	assert.equal(h.storage.has('botsubscription_checkout_topup_idempotency'), false);
	h.checkout.stopPolling();
});

test('a blocked funding control does not freeze an unsubmitted amount or persist its key', async () => {
	const h = formHarness([{ id, provider: 'stripe', label: 'Test payment option', supported_networks: [] }]);
	const parent = node();
	let allowed = false;
	h.checkout.renderBalanceFunding(parent, 'USD', { begin: () => allowed, defer() {}, end() {} });
	parent.children[0].click();
	const form = parent.children.find(item => item.attributes['data-balance-form']);
	form.reportValidity = () => true;
	h.requests[h.requests.length - 1].resolve({ data: { email_required: false, settlement_currencies: null } });
	await new Promise(setImmediate);
	const amount = form.querySelector('input[name="balance_amount"]');
	amount.value = '10';
	await form.submit({ preventDefault() {} });
	assert.equal(h.requests.some(request => request.path === '/balance/topup'), false);
	assert.equal(amount.disabled, false);
	assert.equal(h.storage.has('botsubscription_checkout_topup_idempotency'), false);
	amount.value = '25';
	allowed = true;
	const pending = form.submit({ preventDefault() {} });
	const request = h.requests[h.requests.length - 1];
	assert.equal(request.path, '/balance/topup');
	assert.equal(JSON.parse(request.options.body).amount, '25');
	request.resolve({ data: { attempt_id: id, status: 'pending', request_type: 'balance', poll_after: 5, action: { type: 'none' } } });
	await pending;
	h.checkout.stopPolling();
});

test('funding without payment options displays availability without resetting the completed attempt', () => {
	const h = harness();
	h.window.BotSubscriptionCheckoutConfig.messages.noPaymentOptions = 'No payment options are available';
	h.checkout.bootstrapData = { merchant_accounts: [] };
	h.checkout.state = machine.STATES.COMPLETED;
	const attempt = { attempt_id: id, status: 'completed', request_type: 'balance', poll_after: null };
	h.checkout.attempt = attempt;
	const parent = node();
	h.checkout.renderBalanceFunding(parent, 'USD', { begin() { throw new Error('Unexpected funding control'); } });
	assert.equal(parent.children.length, 1);
	assert.equal(parent.children[0].textContent, 'No payment options are available');
	assert.equal(parent.children.some(item => item.attributes['data-balance-funding']), false);
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
	assert.equal(h.checkout.attempt, attempt);
	assert.equal(h.storage.size, 0);
});

test('funding sends only enabled crypto settlement fields and affirmative save consent', async () => {
	const h = await fundingHarness('nowpayments', { email_required: false, settlement_currencies: ['USDT'] });
	h.fundingInput('amount').value = '10';
	h.fundingSelect('pay_network').value = 'TRC20';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	const request = h.requests[h.requests.length - 1];
	const body = JSON.parse(request.options.body);
	assert.equal(body.pay_currency, 'USDT');
	assert.equal(body.pay_network, 'TRC20');
	assert.equal(body.save_payment_method, true);
	assert.equal(body.email, undefined);
	assert.equal(body.payment_type, undefined);
	request.resolve({ data: { attempt_id: id, status: 'pending', request_type: 'balance', poll_after: 5, action: { type: 'none' } } });
	await pending;
	h.checkout.stopPolling();
});

test('funding saved methods load automatically and exclude cross-merchant or unusable methods', async () => {
	const h = await fundingHarness();
	const methodId = '40000000-0000-4000-8000-000000000002';
	assert.equal(h.autoLists, 1);
	const load = h.fundingForm.children.find(item => item.attributes['data-funding-methods']);
	const pending = load.click();
	h.fundingInput('amount').value = '10';
	await h.fundingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.some(request => request.path === '/balance/topup'), false);
	const request = h.requests[h.requests.length - 1];
	assert.equal(request.path, '/payment-methods');
	assert.deepEqual(JSON.parse(request.options.body), { operation: 'list' });
	request.resolve({ data: { methods: [
		{ id: methodId, merchant_account_id: id, label: 'Visa 4242', usable: true },
		{ id: '40000000-0000-4000-8000-000000000003', merchant_account_id: methodId, label: 'Other merchant', usable: true },
		{ id: '40000000-0000-4000-8000-000000000004', merchant_account_id: id, label: 'Unavailable', usable: false }
	] } });
	await pending;
	const choice = h.fundingSelect('payment_method_id');
	assert.equal(choice.children.length, 2);
	assert.equal(choice.value, '');
	choice.value = methodId;
	await choice.change();
	assert.equal(h.fundingInput('save_method').disabled, true);
	assert.equal(h.fundingSelect('pay_currency').disabled, true);
	const submitted = h.fundingForm.submit({ preventDefault() {} });
	const payment = h.requests[h.requests.length - 1];
	const body = JSON.parse(payment.options.body);
	assert.equal(body.payment_method_id, methodId);
	assert.equal(body.merchant_account_id, id);
	assert.equal(body.save_payment_method, false);
	assert.equal(body.pay_currency, undefined);
	payment.resolve({ data: { attempt_id: id, status: 'pending', request_type: 'balance', poll_after: 5, action: { type: 'none' } } });
	await submitted;
	h.checkout.stopPolling();
});

test('switching providers during a funding read loads the last selection without a manual retry', async () => {
	const h = await fundingHarness('stripe', undefined, [
		{ id, provider: 'stripe' }, { id: 'card', provider: 'paypal' }, { id: 'coin', provider: 'nowpayments' }
	]);
	const field = h.fundingSelect('merchant_account_id');
	const choose = value => {
		field.children[1].children.forEach(row => { row.children[1].checked = row.children[1].value === value; });
		field.change();
	};
	choose('card');
	const earlier = h.requests.at(-1);
	choose(id);
	choose('coin');
	assert.equal(h.requests.at(-1), earlier);
	earlier.resolve({ data: { email_required: false, settlement_currencies: ['USD'] } });
	await new Promise(setImmediate);
	const latest = h.requests.at(-1);
	assert.equal(JSON.parse(latest.options.body).merchant_account_id, 'coin');
	assert.equal(h.fundingForm.querySelector('button[type="submit"]').disabled, true);
	latest.resolve({ data: { email_required: false, settlement_currencies: ['BTC'] } });
	await new Promise(setImmediate);
	assert.equal(h.fundingSelect('pay_currency').value, 'BTC');
	assert.equal(h.fundingForm.querySelector('button[type="submit"]').disabled, false);
});

test('a withdrawn network cannot remain selected after local rejection', async () => {
	for (const remaining of [[], ['SOL']]) {
		const requirements = { email_required: false, settlement_currencies: null };
		const h = await fundingHarness('nowpayments', requirements, [{ id, provider: 'nowpayments', supported_networks: ['TRC20', ...remaining] }]);
		h.fundingInput('amount').value = '25';
		h.fundingSelect('pay_network').value = 'TRC20';
		const submitted = h.fundingForm.submit({ preventDefault() {} });
		h.requests.at(-1).reject(Object.assign(new Error('Unavailable'), {
			status: 422, code: 'botsubscription_checkout_network_not_supported', optionsRejectedBeforeSubmission: true
		}));
		await submitted;
		h.requests.at(-1).resolve({ data: requirements });
		await new Promise(setImmediate);
		assert.deepEqual(h.fundingSelect('pay_network').children.map(item => item.value), ['', ...remaining]);
		assert.equal(h.fundingForm.querySelector('button[type="submit"]').disabled, !remaining.length);
	}
});

test('a stale quote displays the local message and keeps the original top-up key', async () => {
	const h = await fundingHarness();
	const amount = h.fundingInput('amount');
	assert.notEqual(amount.inputMode, 'decimal');
	for (const invalid of ['1,234', '1,50']) {
		amount.value = invalid;
		await h.fundingForm.submit({ preventDefault() {} });
		assert.notEqual(h.requests.at(-1).path, '/balance/topup');
	}
	amount.value = '1.50';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	const key = JSON.parse(h.requests.at(-1).options.body).idempotency_key;
	h.requests.at(-1).reject(Object.assign(new Error('Check the new amount'), { status: 409, code: 'botsubscription_checkout_quote_stale' }));
	await pending;
	assert.equal(h.status.children[0].children[1].textContent, 'Check the new amount');
	assert.equal(h.storage.get('botsubscription_checkout_topup_idempotency'), key);
});

test('only a confirmed local rejection of a fresh funding option allows reloading requirements', async () => {
	for (const scenario of ['local', 'restored', 'upstream']) {
		const h = await fundingHarness();
		const key = 'botsubscription_checkout_topup_idempotency';
		if (scenario === 'restored') { h.storage.set(key, id); }
		h.fundingInput('amount').value = '20';
		const submitted = h.fundingForm.submit({ preventDefault() {} });
		h.requests.at(-1).reject(Object.assign(new Error('Choose a currency'), {
			code: 'botsubscription_checkout_currency_not_supported', status: 422, optionsRejectedBeforeSubmission: scenario !== 'upstream'
		}));
		await submitted;
		assert.equal(h.storage.has(key), scenario !== 'local');
		assert.equal(h.fundingInput('amount').disabled, scenario !== 'local');
		assert.equal(h.requests.at(-1).path, scenario === 'local' ? '/requirements' : '/balance/topup');
	}
});

test('only a fresh top-up rejected locally can release a saved payment method', async () => {
	for (const scenario of ['local', 'upstream', 'restored', 'retry']) {
		const h = await fundingHarness();
		const key = 'botsubscription_checkout_topup_idempotency';
		const methodId = '40000000-0000-4000-8000-000000000002';
		const listed = h.fundingForm.children.find(item => item.attributes['data-funding-methods']).click();
		h.requests.at(-1).resolve({ data: { methods: [{ id: methodId, merchant_account_id: id, label: 'Card', usable: true }] } });
		await listed;
		const choice = h.fundingSelect('payment_method_id');
		choice.value = methodId;
		await choice.change();
		h.fundingInput('amount').value = '20';
		if (scenario === 'restored') { h.storage.set(key, id); }
		if (scenario === 'retry') {
			const first = h.fundingForm.submit({ preventDefault() {} });
			h.requests.at(-1).reject(new Error('Timed out'));
			await first;
			vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
		}
		const submitted = h.fundingForm.submit({ preventDefault() {} });
		h.requests.at(-1).reject(Object.assign(new Error('Choose another method'), {
			code: 'botsubscription_checkout_payment_method_invalid', status: 422, methodRejectedBeforeSubmission: scenario !== 'upstream'
		}));
		await submitted;
		assert.equal(choice.disabled, scenario !== 'local');
		assert.equal(h.storage.has(key), scenario !== 'local');
		if (scenario === 'retry' || scenario === 'restored') {
			assert.equal(section(h.status, 'issue').children[1].textContent, 'Check Balance before paying again.');
		}
		if (scenario === 'local') {
			assert.equal(choice.value, '');
			assert.equal(h.requests.at(-1).path, '/requirements');
			assert.equal(h.requests.filter(request => request.path === '/balance/topup').length, 1);
		}
	}
});

test('funding saved selection invalidates late hosted requirements and remains frozen across uncertain retries', async () => {
	const h = await fundingHarness();
	const methodId = '40000000-0000-4000-8000-000000000002';
	const listed = h.fundingForm.children.find(item => item.attributes['data-funding-methods']).click();
	h.requests[h.requests.length - 1].resolve({ data: { methods: [{ id: methodId, merchant_account_id: id, label: 'Visa 4242', usable: true }] } });
	await listed;
	const choice = h.fundingSelect('payment_method_id');
	const hosted = choice.change();
	const stale = h.requests[h.requests.length - 1];
	choice.value = methodId;
	await choice.change();
	stale.resolve({ data: { email_required: true, settlement_currencies: ['USDT'] } });
	await hosted;
	assert.equal(h.fundingSelect('pay_currency').disabled, true);
	assert.equal(h.fundingInput('save_method').disabled, true);
	h.fundingInput('amount').value = '20';
	const first = h.fundingForm.submit({ preventDefault() {} });
	const original = h.requests[h.requests.length - 1];
	original.reject(new Error('Timed out'));
	await first;
	assert.equal(choice.disabled, true);
	assert.equal(h.fundingSelect('merchant_account_id').disabled, true);
	choice.value = '';
	await choice.change();
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	const retry = h.fundingForm.submit({ preventDefault() {} });
	const repeated = h.requests[h.requests.length - 1];
	assert.equal(repeated.options.body, original.options.body);
	assert.equal(JSON.parse(repeated.options.body).payment_method_id, methodId);
	repeated.resolve({ data: { attempt_id: id, status: 'pending', request_type: 'balance', poll_after: 5, action: { type: 'none' } } });
	await retry;
	h.checkout.stopPolling();
});

test('funding merchant changes reset saved selection and malformed refresh cannot silently charge hosted checkout', async () => {
	const other = '40000000-0000-4000-8000-000000000002';
	const methodId = '40000000-0000-4000-8000-000000000003';
	const h = await fundingHarness('stripe', { email_required: false, settlement_currencies: null }, [
		{ id, provider: 'stripe', label: 'First', supported_networks: [] },
		{ id: other, provider: 'stripe', label: 'Second', supported_networks: [] }
	]);
	const button = h.fundingForm.children.find(item => item.attributes['data-funding-methods']);
	const listed = button.click();
	h.requests[h.requests.length - 1].resolve({ data: { methods: [{ id: methodId, merchant_account_id: id, label: 'Visa', usable: true }] } });
	await listed;
	const choice = h.fundingSelect('payment_method_id');
	choice.value = methodId;
	await choice.change();
	h.fundingSelect('merchant_account_id').children[1].children.forEach(row => { row.children[1].checked = row.children[1].value === other; });
	h.fundingSelect('merchant_account_id').change();
	assert.equal(choice.value, '');
	assert.equal(choice.children.length, 1);
	h.requests[h.requests.length - 1].resolve({ data: { email_required: false, settlement_currencies: null } });
	await new Promise(setImmediate);
	const malformed = button.click();
	h.requests[h.requests.length - 1].resolve({ data: { methods: [{ id: methodId, merchant_account_id: other, label: 'Bad usable flag', usable: 'yes' }] } });
	await malformed;
	h.fundingInput('amount').value = '10';
	await h.fundingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.some(request => request.path === '/balance/topup'), false);
	assert.equal(choice.value, '');
});

test('missing secure randomness prevents funding and plan payment creation without throwing', async () => {
	const h = await fundingHarness();
	h.window.crypto = undefined;
	h.fundingInput('amount').value = '10';
	await h.fundingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.some(request => request.path === '/balance/topup'), false);
	assert.equal(h.fundingInput('amount').disabled, false);
	assert.equal(h.storage.has('botsubscription_checkout_topup_idempotency'), false);
	const shop = formHarness();
	shop.window.crypto = undefined;
	shop.form.requirementsReady = true;
	shop.form.reportValidity = () => true;
	await shop.checkout.submit({ currentTarget: shop.form, preventDefault() {} });
	assert.equal(shop.requests.some(request => request.path === '/attempts'), false);
	assert.equal(shop.checkout.state, machine.STATES.FAILED);
});

test('uncertain funding freezes its values and retries the same request with the same key', async () => {
	const h = await fundingHarness();
	h.fundingInput('amount').value = '15';
	const failed = h.fundingForm.submit({ preventDefault() {} });
	const original = h.requests[h.requests.length - 1];
	original.reject(new Error('Timed out'));
	await failed;
	const submit = h.fundingForm.querySelector('button[type="submit"]');
	assert.equal(submit.disabled, true);
	assert.ok(h.fundingForm.children.some(child => child.textContent === 'Please wait before retrying.'));
	assert.equal(h.fundingInput('amount').disabled, true);
	assert.equal(h.fundingSelect('merchant_account_id').disabled, true);
	const count = h.requests.length;
	await h.fundingForm.submit({ preventDefault() {} });
	assert.equal(h.requests.length, count);
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	for (const timer of Array.from(h.checkout.readControlTimers)) {
		const callback = h.timers.get(timer);
		h.timers.delete(timer);
		callback();
	}
	assert.equal(submit.disabled, false);
	assert.equal(h.fundingForm.children.some(child => child.textContent === 'Please wait before retrying.'), false);
	const retry = h.fundingForm.submit({ preventDefault() {} });
	const repeated = h.requests[h.requests.length - 1];
	assert.equal(repeated.options.body, original.options.body);
	repeated.resolve({ data: { attempt_id: id, status: 'completed', request_type: 'balance', poll_after: null, action: { type: 'none' } } });
	await retry;
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
	assert.equal(section(h.content, 'payment-actions').children[0].href, 'https://example.test/checkout?bs_page=balance');
	assert.equal(h.back.href, 'https://example.test/checkout');
	assert.ok(section(section(section(h.content, 'sidebar'), 'menu'), 'authentication'));
	assert.equal(h.requests.filter(request => request.path === '/entitlement').length, 0);
	assert.equal(h.requests.filter(request => request.path === '/account/balance').length, 1);
	assert.equal(h.timers.size, 0);
});

test('funding rejects invalid bounds before creating a payment and retains the key for correctable server input', async () => {
	const h = await fundingHarness();
	for (const amount of ['0', '-1', '10000.000000000000000001', '10001', '1e3', '10,00']) {
		h.fundingInput('amount').value = amount;
		await h.fundingForm.submit({ preventDefault() {} });
	}
	assert.equal(h.requests.some(request => request.path === '/balance/topup'), false);
	h.fundingInput('amount').value = '00010.50';
	const failed = h.fundingForm.submit({ preventDefault() {} });
	const first = h.requests[h.requests.length - 1];
	first.reject(Object.assign(new Error('Invalid amount'), { code: 'botsubscription_checkout_invalid_topup_amount' }));
	await failed;
	assert.equal(h.fundingInput('amount').disabled, false);
	h.fundingInput('amount').value = '11';
	const corrected = h.fundingForm.submit({ preventDefault() {} });
	const second = h.requests[h.requests.length - 1];
	assert.equal(JSON.parse(first.options.body).idempotency_key, JSON.parse(second.options.body).idempotency_key);
	second.resolve({ data: { attempt_id: id, status: 'pending', request_type: 'balance', poll_after: 5, action: { type: 'none' } } });
	await corrected;
	h.checkout.stopPolling();
});

test('a top-up conflict releases only its matching key after confirmed terminal recovery', async () => {
	for (const scenario of ['completed', 'pending', 'replaced', 'stale', 'plan']) {
		const h = await fundingHarness();
		const key = 'botsubscription_checkout_topup_idempotency';
		const stored = '40000000-0000-4000-8000-000000000003';
		h.storage.set(key, stored);
		h.fundingInput('amount').value = '21';
		const pending = h.fundingForm.submit({ preventDefault() {} });
		h.requests.at(-1).reject(Object.assign(new Error('Conflict'), {
			code: scenario === 'pending' ? 'botsubscription_checkout_replay_unverifiable' : 'botsubscription_checkout_idempotency_conflict',
			status: 409, attemptId: id
		}));
		await new Promise(setImmediate);
		assert.equal(h.requests.at(-1).path, '/attempts/' + id);
		if (scenario === 'replaced') { h.storage.set(key, id); }
		const completed = { attempt_id: id, request_type: 'balance', status: 'completed', poll_after: null, action: { type: 'none' } };
		const view = { ...completed, stale: scenario === 'stale' };
		if (scenario === 'pending') { view.status = 'pending'; view.poll_after = 5; }
		if (scenario === 'plan') { view.request_type = 'plan'; }
		h.requests.at(-1).resolve({ data: view });
		await pending;
		assert.equal(h.storage.get(key), scenario === 'completed' ? undefined : scenario === 'replaced' ? id : stored);
		if (scenario === 'pending') {
			const association = 'botsubscription_checkout_topup_recovery';
			assert.equal(h.storage.get(association), id + '|' + stored);
			for (const mode of ['return', 'stale', 'changed', 'malformed', 'logout']) {
				const tab = harness('https://example.test/checkout?botsubscription_attempt=' + id, h.storage);
				tab.checkout.bootstrapData = signedInBootstrap().data;
				tab.checkout.request = async () => ({ data: { ...completed, stale: mode === 'stale' } });
				if (mode === 'changed') { tab.storage.set(key, id); }
				if (mode === 'malformed') { tab.storage.set(association, 'invalid|' + stored); }
				if (mode === 'logout') { await tab.checkout.logout({ currentTarget: node('button') }); }
				else { await tab.checkout.refreshAttempt(id); }
				const cleared = mode === 'return' || mode === 'logout';
				assert.equal(tab.storage.has(key), !cleared, mode);
				assert.equal(tab.storage.has(association), !cleared, mode);
			}
			const refresh = h.checkout.refreshAttempt(id);
			h.requests.at(-1).resolve({ data: completed });
			await refresh;
			assert.equal(h.storage.has(key), false);
		}
		assert.equal(h.requests.filter(item => item.path === '/balance/topup').length, 1);
		h.checkout.stopPolling();
	}
});

test('funding can deliberately start a new checkout after completion without reviving the old attempt', async () => {
	const h = await fundingHarness();
	h.checkout.state = machine.STATES.COMPLETED;
	h.checkout.attempt = { attempt_id: id, status: 'completed', request_type: 'balance', poll_after: null };
	h.checkout.renderAttempt();
	assert.equal(section(h.content, 'payment-actions').children[0].href, 'https://example.test/checkout?bs_page=balance');
	h.content.replaceChildren();
	const balance = h.checkout.renderAccountDetails('balance');
	const panel = h.content.children[0];
	h.requests[h.requests.length - 1].resolve({ data: { balance: '20', currency: 'USD' } });
	await balance;
	const result = panel.children.find(item => item.attributes.role === 'status');
	result.children.find(item => item.attributes['data-balance-funding']).click();
	assert.equal(h.checkout.state, machine.STATES.READY);
	assert.equal(h.checkout.root.attributes['data-checkout-state'], machine.STATES.READY);
	assert.equal(h.checkout.statusNode.textContent, 'Funds are added to this project balance.');
	assert.equal(h.checkout.attempt, null);
	assert.equal(h.requests[h.requests.length - 1].path, '/requirements');
	assert.equal(h.requests.some(request => request.path === '/balance/topup'), false);
	h.checkout.stopPolling();
});

test('refresh retries the requested page after Next fails', async () => {
	const h = accountHarness();
	const first = h.open('history');
	h.requests[0].resolve(historyPage(0, 11, 10));
	await first;
	const next = h.pageButton('next').click();
	h.requests[1].reject(new Error('Unavailable'));
	await next;
	assert.equal(h.pageButton('previous').hidden, false);
	assert.equal(h.pageButton('previous').disabled, false);
	assert.equal(h.pageButton('next').disabled, true);
	const retry = h.refresh.click();
	assert.deepEqual(JSON.parse(h.requests[2].options.body), { offset: 10 });
	h.requests[2].reject(new Error('Still unavailable'));
	await retry;
	const previous = h.pageButton('previous').click();
	assert.deepEqual(JSON.parse(h.requests[3].options.body), { offset: 0 });
	h.requests[3].resolve(historyPage(0, 11, 10));
	await previous;
	assert.equal(h.pageButton('previous').disabled, true);
});

test('account errors reject malformed responses and honor Retry-After across resources', async () => {
	const h = accountHarness();
	const pending = h.open('history');
	h.requests[0].reject(Object.assign(new Error('Rate limited'), { retryAfter: 30 }));
	await pending;
	assert.equal(h.refresh.disabled, true);
	await h.refresh.click();
	assert.equal(h.requests.length, 1);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	h.timers.get(timer)();
	assert.equal(h.refresh.disabled, false);
	const malformed = h.refresh.click();
	const response = historyPage(0, 1, 1);
	response.data.items[0].amount = 12.5;
	h.requests[1].resolve(response);
	await malformed;
	assert.equal(h.accountResult.children.length, 1);
	assert.equal(h.accountResult.children[0].children.length, 0);
	assert.equal(h.pageButton('next').hidden, true);
	h.checkout.stopPolling();
	assert.equal(h.checkout.readControlTimers.size, 0);
});

test('account responses cannot repopulate a cleaned-up view', async () => {
	const h = accountHarness();
	const pending = h.open('history');
	const loading = h.accountResult.children[0];
	h.checkout.stopPolling();
	h.requests[0].resolve(historyPage(0, 1, 1));
	await pending;
	assert.equal(h.accountResult.children[0], loading);
	assert.equal(h.accountResult.children.length, 1);
	assert.equal(h.timers.size, 0);
});

test('account details remain available before purchase without a catalog and after completion', () => {
	const h = harness();
	h.checkout.bootstrapData = { authentication: { authenticated: true }, plans: [], merchant_accounts: [] };
	h.checkout.renderReady();
	assert.ok(section(h.content, 'sidebar'));
	h.checkout.state = machine.STATES.PENDING;
	h.checkout.attempt = { attempt_id: id, status: 'completed', poll_after: null };
	h.checkout.renderAttempt();
	assert.ok(section(h.content, 'payment-actions').children.some(child => child.href?.endsWith('?bs_page=memberships')));
	const anonymous = harness();
	anonymous.checkout.bootstrapData = { authentication: { authenticated: false } };
	anonymous.checkout.renderAccountDetails();
	assert.equal(anonymous.content.children.length, 0);
});

test('coupon entry can be omitted entirely and Enter previews without paying', async () => {
	const hidden = formHarness(undefined, true);
	assert.equal(hidden.form.querySelector('input[name="coupon_code"]'), null);
	assert.equal(section(section(section(hidden.form, 'order'), 'order-foot'), 'coupon'), undefined);
	const h = formHarness();
	const coupon = h.form.querySelector('input[name="coupon_code"]');
	coupon.value = 'HELLO';
	let prevented = false;
	coupon.keydown({ key: 'Enter', preventDefault() { prevented = true; } });
	assert.equal(prevented, true);
	assert.deepEqual(h.requests.map(r => r.path), ['/requirements', '/coupon-preview']);
	h.requests.at(-1).resolve({ data: { eligible: false, final_amount: '10', currency: 'USD' } });
	await new Promise(setImmediate);
});

test('disabled billing clears the editor but an unconfirmed update stays locked', async () => {
	for (const disabled of [true, false]) {
		const h = await billingHarness();
		h.window.BotSubscriptionCheckoutConfig.messages.billingDisabled = 'Billing disabled';
		h.billingForm.querySelector('input[name="name"]').value = 'Changed';
		const pending = h.billingForm.submit({ preventDefault() {} });
		h.requests.at(-1).reject(Object.assign(new Error('Unavailable'), {
			code: disabled ? 'botsubscription_checkout_billing_not_available' : 'botsubscription_checkout_billing_update_unconfirmed',
			status: disabled ? 403 : 401
		}));
		await pending;
		assert.equal(h.billingResult.children.includes(h.billingForm), !disabled);
		if (disabled) { assert.equal(h.billingResult.children[0].textContent, 'Billing disabled'); }
		else { assert.equal(h.billingForm.children.find(item => item.type === 'submit').disabled, true); }
	}
});

test('a rejected code gives a correction path while outages remain retryable', async () => {
	const h = formHarness();
	Object.assign(h.window.BotSubscriptionCheckoutConfig.messages, { couponRejected: 'Check the code', couponUnavailable: 'Retry later' });
	const panel = section(section(section(h.form, 'order'), 'order-foot'), 'coupon');
	panel.querySelector('input').value = 'UNKNOWN';
	for (const status of [404, 422, 503]) {
		const pending = panel.querySelector('button').click();
		h.requests.at(-1).reject(Object.assign(new Error('Unavailable'), { status }));
		await pending;
		assert.equal(panel.children.at(-1).children[0].textContent, status === 503 ? 'Retry later' : 'Check the code');
	}
	assert.ok(!h.requests.some(r => r.path === '/attempts'));
});

test('coupon previews cannot update a submitted or uncertain checkout', async () => {
	for (const success of [true, false]) {
		const h = formHarness();
		h.requests[0].resolve({ data: { email_required: false, settlement_currencies: null } });
		await new Promise(setImmediate);
		const panel = section(section(section(h.form, 'order'), 'order-foot'), 'coupon');
		const preview = panel.querySelector('button');
		panel.querySelector('input').value = 'TEST';
		const checking = preview.click();
		const request = h.requests.at(-1);
		h.form.elements = [preview, h.form.querySelector('button[type="submit"]')];
		h.form.reportValidity = () => true;
		h.context.FormData = class { entries() { return [['plan_id', 'plan'], ['coupon_code', 'TEST']]; } };
		const paying = h.checkout.submit({ preventDefault() {}, currentTarget: h.form });
		const payment = h.requests.at(-1);
		assert.equal(payment.path, '/attempts');
		assert.equal(panel.children.at(-1).children.length, 0);
		if (success) { request.resolve({ data: { eligible: true, final_amount: '10', currency: 'USD' } }); }
		else { request.reject(Object.assign(new Error('Unavailable'), { status: 503 })); }
		payment.reject(new Error('Unknown outcome'));
		await Promise.all([checking, paying]);
		assert.equal(panel.children.at(-1).children.length, 0);
		assert.equal(preview.disabled, true);
		await preview.click();
		assert.equal(h.requests.at(-1), payment);
	}
});

test('coupon preview is deliberate, ignores stale input, and never starts a payment', async () => {
	const h = formHarness();
	const coupon = h.form.querySelector('input[name="coupon_code"]');
	const disclosure = section(section(section(h.form, 'order'), 'order-foot'), 'coupon');
	assert.equal(disclosure.tag, 'details');
	assert.ok(!disclosure.open);
	const button = disclosure.querySelector('button');
	const result = disclosure.children.at(-1);
	assert.equal(h.requests.some(request => request.path === '/coupon-preview'), false);
	coupon.value = 'FIRST';
	const pending = button.click();
	const preview = h.requests.find(request => request.path === '/coupon-preview');
	assert.equal(result.children[0].textContent, 'Checking code');
	assert.deepEqual(JSON.parse(preview.options.body), { plan_id: 'plan', coupon_code: 'FIRST' });
	coupon.value = 'SECOND';
	coupon.input();
	preview.resolve({ data: { eligible: true, final_amount: '10', currency: 'USD' } });
	await pending;
	assert.equal(result.children.length, 0);
	const fresh = button.click();
	h.requests[h.requests.length - 1].resolve({ data: { eligible: true, final_amount: '<img onerror=bad>', currency: '<script>' } });
	await fresh;
	assert.match(result.children[1].textContent, /<script> <img onerror=bad>/);
	assert.equal(result.children[1].children.length, 0);
	assert.equal(h.requests.some(request => request.path.includes('attempt')), false);
});

test('an unavailable catalog keeps a direct route to memberships without a second entitlement UI', () => {
	const h = harness();
	h.checkout.bootstrapData = { authentication: { authenticated: true, platform: 'discord' }, plans: [], merchant_accounts: [] };
	h.checkout.renderReady();
	assert.equal(h.content.children.at(-1).href, 'https://example.test/checkout?bs_page=memberships');
	assert.equal(section(h.content, 'account'), undefined);
});

test('coupon preview honors retry delay across input changes and clears its timer on cleanup', async () => {
	const h = formHarness();
	const coupon = h.form.querySelector('input[name="coupon_code"]');
	const button = section(section(section(h.form, 'order'), 'order-foot'), 'coupon').querySelector('button');
	coupon.value = 'TEST';
	const pending = button.click();
	h.requests[h.requests.length - 1].reject(Object.assign(new Error('Rate limited'), { retryAfter: 30 }));
	await pending;
	assert.equal(button.disabled, true);
	assert.equal(h.checkout.readControlTimers.size, 1);
	coupon.value = 'CHANGED'; coupon.input();
	const count = h.requests.length;
	await button.click();
	assert.equal(h.requests.length, count);
	h.checkout.stopPolling();
	assert.equal(h.checkout.readControlTimers.size, 0);
});

test('read control retry expiry enables a deliberate retry without requesting anything', () => {
	const h = harness();
	const button = node();
	const control = h.checkout.readControl(button);
	assert.equal(control.begin(), true);
	control.defer({ retryAfter: 99999 });
	control.end();
	assert.equal(button.disabled, true);
	assert.equal(control.begin(), false);
	const timer = Array.from(h.checkout.readControlTimers)[0];
	vm.runInContext('Date.now = function () { return 9999999999999; };', h.context);
	h.timers.get(timer)();
	assert.equal(button.disabled, false);
	assert.equal(h.checkout.readControlTimers.size, 0);
	assert.equal(control.begin(), true);
});

test('membership refresh replaces one empty state with the list and never requests a second snapshot', async () => {
	const h = accountHarness();
	h.window.BotSubscriptionCheckoutConfig.messages.membershipNotice = 'Your chat access';
	const pending = h.open('memberships');
	h.requests[0].resolve({ data: { offset: 0, total: 0, limit: 10, items: [] } });
	await pending;
	assert.equal(h.status.textContent, '');
	assert.equal(h.accountResult.children.length, 1);
	assert.ok(section(h.accountResult, 'empty-memberships'));
	assert.equal(section(h.panel, 'account'), undefined);
	const refresh = h.refresh.click();
	h.requests[1].resolve({ data: { offset: 0, total: 1, limit: 10, items: [{ membership_id: id, plan_id: id, plan_name: 'Pass', membership_start_date: '2026-01-01T00:00:00Z', membership_end_date: null }] } });
	await refresh;
	assert.equal(h.status.textContent, 'Your chat access');
	assert.equal(section(h.accountResult, 'empty-memberships'), undefined);
	assert.deepEqual(h.requests.map(r => r.path), ['/account/memberships', '/account/memberships', '/account/targets']);
});

test('completed payment offers a separate authoritative access read without assuming fulfilment', async () => {
	const h = harness();
	h.checkout.state = machine.STATES.PENDING;
	h.checkout.bootstrapData = { authentication: { authenticated: true }, plans: [] };
	h.checkout.attempt = { attempt_id: id, status: 'completed', poll_after: null };
	let requests = 0;
	h.checkout.request = async path => { requests++; assert.equal(path, '/entitlement'); return { data: { active: false, plan_ids: [] } }; };
	h.checkout.renderAttempt();
	assert.equal(requests, 0);
	assert.ok(section(h.content, 'payment-actions').children.some(child => child.href?.endsWith('?bs_page=memberships')));
	assert.equal(requests, 0);
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
});

test('selected plan summary renders authoritative text and replaces the prior selection', () => {
	const h = formHarness();
	const summary = section(section(h.form, 'order'), 'summary');
	assert.equal(summary.attributes['aria-live'], 'polite');
	assert.equal(summary.attributes['aria-atomic'], 'true');
	h.checkout.renderPlanSummary(summary, { name: '<b>Annual</b>', price_formatted: 'EUR 100', duration: 'Every year', trial: '7 days', recurring: true, one_time: true });
	assert.deepEqual(summary.children.map(child => child.textContent), [
		'Your selected plan', '<b>Annual</b>', 'Recurring plan', 'EUR 100'
	]);
	h.checkout.renderPlanSummary(summary, { name: 'Monthly', price_formatted: 'EUR 10' });
	assert.equal(summary.children.some(child => child.textContent === 'Every year'), false);
	assert.equal(summary.children[1].textContent, 'Monthly');
	assert.equal(summary.children.some(child => child.textContent === 'Recurring plan'), false);
	h.checkout.renderPlanSummary(summary, null);
	assert.equal(summary.children.length, 0);
});

test('saved method expiry is display-only and malformed expiry is omitted', () => {
	const h = harness();
	assert.equal(h.checkout.paymentMethodLabel({ label: 'Visa', exp_month: 3, exp_year: 2020 }), 'Visa · Expires 03/2020');
	for (const pair of [[null, null], [13, 2030], [0, 2030], [1, '2030'], [1, 30], [1, 2030.5]]) {
		assert.equal(h.checkout.paymentMethodLabel({ label: 'Visa', exp_month: pair[0], exp_year: pair[1] }), 'Visa');
	}
});

test('saved method lists stop showing payment controls when access ends', async () => {
	for (const code of ['authentication_required', 'account_unavailable']) {
		for (const surface of ['plan', 'payment-methods', 'balance']) {
			const h = surface === 'balance' ? await fundingHarness() :
				formHarness([{ id, provider: 'paypal' }], false, surface === 'plan' ? '' : surface, true);
			if (surface === 'balance') { h.fundingForm.children.find(item => item.attributes['data-funding-methods']).click(); }
			const request = h.requests.at(-1);
			assert.equal(request.path, '/payment-methods');
			request.reject(Object.assign(new Error('Access ended'), { code: 'botsubscription_checkout_' + code }));
			await new Promise(setImmediate);
			assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED, surface + ' ' + code);
			assert.equal(h.checkout.bootstrapData.authentication.authenticated, false);
		}
	}
});

test('checkout lists methods automatically and keeps hosted payment selected by default', async () => {
	const h = formHarness([{ id, provider: 'paypal' }], false, '', true);
	assert.deepEqual(h.requests.map(r => r.path), ['/requirements', '/payment-methods']);
	assert.deepEqual(JSON.parse(h.requests[1].options.body), { operation: 'list' });
	h.requests[0].resolve({ data: { email_required: false, settlement_currencies: ['USD'] } });
	await new Promise(setImmediate);
	assert.equal(h.form.querySelector('button[type="submit"]').disabled, false);
	h.requests[1].resolve({ data: { methods: [
		{ id, merchant_account_id: id, label: 'Card', usable: true, exp_month: 3, exp_year: 2020 },
		{ id: '40000000-0000-4000-8000-000000000002', merchant_account_id: id, label: 'Dead card', usable: false },
		{ id: '40000000-0000-4000-8000-000000000003', merchant_account_id: '60000000-0000-4000-8000-000000000002', label: 'Other merchant', usable: true }
	] } });
	await new Promise(setImmediate);
	const choice = h.form.querySelector('select[name="payment_method_id"]');
	assert.equal(choice.children.length, 2);
	assert.equal(choice.value, '');
	assert.equal(choice.children[1].textContent, 'Saved · Card · Expires 03/2020');
	assert.equal(h.form.querySelector('a').href, 'https://example.test/checkout?bs_page=payment-methods');
	assert.equal(h.storage.size, 0);
});

test('Back links stay within canonical portal pages and never replay return parameters', () => {
	const pageUrls = { checkout: 'https://example.test/shop/', memberships: 'https://example.test/access/', documents: 'https://example.test/docs/' };
	for (const [referrer, destination] of [[pageUrls.documents, 'documents'], [pageUrls.memberships, 'checkout'], ['https://elsewhere.test/', 'checkout'], [pageUrls.documents + '?token=private', 'checkout'], ['', 'checkout']]) {
		const h = harness(pageUrls.memberships, [], { pageRole: 'memberships', pageUrls });
		h.context.document.referrer = referrer;
		h.checkout.setState(machine.STATES.READY);
		assert.equal(h.back.hidden, false);
		assert.equal(h.back.href, pageUrls[destination]);
		assert.equal(h.back.attributes['aria-label'], 'Back to ' + pages[destination]);
		h.checkout.setState(machine.STATES.UNAUTHENTICATED);
		assert.equal(h.back.hidden, true);
	}
	assert.equal(formHarness().back.hidden, true);
});

test('the signed-in account identifies Telegram even without a useful display name', () => {
	const h = accountHarness();
	h.checkout.bootstrapData.authentication = { authenticated: true, platform: 'telegram', display_name: ' Unknown ' };
	h.checkout.renderIdentity(h.content);
	const identity = section(h.content, 'authentication');
	assert.equal(section(identity, 'customer-name'), undefined);
	assert.equal(section(identity, 'authentication-status').textContent, 'Signed in with Telegram');
});

test('the menu shows a text-only customer name and exact zero balance without persisting either', async () => {
	const h = accountHarness();
	h.checkout.csrfToken = 'synthetic';
	h.checkout.bootstrapData.authentication = { authenticated: true, platform: 'telegram', display_name: '<Example>' };
	h.checkout.renderNavigation();
	const menu = section(section(h.content, 'sidebar'), 'menu');
	const identity = section(menu, 'authentication');
	const label = section(identity, 'customer-name');
	assert.equal(label.tag, 'bdi');
	assert.equal(label.textContent, '<Example>');
	assert.equal(identity.attributes['data-platform'], 'telegram');
	assert.equal(h.checkout.balanceBadge.textContent, '');
	assert.deepEqual(h.requests.map(r => r.path), ['/account/balance']);
	h.requests[0].resolve({ data: { balance: '0', currency: 'USD' } });
	await new Promise(setImmediate);
	assert.equal(h.checkout.balanceBadge.textContent, '0 USD');
	assert.equal(h.storage.size, 0);
});

test('missing names, failed balance reads and stale replies leave no misleading account details', async () => {
	for (const scenario of ['failed', 'invalid', 'stale']) {
		const h = accountHarness();
		h.checkout.csrfToken = 'synthetic';
		h.checkout.bootstrapData.authentication.platform = 'discord';
		h.checkout.renderNavigation();
		const menu = section(section(h.content, 'sidebar'), 'menu');
		const identity = section(menu, 'authentication');
		assert.equal(section(identity, 'customer-name'), undefined);
		assert.equal(identity.attributes['data-platform'], 'discord');
		if (scenario === 'stale') { h.checkout.stopPolling(); }
		if (scenario === 'failed') { h.requests[0].reject(new Error('Offline')); }
		else { h.requests[0].resolve({ data: { balance: scenario === 'invalid' ? null : '25', currency: 'USD' } }); }
		await new Promise(setImmediate);
		assert.equal(h.checkout.balanceBadge.textContent, '');
		assert.equal(h.checkout.balanceLabel, undefined);
	}
});

test('each shareable account link opens only its requested resource, including with plain permalinks', () => {
	for (const [slug, endpoint] of Object.entries({ memberships: 'memberships', 'payment-history': 'history', documents: 'documents', balance: 'balance', 'balance-activity': 'transactions', billing: 'billing', 'payment-methods': 'payment-methods' })) {
		const h = formHarness([], false, slug, true);
		assert.equal(h.title.textContent, pages[slug]);
		assert.equal(h.form, undefined);
		assert.deepEqual(h.requests.map(r => r.path), [endpoint === 'payment-methods' ? '/payment-methods' : '/account/' + endpoint]);
		const menu = section(section(h.content, 'sidebar'), 'menu');
		const links = menu.children.filter(child => child.tag === 'a');
		assert.deepEqual(links.map(child => child.attributes['data-page']), ['checkout', 'memberships', 'payment-history', 'payment-methods', 'balance']);
		if (!['documents', 'billing', 'balance-activity'].includes(slug)) {
			assert.equal(links.find(child => child.attributes['aria-current']).href, h.window.location.href);
		}
	}
	const h = harness('https://example.test/?page_id=2&bs_page=unknown&token=untrusted#private');
	h.checkout.bootstrapData = { authentication: { authenticated: true }, plans: [] };
	h.checkout.renderReady();
	const sidebar = section(h.content, 'sidebar');
	const menu = section(sidebar, 'menu');
	assert.equal(menu.children.find(child => child.attributes['data-page'] === 'balance').href, 'https://example.test/?page_id=2&bs_page=balance');
	sidebar.children[0].click();
	assert.equal(sidebar.children[0].attributes['aria-expanded'], 'true');
	assert.equal(h.title.textContent, 'Checkout');
});

test('login restores only a recognized page and account links bypass unrelated stored payment recovery', async () => {
	const start = harness('https://example.test/checkout?bs_page=documents');
	start.window.location.assign = () => {};
	start.checkout.request = async () => ({ data: { authorization_url: 'https://login.example.test/auth' } });
	await start.checkout.beginLogin('telegram', node());
	const back = harness('https://example.test/checkout#exchange=' + 'x'.repeat(43), start.storage);
	assert.equal(back.window.location.search, '?bs_page=documents');
	assert.equal(back.storage.size, 0);
	back.storage.set('botsubscription_checkout_active_attempt', id);
	assert.equal(back.checkout.recoveryAttemptId(), null);
	assert.equal(back.storage.size, 1);
	const bad = harness('https://example.test/checkout#error=cancelled', [['botsubscription_checkout_login_page', 'https://other.example/']]);
	assert.equal(bad.window.location.href, 'https://example.test/checkout');
	const returned = harness('https://example.test/checkout?bs_page=payment-methods&botsubscription_method_return=success&token=synthetic&PayerID=discard');
	assert.equal(returned.window.location.href, 'https://example.test/checkout?bs_page=payment-methods');
});

async function managerHarness(methods = [{ id, merchant_account_id: id, label: 'Test method', usable: true }]) {
	const h = formHarness([{ id, provider: 'paypal', supports_setup: true }, { id: 'other', provider: 'paystack' }], false, 'payment-methods', true);
	assert.equal(h.requests.length, 1);
	assert.deepEqual(JSON.parse(h.requests[0].options.body), { operation: 'list' });
	h.requests[0].resolve({ data: { methods } });
	await new Promise(setImmediate);
	h.manager = section(h.content, 'payment-methods');
	h.list = h.manager.querySelector('ul');
	h.setup = section(h.manager, 'setup').querySelector('button');
	h.refresh = section(h.content, 'refresh');
	h.window.confirm = () => true;
	return h;
}

function enableDialog(h, panel) {
	const create = h.context.document.createElement;
	h.window.confirm = () => { throw new Error('Unexpected browser prompt'); };
	h.context.document.createElement = tag => {
		const el = create(tag);
		el.append = (...children) => el.children.push(...children);
		if (tag === 'dialog') {
			el.showModal = () => { el.open = true; };
			el.remove = () => { panel.children = panel.children.filter(item => item !== el); };
			el.close = () => { el.open = false; el.onClose(); };
			const listen = el.addEventListener;
			el.addEventListener = (name, handler) => listen.call(el, name === 'close' ? 'onClose' : name, handler);
		}
		return el;
	};
}

test('the method dialog restores focus on cancel and confirms the selected merchant just once', async () => {
	const h = await managerHarness();
	h.setup.isConnected = true;
	enableDialog(h, h.manager);
	h.setup.click();
	const dialog = h.manager.querySelector('dialog');
	assert.equal(dialog.open, true);
	assert.equal(dialog.attributes['aria-labelledby'], dialog.children[0].id);
	assert.equal(dialog.attributes['aria-describedby'], dialog.children[1].id);
	assert.equal(dialog.children[2].children[0].autofocus, true);
	dialog.children[2].children[0].click();
	assert.equal(h.setup.focused, true);
	assert.equal(h.requests.length, 1);
	h.setup.click();
	const confirm = h.manager.querySelector('dialog').children[2].children[1];
	const pending = confirm.click();
	confirm.click();
	assert.equal(h.requests.length, 2);
	assert.deepEqual(JSON.parse(h.requests[1].options.body), { operation: 'setup', confirmed: true, merchant_account_id: id });
	h.requests[1].reject(Object.assign(new Error('Unavailable'), { status: 422 }));
	await pending;
	assert.equal(h.manager.querySelector('dialog'), null);
});

test('standalone setup requires consent, a supported provider and a validated hosted URL', async () => {
	const h = await managerHarness();
	const navigations = [];
	h.window.location.assign = url => navigations.push(url);
	h.window.confirm = () => false;
	h.setup.click();
	h.list.children[0].children[2].click();
	assert.equal(h.requests.length, 1);
	h.window.confirm = () => true;
	const request = h.setup.click();
	h.setup.click();
	assert.equal(h.requests.length, 2);
	assert.deepEqual(JSON.parse(h.requests[1].options.body), { operation: 'setup', confirmed: true, merchant_account_id: id });
	h.requests[1].resolve({ data: { setup_url: 'https://payments.example.test/approve' } });
	await request;
	assert.deepEqual(navigations, ['https://payments.example.test/approve']);
	assert.equal(h.storage.size, 0);
	const other = formHarness([{ id, provider: 'paystack', supports_setup: false }], false, 'payment-methods', true);
	assert.equal(section(section(other.content, 'payment-methods'), 'setup'), undefined);
});

test('invalid setup results and timeouts allow manual refresh without replaying setup', async () => {
	for (const target of [null, 'http://example.test','https://user@example.test/']) {
		const h = await managerHarness();
		const routes = [];
		h.window.location.assign = url => routes.push(url);
		const pending = h.setup.click();
		if (target) { h.requests[1].resolve({ data: { setup_url: target } }); }
		else { h.requests[1].reject(new Error('Timeout')); }
		await pending;
		h.setup.click();
		assert.equal(h.requests.length, 2);
		assert.equal(h.list.children.length, 1);
		assert.equal(routes.length, 0);
		const reload = h.refresh.click();
		assert.deepEqual(JSON.parse(h.requests[2].options.body), { operation: 'list' });
		h.requests[2].resolve({ data: { methods: [] } });
		await reload;
		assert.equal(h.list.children.length, 0);
		assert.equal(h.storage.size, 0);
	}
});

test('definitive setup refusals preserve the saved list and removal needs an affirmative result', async () => {
	const h = await managerHarness();
	const request = h.setup.click();
	h.requests[1].reject(Object.assign(new Error('Unsupported provider'), { status: 422 }));
	await request;
	assert.equal(h.manager.querySelector('p').textContent, 'Unsupported provider');
	assert.equal(h.list.children.length, 1);
	const remove = h.list.children[0].children[2];
	remove.click();
	assert.deepEqual(JSON.parse(h.requests[2].options.body), { operation: 'remove', confirmed: true, payment_method_id: id });
	h.requests[2].resolve({ data: { removed: false } });
	await new Promise(setImmediate);
	assert.equal(h.list.children.length, 1);
	assert.equal(remove.disabled, true);
	assert.equal(h.manager.disabled, false);
	const listing = h.refresh.click();
	assert.equal(JSON.parse(h.requests[3].options.body).operation, 'list');
	h.requests[3].resolve({ data: { methods: [] } });
	await listing;
	assert.equal(h.list.children.length, 0);
});

test('removing a saved method announces success without interrupting unrelated work', async () => {
	const method = { id, merchant_account_id: id, label: 'Test method', usable: true };
	for (const last of [false, true]) {
		const h = await managerHarness(last ? [method] : [method, { ...method, id: '40000000-0000-4000-8000-000000000002' }]);
		h.window.BotSubscriptionCheckoutConfig.messages.methodRemoved = 'Removed.';
		h.window.BotSubscriptionCheckoutConfig.messages.noMethods = 'None left.';
		h.manager.contains = () => false;
		h.list.children[0].children[2].click();
		if (last) { h.context.document.activeElement = node('input'); }
		h.requests[1].resolve({ data: { removed: true } });
		await new Promise(setImmediate);
		const status = section(h.manager, 'methods-status');
		assert.equal(status.textContent, last ? 'Removed. None left.' : 'Removed.');
		assert.equal(!!status.focused, !last);
		assert.equal(h.list.children.length, last ? 0 : 1);
	}
});

test('a method list discarded during submission can be refreshed after a definitive rejection', async () => {
	for (const balance of [false, true]) {
		const h = balance ? await fundingHarness('stripe', undefined, undefined, true) : formHarness([{ id, provider: 'paypal' }], false, '', true);
		if (balance) { h.fundingInput('amount').value = '10'; }
		else {
			h.requests[0].resolve({ data: { email_required: false, settlement_currencies: null } });
			await new Promise(setImmediate);
			h.form.reportValidity = () => true;
			h.context.FormData = class { entries() { return [['plan_id', 'plan']]; } };
		}
		const refresh = balance ? h.fundingForm.children.find(x => x.attributes['data-funding-methods']) : section(section(h.form, 'payment'), 'refresh');
		const pending = balance ? h.fundingForm.submit({ preventDefault() {} }) : h.checkout.submit({ preventDefault() {}, currentTarget: h.form });
		h.requests.find(x => x.path === '/payment-methods').resolve({ data: { methods: [] } });
		await new Promise(setImmediate);
		assert.equal(refresh.disabled, true);
		h.requests.at(-1).reject(Object.assign(new Error('Invalid'), { code: balance ? 'botsubscription_checkout_invalid_topup_amount' : 'botsubscription_checkout_invalid_coupon_code', status: 422 }));
		await pending;
		assert.ok(!refresh.hidden && !refresh.disabled);
		refresh.click();
		assert.equal(h.requests.filter(x => x.path === '/payment-methods').length, 2);
	}
});

test('an automatic method read cannot replace a frozen submission or allow an invalid list', async () => {
	const h = formHarness([{ id, provider: 'paypal' }], false, '', true);
	const method = { id, merchant_account_id: id, label: 'Test method', usable: true };
	h.requests[1].resolve({ data: { methods: [method, method] } });
	await new Promise(setImmediate);
	const refresh = section(section(h.form, 'payment'), 'refresh');
	assert.equal(refresh.hidden, false);
	const retry = refresh.click();
	h.form.pendingPayment = { idempotency_key: id };
	h.requests[2].resolve({ data: { methods: [method] } });
	await retry;
	assert.equal(h.form.querySelector('select[name="payment_method_id"]').children.length, 1);
	assert.equal(h.form.pendingPayment.idempotency_key, id);
});

test('returning from setup lists once, skips an older attempt and never starts another setup', async () => {
	const h = formHarness([{ id, provider: 'paypal', supports_setup: true }], false, 'payment-methods&botsubscription_method_return=cancelled&token=discard', true);
	assert.equal(h.window.location.search, '?bs_page=payment-methods');
	assert.deepEqual(h.requests.map(r => JSON.parse(r.options.body)), [{ operation: 'list' }]);
	h.requests[0].resolve({ data: { methods: [] } });
	await h.ready;
	assert.equal(h.requests.length, 1);
	assert.ok(section(h.content, 'payment-methods'));
});

test('a checkout payment return takes priority over an account URL', () => {
	const h = harness('https://example.test/checkout?bs_page=billing&botsubscription_attempt=' + id + '&botsubscription_result=success');
	assert.equal(h.checkout.recoveryAttemptId(), id);
	assert.equal(h.window.location.search, '');
	assert.equal(h.checkout.checkoutHeading(), 'Checkout');
});

test('each plan choice includes duration, price and one currency label in catalog order', () => {
	const h = formHarness();
	h.checkout.bootstrapData.plans = ['Annual', 'Monthly', 'Season', 'Week'].map((name, i) => ({
		id: 'plan-' + i, name, duration: 'Period ' + i, recurring: i === 1, price_formatted: i === 0 ? 'USD 12' : '$5', currency: 'USD'
	}));
	h.checkout.renderReady({ plan_id: 'plan-2', merchant_account_id: 'card' });
	const form = h.content.children.find(child => child.tag === 'form');
	const order = section(form, 'order');
	const labels = section(order, 'plans').children.slice(1);
	assert.deepEqual(labels.map(label => label.children[1].children[0].textContent), ['Annual', 'Monthly', 'Season', 'Week']);
	assert.deepEqual(labels.map(label => label.children[0].checked), [false, false, true, false]);
	assert.deepEqual(merchantRows(form).map(row => row.children[1].checked), [false, true]);
	assert.equal(labels[0].children[2].children.length, 0);
	assert.equal(labels[1].children[2].children[0].textContent, 'USD');
	assert.equal(labels[1].children[1].children[1].textContent, 'Period 1');
	assert.equal(labels[1].children[1].children[2].textContent, 'Recurring plan');
	assert.equal(labels[0].children[1].children.length, 2);
	assert.equal(order.children[2].attributes['aria-live'], 'polite');
	assert.match(order.children[2].className, /screen-reader-text/);
});

test('switching plans rebuilds only eligible merchant rows and ignores the earlier response', async () => {
	const h = formHarness();
	h.checkout.bootstrapData.plans.push({ id: 'annual', name: 'Annual', currency: 'USD', merchant_account_ids: ['card'] });
	h.checkout.renderReady();
	const form = h.content.children.find(child => child.tag === 'form');
	const plans = section(section(form, 'order'), 'plans').children.slice(1).map(label => label.children[0]);
	assert.equal(merchantRows(form).length, 2);
	plans[0].checked = false;
	plans[1].checked = true;
	form.change({ target: plans[1] });
	assert.equal(merchantRows(form).length, 1);
	assert.equal(form.querySelector('input[name="merchant_account_id"]:checked').value, 'card');
	assert.deepEqual(JSON.parse(h.requests.at(-1).options.body), { merchant_account_id: 'card' });
	h.requests.at(-1).resolve({ data: { email_required: true, settlement_currencies: null } });
	h.requests.at(-2).resolve({ data: { email_required: false, settlement_currencies: ['BTC'] } });
	await new Promise(setImmediate);
	assert.equal(form.querySelector('input[name="email"]').required, true);
	assert.equal(form.querySelector('select[name="pay_currency"]').value, 'USD');
});

test('email follows the selected gateway and a sole currency stays submittable', async () => {
	const h = formHarness([{ id: 'mail', provider: 'fastspring' }, { id: 'card', provider: 'paypal', supported_currencies: ['USD'] }]);
	const fields = section(section(h.form, 'payment'), 'fields');
	const email = h.form.querySelector('input[name="email"]');
	const currency = h.form.querySelector('select[name="pay_currency"]');
	const wrapper = control => fields.children.find(child => child.children.includes(control));
	assert.equal(email.disabled, true);
	h.requests[0].resolve({ data: { email_required: true, settlement_currencies: null } });
	await new Promise(setImmediate);
	assert.equal(wrapper(email).hidden, false);
	assert.equal(email.disabled, false);
	email.value = 'buyer@example.test';
	chooseMerchant(h.form, 'card');
	assert.equal(email.value, '');
	assert.equal(email.disabled, true);
	h.requests[1].resolve({ data: { email_required: false, settlement_currencies: null } });
	await new Promise(setImmediate);
	assert.equal(wrapper(email).hidden, true);
	assert.equal(email.required, false);
	assert.equal(wrapper(currency).hidden, true);
	assert.equal(currency.disabled, false);
	assert.equal(currency.value, 'USD');
	assert.equal(h.form.requirementsReady, true);
});

test('requirements and preview handle lost access without interrupting payment submission', async () => {
	for (const kind of ['plan', 'balance', 'coupon', 'late']) {
		const h = formHarness(undefined, false, kind === 'balance' ? 'balance' : '');
		if (kind === 'balance') {
			h.requests[0].resolve({ data: { balance: '0', currency: 'USD' } });
			await h.ready;
			const result = section(section(h.content, 'account'), 'account-result');
			result.children.find(item => item.attributes['data-balance-funding']).click();
		}
		if (kind === 'coupon' || kind === 'late') {
			const coupon = section(section(section(h.form, 'order'), 'order-foot'), 'coupon');
			coupon.querySelector('input').value = 'EXAMPLE';
			coupon.querySelector('button').click();
			if (kind === 'late') { h.checkout.state = machine.STATES.SUBMITTING; }
		}
		const request = h.requests.at(-1);
		assert.equal(request.path, kind === 'plan' || kind === 'balance' ? '/requirements' : '/coupon-preview');
		request.reject(Object.assign(new Error('Expired'), {
			code: kind === 'balance' ? 'botsubscription_checkout_account_unavailable' : 'botsubscription_checkout_authentication_required'
		}));
		await new Promise(setImmediate);
		assert.equal(h.checkout.state, kind === 'late' ? machine.STATES.SUBMITTING : machine.STATES.UNAUTHENTICATED, kind);
	}
});

test('changing merchant honors a requirements rate limit but allows switching after a service error', async () => {
	for (const status of [429, 503]) {
		const h = formHarness();
		h.requests[0].reject(Object.assign(new Error('Unavailable'), { status, retryAfter: 30 }));
		await new Promise(setImmediate);
		chooseMerchant(h.form, 'card');
		if (status === 429) {
			assert.equal(h.requests.length, 1);
			assert.equal(h.form.requirementsReady, false);
			vm.runInContext('Date.now = () => 9999999999999', h.context);
			chooseMerchant(h.form, 'crypto');
		}
		assert.equal(h.requests.length, 2);
	}
});

test('a late requirements rate limit applies across payment options without changing the new selection', async () => {
	const h = formHarness();
	chooseMerchant(h.form, 'card');
	h.requests[0].reject(Object.assign(new Error('Wait'), { status: 429, retryAfter: 30 }));
	h.requests[1].resolve({ data: { email_required: false, settlement_currencies: null } });
	await new Promise(setImmediate);
	assert.equal(h.form.requirementsReady, true);
	chooseMerchant(h.form, 'crypto');
	assert.equal(h.requests.length, 2);
	assert.equal(h.form.requirementsReady, false);
});

test('a withdrawn settlement currency refreshes options before enabling another hosted submission', async () => {
	const h = formHarness();
	h.requests[0].resolve({ data: { email_required: false, settlement_currencies: ['BTC'] } });
	await new Promise(setImmediate);
	const currency = h.form.querySelector('select[name="pay_currency"]');
	const button = h.form.querySelector('button[type="submit"]');
	h.form.elements = [button, currency];
	h.form.reportValidity = () => true;
	h.context.FormData = class { entries() { return [['plan_id', 'plan'], ['merchant_account_id', 'crypto'], ['pay_currency', currency.value]]; } };
	const submit = h.checkout.submit({ preventDefault() {}, currentTarget: h.form });
	assert.equal(JSON.parse(h.requests.at(-1).options.body).pay_currency, 'BTC');
	const first = JSON.parse(h.requests.at(-1).options.body).idempotency_key;
	h.requests.at(-1).reject(Object.assign(new Error('Currency unavailable'), {
		status: 422, code: 'botsubscription_checkout_currency_not_supported', optionsRejectedBeforeSubmission: true
	}));
	await new Promise(setImmediate);
	assert.equal(h.requests.at(-1).path, '/requirements');
	assert.equal(button.disabled, true);
	h.requests.at(-1).resolve({ data: { email_required: false, settlement_currencies: ['USDT'] } });
	await submit;
	assert.equal(button.disabled, false);
	assert.equal(currency.value, 'USDT');
	assert.equal(h.requests.filter(request => request.path === '/attempts').length, 1);
	assert.equal(h.storage.has('botsubscription_checkout_idempotency'), false);
	const next = h.checkout.submit({ preventDefault() {}, currentTarget: h.form });
	assert.notEqual(JSON.parse(h.requests.at(-1).options.body).idempotency_key, first);
	h.requests.at(-1).reject(Object.assign(new Error('Refused'), { status: 422, hostedPlanRejected: true }));
	await next;
	assert.equal(h.storage.has('botsubscription_checkout_idempotency'), false);
});

test('selected requirements use gateway currencies and discard a stale account response', async () => {
	const h = formHarness();
	assert.equal(h.form.requirementsReady, false);
	assert.equal(h.requests[0].path, '/requirements');
	chooseMerchant(h.form, 'card');
	h.requests[1].resolve({ data: { email_required: true, settlement_currencies: null } });
	await new Promise(setImmediate);
	assert.equal(h.form.querySelector('input[name="email"]').required, true);
	assert.equal(h.form.querySelector('select[name="pay_currency"]').value, 'USD');
	assert.equal(h.form.querySelector('select[name="pay_currency"]').children.length, 1);
	h.requests[0].resolve({ data: { email_required: false, settlement_currencies: ['BTC'] } });
	await new Promise(setImmediate);
	assert.equal(h.form.querySelector('input[name="email"]').required, true);
	assert.equal(h.form.querySelector('select[name="pay_currency"]').value, 'USD');
	chooseMerchant(h.form, 'crypto');
	h.requests[2].resolve({ data: { email_required: false, settlement_currencies: ['BTC', 'USDT'] } });
	await new Promise(setImmediate);
	assert.equal(h.form.querySelector('select[name="pay_currency"]').value, 'BTC');
	assert.equal(section(section(h.form, 'payment'), 'fields').children[0].hidden, false);
	assert.equal(h.form.requirementsReady, true);
	assert.equal(h.form.querySelector('input[name="email"]').required, false);
	assert.equal(h.form.querySelector('select[name="pay_network"]').required, false);
});

test('empty required options block submission and expose deliberate retry', async () => {
	const h = formHarness();
	const currency = h.form.querySelector('select[name="pay_currency"]');
	const field = section(section(h.form, 'payment'), 'fields').children.find(child => child.children.includes(currency));
	h.requests[0].resolve({ data: { email_required: false, settlement_currencies: [] } });
	await new Promise(setImmediate);
	assert.equal(field.hidden, true);
	assert.equal(h.form.requirementsReady, false);
	await h.checkout.submit({ preventDefault() {}, currentTarget: h.form });
	assert.equal(h.requests.length, 1);
	const retry = section(h.form, 'payment').children.find(child => child.tag === 'button' && child.textContent === 'Retry');
	assert.equal(retry.hidden, false);
	retry.click();
	assert.equal(h.requests.length, 2);
	h.requests[1].reject(Object.assign(new Error('Busy'), { retryAfter: 20 }));
	await new Promise(setImmediate);
	assert.equal(retry.disabled, true);
	retry.click();
	assert.equal(h.requests.length, 2);
	Array.from(h.timers.values())[0]();
	retry.click();
	h.requests[2].resolve({ data: { email_required: false, settlement_currencies: ['BTC'] } });
	await new Promise(setImmediate);
	assert.equal(field.hidden, true);
	assert.equal(currency.disabled, false);
	assert.equal(currency.value, 'BTC');
	assert.equal(h.form.requirementsReady, true);
});

test('Razorpay choices are optional and reset before stale merchant requirements resolve', async () => {
	const h = formHarness([{ id: 'razor', provider: 'razorpay' }, { id: 'card', provider: 'stripe' }]);
	const paymentType = h.form.querySelector('select[name="payment_type"]');
	assert.equal(paymentType.disabled, true);
	h.requests[0].resolve({ data: { email_required: false, settlement_currencies: null } });
	await new Promise(setImmediate);
	assert.equal(paymentType.disabled, false);
	assert.equal(paymentType.required, false);
	assert.equal(paymentType.value, '');
	assert.deepEqual(paymentType.children.map(option => option.value), ['', 'standard', 'upi']);
	paymentType.value = 'upi';
	chooseMerchant(h.form, 'card');
	assert.equal(paymentType.disabled, true);
	assert.equal(paymentType.value, '');
	chooseMerchant(h.form, 'razor');
	h.requests[2].resolve({ data: { email_required: false, settlement_currencies: null } });
	await new Promise(setImmediate);
	h.requests[1].resolve({ data: { email_required: true, settlement_currencies: null } });
	await new Promise(setImmediate);
	assert.equal(paymentType.disabled, false);
	assert.equal(paymentType.value, '');
	assert.equal(h.form.querySelector('input[name="email"]').required, false);
});

test('payment type is provider-scoped and a double submit keeps one logical attempt', async () => {
	for (const provider of ['razorpay', 'stripe']) {
		const h = harness();
		h.checkout.state = machine.STATES.READY;
		h.checkout.bootstrapData = { merchant_accounts: [{ id: 'merchant', provider }] };
		h.storage.set('botsubscription_checkout_idempotency', id);
		h.context.FormData = class { entries() { return [['merchant_account_id', 'merchant'], ['payment_type', 'upi']][Symbol.iterator](); } };
		const form = { reportValidity: () => true, querySelector: () => node() };
		const requests = [];
		let resolve;
		h.checkout.request = (path, options) => { requests.push({ path, body: JSON.parse(options.body) }); return new Promise(done => { resolve = done; }); };
		h.checkout.renderAttempt = () => {};
		const event = { preventDefault() {}, currentTarget: form };
		const first = h.checkout.submit(event);
		await h.checkout.submit(event);
		assert.equal(requests.length, 1);
		assert.equal(requests[0].body.payment_type, provider === 'razorpay' ? 'upi' : undefined);
		assert.equal(requests[0].body.idempotency_key, id);
		resolve({ data: { attempt_id: id, status: 'pending', request_type: 'plan', poll_after: 3 } });
		await first;
		assert.equal(h.checkout.attempt.attempt_id, id);
	}
});

test('a browser timeout waits for the saved plan attempt and never posts a second order', async () => {
	const h = harness();
	const checkout = h.checkout;
	checkout.state = machine.STATES.READY;
	checkout.bootstrapData = { merchant_accounts: [] };
	checkout.csrfToken = 'test';
	const button = node();
	const field = node();
	const form = { elements: [field, button], reportValidity: () => true, querySelector: () => button };
	h.context.FormData = class { entries() { return [['plan_id', id]]; } };
	const calls = [];
	const measures = [];
	h.window.performance = { now: () => 10, measure: (name, options) => measures.push([name, options.start]) };
	h.context.fetch = async (url, options) => {
		calls.push({ url, options });
		if (calls.length === 1) {
			return new Promise((resolve, reject) => options.signal.addEventListener('abort', () => reject(new Error('Timeout'))));
		}
		return { ok: true, json: async () => ({ data: calls.length === 2 ? { waiting: true } :
			{ attempt_id: id, request_type: 'plan', status: 'completed', poll_after: null } }) };
	};
	const event = { preventDefault() {}, currentTarget: form };
	const payment = checkout.submit(event);
	Array.from(h.timers.values())[0]();
	await new Promise(setImmediate);
	assert.equal(h.status.textContent, 'Checking original payment');
	assert.equal(button.disabled && field.disabled, true);
	await checkout.submit(event);
	assert.equal(calls.length, 2);
	Array.from(h.timers.values())[0]();
	await payment;
	assert.deepEqual(calls.map(c => c.url), ['/api/attempts', '/api/attempts/lookup', '/api/attempts/lookup']);
	assert.ok(calls.every(c => c.options.body === calls[0].options.body && c.options.headers['X-BotSubscription-CSRF'] === 'test'));
	assert.equal(checkout.state, machine.STATES.COMPLETED);
	assert.deepEqual(measures, [['BotSubscription checkout', 10]]);
	assert.equal(h.timers.size, 0);
});

test('multisite checkout keeps login returns and retries separate in a shared tab', async () => {
	const prefix = 'botsubscription_checkout_';
	const shared = new Map();
	const keys = ['idempotency', 'topup_idempotency', 'topup_recovery', 'received', 'login_page', 'login_payment'];
	for (const key of keys) {
		shared.set(prefix + key, 'legacy');
		shared.set(prefix + key + '_1', 'first');
	}
	const h = harness('https://example.test/second/checkout', [], { siteId: 2 }, shared);
	h.checkout.bootstrapData = signedInBootstrap().data;
	h.checkout.state = machine.STATES.READY;
	h.context.FormData = class { entries() { return [['plan_id', id]]; } };
	const submit = node('button');
	const form = { elements: [submit], reportValidity: () => true, querySelector: () => submit };
	let submitted;
	h.checkout.request = async (path, options) => {
		if (path === '/auth/logout') { return { data: {} }; }
		submitted = JSON.parse(options.body).idempotency_key;
		throw Object.assign(new Error('Retry later'), { status: 422 });
	};
	await h.checkout.submit({ preventDefault() {}, currentTarget: form });
	assert.match(submitted, /^[a-f0-9-]{36}$/);
	assert.equal(shared.get(prefix + 'idempotency_2'), submitted);
	for (const key of keys.slice(1)) { shared.set(prefix + key + '_2', 'second'); }
	await h.checkout.logout({ currentTarget: node('button') });
	for (const key of keys.slice(0, 4)) { assert.equal(shared.has(prefix + key + '_2'), false); }
	harness('https://example.test/second/checkout#exchange=example', [], { siteId: 2 }, shared);
	for (const key of keys) {
		assert.equal(shared.get(prefix + key), 'legacy');
		assert.equal(shared.get(prefix + key + '_1'), 'first');
		assert.equal(shared.has(prefix + key + '_2'), false);
	}
});

test('a delayed first read after a top-up conflict allows logout while polling', async () => {
	const h = await fundingHarness();
	h.fundingInput('amount').value = '15';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	h.requests.at(-1).reject(Object.assign(new Error('Conflict'), {
		status: 409, code: 'botsubscription_checkout_idempotency_conflict', attemptId: id
	}));
	await new Promise(setImmediate);
	h.requests.at(-1).reject(new Error('Timeout'));
	await pending;
	assert.equal(h.checkout.state, machine.STATES.PENDING);
	assert.ok(h.checkout.pollTimer);
	const logout = h.checkout.logout({ currentTarget: node('button') });
	assert.equal(h.requests.at(-1).path, '/auth/logout');
	h.requests.at(-1).resolve({ data: {} });
	await logout;
	assert.equal(h.requests.filter(request => request.path === '/balance/topup').length, 1);
});

test('gateway timeout recovers a top-up without a second payment submission', async () => {
	const h = await fundingHarness();
	h.fundingInput('amount').value = '15';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	const original = h.requests.at(-1);
	original.reject(Object.assign(new Error('Gateway timeout'), { status: 504 }));
	await new Promise(setImmediate);
	const lookup = h.requests.at(-1);
	assert.equal(lookup.path, '/attempts/lookup');
	assert.equal(lookup.options.body, original.options.body);
	lookup.resolve({ data: { attempt_id: id, request_type: 'balance', status: 'completed', poll_after: null } });
	await pending;
	assert.equal(h.requests.filter(request => request.path === '/balance/topup').length, 1);
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
});

test('only login expiry during interrupted payment lookup warns before retrying', async () => {
	for (const balance of [true, false]) {
		for (const interrupted of [true, false]) {
			const h = balance ? await fundingHarness() : harness();
			h.window.BotSubscriptionCheckoutConfig.messages.paymentLoginLost = 'Check before paying again';
			if (balance) { h.fundingInput('amount').value = '10'; }
			else {
				h.checkout.bootstrapData = signedInBootstrap().data;
				h.checkout.state = machine.STATES.READY;
				h.context.FormData = class { entries() { return [['plan_id', id]]; } };
			}
			h.checkout.bootstrapData.authentication.allowed_platforms = ['discord'];
			const calls = [];
			h.checkout.request = async path => {
				calls.push(path);
				if (interrupted && calls.length === 1) { throw Object.assign(new Error('Timeout'), { status: 504 }); }
				throw Object.assign(new Error('Login expired'), { status: 401, code: 'botsubscription_checkout_authentication_required' });
			};
			const button = node('button');
			const form = { elements: [button], reportValidity: () => true, querySelector: () => button };
			if (balance) { await h.fundingForm.submit({ preventDefault() {} }); }
			else { await h.checkout.submit({ preventDefault() {}, currentTarget: form }); }
			assert.deepEqual(calls, [balance ? '/balance/topup' : '/attempts', ...(interrupted ? ['/attempts/lookup'] : [])]);
			assert.equal(h.status.textContent, interrupted ? 'Check before paying again' : 'Login expired');
			assert.equal(h.storage.size, 0);
		}
	}
});

test('a blocked account stops lookup and hides the previous payment controls', async () => {
	const h = await fundingHarness();
	h.fundingInput('amount').value = '15';
	const pending = h.fundingForm.submit({ preventDefault() {} });
	h.requests.at(-1).reject(Object.assign(new Error('Timeout'), { status: 504 }));
	await new Promise(setImmediate);
	assert.equal(h.requests.at(-1).path, '/attempts/lookup');
	h.requests.at(-1).reject(Object.assign(new Error('Account unavailable'), { status: 403, code: 'botsubscription_checkout_account_unavailable' }));
	await pending;
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.status.textContent, 'Account unavailable');
	assert.equal(h.content.children.length, 0);
	assert.equal(h.timers.size, 0);
});

test('recovery is bounded, honors backoff and cancels on teardown', async () => {
	for (const scenario of ['stop', 'limit', 'backoff', 'decline']) {
		const h = harness();
		const paths = [];
		const failure = Object.assign(new Error('Original'), { status: scenario === 'decline' ? 422 : 408 });
		h.checkout.request = async path => {
			paths.push(path);
			if (paths.length === 1) throw failure;
			if (scenario === 'backoff') throw Object.assign(new Error('Slow down'), { status: 429, retryAfter: 120 });
			return { data: { waiting: true } };
		};
		const done = assert.rejects(h.checkout.sendPayment('/attempts', {}, node()), /Original/);
		await new Promise(setImmediate);
		if (scenario === 'stop') h.checkout.stopPolling();
		for (let i = 0; i < 12 && h.timers.size; ++i) {
			Array.from(h.timers.values())[0]();
			await new Promise(setImmediate);
		}
		await done;
		assert.equal(paths.length, { stop: 2, limit: 13, backoff: 2, decline: 1 }[scenario]);
		assert.ok(paths.slice(1).every(p => p === '/attempts/lookup'));
		assert.equal(h.timers.size, 0);
	}
});

test('uncertain plan responses freeze the input and keep one attempt even without session storage', async () => {
	for (const reply of [null, { attempt_id: id, status: 'completed', request_type: 'balance', poll_after: null }, { status: 'completed' }]) {
		const h = harness();
		h.window.sessionStorage = null;
		h.checkout.state = machine.STATES.READY;
		h.checkout.bootstrapData = { merchant_accounts: [] };
		const input = node();
		const submit = node();
		const form = { elements: [input, submit], reportValidity: () => true, querySelector: () => submit };
		const event = { preventDefault() {}, currentTarget: form };
		let plan = 'first';
		h.context.FormData = class { entries() { return [['plan_id', plan]]; } };
		const bodies = [];
		h.checkout.request = async (path, options) => {
			bodies.push(options.body);
			if (bodies.length === 1) {
				if (!reply) { throw new Error('Timeout'); }
				return { data: reply };
			}
			return { data: { attempt_id: id, request_type: 'plan', status: 'completed', poll_after: null } };
		};
		await h.checkout.submit(event);
		assert.equal(h.checkout.state, machine.STATES.FAILED);
		assert.equal(input.disabled, true);
		assert.equal(submit.disabled, false);
		assert.equal(h.checkout.attempt, null);
		plan = 'changed';
		await h.checkout.submit(event);
		assert.equal(bodies.length, 2);
		assert.equal(bodies[0], bodies[1]);
		assert.equal(JSON.parse(bodies[1]).plan_id, 'first');
		assert.equal(h.checkout.state, machine.STATES.COMPLETED);
		assert.equal(h.status.focused, true);
	}
});

test('a rejected merchant configuration gives a support reference and releases the failed payment key', async () => {
	const h = harness();
	let copied;
	h.window.navigator = { clipboard: { writeText: async value => { copied = value; } } };
	h.checkout.state = machine.STATES.READY;
	h.context.FormData = class { entries() { return []; } };
	const submit = node();
	const form = { elements: [submit], reportValidity: () => true, querySelector: () => submit };
	h.checkout.request = async () => { throw Object.assign(new Error('Different environment'), { status: 422, requestId: id, code: 'botsubscription_checkout_environment_mismatch' }); };
	await h.checkout.submit({ preventDefault() {}, currentTarget: form });
	assert.equal(h.checkout.state, machine.STATES.READY);
	assert.equal(h.storage.has('botsubscription_checkout_idempotency'), false);
	const issue = section(h.status, 'issue');
	assert.equal(issue.children[0].textContent, 'Checkout needs attention');
	assert.equal(issue.children[1].textContent, 'Different environment');
	const details = issue.children[2];
	assert.equal(details.tag, 'details');
	assert.equal(details.children[1].textContent, id);
	await details.children[2].click();
	assert.equal(copied, id);
	assert.equal(details.children[2].textContent, 'Copied');
	assert.equal(h.status.focused, true);
	assert.equal(submit.disabled, false);
});

test('rate limited purchases can be corrected but cannot be submitted during cooldown', async () => {
	const h = harness();
	h.checkout.state = machine.STATES.READY;
	h.context.FormData = class { entries() { return []; } };
	const submit = node();
	const input = node();
	const form = { elements: [input, submit], reportValidity: () => true, querySelector: () => submit };
	let calls = 0;
	h.checkout.request = async () => { calls++; throw Object.assign(new Error('Wait'), { status: 429, retryAfter: 5 }); };
	const event = { preventDefault() {}, currentTarget: form };
	await h.checkout.submit(event);
	assert.equal(h.checkout.state, machine.STATES.READY);
	assert.equal(input.disabled, false);
	assert.equal(submit.disabled, true);
	await h.checkout.submit(event);
	assert.equal(calls, 1);
	Array.from(h.timers.values())[0]();
	assert.equal(submit.disabled, false);
	assert.equal(h.checkout.readControlTimers.size, 0);
});

test('login and provider actions require secure destinations', async () => {
	const h = harness();
	const navigations = [];
	h.window.location.assign = url => navigations.push(url);
	for (const value of ['javascript:void(0)', 'http://example.test', 'https://user@example.test', 'https://example.test:8433/', '/pay']) {
		h.checkout.request = async () => ({ data: { authorization_url: value } });
		await h.checkout.beginLogin('telegram', node());
		h.checkout.renderAction({ type: 'redirect', url: value });
	}
	assert.equal(navigations.length, 0);
	assert.equal(h.content.children.length, 0);
	h.checkout.request = async () => ({ data: { authorization_url: 'https://login.example.test/start' } });
	await h.checkout.beginLogin('telegram', node());
	assert.deepEqual(navigations, ['https://login.example.test/start']);
});

test('post-payment membership actions are explicit and a new checkout clears the completed view', async () => {
	const h = harness();
	h.checkout.bootstrapData = { authentication: { authenticated: true, platform: 'telegram' }, plans: [] };
	h.checkout.state = machine.STATES.PENDING;
	h.checkout.attempt = { attempt_id: id, status: 'completed', request_type: 'plan', poll_after: null };
	const requests = [];
	h.checkout.request = async path => { requests.push(path); return { data: { items: [], limit: 10, total: 0, offset: 0 } }; };
	h.checkout.renderAttempt();
	assert.equal(section(h.content, 'payment-actions').children[1].href, 'https://example.test/checkout?bs_page=memberships');
	assert.equal(h.back.href, 'https://example.test/checkout');
	assert.equal(requests.length, 0);
});

test('signed-out completion leads back to the configured login without another payment', () => {
	const h = harness();
	h.checkout.bootstrapData = bootstrap().data;
	h.checkout.attempt = { attempt_id: id, status: 'completed', request_type: 'plan', poll_after: null };
	h.checkout.renderAttempt();
	h.content.children[0].click();
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.content.children[0].attributes['data-login-platform'], 'discord');
});

test('QR-only payment text stays selectable even if the image fails', () => {
	const h = harness();
	h.checkout.renderAction({ type: 'crypto', qr_code: { image_url: 'https://example.org/qr', data: 'payment-text' } });
	const panel = h.content.children[0];
	const image = panel.children.find(child => child.src);
	const details = section(panel, 'instructions');
	assert.equal(section(details, 'transfer').children[1].textContent, 'payment-text');
	image.error();
	assert.equal(image.hidden, true);
	assert.equal(details.children.length, 1);
	assert.equal(section(section(panel, 'instructions'), 'transfer').children[1].textContent, 'payment-text');
});

test('crypto instructions preserve exact values and remove payment details at the earlier QR deadline', async () => {
	const h = harness();
	h.checkout.state = machine.STATES.PENDING;
	h.window.BotSubscriptionCheckoutConfig.messages.network = 'Network';
	const copies = [];
	h.window.navigator = { clipboard: { writeText: async value => copies.push(value) } };
	const expires = new Date(Date.now() + 60000).toISOString();
	const action = { type: 'crypto', network: 'trc20', expires_at: new Date(Date.now() + 90000).toISOString(), pay_address: '<untrusted-address>',
		crypto_amount: '0.000000012345678901', currency: 'usdt', qr_code: { expires_at: expires, image_url: 'https://example.org/qr' } };
	h.checkout.renderAction(action);
	const panel = h.content.children[0];
	const details = section(panel, 'instructions');
	assert.equal(section(details, 'network').textContent, 'Network: TRC20');
	assert.equal(section(details, 'deadline').children[0].dateTime, expires);
	for (const field of details.children.filter(item => item.className?.endsWith('__transfer'))) { await field.children.at(-1).click(); }
	assert.deepEqual(copies, [action.crypto_amount, action.pay_address]);
	h.timers.get(h.checkout.expiryTimer)();
	assert.equal(panel.children.length, 1);
	assert.equal(panel.children[0].textContent, 'Window closed');
	h.checkout.renderAction({ ...action, expires_at: '2020-01-01T12:00:00+00:00' });
	assert.equal(h.content.children[1].children[0].textContent, 'Window closed');
	assert.equal(h.checkout.state, machine.STATES.PENDING);
	h.checkout.stopPolling();
	assert.equal(h.timers.size, 0);
});

test('only an initial hosted plan with a recorded rejection can start a new payment on resubmit', async () => {
	for (const scenario of ['same', 'email', 'coupon_code', 'missing', 'saved', 'restored', 'timeout']) {
		const h = harness();
		h.checkout.state = machine.STATES.READY;
		const fields = { plan_id: 'p' };
		if (scenario === 'saved') { fields.payment_method_id = id; }
		if (scenario === 'restored') { h.storage.set('botsubscription_checkout_idempotency', id); }
		h.context.FormData = class { entries() { return Object.entries(fields); } };
		const button = node();
		const form = { elements: [button], reportValidity: () => true, querySelector: () => button };
		const keys = [];
		h.checkout.request = async (path, options) => {
			keys.push(JSON.parse(options.body).idempotency_key);
			throw Object.assign(new Error('Refused'), {
				status: scenario === 'timeout' ? 504 : 422,
				code: 'botsubscription_checkout_refused', hostedPlanRejected: scenario !== 'missing'
			});
		};
		await h.checkout.submit({ preventDefault() {}, currentTarget: form });
		assert.equal(keys.length, 1);
		const released = ['same', 'email', 'coupon_code'].includes(scenario);
		assert.equal(h.storage.has('botsubscription_checkout_idempotency'), !released);
		if (!released) { continue; }
		if (scenario !== 'same') { fields[scenario] = 'changed'; }
		await h.checkout.submit({ preventDefault() {}, currentTarget: form });
		assert.equal(keys.length, 2);
		assert.notEqual(keys[0], keys[1]);
	}
});

test('conflicting creation offers owned status recovery without creating another payment', async () => {
	const h = harness();
	h.checkout.state = machine.STATES.READY;
	h.storage.set('botsubscription_checkout_idempotency', id);
	h.context.FormData = class { entries() { return [['plan_id', 'plan']][Symbol.iterator](); } };
	const submit = node();
	const form = Object.assign(node(), { reportValidity: () => true, querySelector: () => submit });
	h.checkout.request = async () => { throw Object.assign(new Error('Conflict'), { code: 'botsubscription_checkout_idempotency_conflict', attemptId: id }); };
	let recovered = null;
	h.checkout.refreshAttempt = value => { recovered = value; };
	await h.checkout.submit({ preventDefault() {}, currentTarget: form });
	assert.equal(submit.disabled, true);
	assert.equal(form.children.length, 1);
	assert.equal(h.storage.get('botsubscription_checkout_idempotency'), id);
	form.children[0].click();
	assert.equal(recovered, id);
	assert.equal(h.storage.has('botsubscription_checkout_active_attempt'), false);
	assert.equal(h.storage.has('botsubscription_checkout_idempotency'), false);
});

test('a rejected saved-method charge says so, but an earlier started payment does not claim a failed charge', async () => {
	for (const scenario of ['rejected', 'conflict', 'invalid_coupon_code', 'coupon_not_applicable']) {
		const h = harness();
		h.window.BotSubscriptionCheckoutConfig.messages.savedChargeFailed = 'Saved method not charged.';
		h.checkout.state = machine.STATES.READY;
		h.context.FormData = class { entries() { return [['plan_id', 'plan'], ['payment_method_id', id]][Symbol.iterator](); } };
		const submit = node();
		const form = Object.assign(node(), { reportValidity: () => true, querySelector: () => submit });
		const failure = scenario.includes('coupon') ? Object.assign(new Error('Check coupon'), { code: 'botsubscription_checkout_' + scenario, status: 422 }) : scenario === 'rejected'
			? Object.assign(new Error('Declined'), { code: 'botsubscription_checkout_payment_method_invalid', status: 422 })
			: Object.assign(new Error('Already started'), { code: 'botsubscription_checkout_idempotency_conflict', status: 409, attemptId: id });
		h.checkout.request = async () => { throw failure; };
		h.checkout.refreshAttempt = () => {};
		await h.checkout.submit({ preventDefault() {}, currentTarget: form });
		const notice = h.status.children[0];
		assert.equal(notice.children[1].textContent, scenario === 'rejected' ? 'Saved method not charged. Declined' : failure.message);
	}
});

test('deadline covers the body read and abort cleanup releases the controller', async () => {
	const h = harness();
	h.context.fetch = async (url, options) => ({ ok: true, json: () => new Promise((resolve, reject) => {
		options.signal.addEventListener('abort', () => reject(new Error('Body aborted')));
	}) });
	const result = h.checkout.request('/bootstrap');
	await new Promise(setImmediate);
	assert.equal(h.timers.size, 1);
	assert.equal(h.checkout.requestControllers.size, 1);
	Array.from(h.timers.values())[0]();
	await assert.rejects(result, /Unavailable/);
	assert.equal(h.timers.size, 0);
	assert.equal(h.checkout.requestControllers.size, 0);
});

test('component cleanup aborts an unfinished body', async () => {
	const h = harness();
	h.context.fetch = async (url, options) => ({ ok: true, json: () => new Promise((resolve, reject) => {
		options.signal.addEventListener('abort', () => reject(new Error('Removed')));
	}) });
	const result = h.checkout.request('/bootstrap');
	await new Promise(setImmediate);
	h.checkout.stopPolling();
	await assert.rejects(result, /Unavailable/);
	assert.equal(h.timers.size, 0);
});

test('independent requests cannot cancel a saved-method mutation', async () => {
	const h = harness();
	const requests = [];
	h.context.fetch = (url, options) => new Promise((resolve, reject) => {
		requests.push({ url, options, resolve });
		options.signal.addEventListener('abort', () => reject(new Error('Aborted')));
	});
	const mutation = h.checkout.request('/payment-methods', { method: 'POST', body: '{}' });
	const requirements = h.checkout.request('/requirements', { method: 'POST', body: '{}' });
	assert.equal(requests[0].options.signal.aborted, false);
	assert.equal(h.checkout.requestControllers.size, 2);
	requests[1].resolve({ ok: true, json: async () => ({ data: 'requirements' }) });
	await requirements;
	assert.equal(requests[0].options.signal.aborted, false);
	assert.equal(h.checkout.requestControllers.size, 1);
	requests[0].resolve({ ok: true, json: async () => ({ data: 'setup' }) });
	await mutation;
	assert.equal(h.checkout.requestControllers.size, 0);
	assert.equal(h.timers.size, 0);
});

test('payment status never offers cancellation, including for cached attempts and paused polls', () => {
	for (const request_type of ['plan', 'balance']) {
		for (const poll_after of [5, null]) {
			const h = harness();
			h.checkout.bootstrapData = { polling_timeout_seconds: 600, authentication: { authenticated: true } };
			h.checkout.attempt = { attempt_id: id, request_type, status: 'action_required', poll_after, can_cancel: true, action: { type: 'redirect', provider: 'stripe', url: 'https://payments.example/hosted' } };
			h.checkout.renderAttempt();
			const panel = h.checkout.paymentContent();
			assert.deepEqual(hostedPaymentLinks(panel), ['https://payments.example/hosted']);
			assert.equal(panel.children.some(item => item.attributes['data-checkout-cancel']), false);
			assert.ok(panel.children.some(item => item.attributes['data-checkout-refresh']));
			h.checkout.stopPolling();
		}
	}
});

test('explicit payment status keeps navigation and never sends the buyer to the provider automatically', async () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id);
	const data = { ...bootstrap().data, authentication: { authenticated: true, allowed_platforms: ['discord'], platform: 'discord' } };
	const attempt = { attempt_id: id, status: 'action_required', request_type: 'plan', poll_after: 5, action: { type: 'redirect', provider: 'paypal', url: 'https://payments.example/order' } };
	const requests = [];
	const destinations = [];
	h.window.location.assign = url => destinations.push(url);
	h.checkout.request = async path => {
		requests.push(path);
		return { data: path === '/bootstrap' ? data : attempt };
	};
	await h.checkout.start();
	assert.deepEqual(requests, ['/bootstrap', '/attempts/' + id, '/account/balance']);
	const sidebar = section(h.content, 'sidebar');
	sidebar.children[0].click();
	h.checkout.renderAttempt();
	assert.equal(section(h.content, 'sidebar'), sidebar);
	assert.equal(sidebar.children[0].attributes['aria-expanded'], 'true');
	assert.deepEqual(section(h.content, 'payment-actions').children.filter(c => c.href).map(c => c.href), [attempt.action.url]);
	assert.equal(h.back.href, 'https://example.test/checkout');
	assert.deepEqual(destinations, []);
	h.checkout.stopPolling();
});


test('a payment still being prepared is not reported as a failed status check', async () => {
	for (const [code, message] of [['SUBSCRIPTION_IN_PROGRESS', 'Preparing payment'], ['IDEMPOTENCY_KEY_IN_PROGRESS', 'Preparing payment'], ['UPSTREAM_UNAVAILABLE', 'Refresh delayed']]) {
		const h = harness();
		h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
		h.checkout.attempt = { attempt_id: id, status: 'pending', poll_after: 5, stale: true, last_error_code: code };
		h.checkout.request = async () => ({ data: h.checkout.attempt });
		await h.checkout.refreshAttempt(id);
		assert.equal(h.checkout.statusNode.textContent, message, code);
		h.checkout.stopPolling();
	}
});

test('a rate-limited payment says when it can be retried', async () => {
	for (const [retryAfter, hint] of [[29.2, 'Try again in 30 s'], [61, 'Try again in 2 min'], [600, 'Try again in 10 min']]) {
		const h = formHarness();
		h.requests[0].resolve({ data: { email_required: false, settlement_currencies: null } });
		await new Promise(setImmediate);
		const button = h.form.querySelector('button[type="submit"]');
		h.form.elements = [button];
		h.form.reportValidity = () => true;
		h.context.FormData = class { entries() { return [['plan_id', 'plan'], ['merchant_account_id', 'crypto']]; } };
		const submit = h.checkout.submit({ preventDefault() {}, currentTarget: h.form });
		h.requests.at(-1).reject(Object.assign(new Error('Busy.'), { status: 429, code: 'botsubscription_checkout_rate_limited', retryAfter }));
		await submit;
		assert.ok(JSON.stringify(h.checkout.statusNode, (key, value) => key === 'parentNode' ? undefined : value).includes('Busy. ' + hint), hint);
		assert.equal(button.disabled, true);
	}
});

test('manual checks respect backoff on stale WordPress reads and rate limits', async () => {
	const h = harness();
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	h.checkout.attempt = { attempt_id: id, status: 'pending', poll_after: 35, stale: true };
	h.checkout.request = async () => ({ data: h.checkout.attempt });
	await h.checkout.refreshAttempt(id, true);
	assert.ok(h.checkout.nextRefreshAt - Date.now() > 33000);
	assert.equal(h.checkout.refreshButton.disabled, true);
	h.checkout.request = async () => { throw Object.assign(new Error(), { retryAfter: 70 }); };
	await h.checkout.refreshAttempt(id);
	assert.ok(h.checkout.nextRefreshAt - Date.now() > 68000);
	h.checkout.stopPolling();
	assert.equal(h.timers.size, 0);
});

test('a crypto poll after ten minutes does not renew the manual button cooldown', async () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id);
	let now = Date.now();
	h.context.Date = class extends Date { static now() { return now; } };
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	const action = { type: 'crypto', expires_at: new Date(now + 1200000).toISOString() };
	const attempt = { attempt_id: id, status: 'action_required', poll_after: 60, action };
	h.checkout.attempt = attempt;
	h.checkout.renderAttempt();
	const panel = section(h.content, 'action');
	const requests = [];
	h.checkout.request = async (path, options) => { requests.push(options); return { data: attempt }; };
	h.checkout.refreshButton.click();
	h.checkout.refreshButton.click();
	await new Promise(setImmediate);
	assert.equal(requests.length, 1);
	assert.equal(requests[0].headers['X-BotSubscription-Refresh'], '1');
	assert.equal(h.checkout.refreshButton.disabled, true);
	assert.equal(h.checkout.refreshButton.textContent, 'Check again in 5 s');
	now += 5000;
	h.timers.get(h.checkout.statusRefreshTimer)();
	assert.equal(h.checkout.refreshButton.disabled, false);
	now += 610000;
	h.timers.get(h.checkout.pollTimer)();
	await new Promise(setImmediate);
	assert.equal(requests[1].headers, undefined);
	assert.equal(section(h.content, 'action'), panel);
	assert.equal(h.checkout.refreshButton.disabled, false);
	assert.ok(h.checkout.pollTimer);
	assert.equal(section(h.content, 'countdown').textContent, 'Next automatic check in 60 s');
	now += 700000;
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.pollTimer, null);
	assert.equal(h.checkout.refreshButton.disabled, false);
	h.checkout.request = async () => ({ data: { attempt_id: id, status: 'completed', poll_after: null } });
	h.checkout.refreshButton.click();
	await new Promise(setImmediate);
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
});

test('paused payment offers a status-only retry without creating another attempt', async () => {
	const h = harness();
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	h.checkout.attempt = { attempt_id: id, status: 'pending', poll_after: null };
	h.checkout.renderAttempt();
	assert.equal(h.timers.size, 0);
	const button = h.content.children[0];
	assert.equal(button.attributes['data-checkout-refresh'], 'true');
	const requests = [];
	let resolve;
	h.checkout.request = (path, options) => {
		requests.push({ path, options });
		return new Promise(done => { resolve = done; });
	};
	button.click();
	button.click();
	assert.equal(requests.length, 1);
	assert.equal(requests[0].path, '/attempts/' + id);
	assert.equal(requests[0].options.method, 'GET');
	resolve({ data: { attempt_id: id, status: 'completed', poll_after: null } });
	await new Promise(setImmediate);
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
	assert.equal(h.content.children.length, 1);
	assert.equal(h.content.children[0].type, 'button');
	assert.equal(h.timers.size, 0);
});

test('mismatched completion response cannot complete the active payment', async () => {
	const h = harness();
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	h.checkout.state = machine.STATES.PENDING;
	h.checkout.attempt = { attempt_id: id, status: 'pending', poll_after: 5 };
	h.checkout.request = async () => ({ data: { attempt_id: '40000000-0000-4000-8000-000000000002', status: 'completed', poll_after: null } });
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.state, machine.STATES.PENDING);
	assert.equal(h.checkout.attempt.attempt_id, id);
	assert.equal(h.checkout.attempt.status, 'pending');
	assert.equal(h.checkout.refreshButton.disabled, true);
	h.checkout.stopPolling();
	assert.equal(h.timers.size, 0);
});

test('server-submitting recovery is pending rather than a new browser submission', async () => {
	const h = harness();
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	h.checkout.request = async () => ({ data: { attempt_id: id, status: 'submitting', poll_after: 5 } });
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.state, machine.STATES.PENDING);
	h.checkout.stopPolling();
});

test('account unavailability stops scheduled checks and clears an active payment', async () => {
	const h = harness();
	h.checkout.bootstrapData = signedInBootstrap().data;
	h.checkout.state = machine.STATES.ACTION_REQUIRED;
	h.checkout.attempt = { attempt_id: id, status: 'action_required', poll_after: 5 };
	h.content.appendChild(node('a'));
	h.checkout.schedulePoll(5);
	h.checkout.request = async () => { throw Object.assign(new Error('Blocked'), { status: 403, code: 'botsubscription_checkout_account_unavailable' }); };
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.attempt, null);
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.status.textContent, 'Blocked');
	assert.equal(h.timers.size, 0);
	assert.equal(h.content.children.length, 0);
});

test('missing attempt clears stale provider actions before offering restart', async () => {
	const h = harness();
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	h.checkout.state = machine.STATES.ACTION_REQUIRED;
	h.checkout.attempt = { attempt_id: id, status: 'action_required', poll_after: 5 };
	const staleLink = node();
	h.content.appendChild(staleLink);
	h.checkout.request = async () => { throw Object.assign(new Error('Not found'), { code: 'botsubscription_checkout_attempt_not_found' }); };
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.state, machine.STATES.FAILED);
	assert.equal(h.checkout.attempt, null);
	assert.equal(h.content.children.includes(staleLink), false);
	assert.equal(h.content.children.length, 1);
});

test('component cleanup cancels every outstanding request', async () => {
	const h = harness();
	h.context.fetch = (url, options) => new Promise((resolve, reject) => {
		options.signal.addEventListener('abort', () => reject(new Error('Removed')));
	});
	const first = h.checkout.request('/requirements');
	const second = h.checkout.request('/payment-methods');
	h.checkout.stopPolling();
	await assert.rejects(first, /Unavailable/);
	await assert.rejects(second, /Unavailable/);
	assert.equal(h.checkout.requestControllers.size, 0);
	assert.equal(h.timers.size, 0);
});

test('cancelled status read cannot restart polling after a view change', async () => {
	const h = harness();
	h.checkout.bootstrapData = { polling_timeout_seconds: 600 };
	h.checkout.state = machine.STATES.PENDING;
	h.checkout.attempt = { attempt_id: id, status: 'pending', poll_after: 5 };
	h.context.fetch = (url, options) => new Promise((resolve, reject) => {
		options.signal.addEventListener('abort', () => reject(new Error('Cancelled')));
	});
	const pending = h.checkout.refreshAttempt(id);
	h.checkout.stopPolling();
	await pending;
	assert.equal(h.timers.size, 0);
	assert.equal(h.checkout.pollTimer, null);
	assert.equal(h.content.children.length, 0);
});

test('deadline also covers requests that never receive headers', async () => {
	const h = harness();
	h.context.fetch = (url, options) => new Promise((resolve, reject) => {
		options.signal.addEventListener('abort', () => reject(new Error('Request aborted')));
	});
	const result = h.checkout.request('/bootstrap');
	Array.from(h.timers.values())[0]();
	await assert.rejects(result, /Unavailable/);
	assert.equal(h.timers.size, 0);
});

test('successful transport returns data and clears its deadline', async () => {
	const h = harness();
	const payload = bootstrap();
	h.context.fetch = async () => ({ ok: true, json: async () => payload });
	assert.equal(await h.checkout.request('/bootstrap'), payload);
	assert.equal(h.timers.size, 0);
	assert.equal(h.checkout.requestControllers.size, 0);
});

test('malformed JSON fails safely and clears the deadline', async () => {
	const h = harness();
	h.context.fetch = async () => ({ ok: true, json: async () => { throw new SyntaxError('private response'); } });
	await assert.rejects(h.checkout.request('/bootstrap'), /^Error: Unavailable$/);
	assert.equal(h.timers.size, 0);
});

test('a provider return clears checkout parameters before bootstrap and waits for authoritative completion', async () => {
	const h = harness('https://example.test/checkout?lang=en&botsubscription_attempt=' + id + '&botsubscription_result=success&token=example&PayerID=buyer');
	assert.equal(h.window.location.href, 'https://example.test/checkout?lang=en');
	assert.equal(h.storage.size, 0);
	const pending = { attempt_id: id, status: 'action_required', action: { type: 'redirect', url: 'https://payments.example/hosted' }, can_cancel: true, poll_after: 5 };
	h.checkout.request = async path => path === '/bootstrap' ? signedInBootstrap() : { data: pending };
	await h.checkout.start();
	assert.equal(h.checkout.state, machine.STATES.PENDING);
	assert.equal(h.status.textContent, 'Checking payment');
	assert.equal(h.checkout.paymentContent().children.some(item => item.href || item.attributes['data-checkout-cancel']), false);
	assert.equal(h.storage.has('botsubscription_checkout_active_attempt'), false);
	h.checkout.request = async () => ({ data: { attempt_id: id, status: 'completed', poll_after: null } });
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.state, machine.STATES.COMPLETED);
	assert.equal(h.storage.size, 0);
});

test('native pages use assigned permalinks and legacy links move to the published page after login', async () => {
	const pageUrls = { checkout: 'https://example.test/shop/', documents: 'https://example.test/receipts/', balance: 'https://example.test/?page_id=9', billing: 'https://outside.example/' };
	const docs = harness(pageUrls.documents + '?bs_page=balance', [['botsubscription_checkout_active_attempt', id]], { pageUrls, pageRole: 'documents' });
	assert.equal(docs.checkout.recoveryAttemptId(), null);
	docs.checkout.bootstrapData = { authentication: { authenticated: true } };
	docs.checkout.renderNavigation();
	const links = section(section(docs.content, 'sidebar'), 'menu').children.filter(child => child.tag === 'a');
	assert.equal(links.some(link => link.attributes['aria-current']), false);
	assert.equal(links.find(link => link.attributes['data-page'] === 'balance').href, pageUrls.balance);
	assert.equal(links.some(link => link.attributes['data-page'] === 'billing'), false);
	for (const login of [false, true]) {
		const h = harness(pageUrls.checkout + (login ? '#exchange=' + 'x'.repeat(43) : '?bs_page=documents&token=ignored'), login ? [['botsubscription_checkout_login_page', 'documents']] : [], { pageUrls });
		const events = [];
		h.window.location.replace = href => events.push(href);
		h.checkout.completeLogin = async () => { events.push('login'); };
		await h.checkout.start();
		assert.deepEqual(events, login ? ['login', pageUrls.documents] : [pageUrls.documents]);
	}
});

test('pending website verification keeps memberships reachable without offering checkout', async () => {
	const h = formHarness();
	h.checkout.bootstrapData.website_pending = true;
	const balance = node();
	h.checkout.renderBalanceFunding(balance, 'USD');
	assert.equal(balance.children[0].tag, 'p');
	await h.checkout.renderReady();
	assert.equal(h.content.children.some(item => item.tag === 'form'), false);
	assert.equal(h.content.children.at(-1).href, 'https://example.test/checkout?bs_page=memberships');
});

test('checkout lists owned plans last as static cards and selects the first purchasable plan', async () => {
	const h = formHarness();
	const other = '40000000-0000-4000-8000-000000000002';
	const plans = [{ id, name: 'Pass', currency: 'USD' }, { id: other, name: 'Monthly', recurring: true, currency: 'USD' }];
	h.checkout.bootstrapData.plans = plans;
	h.checkout.csrfToken = 'synthetic';
	const pending = h.checkout.renderReady({ plan_id: id });
	assert.equal(h.content.children.some(item => item.tag === 'form'), false);
	const check = h.requests.at(-1);
	assert.equal(check.path, '/account/plan-availability');
	assert.equal(check.options.body, '{}');
	check.resolve({ data: { one_time: [id, other], recurring: [] } });
	await pending;
	const form = h.content.children.find(item => item.tag === 'form');
	assert.equal(form.querySelector('input[name="plan_id"]:checked').value, other);
	const planList = section(section(form, 'order'), 'plans');
	const card = section(planList, 'owned-plan');
	assert.equal(planList.children.at(-1), card);
	assert.equal(card.tag, 'div');
	assert.equal(card.href, undefined);
	assert.equal(card.querySelector('input'), null);
	assert.deepEqual(section(card, 'plan-body').children.map(item => item.textContent), ['Pass', 'You already have this plan']);
	assert.equal(section(card, 'owned-badge').textContent, 'Active');
	const all = h.checkout.renderReady();
	h.requests.at(-1).resolve({ data: { one_time: [id, other], recurring: [other] } });
	await all;
	assert.equal(h.content.children.some(item => item.tag === 'form'), false);
	assert.equal(h.content.children.at(-1).href, 'https://example.test/checkout?bs_page=memberships');
});

test('an unavailable account during plan checks clears the purchase form', async () => {
	const h = formHarness();
	h.checkout.csrfToken = 'synthetic';
	const pending = h.checkout.renderReady();
	h.requests.at(-1).reject(Object.assign(new Error('Account unavailable'), { code: 'botsubscription_checkout_account_unavailable' }));
	await pending;
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.checkout.bootstrapData.authentication.authenticated, false);
	assert.equal(h.content.children.length, 0);
	assert.equal(h.status.textContent, 'Account unavailable');
});

test('unavailable plan checks preserve authoritative checkout and ignore stale replies', async () => {
	for (const scenario of ['timeout', 'malformed', 'stale']) {
		const h = formHarness();
		h.checkout.csrfToken = 'synthetic';
		const pending = h.checkout.renderReady();
		if (scenario === 'stale') { h.checkout.stopPolling(); }
		if (scenario === 'timeout') { h.requests.at(-1).reject(new Error('Offline')); }
		else { h.requests.at(-1).resolve({ data: { one_time: ['invalid'], recurring: [] } }); }
		await pending;
		assert.equal(h.content.children.some(item => item.tag === 'form'), scenario !== 'stale');
	}
});

test('a cancel return checks the order once and restores the ordinary form unless payment completed', async () => {
	for (const status of ['action_required', 'pending', 'failed', 'cancelled', 'expired', 'completed']) {
		const h = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=cancelled');
		const data = { ...bootstrap().data, authentication: { authenticated: true, allowed_platforms: ['discord'], platform: 'discord' },
			plans: [{ id: 'other' }, { id: 'p' }], merchant_accounts: [{ id: 'card' }, { id: 'merchant', provider: 'paypal' }] };
		const requests = [];
		h.checkout.request = async path => {
			requests.push(path);
			return { data: path === '/bootstrap' ? data : { attempt_id: id, request_type: 'plan', status, poll_after: 5,
				can_cancel: true, action: { type: 'redirect', provider: 'stripe', url: 'https://payments.example/order' }, replacement: { plan_id: 'p', merchant_account_id: 'merchant' } } };
		};
		let form;
		h.checkout.renderPurchaseForm = (...args) => { form = args; };
		await h.checkout.start();
		const expected = ['/bootstrap', '/attempts/' + id, '/account/balance'];
		if (status !== 'completed') { expected.push('/account/plan-availability'); }
		assert.deepEqual(requests, expected);
		assert.ok(section(h.content, 'sidebar'));
		assert.equal(h.timers.size, 0);
		assert.equal(h.storage.size, 0);
		if (status === 'completed') {
			assert.equal(h.checkout.state, machine.STATES.COMPLETED);
			assert.equal(form, undefined);
		} else {
			assert.equal(h.checkout.state, machine.STATES.READY);
			assert.equal(form[0][0].id, 'other');
			assert.equal(form[1][0].id, 'card');
			assert.equal(form[2].plan_id, 'p');
			assert.equal(form[2].merchant_account_id, 'merchant');
			assert.equal(h.checkout.attempt, null);
		}
	}
});

test('a provider return stays pending until the status read confirms a plan purchase', async () => {
	const destination = 'https://example.test/memberships/';
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=success', [], { pageUrls: { memberships: destination } });
	const redirects = [];
	h.window.location.replace = url => redirects.push(url);
	h.checkout.bootstrapData = { authentication: { authenticated: true }, polling_timeout_seconds: 600 };
	let status = 'action_required';
	h.checkout.request = async path => {
		assert.equal(path, '/attempts/' + id);
		return { data: { attempt_id: id, request_type: 'plan', status, action: { type: 'redirect' }, poll_after: status === 'completed' ? null : 2 } };
	};
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.state, machine.STATES.PENDING);
	assert.equal(h.title.textContent, 'Payment pending');
	assert.equal(h.status.textContent, 'Checking payment');
	assert.equal(redirects.length, 0);
	assert.equal(h.storage.size, 0);
	status = 'completed';
	await h.checkout.refreshAttempt(id);
	h.checkout.renderAttempt();
	assert.deepEqual(redirects, [destination]);
	assert.equal(h.checkout.pollTimer, null);
	const key = 'botsubscription_checkout_received';
	assert.match(h.storage.get(key), /^\d+$/);
	const account = accountHarness();
	account.storage.set(key, h.storage.get(key));
	account.open('memberships');
	assert.equal(section(account.panel, 'receipt').textContent, 'Payment received');
	assert.equal(account.storage.has(key), false);
	account.open('memberships');
	assert.equal(section(account.panel, 'receipt'), undefined);
	account.storage.set(key, String(Date.now() - 61000));
	account.open('memberships');
	assert.equal(section(account.panel, 'receipt'), undefined);
});

test('unsuccessful top-up returns offer the assigned or fallback Balance page as the only payment action', () => {
	for (const status of ['failed', 'cancelled', 'expired']) {
		for (const pageUrls of [{ balance: 'https://example.test/wallet/' }, {}]) {
			const h = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=cancelled', [], { pageUrls });
			h.checkout.bootstrapData = signedInBootstrap().data;
			h.checkout.loadMenuBalance = () => {};
			h.checkout.attempt = { attempt_id: id, request_type: 'balance', status, poll_after: null };
			h.checkout.renderAttempt();
			const actions = section(h.content, 'payment-actions').children;
			assert.deepEqual(actions.map(action => action.href), [pageUrls.balance || 'https://example.test/checkout?bs_page=balance']);
		}
	}
});

test('top-ups, failed orders and signed-out returns never redirect to memberships', () => {
	for (const [request_type, status, authenticated] of [['balance', 'completed', true], ['plan', 'failed', true], ['plan', 'completed', false], ['balance', 'failed', false]]) {
		const h = accountHarness();
		h.checkout.bootstrapData.authentication.authenticated = authenticated;
		h.checkout.csrfToken = 'synthetic';
		const redirects = [];
		h.window.location.replace = url => redirects.push(url);
		h.checkout.attempt = { attempt_id: id, request_type, status, poll_after: null };
		h.checkout.renderAttempt();
		assert.equal(h.requests.length, authenticated ? 1 : 0);
		if (!authenticated || status === 'failed') {
			const actions = authenticated ? section(h.content, 'payment-actions') : h.content;
			assert.equal(actions.children[0].tag, 'button');
		}
		assert.deepEqual(redirects, []);
		assert.equal(h.storage.size, 0);
	}
});

test('a delayed cancellation status still offers a way back to plans', async () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=cancelled');
	h.checkout.request = async path => {
		if (path === '/bootstrap') { return signedInBootstrap(); }
		throw new Error('Timeout');
	};
	await h.checkout.start();
	assert.equal(h.back.href, 'https://example.test/checkout');
	assert.equal(h.checkout.attempt.status, 'pending');
	h.checkout.stopPolling();
});

test('a signed-out payment return logs in first and then checks the same payment', async () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=success');
	const paths = [];
	const destinations = [];
	h.window.location.assign = url => destinations.push(url);
	h.checkout.request = async path => {
		paths.push(path);
		return path === '/auth/login' ? { data: { authorization_url: 'https://login.example/start' } } : bootstrap();
	};
	await h.checkout.start();
	assert.deepEqual(paths, ['/bootstrap']);
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.status.textContent, 'Log in to check your payment');
	assert.equal(h.storage.size, 0);
	await h.checkout.beginLogin('discord', node());
	assert.equal(destinations.length, 1);
	const stored = [...h.storage];

	const cancelled = harness('https://example.test/checkout#error=cancelled', stored);
	assert.equal(cancelled.checkout.recoveryAttemptId(), id);
	assert.equal(cancelled.storage.size, 0);

	const visit = harness('https://example.test/checkout', stored);
	assert.equal(visit.checkout.recoveryAttemptId(), null);
	assert.equal(visit.storage.size, 0);

	const resumed = harness('https://example.test/checkout#exchange=' + 'x'.repeat(43), stored);
	const reads = [];
	resumed.checkout.completeLogin = async () => {};
	resumed.checkout.request = async path => {
		reads.push(path);
		return path === '/bootstrap' ? signedInBootstrap()
			: { data: { attempt_id: id, request_type: 'plan', status: 'action_required', action: { type: 'redirect', provider: 'paypal', url: 'https://payments.example/order' }, poll_after: 5 } };
	};
	await resumed.checkout.start();
	assert.deepEqual(reads.slice(0, 2), ['/bootstrap', '/attempts/' + id]);
	assert.equal(resumed.checkout.state, machine.STATES.PENDING);
	assert.equal(resumed.status.textContent, 'Checking payment');
	assert.equal(resumed.storage.size, 0);
	resumed.checkout.stopPolling();
});

test('an expired login stops payment checks and keeps the payment for after login', async () => {
	for (const state of [machine.STATES.PENDING, machine.STATES.ACTION_REQUIRED]) {
		const h = harness();
		h.checkout.bootstrapData = signedInBootstrap().data;
		h.checkout.state = state;
		h.checkout.attempt = { attempt_id: id, status: state, poll_after: 5 };
		let reads = 0;
		h.checkout.request = async () => {
			reads++;
			throw Object.assign(new Error('Please log in to continue.'), { code: 'botsubscription_checkout_authentication_required' });
		};
		await h.checkout.refreshAttempt(id);
		assert.equal(reads, 1);
		assert.equal(h.timers.size, 0);
		assert.equal(h.checkout.attempt, null);
		assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
		assert.equal(h.status.textContent, 'Log in to check your payment');
		assert.equal(h.content.children[0].attributes['data-login-platform'], 'discord');
		h.window.location.assign = () => {};
		h.checkout.csrfToken = 'replaced-in-another-tab';
		const tokens = [];
		h.checkout.request = async path => {
			tokens.push([path, h.checkout.csrfToken]);
			return { data: path === '/auth/context' ? { csrf_token: 'current' } : { authorization_url: 'https://login.example/start' } };
		};
		await h.checkout.beginLogin('discord', node());
		assert.deepEqual(tokens, [['/auth/context', 'replaced-in-another-tab'], ['/auth/login', 'current']]);
		const resumed = harness('https://example.test/checkout#exchange=' + 'x'.repeat(43), [...h.storage]);
		assert.equal(resumed.checkout.recoveryAttemptId(), id);
	}
});

test('each deliberate plan submission uses a fresh key and opens the returned provider only on submit', async () => {
	const h = harness();
	h.checkout.bootstrapData = { authentication: { authenticated: true, platform: 'discord' }, polling_timeout_seconds: 600, merchant_accounts: [] };
	h.checkout.state = machine.STATES.READY;
	h.context.FormData = class { entries() { return [['plan_id', 'p']]; } };
	const button = node();
	const form = { elements: [button], reportValidity: () => true, querySelector: () => button };
	const bodies = [];
	const destinations = [];
	h.window.location.assign = url => destinations.push(url);
	h.checkout.request = async (path, options) => {
		assert.equal(path, '/attempts');
		bodies.push(JSON.parse(options.body));
		if (bodies.length === 1) { throw Object.assign(new Error('Open'), { status: 409, code: 'botsubscription_checkout_purchase_in_progress', attemptId: id }); }
		return { data: { attempt_id: id, request_type: 'plan', status: 'action_required', action: { type: 'redirect', provider: 'paypal', url: 'https://payments.example/order' }, poll_after: 5 } };
	};
	await h.checkout.submit({ preventDefault() {}, currentTarget: form });
	assert.equal(section(h.status, 'issue').children[2].href, 'https://example.test/checkout?botsubscription_attempt=' + id);
	assert.equal(h.checkout.state, machine.STATES.READY);
	assert.equal(button.disabled, false);
	assert.equal(bodies.length, 1);
	assert.deepEqual(destinations, []);
	await h.checkout.submit({ preventDefault() {}, currentTarget: form });
	assert.equal(bodies.length, 2);
	assert.notEqual(bodies[0].idempotency_key, bodies[1].idempotency_key);
	assert.ok(bodies.every(body => !('replace_attempt_id' in body)));
	h.checkout.renderAttempt();
	assert.deepEqual(destinations, ['https://payments.example/order']);
	assert.deepEqual(section(h.content, 'payment-actions').children.filter(child => child.href).map(child => child.href), ['https://payments.example/order']);
	h.checkout.stopPolling();
});

test('a hosted payment shows the plan and provider without implying the current list price is owed', async () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id);
	Object.assign(h.window.BotSubscriptionCheckoutConfig.messages, {
		actionTitle: 'Complete your payment', action_required: 'Your payment isn’t finished yet.', pending: 'Waiting for payment…',
		continuePayment: 'Continue to payment', redirectPrompt: 'You’ll complete your payment with %s.', redirectGeneric: 'You’ll complete your payment with the payment provider.'
	});
	const plan = { id: '30303030-3030-4030-8030-303030303030', name: 'Season Pass', price_formatted: '$75.00', currency: 'USD' };
	const account = { id: '40404040-4040-4040-8040-404040404040', provider: 'paypal', label: 'PayPal', environment: 'production' };
	h.checkout.bootstrapData = { authentication: { authenticated: true, platform: 'discord' }, polling_timeout_seconds: 600, plans: [plan], merchant_accounts: [account] };
	h.checkout.attempt = { attempt_id: id, request_type: 'plan', plan_id: plan.id, merchant_account_id: account.id, status: 'action_required', poll_after: 5, action: { type: 'redirect', provider: 'paypal', url: 'https://payments.example/order' } };
	h.checkout.renderAttempt();
	const panel = section(h.content, 'payment-actions');
	assert.equal(panel.attributes['data-payment-action'], 'redirect');
	assert.equal(h.title.textContent, 'Complete your payment');
	const summary = panel.children[0];
	assert.equal(summary.attributes['data-provider'], 'paypal');
	assert.equal(summary.children[0].children[0].textContent, 'Season Pass');
	assert.equal(summary.children[0].children[1].textContent, 'PayPal');
	assert.equal(summary.children.length, 1);
	assert.equal(panel.children[1].textContent, 'Waiting for payment…');
	assert.deepEqual(panel.children.filter(child => child.href).map(child => child.href), ['https://payments.example/order']);
	assert.equal(panel.children[3].textContent, 'You’ll complete your payment with PayPal.');
	const link = panel.children[2];
	link.focus();
	h.checkout.request = async () => ({ data: { ...h.checkout.attempt } });
	await h.checkout.refreshAttempt(id);
	assert.equal(panel.children[2], link);
	assert.equal(link.focused, true);
	assert.equal(link.attributes['aria-busy'], undefined);
	for (const moved of [false, true]) {
		h.context.document.activeElement = h.checkout.refreshButton;
		const poll = h.checkout.refreshAttempt(id);
		h.context.document.activeElement = moved ? link : null;
		await poll;
		assert.equal(Boolean(h.checkout.refreshButton.focused), !moved);
	}
	const before = new Set(h.timers.keys());
	link.click();
	assert.equal(link.attributes['aria-busy'], 'true');
	const fallback = [...h.timers.keys()].filter(key => !before.has(key));
	assert.equal(fallback.length, 1);
	h.timers.get(fallback[0])();
	assert.equal(link.attributes['aria-busy'], 'false');
	h.checkout.request = async () => ({ data: { ...h.checkout.attempt, action: { ...h.checkout.attempt.action, url: 'https://payments.example/new' } } });
	await h.checkout.refreshAttempt(id);
	assert.equal(panel.children[2].href, 'https://payments.example/new');
	h.checkout.attempt = { ...h.checkout.attempt, status: 'pending', action: { type: 'none' } };
	h.checkout.renderAttempt();
	assert.equal(panel.attributes['data-payment-action'], '');
	h.checkout.stopPolling();
});

test('automatic pending checks restore the status button and respect focus outside checkout', async () => {
	const h = harness();
	h.checkout.bootstrapData = signedInBootstrap().data;
	h.checkout.state = machine.STATES.PENDING;
	h.checkout.attempt = { attempt_id: id, request_type: 'plan', status: 'pending', action: { type: 'none' }, poll_after: 5 };
	h.checkout.renderAttempt();
	h.context.document.activeElement = h.checkout.refreshButton;
	h.checkout.request = async () => ({ data: { ...h.checkout.attempt } });
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.refreshButton.focused, true);
	h.context.document.activeElement = node('input');
	h.checkout.request = async () => ({ data: { ...h.checkout.attempt, status: 'failed', poll_after: null } });
	await h.checkout.refreshAttempt(id);
	assert.equal(h.checkout.state, machine.STATES.FAILED);
	assert.ok(!h.status.focused);
});

test('checkout conflicts release the rejected key and link to the relevant page', async () => {
	for (const code of ['duplicate_active_subscription', 'duplicate_active_membership', 'purchase_in_progress']) {
		const h = harness();
		h.checkout.state = machine.STATES.READY;
		h.context.FormData = class { entries() { return []; } };
		const submit = node();
		const form = { elements: [submit], reportValidity: () => true, querySelector: () => submit };
		let busyDuringRequest;
		h.checkout.request = async () => {
			busyDuringRequest = submit.attributes['aria-busy'];
			throw Object.assign(new Error('Conflict'), { status: 409, code: 'botsubscription_checkout_' + code });
		};
		await h.checkout.submit({ preventDefault() {}, currentTarget: form });
		assert.equal(busyDuringRequest, 'true');
		assert.equal(submit.attributes['aria-busy'], 'false');
		assert.equal(h.storage.size, 0);
		const issue = section(h.status, 'issue');
		if (code === 'purchase_in_progress') {
			assert.equal(issue.children[2].href, 'https://example.test/checkout?bs_page=memberships');
		} else {
			assert.equal(issue.children[0].textContent, 'Membership already active');
			assert.equal(issue.children[2].href, 'https://example.test/checkout?bs_page=memberships');
		}
		assert.equal(submit.disabled, false);
	}
});

test('an unverified interrupted purchase points to Memberships without retrying payment', async () => {
	const h = harness();
	h.checkout.state = machine.STATES.READY;
	h.context.FormData = class { entries() { return []; } };
	const submit = node();
	const form = { elements: [submit], reportValidity: () => true, querySelector: () => submit };
	const paths = [];
	h.checkout.request = async path => {
		paths.push(path);
		if (paths.length === 1) { throw Object.assign(new Error('Timeout'), { status: 504 }); }
		throw Object.assign(new Error('Could not verify'), { status: 409, code: 'botsubscription_checkout_purchase_in_progress' });
	};
	await h.checkout.submit({ preventDefault() {}, currentTarget: form });
	assert.deepEqual(paths, ['/attempts', '/attempts/lookup']);
	assert.equal(section(h.status, 'issue').children[2].href, 'https://example.test/checkout?bs_page=memberships');
	assert.equal(h.storage.size, 0);
});

test('unrecognized hosted methods retain their payment action and unrelated page tokens are untouched', () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=' + id + '&botsubscription_result=cancelled&token=example');
	assert.equal(h.window.location.search, '');
	assert.equal(h.checkout.recoveryAttemptId(), id);
	h.checkout.bootstrapData = bootstrap().data;
	h.checkout.attempt = { attempt_id: id, status: 'action_required', action: { type: 'redirect', url: 'https://payments.example/hosted' }, poll_after: 5 };
	h.checkout.renderAttempt();
	assert.deepEqual(hostedPaymentLinks(h.content), ['https://payments.example/hosted']);
	const unrelated = harness('https://example.test/checkout?token=unrelated');
	assert.equal(unrelated.window.location.search, '?token=unrelated');
});

test('invalid URL and stored recovery IDs do not suppress the login form', async () => {
	const h = harness('https://example.test/checkout?botsubscription_attempt=invalid', [['botsubscription_checkout_active_attempt', 'invalid']]);
	h.checkout.request = async () => bootstrap();
	await h.checkout.start();
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.content.children[0].textContent, 'Discord');
	assert.equal(h.storage.size, 0);
});

test('ordinary checkout ignores server and tab recovery hints, including after a cancelled order', async () => {
	const h = harness('https://example.test/checkout', [['botsubscription_checkout_active_attempt', id], ['botsubscription_checkout_cancel_return', id]]);
	const paths = [];
	h.checkout.request = async path => {
		paths.push(path);
		return { data: { ...bootstrap().data, authentication: { authenticated: true, allowed_platforms: ['discord'], platform: 'discord' }, active_attempt_id: id, active_plan_attempt_id: id } };
	};
	await h.checkout.start();
	assert.deepEqual(paths, ['/bootstrap', '/account/balance']);
	assert.equal(h.checkout.state, machine.STATES.READY);
	assert.equal(h.storage.size, 0);
});

test('incomplete bootstrap gives a working retry instead of an empty login gate', async () => {
	const h = harness();
	h.checkout.request = async () => ({ data: {} });
	await h.checkout.start();
	assert.equal(h.checkout.state, machine.STATES.CONFIGURATION_ERROR);
	assert.equal(h.status.textContent, 'Incomplete login settings');
	h.checkout.request = async () => bootstrap();
	h.content.children[0].click();
	await new Promise(setImmediate);
	assert.equal(h.checkout.state, machine.STATES.UNAUTHENTICATED);
	assert.equal(h.status.focused, true);
});

test('upstream failure preserves safe reference and delays manual retry', async () => {
	const h = harness();
	h.context.fetch = async () => ({ ok: false, json: async () => ({ code: 'upstream_error', message: 'Temporarily busy', data: { request_id: id, retry_after_seconds: 120 } }) });
	await h.checkout.start();
	assert.equal(h.checkout.state, machine.STATES.CONFIGURATION_ERROR);
	assert.match(h.content.children[0].textContent, new RegExp(id));
	const retry = h.content.children.at(-1);
	assert.equal(retry.disabled, true);
	assert.equal(h.timers.size, 1);
	Array.from(h.timers.values())[0]();
	assert.equal(retry.disabled, false);
});

test('wrapped checkout rejections recover a valid HTTP error status only on successful transport', async () => {
	for (const [status, wrapped, expected] of [[200, 422, 422], [200, 503, 503], [502, 422, 502], [200, '422', 200], [200, 600, 200]]) {
		const h = harness();
		h.context.fetch = async () => ({ ok: status === 200, status, json: async () => ({
			code: 'botsubscription_checkout_refused', data: { status: wrapped, hosted_plan_rejected: true }
		}) });
		await assert.rejects(h.checkout.request('/attempts'), error => error.status === expected && error.hostedPlanRejected);
	}
});

test('an error envelope under HTTP 200 is not treated as successful bootstrap data', async () => {
	const h = harness();
	h.context.fetch = async () => ({ ok: true, json: async () => ({ code: 'botsubscription_checkout_upstream_error', message: 'Temporarily busy', data: { status: 530, request_id: id, retry_after_seconds: 120 } }) });
	await h.checkout.start();
	assert.equal(h.checkout.state, machine.STATES.CONFIGURATION_ERROR);
	assert.equal(h.status.textContent, 'Temporarily busy');
	assert.match(h.content.children[0].textContent, new RegExp(id));
});

test('ordinary heading anchors do not start a login callback', () => {
	for (const anchor of ['message', 'error', 'exchange', 'message&section=two']) {
		const h = harness('https://example.test/checkout#' + anchor);
		assert.equal(h.window.location.hash, '#' + anchor);
	}
	for (const assignment of ['message=', 'error=', 'exchange=', '%65rror=cancelled']) {
		assert.equal(harness('https://example.test/checkout#' + assignment).window.location.hash, '');
	}
});

test('a removed checkout does not bootstrap after an interrupted exchange', async () => {
	const h = harness('https://example.test/checkout#exchange=' + 'x'.repeat(43));
	const requests = [];
	h.checkout.request = async path => {
		requests.push(path);
		if (path === '/auth/context') { return { data: { csrf_token: 'synthetic' } }; }
		h.checkout.stopPolling();
		throw new Error('Removed');
	};
	await h.checkout.start();
	assert.deepEqual(requests, ['/auth/context', '/auth/exchange']);
	assert.equal(h.timers.size, 0);
});

test('login sends the callback project only for scoped keys and clears the fragment', async () => {
	const key = 'x'.repeat(43);
	for (const suffix of ['', '&projectId=' + id]) {
		const h = harness('https://example.test/checkout#exchange=' + key + suffix);
		assert.equal(h.window.location.href, 'https://example.test/checkout');
		const exchanges = [];
		h.checkout.request = async (path, options) => {
			if (path === '/auth/context') return { data: { csrf_token: 'synthetic' } };
			if (path === '/auth/exchange') exchanges.push(JSON.parse(options.body));
			return bootstrap();
		};
		await h.checkout.start();
		assert.deepEqual(exchanges, [suffix ? { key, project_id: id } : { key }]);
	}
});

test('login returns distinguish cancellation, temporary errors and account conflicts without echoing provider text', async () => {
	for (const [fragment, message] of [
		['error=cancelled', 'Login cancelled'],
		['error=cancelled&exchange=' + 'x'.repeat(43), 'Login cancelled'],
		['error=CONFLICT&federationReason=RATE_LIMITED', 'Try again later'],
		['error=CONFLICT&federationReason=UNAVAILABLE', 'Try again later'],
		['error=CONFLICT&federationHandle=synthetic', 'Review account'],
		['error=CONFLICT', 'Review account'],
		['error=unknown', 'Try again later'],
		['exchange=malformed', 'Link expired'],
		['exchange=' + 'x'.repeat(43) + '&projectId=', 'Link expired'],
		['exchange=' + 'x'.repeat(43) + '&projectId=' + id + '&projectId=' + id, 'Link expired'],
		['exchange=' + 'x'.repeat(43) + '&exchange=' + 'y'.repeat(43), 'Link expired']
	]) {
		const h = harness('https://example.test/checkout?plan=one#' + fragment + '&message=private');
		assert.equal(h.window.location.href, 'https://example.test/checkout?plan=one');
		const requests = [];
		h.checkout.request = async path => { requests.push(path); return bootstrap(); };
		await h.checkout.start();
		assert.deepEqual(requests, ['/bootstrap']);
		assert.equal(h.status.textContent, message);
		assert.equal(h.content.children[0].disabled, false);
	}
});

test('login initialization failure displays its safe diagnostic reference', async () => {
	const h = harness();
	h.checkout.request = async () => { throw Object.assign(new Error('Login rejected'), { requestId: id }); };
	const button = node();
	await h.checkout.beginLogin('discord', button);
	assert.match(h.status.textContent, new RegExp(id));
	assert.equal(button.disabled, false);
});

test('known login rejection disables login before a click and shows the reference', () => {
	const h = harness();
	h.checkout.bootstrapData = bootstrap().data;
	h.checkout.bootstrapData.login_readiness = { blocked: true, message: 'Login configuration rejected', request_id: id };
	h.checkout.renderLogin();
	assert.equal(h.content.children[0].disabled, true);
	assert.match(h.status.textContent, /Login configuration rejected/);
	assert.match(h.status.textContent, new RegExp(id));
});

test('local HTTP warning does not block a backend that may permit development login', () => {
	const h = harness();
	h.checkout.bootstrapData = bootstrap().data;
	h.checkout.bootstrapData.login_readiness = { blocked: false, message: 'Local HTTP requires backend permission' };
	h.checkout.renderLogin();
	assert.equal(h.content.children[0].disabled, false);
	assert.match(h.status.textContent, /Local HTTP/);
});

test('a configuration rejection keeps the login button disabled', async () => {
	const h = harness();
	h.checkout.request = async () => { throw Object.assign(new Error('Login rejected'), { code: 'botsubscription_checkout_login_initialization_rejected' }); };
	const button = node();
	await h.checkout.beginLogin('discord', button);
	assert.equal(button.disabled, true);
});

test('a specific login error survives the local readiness warning', () => {
	const h = harness();
	h.checkout.bootstrapData = bootstrap().data;
	h.checkout.bootstrapData.login_readiness = { blocked: false, message: 'Local HTTP needs permission' };
	h.checkout.renderLogin('This login link expired');
	assert.equal(h.status.textContent, 'This login link expired');
	assert.equal(h.content.children[0].textContent, 'Local HTTP needs permission');
	assert.equal(h.content.children.at(-1).disabled, false);
});

test('bootstrap cooldown enables retry without automatically starting login', () => {
	const h = harness();
	h.checkout.bootstrapData = bootstrap().data;
	h.checkout.bootstrapData.login_readiness = { blocked: true, code: 'LOGIN_INITIALIZATION_REJECTED', message: 'Rejected', retry_after_seconds: 120 };
	h.checkout.renderLogin();
	const button = h.content.children[0];
	assert.equal(button.disabled, true);
	assert.equal(h.timers.size, 1);
	Array.from(h.timers.values())[0]();
	assert.equal(button.disabled, false);
	assert.equal(h.status.textContent, 'You can retry login now');
	assert.equal(h.checkout.retryTimer, null);
});

test('login rejection and rate limiting both honor retry delays', async () => {
	for (const code of ['botsubscription_checkout_login_initialization_rejected', 'botsubscription_checkout_rate_limited']) {
		const h = harness();
		let requests = 0;
		h.checkout.request = async () => { requests++; throw Object.assign(new Error('Wait'), { code, retryAfter: 120 }); };
		const button = node();
		await h.checkout.beginLogin('discord', button);
		assert.equal(button.disabled, true);
		assert.equal(h.timers.size, 1);
		Array.from(h.timers.values())[0]();
		assert.equal(button.disabled, false);
		assert.equal(requests, 1);
	}
});

test('cleanup cancels the login retry timer', () => {
	const h = harness();
	const button = node();
	h.checkout.allowLoginRetry(button, 120);
	h.checkout.stopPolling();
	assert.equal(h.timers.size, 0);
	assert.equal(h.checkout.retryTimer, null);
	assert.equal(button.disabled, true);
});

test('a failed single-use exchange is not repeated on retry or by a second checkout', async () => {
	const h = harness();
	let exchanges = 0;
	h.checkout.request = async (url) => {
		if (url === '/auth/context') return { data: { csrf_token: 'synthetic' } };
		exchanges++;
		throw new Error('Exchange uncertain');
	};
	await assert.rejects(h.checkout.completeLogin('synthetic-key'), /Exchange uncertain/);
	await assert.rejects(h.checkout.completeLogin('synthetic-key'), /Exchange uncertain/);
	const second = new h.window.TestCheckout(h.checkout.root);
	await assert.rejects(second.completeLogin('synthetic-key'), /Exchange uncertain/);
	assert.equal(exchanges, 1);
});
