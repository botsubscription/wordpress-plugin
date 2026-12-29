'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '../..');
const checkout = fs.readFileSync(path.join(root, 'assets/js/checkout.js'), 'utf8');
const renderer = fs.readFileSync(path.join(root, 'includes/Frontend/Renderer.php'), 'utf8');
const template = fs.readFileSync(path.join(root, 'templates/checkout.php'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'assets/css/checkout.css'), 'utf8');
const editor = fs.readFileSync(path.join(root, 'blocks/checkout/editor.js'), 'utf8');
const block = JSON.parse(fs.readFileSync(path.join(root, 'blocks/checkout/block.json'), 'utf8'));

test('public rendering exposes accessible status and labeling primitives', () => {
	assert.match(template, /role="status"/);
	assert.match(template, /aria-live="polite"/);
	assert.match(template, /aria-labelledby=/);
	assert.match(checkout, /document\.createElement\('label'\)/);
	assert.match(checkout, /\.htmlFor = id/);
	assert.match(checkout, /image\.alt = config\.messages\.paymentQrAlt/);
});

test('remote content is rendered as text and never injected as HTML', () => {
	assert.doesNotMatch(checkout, /innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\s*\(|new Function/);
	assert.match(checkout, /node\.textContent = value/);
	assert.match(checkout, /new URL\(window\.location\.href\)/);
});

test('OAuth callback material is consumed once without browser token storage', () => {
	assert.match(checkout, /fragment = window\.location\.hash\.slice\(1\)/);
	assert.match(checkout, /new URLSearchParams\(fragment\)/);
	assert.match(checkout, /assigned\.has\('message'\)/);
	assert.doesNotMatch(checkout, /\.get\('message'\)/);
	assert.match(checkout, /window\.history\.replaceState\([^;]+window\.location\.pathname \+ window\.location\.search\)/);
	assert.match(checkout, /this\.request\('\/auth\/exchange'/);
	assert.match(checkout, /this\.request\('\/auth\/login'/);
	assert.doesNotMatch(checkout, /localStorage|authentication\.token|customer_token|customerToken/);
});

test('checkout renders a mandatory project-platform login gate and local logout', () => {
	assert.match(checkout, /machine\.STATES\.UNAUTHENTICATED/);
	assert.match(checkout, /authentication\.allowed_platforms/);
	assert.match(checkout, /config\.messages\.loginWithDiscord/);
	assert.match(checkout, /config\.messages\.loginWithTelegram/);
	assert.match(checkout, /this\.request\('\/auth\/logout'/);
});

test('every checkout message reference is provided by the localized configuration', () => {
	const references = new Set(Array.from(checkout.matchAll(/config\.messages\.([A-Za-z0-9_]+)/g), (match) => match[1]));
	const definitions = new Set(Array.from(renderer.matchAll(/'([A-Za-z0-9_]+)'\s*=>\s*__\s*\(/g), (match) => match[1]));

	for (const reference of references) {
		assert.ok(definitions.has(reference), `Missing localized message: ${reference}`);
	}
});

test('block metadata defines only public presentation attributes', () => {
	assert.equal(block.apiVersion, 3);
	assert.equal(block.name, 'botsubscription/checkout');
	assert.deepEqual(Object.keys(block.attributes).sort(), ['compact', 'showTitle']);
	assert.equal(block.attributes.compact.type, 'boolean');
	assert.equal(block.attributes.showTitle.type, 'boolean');
	assert.equal(block.supports.html, false);
	assert.equal(block.supports.customClassName, true);
	assert.equal(block.supports.color.background, true);
	assert.equal(block.supports.spacing.padding, true);
	assert.equal(block.supports.typography.fontSize, true);
	assert.equal(block.supports.__experimentalBorder.radius, true);
	assert.match(editor, /useBlockProps/);
	assert.equal(block.editorStyle, 'botsubscription-checkout');
	assert.equal(block.style, undefined, 'Classic themes would load a front-end block style on every page.');
});

test('provider-only network control remains hidden and disabled without capabilities', () => {
	assert.match(checkout, /account\.supported_networks/);
	assert.match(checkout, /networkSelect\.wrapper\.hidden = !networks\.length/);
	assert.match(checkout, /networkSelect\.select\.disabled = !networks\.length/);
	assert.match(styles, /\.botsubscription-checkout \[hidden\][^{]*\{[^}]*display:\s*none\s*!important/s);
});

test('checkout exposes WordPress-native visual extension points', () => {
	assert.match(renderer, /locate_template\( 'botsubscription-checkout\/checkout\.php'/);
	assert.match(renderer, /botsubscription_checkout_template_path/);
	assert.match(renderer, /botsubscription_checkout_before/);
	assert.match(renderer, /botsubscription_checkout_after/);
	assert.match(checkout, /wp-element-button/);
	assert.match(styles, /--botsubscription-checkout-accent/);
});
