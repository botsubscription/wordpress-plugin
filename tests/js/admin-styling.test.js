'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '../..');
const styles = fs.readFileSync(path.join(root, 'assets/css/admin.css'), 'utf8');
const viewsDirectory = path.join(root, 'includes/Admin/views');
const views = Object.fromEntries(
	fs.readdirSync(viewsDirectory).map((file) => [path.basename(file, '.php'), fs.readFileSync(path.join(viewsDirectory, file), 'utf8')])
);
const page = fs.readFileSync(path.join(root, 'includes/Admin/AdminPage.php'), 'utf8');

function declarations(selector) {
	const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
	const match = styles.match(new RegExp(`(?:^|\\n)${escaped} \\{([^}]+)\\}`));
	assert.ok(match, `missing rule for ${selector}`);

	return match[1];
}

test('administration screens fill the WordPress content area', () => {
	const wrapper = declarations('.botsubscription-checkout-admin');

	assert.doesNotMatch(wrapper, /max-width/);
	assert.match(wrapper, /display: flex;\s*flex-direction: column;\s*gap: var\(--bs-gap\);/);
	assert.match(styles, /\.botsubscription-checkout-admin > \* \{ margin-block: 0; \}/);
});

test('pointer clicks leave no focus ring while keyboard focus draws one', () => {
	const targets = ':is(a, button, summary, pre, input, select, textarea, .button)';

	assert.match(declarations(`.botsubscription-checkout-admin ${targets}:focus:not(:focus-visible)`), /outline: 0;\s*box-shadow: none;/);
	assert.match(declarations(`.botsubscription-checkout-admin ${targets}:focus-visible`), /outline: 2px solid var\(--bs-focus\);\s*outline-offset: 2px;/);
});

test('button labels and icons share one center line in every state', () => {
	const button = styles.match(/\.botsubscription-checkout-admin\.wrap \.button,\s*\.botsubscription-checkout-admin\.wrap \.button:is\(:hover, :focus, :active\) \{([^}]+)\}/);

	assert.ok(button);
	assert.match(button[1], /display: inline-flex;\s*align-items: center;/);
	assert.match(button[1], /min-height: var\(--bs-control\);/);
	assert.match(declarations('.botsubscription-checkout-admin.wrap .button > .dashicons'), /line-height: 1;/);
});

test('overview metrics keep the figure under its label with the icon centered beside both', () => {
	assert.match(declarations('.bs-admin-stat'), /grid-template-columns: minmax\(0, 1fr\) auto;[^}]*align-items: center;/);
	assert.match(declarations('.bs-admin-stat > .dashicons'), /grid-area: 1 \/ 2 \/ 3 \/ 3;/);
	assert.match(views.overview, /class="bs-admin-card bs-admin-stat"/);
});

test('system status pairs each label with its value and spans actions across the card', () => {
	assert.equal((views.overview.match(/<dt>/g) || []).length, 4);
	assert.match(views.overview, /<dl class="bs-admin-status">\s*<div>\s*<dt>/);
	assert.match(declarations('.bs-admin-status > div'), /display: flex;\s*align-items: center;\s*justify-content: space-between;/);
	assert.match(declarations('.bs-admin-status + .bs-admin-card-actions'), /grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);/);
	assert.match(views.overview, /<\/dl>\s*<div class="bs-admin-card-actions">/);
});

test('portal shortcuts reserve room for hover and focus states', () => {
	assert.match(views.overview, /<div class="bs-admin-shortcuts">/);
	assert.match(declarations('.botsubscription-checkout-admin .bs-admin-shortcut'), /padding: \.85rem \.75rem;\s*border-radius: \.75rem;/);
});

test('form labels are offset to the center of the first control in their row', () => {
	assert.match(declarations('.bs-admin-card .form-table th'), /padding: calc\(1rem \+ \(var\(--bs-control\) - 1\.5em\) \/ 2\) 1\.5rem 1rem 0;/);
	assert.match(declarations('.bs-admin-card label:has(> input[type="checkbox"])'), /min-height: var\(--bs-control\);/);
	assert.ok(views.connection.indexOf('id="botsubscription-api-key"') < views.connection.indexOf('An API key is saved securely.'));
});

test('the admin header and sidebar menu carry the BotSubscription logo', () => {
	assert.match(page, /<a class="bs-admin-logo"[\s\S]{0,120}<svg[^>]*role="img" aria-label="BotSubscription"/);
	assert.match(page, /<span class="bs-admin-lockup">\s*<a class="bs-admin-logo"[\s\S]*?<\/a>\s*<span class="bs-admin-version"><span class="screen-reader-text"><\?php esc_html_e\( 'Plugin version', 'botsubscription-checkout' \); \?> <\/span><\?php echo esc_html\( 'v' \. BOTSUBSCRIPTION_CHECKOUT_VERSION \); \?><\/span>\s*<\/span>\s*<span class="bs-admin-environment">/);
	assert.match(page, /add_menu_page\([^;]*self::menu_icon\(\)/);
	assert.match(page, /'data:image\/svg\+xml;base64,' \. base64_encode\( \$svg \)/);
	assert.doesNotMatch(page, /dashicons-tickets-alt/);
	assert.match(declarations('.botsubscription-checkout-admin'), /--bs-brand: #067ef0;\s*--bs-brand-light: #6fdce9;/);
});

test('reference values sit behind a technical details disclosure', () => {
	for (const name of ['health', 'connection', 'support']) {
		assert.match(views[name], /<details class="bs-admin-card bs-admin-technical">\s*<\?php \$this->technical_summary\(\); \?>/, name);
	}

	const disclosure = (source) => source.indexOf('bs-admin-technical');

	assert.ok(views.health.indexOf('Customer login readiness') > disclosure(views.health));
	assert.ok(views.health.indexOf("'Webhook endpoint'") > disclosure(views.health));
	assert.ok(views.connection.indexOf("'API origin'") > disclosure(views.connection));
	assert.ok(views.support.indexOf('recent_errors()') < views.support.indexOf('Report a problem'));
	assert.ok(views.support.indexOf('Report diagnostics to BotSubscription') < disclosure(views.support));
	assert.doesNotMatch(views.health, /notice-warning inline'/);
});

test('administration markup carries no inline styles', () => {
	for (const [name, source] of Object.entries({ ...views, AdminPage: page })) {
		assert.doesNotMatch(source, /\sstyle=/, name);
	}
});
