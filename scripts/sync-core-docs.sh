#!/usr/bin/env bash
# AGENTS.md and resources/boost live at the repository root, where Laravel Boost finds them in the
# tsitsishvili/elastic-audit package. The tsitsishvili/audit-core package is split from packages/core,
# so it carries its own copies. Run this after editing either; CI fails when the copies drift.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
core="${root}/packages/core"

cp "${root}/AGENTS.md" "${core}/AGENTS.md"
rm -rf "${core}/resources/boost"
cp -R "${root}/resources/boost" "${core}/resources/boost"
