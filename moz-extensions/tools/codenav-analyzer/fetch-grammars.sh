#!/bin/sh
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Fetch Mozilla's tree-sitter grammar for C++ (it understands Gecko's
# macros) into vendor/, pinned to a commit of rust-code-analysis.
#
# The crates.io release of the grammar is from 2023, and a Cargo git
# dependency would also fetch the repository's large submodules, so only the
# grammar's directory is fetched here: shallow, sparse and without blobs of
# other directories. Run this once before building.

set -eu

REPOSITORY=https://github.com/mozilla/rust-code-analysis
REVISION=50f61cd7b675beda39d006f40ef8d1cd5f53153b

cd "$(dirname "$0")"
TARGET=vendor/rust-code-analysis

if [ -f "$TARGET/.revision" ] && [ "$(cat "$TARGET/.revision")" = "$REVISION" ]; then
  exit 0
fi

rm -rf "$TARGET"
mkdir -p "$TARGET"
cd "$TARGET"
git init --quiet
git remote add origin "$REPOSITORY"
git sparse-checkout set --no-cone /tree-sitter-mozcpp/
git fetch --quiet --depth 1 --filter=blob:none origin "$REVISION"
git -c advice.detachedHead=false checkout --quiet FETCH_HEAD
echo "$REVISION" > .revision
