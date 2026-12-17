'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../blocks/checkout/editor.js'), 'utf8');

function preview(mode, attributes = { compact: false, showTitle: true }) {
	let block;
	let selected = mode;
	const saved = [];
	const context = { window: { wp: {
		blocks: { registerBlockType(name, definition) { block = definition; } },
		blockEditor: { InspectorControls: 'InspectorControls', useBlockProps: props => props },
		components: { PanelBody: 'PanelBody', ToggleControl: 'ToggleControl', SelectControl: 'SelectControl' },
		element: {
			Fragment: 'Fragment', useState: () => [mode, value => { selected = value; }],
			createElement: (type, props, ...children) => ({ type, props: props || {}, children })
		},
		i18n: { __: value => value }
	} } };
	vm.runInNewContext(source, context);
	const tree = block.edit({ attributes, setAttributes: value => saved.push(value) });
	const nodes = [];
	function walk(value) {
		if (!value || typeof value !== 'object') return;
		nodes.push(value);
		value.children.forEach(walk);
	}
	walk(tree);
	return { tree, nodes, saved, selected: () => selected, block };
}

test('editor state selection changes only preview state, not published attributes', () => {
	const view = preview('plans');
	view.nodes.find(node => node.type === 'SelectControl').props.onChange('login');
	assert.equal(view.selected(), 'login');
	assert.equal(view.saved.length, 0);
	assert.equal(view.block.save(), null);
});

for (const mode of ['plans', 'login', 'pending']) {
	test(`editor ${mode} preview is labeled and cannot submit payments or login`, () => {
		const view = preview(mode);
		assert.ok(view.nodes.some(node => node.props['data-checkout-state'] === ({ plans: 'ready', login: 'unauthenticated', pending: 'pending' })[mode]));
		assert.match(JSON.stringify(view.tree), /sample content only/);
		assert.ok(!view.nodes.some(node => node.type === 'form' || node.props.onSubmit));
		for (const node of view.nodes.filter(node => ['input', 'select', 'button'].includes(node.type))) {
			assert.equal(node.props.disabled, true);
			assert.equal(node.props.onClick, undefined);
		}
	});
}

test('editor display controls preserve public styling hooks', () => {
	const view = preview('plans', { compact: true, showTitle: false });
	assert.ok(view.nodes.some(node => node.props.className?.includes('botsubscription-checkout--compact')));
	assert.ok(!view.nodes.some(node => node.type === 'h2'));
	assert.ok(view.nodes.some(node => node.props.className === 'botsubscription-checkout__plans'));
	assert.ok(view.nodes.some(node => node.props['data-layout'] === 'single'));
	assert.deepEqual(view.nodes.filter(node => node.type === 'a').map(node => node.props['data-page']),
		['checkout', 'memberships', 'payment-methods', 'payment-history', 'balance']);
	assert.ok(!view.nodes.some(node => node.type === 'a' && node.props.href));
});
