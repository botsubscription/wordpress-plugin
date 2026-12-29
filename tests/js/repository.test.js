'use strict';

const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { checkPluginFile, isPluginFile, isSourceFile, sourceFiles } = require('../../scripts/export-source.js');

const root = path.resolve(__dirname, '../..');
const ignoredDirectories = new Set(['.git', 'build', 'node_modules', 'vendor']);

function filesBelow(directory) {
	const files = [];

	for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
		if (entry.isDirectory() && ignoredDirectories.has(entry.name)) {
			continue;
		}

		const absolute = path.join(directory, entry.name);
		files.push(...(entry.isDirectory() ? filesBelow(absolute) : [absolute]));
	}

	return files;
}

// Inside a checkout, check exactly what would be committed; elsewhere, everything outside dependency and build output.
function repositoryFiles() {
	return fs.existsSync(path.join(root, '.git'))
		? sourceFiles().map(file => path.join(root, file))
		: filesBelow(root);
}

test('source export includes the current publishable files and rejects unexpected paths', () => {
	for (const file of ['.gitignore', 'LICENSE', 'SECURITY.md', 'assets/css/pass.svg', 'includes/Admin/views/data.php', 'tests/fixtures/contracts/confirmed/manifest.json']) {
		assert.ok(isSourceFile(file), file);
	}
	for (const file of ['.env', 'wp-config.php', 'other/notes.md', 'tests/.tmp-123/bootstrap.json', 'docs/../notes.md', 'tests/botsubscription-checkout-support.json', 'build/archive.zip']) {
		assert.equal(isSourceFile(file), false, file);
	}
	if (!fs.existsSync(path.join(root, '.git'))) {
		return;
	}
	const listed = execFileSync('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard'], { cwd: root, encoding: 'utf8' });
	const current = listed.split('\0').filter(file => file && fs.existsSync(path.join(root, file)));
	assert.deepEqual(sourceFiles(), current.sort());
});

test('the integration site mounts only a disposable runtime or archive on loopback', () => {
	const script = fs.readFileSync(path.join(root, 'tests/integration/run-wordpress.sh'), 'utf8');
	assert.ok(script.includes('-p "127.0.0.1:${port}:80"'));
	assert.ok(script.includes('${tmp_dir}/plugin:/var/www/html/wp-content/plugins/botsubscription:ro'));
	assert.doesNotMatch(script, /wp_cli plugin (?:de)?activate botsubscription-checkout\b/);
	assert.ok(script.includes('${tmp_dir}/plugin.zip:/release/plugin.zip:ro'));
	assert.doesNotMatch(script, /\$\{root_dir\}:|\$\{release_dir\}:|--admin_password=synthetic/);
});

test('local Markdown links resolve inside the repository', () => {
	for (const file of repositoryFiles().filter((candidate) => candidate.endsWith('.md'))) {
		const source = fs.readFileSync(file, 'utf8');
		const links = Array.from(source.matchAll(/\[[^\]]*\]\(([^)]+)\)/g), (match) => match[1]);

		for (const link of links) {
			if (/^(?:https?:|mailto:|#)/i.test(link)) {
				continue;
			}

			const target = decodeURIComponent(link.split('#')[0]);
			assert.ok(fs.existsSync(path.resolve(path.dirname(file), target)), `${path.relative(root, file)} -> ${link}`);
		}
	}
});

test('release packaging excludes development-only paths', () => {
	const script = fs.readFileSync(path.join(root, 'scripts/build-release.sh'), 'utf8');
	assert.ok(script.includes('scripts/export-source.js" --plugin'));
	assert.match(script, /rm -f "\$\{archive\}" "\$\{archive\}\.sha256"[\s\S]+export-source\.js" --plugin/);
	const docs = ['setup.md', 'operations.md', 'troubleshooting.md', 'privacy.md', 'customization.md'];
	for (const file of ['LICENSE', 'botsubscription.php', 'uninstall.php', 'readme.txt', 'CHANGELOG.md',
		'assets/css/pass.svg', 'blocks/checkout/block.json', 'blocks/checkout/editor.js', 'includes/Plugin.php', 'templates/checkout.php',
		...docs.map(name => 'docs/' + name)]) {
		assert.ok(isPluginFile(file), file);
	}
	for (const file of ['tests/fixtures/theme/checkout.php', 'assets/vendor/script.js', 'includes/.env', 'blocks/checkout/auth.json',
		'includes/site.php.bak', 'assets/debug.har', 'docs/api-contract.md', 'scripts/export-source.js', 'composer.lock']) {
		assert.equal(isPluginFile(file), false, file);
	}
	const archivePattern = script.match(/^if unzip -Z1 "\$\{stage_dir\}\/plugin.zip" \| rg -qi '([^']+)'; then$/m)?.[1];
	assert.ok(archivePattern, 'archive exclusion must inspect the ZIP listing case-insensitively');
	assert.equal(archivePattern.split('|composer')[0], '(^|/)(tests|vendor|node_modules|scripts|build)(/|$)');
	const forbidden = new RegExp(archivePattern, 'i');
	for (const name of ['plugin/tests/run.php', 'plugin/scripts/build-release.sh', 'plugin/docs/api-contract.md']) {
		assert.ok(forbidden.test(name), name);
	}
	assert.equal(forbidden.test('plugin/includes/BuildInfo.php'), false);
});

test('release files must match regular blobs in the Git index byte for byte', () => {
	const file = 'assets/js/checkout.js';
	const bytes = Buffer.from('test content\n');
	const entry = { mode: '100644', id: 'd670460b4b4aece5915caf5c68d12f560a9fe3e4' };
	checkPluginFile(file, bytes, entry);
	assert.throws(() => checkPluginFile(file, Buffer.from('local change'), entry), /Unstaged/);
	assert.throws(() => checkPluginFile(file, bytes, { ...entry, mode: '120000' }), /regular file/);
	assert.throws(() => checkPluginFile(file, bytes), /regular file/);
});

test('plugin text excludes em dashes and local home directories', () => {
	const prohibited = [
		new RegExp(String.fromCodePoint(0x2014) + '|&(?:mdash|#8212|#x2014);', 'i'),
		/\/(?:home|Users)\/[A-Za-z0-9._-]+\//,
		/[A-Z]:\\Users\\/i,
	];
	const textExtensions = new Set(['.css', '.dist', '.js', '.json', '.md', '.php', '.sh', '.svg', '.txt', '.xml']);

	for (const file of repositoryFiles()) {
		if (!textExtensions.has(path.extname(file)) && !['.gitignore', 'composer.lock'].includes(path.basename(file))) {
			continue;
		}

		const source = fs.readFileSync(file, 'utf8');

		for (const pattern of prohibited) {
			assert.doesNotMatch(source, pattern, path.relative(root, file));
		}
	}
});

test('runtime PHP always selects an explicit filter for request input', () => {
	for (const file of repositoryFiles().filter(file => file.endsWith('.php') && isPluginFile(path.relative(root, file)))) {
		const source = fs.readFileSync(file, 'utf8');
		assert.doesNotMatch(source, /\b(?:FILTER_UNSAFE_RAW|FILTER_DEFAULT)\b/i, file);
		assert.doesNotMatch(source, /\bfilter_input\s*\(\s*INPUT_\w+\s*,\s*[^,()]+\)/i, file);
		assert.doesNotMatch(source, /\bfilter_(?:var|var_array|input_array)\s*\(\s*[^,()]+\)/i, file);
	}
});

test('release-facing version declarations remain consistent', () => {
	const bootstrap = fs.readFileSync(path.join(root, 'botsubscription.php'), 'utf8');
	const readme = fs.readFileSync(path.join(root, 'readme.txt'), 'utf8');
	const packageData = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));
	const composerData = JSON.parse(fs.readFileSync(path.join(root, 'composer.json'), 'utf8'));
	const blockData = JSON.parse(fs.readFileSync(path.join(root, 'blocks/checkout/block.json'), 'utf8'));
	const headerVersion = bootstrap.match(/^ \* Version: ([^\s]+)$/m)?.[1];
	const constantVersion = bootstrap.match(/BOTSUBSCRIPTION_CHECKOUT_VERSION', '([^']+)'/)?.[1];
	const stableTag = readme.match(/^Stable tag: ([^\s]+)$/m)?.[1];

	assert.ok(headerVersion);
	assert.equal(constantVersion, headerVersion);
	assert.equal(stableTag, headerVersion);
	assert.equal(packageData.version, headerVersion);
	assert.equal(composerData.version, headerVersion);
	assert.equal(blockData.version, headerVersion);
	assert.equal(blockData.textdomain, 'botsubscription');
	assert.equal(packageData.name, 'botsubscription');
	assert.equal(blockData.name, 'botsubscription/checkout');
});

test('directory metadata keeps the installed plugin identity and discloses every API origin', () => {
	const readme = fs.readFileSync(path.join(root, 'readme.txt'), 'utf8');
	const bootstrap = fs.readFileSync(path.join(root, 'botsubscription.php'), 'utf8');
	const config = fs.readFileSync(path.join(root, 'includes/Config/ApiConfiguration.php'), 'utf8');
	const name = bootstrap.match(/^ \* Plugin Name: (.+)$/m)?.[1];
	assert.equal(name, 'BotSubscription');
	assert.equal(readme.split('\n')[0], `=== ${name} ===`);
	assert.match(bootstrap, /^ \* Author URI: https:\/\/botsubscription\.com\/$/m);
	assert.match(bootstrap, /^ \* Text Domain: botsubscription$/m);
	const external = readme.split('= External services =')[1]?.split('== Installation ==')[0];
	assert.ok(external);
	assert.match(external, /signed-out visitor[\s\S]*project ID[\s\S]*sign-in options/);
	const origins = config.match(/https:\/\/api\d*\.botsubscription\.com/g);
	assert.ok(origins?.length);
	for (const origin of origins) {
		assert.ok(external.includes(origin), origin);
	}
	for (const policy of ['terms-of-service', 'privacy-policy']) {
		assert.ok(external.includes('https://docs.botsubscription.com/policies/' + policy));
	}
});

test('every package declaration names the same license', () => {
	const license = fs.readFileSync(path.join(root, 'LICENSE'));
	assert.equal(createHash('sha256').update(license).digest('hex'), 'edaef632cbb643e4e7a221717a6c441a4c1a7c918e6e4d56debc3d8739b233f6');
	const bootstrap = fs.readFileSync(path.join(root, 'botsubscription.php'), 'utf8');
	const readme = fs.readFileSync(path.join(root, 'readme.txt'), 'utf8');
	const gplUri = 'https://www.gnu.org/licenses/gpl-2.0.html';

	assert.match(bootstrap, /^ \* License: GPL-2\.0-or-later$/m);
	assert.ok(bootstrap.includes(` * License URI: ${gplUri}\n`));
	assert.match(readme, /^License: GPLv2 or later$/m);
	assert.ok(readme.includes(`License URI: ${gplUri}\n`));
	assert.equal(JSON.parse(fs.readFileSync(path.join(root, 'composer.json'), 'utf8')).license, 'GPL-2.0-or-later');
	assert.equal(JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8')).license, 'GPL-2.0-or-later');
});
