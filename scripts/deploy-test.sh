#!/usr/bin/env bash
set -euo pipefail
umask 077

source_dir="${1:?Supply the downloaded source artifact directory}"
target="${2:-/home/Azureuser/central_server}"
backup_root="${3:-/home/Azureuser/central_server-backups}"
backup_tmp=

fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
cleanup() {
  if [[ -n "$backup_tmp" && -d "$backup_tmp" ]]; then
    rm -rf -- "$backup_tmp"
  fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

[[ "${BUILD_SOURCEBRANCH:-}" == refs/heads/central-server-sync ]] \
  || fail 'Test deployment is allowed only from central-server-sync.'
for tool in rsync flock realpath find mktemp stat id; do
  command -v "$tool" >/dev/null || fail "Required tool is missing: $tool"
done
source_dir=$(realpath -e -- "$source_dir")
[[ -d "$source_dir" ]] || fail 'Source must be a directory.'
[[ -d "$target" && "$(realpath -e -- "$target")" == "$target" ]] \
  || fail 'Target must be an existing directory, not a redirected path.'
[[ "$(realpath -m -- "$backup_root")" == "$backup_root" ]] \
  || fail 'Backup root must not be a redirected path.'
for pair in "$source_dir|$target" "$source_dir|$backup_root" "$target|$backup_root"; do
  first=${pair%%|*}
  second=${pair#*|}
  [[ "$first" != "$second" && "$first" != "$second/"* && "$second" != "$first/"* ]] \
    || fail 'Source, destination, and backup directories must be separate, non-nested paths.'
done
for required in artisan composer.json public/index.php; do
  [[ -s "$source_dir/$required" ]] || fail "Incomplete source artifact: missing $required."
done
[[ -f "$target/.env" ]] || fail 'Destination must already contain a server-owned .env file.'
[[ -z "$(find "$source_dir" ! -type d ! -type f -print -quit)" ]] \
  || fail 'Source must contain only regular files and directories.'
[[ -w "$target" && -x "$target" ]] || fail 'Destination is not writable/traversable.'

mkdir -p -m 700 -- "$backup_root"
[[ "$(stat -c '%u' "$backup_root")" == "$(id -u)" && "$(stat -c '%a' "$backup_root")" == 700 ]] \
  || fail 'Backup root must be owned by the agent account with permissions 700; backups contain secrets.'
exec 9>"$backup_root/.deploy.lock"
flock -n 9 || fail 'Another test deployment is running.'
label=$(date -u +'%Y%m%dT%H%M%SZ')
backup_tmp=$(mktemp -d "$backup_root/.pending-${label}-XXXXXX")
rsync -rlt --links -- "$target/" "$backup_tmp/" \
  || fail 'Backup failed; deployment has not started.'
backup_dir="$backup_root/backup-${backup_tmp##*/.pending-}"
mv -- "$backup_tmp" "$backup_dir"
backup_tmp=
printf 'BACKUP COMPLETE: %s\n' "$backup_dir"

umask 022
rsync -rl --no-perms --no-owner --no-group --chmod=D755,F644 \
  --exclude='/.git/' --exclude='/vendor/' --exclude='/node_modules/' \
  --exclude='/storage/' --exclude='/bootstrap/cache/' \
  --exclude='/public/build/' --exclude='/public/storage/' --exclude='/public/hot' \
  --exclude='.env*' --exclude='auth.json' --exclude='*.sqlite*' \
  -- "$source_dir/" "$target/"
printf '%s\n' 'SOURCE DEPLOYMENT COMPLETE. No dependencies, migrations, caches, services, or HTTP checks were run. No automatic rollback.'