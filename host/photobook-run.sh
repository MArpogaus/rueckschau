#!/bin/bash
# Export the photo manifest of one Nextcloud user and run the photobook
# engine on it. Runs as the Nextcloud service user.
#
# Usage: photobook-run.sh <year>|evaluate
#   <year>    suggestions for that year: $PHOTOBOOK_STATE/select/<year>.txt
#   evaluate  backtest of all variants: $PHOTOBOOK_STATE/evaluate/
#
# Environment:
#   PHOTOBOOK_IMAGE    engine image, pinned by digest (required)
#   PHOTOBOOK_USER     Nextcloud user id (required)
#   PHOTOBOOK_STATE    state directory, a 0700 subvolume (~/data/photobook)
#   PHOTOBOOK_DATA     Nextcloud data directory on the host (~/data/data)
#   PHOTOBOOK_THREADS  CPU threads of the engine (3)
set -euo pipefail
umask 077

die() {
	echo "photobook: $*" >&2
	exit 2
}

target=${1:-}
case $target in
evaluate) dvc_target=evaluate ;;
[0-9][0-9][0-9][0-9]) dvc_target="select@$target" ;;
*) die "usage: photobook-run.sh <year>|evaluate" ;;
esac
image=${PHOTOBOOK_IMAGE:?PHOTOBOOK_IMAGE is not set}
user=${PHOTOBOOK_USER:?PHOTOBOOK_USER is not set}
[[ $user =~ ^[A-Za-z0-9_.@-]+$ ]] || die "bad Nextcloud user id"
state=${PHOTOBOOK_STATE:-$HOME/data/photobook}
data=${PHOTOBOOK_DATA:-$HOME/data/data}
threads=${PHOTOBOOK_THREADS:-3}
[[ $threads =~ ^[0-9]+$ ]] || die "bad PHOTOBOOK_THREADS"
podman=${PHOTOBOOK_PODMAN:-podman}
app=${PHOTOBOOK_APP_CONTAINER:-nextcloud-app}
db=${PHOTOBOOK_DB_CONTAINER:-nextcloud-db}
db_user=${PHOTOBOOK_DB_USER:-nextcloud}
db_name=${PHOTOBOOK_DB_NAME:-nextcloud}
[[ -d $state ]] || die "$state does not exist; create it as a subvolume first"

instanceid=$("$podman" exec -u www-data "$app" php /var/www/html/occ \
	config:system:get instanceid </dev/null)
[[ $instanceid =~ ^[a-z0-9]+$ ]] || die "bad instanceid"
previews="$data/appdata_$instanceid/preview"

echo "photobook: export $user"
mkdir -p "$state/export"
"$podman" run --rm --network=none --entrypoint cat "$image" \
	/opt/photobook/sql/export.sql |
	"$podman" exec -i -u postgres \
		-e PGOPTIONS='-c default_transaction_read_only=on' "$db" \
		psql -U "$db_user" -d "$db_name" -At -F $'\t' -v ON_ERROR_STOP=1 \
		-v uid="$user" >"$state/export/manifest.tsv.tmp"
mv "$state/export/manifest.tsv.tmp" "$state/export/manifest.tsv"
echo "photobook: $(wc -l <"$state/export/manifest.tsv") photos exported"

run_opts=()
[[ $(basename "$podman") == podman ]] && run_opts+=(--cgroups=split)
echo "photobook: engine $dvc_target"
"$podman" run --rm "${run_opts[@]}" --network=none --cap-drop=all \
	--security-opt=no-new-privileges --read-only --tmpfs /tmp:size=256m \
	--pids-limit=512 -e OMP_NUM_THREADS="$threads" -e HOME=/tmp \
	-e DVC_NO_ANALYTICS=1 -e DVC_SITE_CACHE_DIR=/tmp/dvc \
	-v "$previews:/previews:ro" -v "$state:/state:Z" \
	"$image" "$dvc_target"

if [[ $target == evaluate ]]; then
	echo "photobook: done evaluate; results in $state/evaluate/"
else
	echo "photobook: done $target; $(wc -l <"$state/select/$target.txt") suggestions"
fi
