#!/usr/bin/env bash
# Reproduces the committed CI candidate in a throwaway worktree.
set -euo pipefail
root="$(git -C "$(dirname "${BASH_SOURCE[0]}")/.." rev-parse --show-toplevel)"
copy="$(mktemp -d "${TMPDIR:-/tmp}/corex-ci.XXXXXX")"
git -C "$root" worktree add --detach "$copy" HEAD >/dev/null
trap 'git -C "$root" worktree remove --force "$copy"' EXIT
cd "$copy"
echo "ci-local: candidate $(git rev-parse HEAD), Laravel ${LARAVEL_VERSION:-default}"
if [[ "${LARAVEL_VERSION:-}" == 12.* ]]; then
    scripts/php85 composer require --dev 'pestphp/pest:^4.7' --no-update --no-interaction
fi
update_args=(update --prefer-dist --no-interaction --no-progress)
if [[ -n "${LARAVEL_VERSION:-}" ]]; then
    update_args+=(--with "illuminate/contracts:$LARAVEL_VERSION")
fi
scripts/php85 composer "${update_args[@]}"
scripts/php85 python3 scripts/composer-with-snapshots.py --working-dir=packages/access update --prefer-dist --no-interaction --no-progress
if (( $# )); then
    "$@"
else
    scripts/php85 composer test:hermetic
    scripts/php85 composer test:arch
    scripts/php85 composer runtime-globals-gate
    scripts/php85 composer config-cache-check
    scripts/php85 composer configuration-reference
    scripts/php85 composer php-api
    scripts/php85 composer deps:analyse
    scripts/php85 composer analyse:tests-lint
fi
