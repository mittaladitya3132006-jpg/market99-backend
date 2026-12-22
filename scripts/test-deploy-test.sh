#!/usr/bin/env bash
set -euo pipefail

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
sandbox=$(mktemp -d)
trap 'rm -rf -- "$sandbox"' EXIT
source_dir="$sandbox/artifact"
target="$sandbox/site"
backups="$sandbox/backups"

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
assert_content() {
  [[ "$(< "$1")" == "$2" ]] || fail "Unexpected contents: $1"
}
for tree in "$source_dir" "$target"; do
  mkdir -p "$tree"/{public/build,public/storage,vendor,storage/app,bootstrap/cache,database/migrations}
  for file in artisan composer.json public/index.php .env .env.save auth.json public/hot \
    vendor/keep.php storage/app/upload.txt bootstrap/cache/config.php \
    public/build/manifest.json public/storage/upload.txt database/database.sqlite database/migrations/example.php; do
    printf '%s' "$tree" > "$tree/$file"
  done
done
printf 'keep' > "$target/old-source.php"
if BUILD_SOURCEBRANCH=refs/heads/main bash "$script_dir/deploy-test.sh" "$source_dir" "$target" "$backups"; then
  fail 'Wrong branch was not rejected.'
fi
[[ ! -e "$backups" ]] || fail 'Wrong branch created backups.'

export BUILD_SOURCEBRANCH=refs/heads/central-server-sync
bash "$script_dir/deploy-test.sh" "$source_dir" "$target" "$backups"
mapfile -t completed < <(find "$backups" -mindepth 1 -maxdepth 1 -type d -name 'backup-*')
[[ ${#completed[@]} == 1 ]] || fail 'Expected one completed backup.'
assert_content "${completed[0]}/public/index.php" "$target"
assert_content "${completed[0]}/.env" "$target"
assert_content "$target/public/index.php" "$source_dir"
assert_content "$target/database/migrations/example.php" "$source_dir"
for file in .env .env.save auth.json public/hot vendor/keep.php storage/app/upload.txt \
  bootstrap/cache/config.php public/build/manifest.json public/storage/upload.txt database/database.sqlite; do
  assert_content "$target/$file" "$target"
done
[[ -f "$target/old-source.php" ]] || fail 'Deployment deleted an existing file.'
bash "$script_dir/deploy-test.sh" "$source_dir" "$target" "$backups"
mapfile -t completed < <(find "$backups" -mindepth 1 -maxdepth 1 -type d -name 'backup-*')
[[ ${#completed[@]} == 2 ]] || fail 'Repeated deployment must keep both backups.'

rsync() {
  local destination="${@: -1}"
  if [[ "${FAIL_BACKUP:-0}" == 1 && "$destination" == */.pending-* ]]; then
    printf 'partial' > "$destination/partial.txt"
    return 23
  fi
  command rsync "$@"
}
export -f rsync
printf 'must-not-deploy' > "$source_dir/public/index.php"
if FAIL_BACKUP=1 bash "$script_dir/deploy-test.sh" "$source_dir" "$target" "$backups"; then
  fail 'Partial backup failure did not stop deployment.'
fi
assert_content "$target/public/index.php" "$source_dir"
[[ -z "$(find "$backups" -mindepth 1 -maxdepth 1 -type d -name '.pending-*' -print -quit)" ]] \
  || fail 'Partial backup was not cleaned up.'
mapfile -t completed < <(find "$backups" -mindepth 1 -maxdepth 1 -type d -name 'backup-*')
[[ ${#completed[@]} == 2 ]] || fail 'Backup failure changed completed backups.'
printf '%s\n' 'PASS: branch guard, timestamped backups, repeated deployments, protected files, and partial backup failure.'