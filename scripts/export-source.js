'use strict';

const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const rootFiles = new Set([
	'.gitignore', 'CHANGELOG.md', 'LICENSE', 'README.md', 'SECURITY.md',
	'botsubscription-checkout.php', 'composer.json', 'composer.lock',
	'package.json', 'phpcs.xml.dist', 'readme.txt', 'uninstall.php',
]);

function isSourceFile(file) {
	if (rootFiles.has(file)) {
		return true;
	}
	if (!file.split('/').every(part => /^[a-zA-Z0-9][a-zA-Z0-9._-]*$/.test(part))) {
		return false;
	}
	return /^(assets\/.*\.(css|js|svg)|blocks\/.*\.(json|js)|docs\/.*\.md|(?:includes|templates)\/.*\.php|scripts\/.*\.(js|sh)|tests\/.*\.(js|json|md|php|sh))$/.test(file)
		&& !path.basename(file).startsWith('botsubscription-checkout-support');
}

function sourceFiles() {
	if (execFileSync('git', ['ls-files', '--unmerged', '-z'], { cwd: root }).length) {
		throw new Error('Resolve merge conflicts before exporting source files.');
	}
	const listing = execFileSync('git', ['ls-files', '-z', '--cached', '--others', '--exclude-standard', '--deduplicate'], { cwd: root, encoding: 'utf8' });
	// The index can still contain files removed from the working tree.
	const files = listing.split('\0').filter(Boolean).filter(file => {
		const source = path.join(root, file);
		const stat = fs.lstatSync(source, { throwIfNoEntry: false });
		if (!stat) {
			return false;
		}
		if (!isSourceFile(file) || !stat.isFile() || fs.realpathSync(source) !== source) {
			throw new Error('Review unexpected source path before exporting: ' + file);
		}
		return true;
	});
	for (const file of rootFiles) {
		assert.ok(files.includes(file), 'Missing source file: ' + file);
	}
	return files.sort();
}

const pluginFiles = new Set([
	'LICENSE', 'botsubscription-checkout.php', 'uninstall.php', 'readme.txt', 'CHANGELOG.md',
	'docs/setup.md', 'docs/operations.md', 'docs/troubleshooting.md', 'docs/privacy.md', 'docs/customization.md',
]);

function isPluginFile(file) {
	if (pluginFiles.has(file)) { return true; }
	if (!isSourceFile(file) || /\/(tests|vendor|node_modules|scripts|build)\//i.test(file)) { return false; }
	return /^(assets|includes|templates)\//.test(file) || /^blocks\/[^/]+\/(block\.json|editor\.js)$/.test(file);
}

function checkPluginFile(file, data, entry) {
	if (!entry || !/^100(?:644|755)$/.test(entry.mode)) {
		throw new Error('Expected a regular file in the Git index: ' + file);
	}
	// Git hashes a blob header and the exact file bytes, including line endings.
	const hash = createHash(entry.id.length === 64 ? 'sha256' : 'sha1');
	hash.update('blob ' + data.length + '\0');
	assert.equal(hash.update(data).digest('hex'), entry.id, 'Unstaged release changes: ' + file);
}

function stagePlugin() {
	const destination = path.join(root, 'build', 'stage', 'botsubscription-checkout');
	assert.equal(fs.realpathSync(destination), destination, 'Expected a local staging directory');
	const files = sourceFiles().filter(isPluginFile);
	const index = new Map();
	const listing = execFileSync('git', ['ls-files', '--stage', '-z'], { cwd: root, encoding: 'utf8' });
	for (const row of listing.split('\0').filter(Boolean)) {
		const [metadata, file] = row.split('\t');
		const [mode, id, stage] = metadata.split(' ');
		assert.equal(stage, '0', 'Resolve merge conflicts before packaging');
		if (isPluginFile(file)) { index.set(file, { mode, id }); }
	}
	assert.deepEqual(files, [...index.keys()].sort(), 'Stage all release files before packaging');
	for (const file of pluginFiles) {
		assert.ok(index.has(file), 'Missing release file: ' + file);
	}
	for (const file of files) {
		const data = fs.readFileSync(path.join(root, file));
		checkPluginFile(file, data, index.get(file));
		const target = path.join(destination, file);
		fs.mkdirSync(path.dirname(target), { recursive: true });
		fs.writeFileSync(target, data, { flag: 'wx' });
	}
}

function exportSource() {
	const files = sourceFiles();
	const build = path.join(root, 'build');
	fs.mkdirSync(build, { recursive: true });
	assert.equal(fs.realpathSync(build), build, 'Expected a local build directory');
	const destination = fs.mkdtempSync(path.join(build, 'source-'));
	try {
		for (const file of files) {
			const target = path.join(destination, file);
			fs.mkdirSync(path.dirname(target), { recursive: true });
			fs.copyFileSync(path.join(root, file), target, fs.constants.COPYFILE_EXCL);
		}
		assert.deepEqual(sourceFiles(), files, 'Source listing changed during export');
		for (const file of files) {
			assert.ok(fs.readFileSync(path.join(root, file)).equals(fs.readFileSync(path.join(destination, file))), 'Source changed during export: ' + file);
		}
	} catch (error) {
		fs.rmSync(destination, { recursive: true, force: true });
		throw error;
	}
	return destination;
}

if (require.main === module) {
	if (process.argv[2] === '--plugin') {
		stagePlugin();
	} else {
		console.log(exportSource());
	}
}

module.exports = { checkPluginFile, isPluginFile, isSourceFile, sourceFiles };
