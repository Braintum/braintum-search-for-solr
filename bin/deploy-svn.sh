#!/usr/bin/env bash
#
# Publish a release to the WordPress.org plugin directory.
#
#     bash bin/deploy-svn.sh                 prepare everything, commit nothing
#     bash bin/deploy-svn.sh --commit        prepare, show the changes, ask, commit
#     bash bin/deploy-svn.sh --assets-only   only the directory artwork and screenshots
#
# A release copies the package bin/build-release.sh makes into trunk/, copies
# trunk/ to tags/<version>/, and replaces assets/ with .wordpress-org/ (its src/
# folder excepted). Without --commit the working copy is left in build/svn for you
# to inspect, and the command that would commit it is printed.
#
# Refuses to run from a working tree with uncommitted changes, when the version
# strings disagree, or when tags/<version> already exists: a published tag is
# never rewritten. Ship a new version instead. --assets-only needs none of that,
# because artwork and screenshots can change at any time.
#
# Environment:
#
#   SVN_USERNAME   WordPress.org username to commit as (default: braintum)
#
# Subversion asks for the password. It is the SVN password set on your
# WordPress.org profile under Account & Security, not the account password.
#
# Needs svn, rsync and what bin/build-release.sh needs.

set -euo pipefail

SLUG="braintum-search-for-solr"
SVN_URL="https://plugins.svn.wordpress.org/${SLUG}"
SVN_USERNAME="${SVN_USERNAME:-braintum}"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTWORK="${ROOT}/.wordpress-org"
PACKAGE="${ROOT}/build/${SLUG}"
WORK="${ROOT}/build/svn"

COMMIT="no"
ASSETS_ONLY="no"

for arg in "$@"; do
	case "${arg}" in
		--commit) COMMIT="yes" ;;
		--assets-only) ASSETS_ONLY="yes" ;;
		-h | --help)
			sed -n '3,25p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		*)
			echo "Unknown option: ${arg}" >&2
			exit 2
			;;
	esac
done

fail() {
	echo "Deploy: $*" >&2
	exit 1
}

command -v svn > /dev/null || fail "svn is not installed."
command -v rsync > /dev/null || fail "rsync is not installed."

VERSION="$(sed -n 's/^ \* Version: *//p' "${ROOT}/braintum-search-for-solr.php" | head -n 1 | tr -d '[:space:]')"

# --- Checks that need no network ------------------------------------------

for file in icon-128x128.png icon-256x256.png banner-772x250.png banner-1544x500.png; do
	[ -f "${ARTWORK}/${file}" ] || fail ".wordpress-org/${file} is missing. Run: node bin/wporg-assets.js"
done

# Every screenshot the readme captions has to exist, and no more than it captions.
CAPTIONS="$(sed -n '/^== Screenshots ==/,/^== /p' "${ROOT}/readme.txt" | grep -cE '^[0-9]+\. ' || true)"
SHOTS="$(find "${ARTWORK}" -maxdepth 1 -name 'screenshot-*.png' | wc -l | tr -d ' ')"

[ "${CAPTIONS}" = "${SHOTS}" ] || fail "readme.txt captions ${CAPTIONS} screenshots, .wordpress-org has ${SHOTS}."

for ((i = 1; i <= SHOTS; i++)); do
	[ -f "${ARTWORK}/screenshot-${i}.png" ] || fail ".wordpress-org/screenshot-${i}.png is missing; screenshots are numbered from 1 without gaps."
done

if [ "${ASSETS_ONLY}" = "no" ]; then
	if [ -n "$(git -C "${ROOT}" status --porcelain)" ]; then
		fail "the working tree has uncommitted changes. Commit them, so the release is a commit."
	fi

	php "${ROOT}/bin/check-version.php"
fi

# --- Checks against the directory -----------------------------------------

if [ "${ASSETS_ONLY}" = "no" ] && svn ls --non-interactive "${SVN_URL}/tags/${VERSION}" > /dev/null 2>&1; then
	fail "tags/${VERSION} is already published and is never rewritten. Raise the version for a new release."
fi

# --- The package ----------------------------------------------------------

if [ "${ASSETS_ONLY}" = "no" ]; then
	# Rebuilt rather than reused: build/ may hold a package from another commit.
	# This also empties build/, the old working copy with it.
	bash "${ROOT}/bin/build-release.sh"
	[ -f "${PACKAGE}/braintum-search-for-solr.php" ] || fail "the build did not produce ${PACKAGE}."
fi

# --- The working copy -----------------------------------------------------

rm -rf "${WORK}"
mkdir -p "$(dirname "${WORK}")"

# Only what is needed: every past tag is a full copy of the plugin.
svn checkout --non-interactive --quiet --depth immediates "${SVN_URL}" "${WORK}"
svn update --non-interactive --quiet --set-depth infinity "${WORK}/assets"

if [ "${ASSETS_ONLY}" = "no" ]; then
	svn update --non-interactive --quiet --set-depth infinity "${WORK}/trunk"
	rsync -a --delete --exclude .svn "${PACKAGE}/" "${WORK}/trunk/"
fi

# The repository is the record of the artwork: anything in assets/ that is not
# in .wordpress-org is removed. src/ holds the pages the PNGs are rendered from.
rsync -a --delete --exclude .svn --exclude src --exclude .DS_Store "${ARTWORK}/" "${WORK}/assets/"

# Bring Subversion up to date with the files: add what is new, remove what is
# gone. The trailing @ stops svn reading an @ in a file name as a revision.
svn add --force --quiet "${WORK}/trunk" "${WORK}/assets" 2> /dev/null || true

svn status "${WORK}" | sed -n 's/^! *//p' | while IFS= read -r missing; do
	svn rm --quiet "${missing}@"
done

# Without these, the directory serves the images as downloads.
for file in "${WORK}"/assets/*; do
	case "${file}" in
		*.png) svn propset --quiet svn:mime-type image/png "${file}" ;;
		*.jpg | *.jpeg) svn propset --quiet svn:mime-type image/jpeg "${file}" ;;
		*.gif) svn propset --quiet svn:mime-type image/gif "${file}" ;;
		# Forced: svn counts this type as binary and an SVG looks like text to it.
		*.svg) svn propset --quiet --force svn:mime-type image/svg+xml "${file}" ;;
	esac
done

if [ "${ASSETS_ONLY}" = "no" ]; then
	svn update --non-interactive --quiet --set-depth empty "${WORK}/tags"
	svn copy --quiet "${WORK}/trunk" "${WORK}/tags/${VERSION}"
	MESSAGE="Release ${VERSION}"
else
	MESSAGE="Update directory assets"
fi

# --- Report, and commit if asked -------------------------------------------

CHANGES="$(svn status "${WORK}" | grep -c . || true)"

echo
echo "Working copy: ${WORK}"
echo "Changes: ${CHANGES}"
svn status "${WORK}" | sed "s#${WORK}/##" | awk '{ print $1 }' | sort | uniq -c | sed 's/^/  /'
echo
echo "Assets:"
svn status "${WORK}/assets" | sed "s#${WORK}/##" | sed 's/^/  /'

if [ "${CHANGES}" = "0" ]; then
	echo "Nothing to commit."
	exit 0
fi

if [ "${COMMIT}" = "no" ]; then
	echo
	echo "Nothing was committed. To publish exactly this, run:"
	echo
	echo "  svn commit \"${WORK}\" --username \"${SVN_USERNAME}\" -m \"${MESSAGE}\""
	echo
	echo "or run this script again with --commit."
	exit 0
fi

echo
if [ "${ASSETS_ONLY}" = "no" ]; then
	echo "This publishes ${SLUG} ${VERSION} to every site that installs or updates it."
	read -r -p "Type the version (${VERSION}) to commit as ${SVN_USERNAME}: " answer
	[ "${answer}" = "${VERSION}" ] || fail "not confirmed; nothing was committed."
else
	read -r -p "Commit the assets as ${SVN_USERNAME}? [y/N] " answer
	[ "${answer}" = "y" ] || [ "${answer}" = "Y" ] || fail "not confirmed; nothing was committed."
fi

svn commit "${WORK}" --username "${SVN_USERNAME}" -m "${MESSAGE}"

echo
echo "Committed. The directory can take a few minutes to show it:"
echo "  https://wordpress.org/plugins/${SLUG}/"
