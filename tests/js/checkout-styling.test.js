'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const styles = fs.readFileSync(path.join(__dirname, '../../assets/css/checkout.css'), 'utf8');

test('text input sizing excludes native radio and checkbox controls', () => {
	assert.match(styles, /input:not\(\[type="radio"\]\):not\(\[type="checkbox"\]\),\s*\.botsubscription-checkout select/);
});

test('keyboard focus uses foreground contrast rather than inverse button text', () => {
	assert.match(styles, /:is\(input, select, textarea, button, summary, a\):focus-visible\s*\{\s*outline: 3px solid var\(--botsubscription-checkout-text\);/);
	assert.match(styles, /@media \(forced-colors: active\)[\s\S]*outline-color: Highlight;/);
});

test('pointer focus resets theme outlines while keyboard focus moves to the whole choice', () => {
	assert.match(styles, /:is\(input, select, textarea, button, summary, a\):focus:not\(:focus-visible\) \{ outline: none;/);
	assert.match(styles, /@supports selector\(label:has\(input:focus-visible\)\)[\s\S]*label:has\(> input\[type="radio"\]:focus-visible\)[\s\S]*__field:has\(> input\[type="checkbox"\]:focus-visible\) \{\s*outline: 3px solid/);
});

test('multiple plans use two columns only when enough space is available', () => {
	assert.match(styles, /@container [^\n]*min-width: 61rem[\s\S]*__plans:not\(\[data-single\]\) \{ grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/);
	assert.match(styles, /__plans:not\(\[data-single\]\) > :last-child:nth-child\(even\) \{ grid-column: 1\/-1; \}/);
});

test('checkout layout allows long translated content to wrap', () => {
	assert.match(styles, /\.botsubscription-checkout__authentication\s*\{[^}]*grid-template-columns: auto minmax\(0, 1fr\);/);
	assert.match(styles, /\.botsubscription-checkout__field\s*\{[^}]*min-width: 0;/);
	assert.match(styles, /a\.wp-element-button\s*\{[^}]*max-width: 100%;[^}]*white-space: normal;/);
	assert.match(styles, /__payment-methods\s*\{[^}]*min-width: 0;/);
});

test('account navigation adapts to block width and preserves the current page marker', () => {
	assert.match(styles, /@container \(min-width: 52rem\)[\s\S]*grid-template-columns: 15rem minmax\(0, 1fr\)/);
	assert.match(styles, /__menu-toggle\[aria-expanded="false"\] \+ \.botsubscription-checkout__menu \{ display: none/);
	assert.match(styles, /__menu a\[aria-current\]/);
	assert.match(styles, /@container \(max-width: 31.99rem\)[\s\S]*grid-template-columns: minmax\(0, 1fr\)/);
	assert.match(styles, /grid-row: 1 \/ 2;/);
});

test('selecting a menu link does not change label weight or reserve space for a marker', () => {
	const selected = styles.match(/\.botsubscription-checkout__menu a\[aria-current\] \{([^}]+)\}/);
	assert.ok(selected);
	assert.doesNotMatch(selected[1], /font-weight|padding|gap|width/);
	assert.doesNotMatch(styles, /__menu a\[aria-current\]::after/);
});

test('the default checkout palette shares the administration brand blues', () => {
	const admin = fs.readFileSync(path.join(__dirname, '../../assets/css/admin.css'), 'utf8');
	const adminAccent = admin.match(/--bs-accent: (#[0-9a-f]{6});/)?.[1];

	assert.ok(adminAccent);
	assert.match(styles, new RegExp(`--botsubscription-checkout-accent: ${adminAccent};`));
	assert.match(styles, new RegExp(`--botsubscription-checkout-action: ${adminAccent};`));
	assert.doesNotMatch(styles, /#102536|#075650|#084c4c|#b5fbe3/i);
});

test('theme motion is suppressed inside checkout when reduced motion is requested', () => {
	assert.match(styles, /@media \(prefers-reduced-motion: reduce\)[\s\S]*animation-iteration-count: 1 !important;/);
});

test('payment choices reserve label space and drop initials in narrow checkout blocks', () => {
	assert.match(styles, /__merchants > div \{\s*grid-template-columns: repeat\(auto-fit, minmax\(min\(100%, 14.5rem\), 1fr\)\)/);
	assert.match(styles, /@container \(max-width: 17.99rem\)[\s\S]*__merchants label::before \{ display: none; \}/);
});

test('payment providers use a generic icon and no bundled third-party artwork', () => {
	assert.doesNotMatch(styles, /\[data-provider="[a-z]+"\]/);
	assert.match(styles, /--bs-card: url\("data:image\/svg\+xml,/);
	for (const surface of ['li[data-provider]::before', '__payment-summary[data-provider]::before']) {
		const rule = styles.slice(styles.indexOf(surface));
		assert.match(rule.slice(0, rule.indexOf('}')), /var\(--bs-logo, var\(--bs-card\)\)/, surface);
	}
});
