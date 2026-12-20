#!/usr/bin/env bash

set -euo pipefail

root_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
version=$(sed -n "s/^define( 'BOTSUBSCRIPTION_CHECKOUT_VERSION', '\([^']*\)' );$/\1/p" "${root_dir}/botsubscription-checkout.php")
source_date_epoch=${SOURCE_DATE_EPOCH:-1783641600}
build_dir="${root_dir}/build"
stage_dir="${build_dir}/stage"
plugin_dir="${stage_dir}/botsubscription-checkout"
archive="${build_dir}/botsubscription-checkout-${version}.zip"

if [[ ! "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][A-Za-z0-9.-]+)?$ ]]; then
	printf '%s\n' 'Unable to read a valid plugin version.' >&2
	exit 1
fi

if [[ ! "${source_date_epoch}" =~ ^[0-9]+$ ]]; then
	printf '%s\n' 'SOURCE_DATE_EPOCH must be a Unix timestamp.' >&2
	exit 1
fi

for command in basename cmp find git mv node rg sed sha256sum sort touch unzip zip; do
	command -v "${command}" >/dev/null
done

if [[ ! -f "${root_dir}/LICENSE" ]]; then
	printf '%s\n' 'Add the GPL-2.0 text as LICENSE before building a release.' >&2
	exit 1
fi

if [[ -L "${build_dir}" || -L "${stage_dir}" ]]; then
	printf '%s\n' 'The build and staging directories must not be symbolic links.' >&2
	exit 1
fi

rm -f "${archive}" "${archive}.sha256"
rm -rf "${stage_dir}"
mkdir -p "${plugin_dir}"
trap 'rm -rf "${stage_dir}"' EXIT
node "${root_dir}/scripts/export-source.js" --plugin

find "${plugin_dir}" -type d -exec chmod 0755 {} +
find "${plugin_dir}" -type f -exec chmod 0644 {} +
find "${plugin_dir}" -exec touch -d "@${source_date_epoch}" {} +

(
	cd "${stage_dir}"
	find botsubscription-checkout -type f -print | LC_ALL=C sort > files.txt
	zip -X -q plugin.zip -@ < files.txt
	unzip -Z1 plugin.zip > archive.txt
	cmp files.txt archive.txt
)

unzip -tqq "${stage_dir}/plugin.zip"
if unzip -Z1 "${stage_dir}/plugin.zip" | rg -qi '(^|/)(tests|vendor|node_modules|scripts|build)(/|$)|composer\.|package(-lock)?\.json|phpcs\.xml|api-contract|architecture-decisions|threat-model|testing\.md|releasing\.md'; then
	printf '%s\n' 'The release archive contains a development-only path.' >&2
	exit 1
fi

mv -fT "${stage_dir}/plugin.zip" "${archive}"
(
	cd "${build_dir}"
	sha256sum "$(basename "${archive}")" > "$(basename "${archive}").sha256"
)
printf 'Built %s\n' "${archive}"
cat "${archive}.sha256"
