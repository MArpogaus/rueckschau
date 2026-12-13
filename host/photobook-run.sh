#!/bin/bash
set -euo pipefail
umask 077

die() {
	echo "photobook: $*" >&2
	exit 2
}

target=${1:-}
case $target in
evaluate | [0-9][0-9][0-9][0-9]) ;;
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
exec 9<"$state"
flock -n 9 || die "another run holds the lock on $state"
bridge="$(dirname "$0")/photobook-bridge.sh"
no_links() {
	local link
	link=$(find "$state" -type l -print -quit)
	[[ -z $link ]] || die "a symlink is in the state: $link"
}
status() {
	"$bridge" status "$target" "$@" || echo "photobook: cannot report the status" >&2
}
trap 'rm -f "$state/export/manifest.tsv.tmp"; status failed' EXIT
cname=
job=
stop_all() {
	while [[ -n $cname ]] && kill -0 "$job" 2>/dev/null; do
		"$podman" stop -t 30 "$cname" >/dev/null 2>&1 || sleep 1
	done
	kill "$job" 2>/dev/null || true
	wait || true
	exit 143
}
trap stop_all TERM INT
status running
no_links

instanceid=$("$podman" exec -u www-data "$app" php /var/www/html/occ \
	config:system:get instanceid </dev/null)
[[ $instanceid =~ ^[a-z0-9]+$ ]] || die "bad instanceid"
previews="$data/appdata_$instanceid/preview"

echo "photobook: export $user"
mkdir -p "$state/export"
cname=photobook-export-$$
"$podman" run --name "$cname" --rm --network=none --cap-drop=all \
	--security-opt=no-new-privileges --read-only --entrypoint cat "$image" \
	/opt/photosieve/sql/export.sql |
	"$podman" exec -i -u postgres \
		-e PGOPTIONS='-c default_transaction_read_only=on' "$db" \
		psql -U "$db_user" -d "$db_name" -At -F $'\t' -v ON_ERROR_STOP=1 \
		-v uid="$user" >"$state/export/manifest.tsv.tmp" &
job=$!
wait $job
cname=
job=
mv "$state/export/manifest.tsv.tmp" "$state/export/manifest.tsv"
echo "photobook: $(wc -l <"$state/export/manifest.tsv") photos exported"

run_opts=()
[[ $(basename "$podman") == podman ]] && run_opts+=(--cgroups=split)
echo "photobook: engine $target"
[[ $target != evaluate ]] || rm -f "$state"/evaluate/*.txt
cname=photobook-$target-$$
"$podman" run --name "$cname" --rm "${run_opts[@]}" --network=none --cap-drop=all \
	--security-opt=no-new-privileges --read-only --tmpfs /tmp:size=256m \
	--pids-limit=512 -e OMP_NUM_THREADS="$threads" -e HOME=/tmp \
	-v "$previews:/previews:ro" \
	-v "$state:/state:Z" -v "$state/export:/state/export:ro" \
	"$image" "$target" &
job=$!
wait $job
cname=
job=
no_links

if [[ $target == evaluate ]]; then
	verdicts=()
	shopt -s nullglob
	for report in "$state"/evaluate/*.txt; do
		variant=$(basename "$report" .txt)
		"$bridge" report "$variant" "$report" ||
			echo "photobook: cannot report $variant" >&2
		verdict=fail
		[[ $(tail -n 1 "$report") == *": pass" ]] && verdict=pass
		verdicts+=("$variant $verdict")
	done
	shopt -u nullglob
	detail=$(printf '%s, ' "${verdicts[@]}")
	trap - EXIT
	status "done" "${detail%, }"
	echo "photobook: done evaluate; results in $state/evaluate/"
else
	count=$(wc -l <"$state/select/$target.txt")
	"$bridge" trips "$target" "$state/select/$target.trips.txt" ||
		echo "photobook: cannot report the trips" >&2
	trap - EXIT
	status ranked "$count suggestions"
	echo "photobook: done $target; $count suggestions"
fi
