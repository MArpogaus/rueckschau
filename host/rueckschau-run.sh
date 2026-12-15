#!/bin/bash
set -euo pipefail
umask 077

die() {
	echo "rueckschau: $*" >&2
	exit 2
}

target=${1:-}
case $target in
evaluate | [0-9][0-9][0-9][0-9]) ;;
*) die "usage: rueckschau-run.sh <year>|evaluate" ;;
esac
image=${RUECKSCHAU_IMAGE:?RUECKSCHAU_IMAGE is not set}
user=${RUECKSCHAU_USER:?RUECKSCHAU_USER is not set}
[[ $user =~ ^[A-Za-z0-9_.@-]+$ ]] || die "bad Nextcloud user id"
state=${RUECKSCHAU_STATE:-$HOME/data/photosieve}
data=${RUECKSCHAU_DATA:-$HOME/data/data}
threads=${RUECKSCHAU_THREADS:-3}
[[ $threads =~ ^[0-9]+$ ]] || die "bad RUECKSCHAU_THREADS"
podman=${RUECKSCHAU_PODMAN:-podman}
app=${RUECKSCHAU_APP_CONTAINER:-nextcloud-app}
db=${RUECKSCHAU_DB_CONTAINER:-nextcloud-db}
db_user=${RUECKSCHAU_DB_USER:-nextcloud}
db_name=${RUECKSCHAU_DB_NAME:-nextcloud}
[[ -d $state ]] || die "$state does not exist; create it as a subvolume first"
exec 9<"$state"
flock -n 9 || die "another run holds the lock on $state"
bridge="$(dirname "$0")/rueckschau-bridge.sh"
export_sql="$(dirname "$0")/rueckschau-export.sql"
[[ -f $export_sql ]] || die "$export_sql is missing"
only_files() {
	local other
	other=$(find "$state" ! -type f ! -type d -print -quit)
	[[ -z $other ]] || die "a symlink or special file is in the state: $other"
}
status() {
	"$bridge" status "$target" "$@" || echo "rueckschau: cannot report the status" >&2
}
trap 'rm -f "$state/export/manifest.tsv.tmp"; status failed' EXIT
cname=
job=
stop_all() {
	while [[ -n $cname ]] && kill -0 "$job" 2>/dev/null; do
		"$podman" stop -t 30 "$cname" >/dev/null 2>&1 || sleep 1
	done
	kill "$job" 2>/dev/null || true
	[[ -z $job ]] || wait "$job" || true
	exit 143
}
trap stop_all TERM INT
status running
only_files

run_opts=()
[[ $(basename "$podman") == podman ]] && run_opts+=(--cgroups=split)
start() {
	cname=rueckschau-$target-$1-$$
	shift
	"$podman" run --name "$cname" --rm "${run_opts[@]}" --network=none --cap-drop=all \
		--security-opt=no-new-privileges --read-only --pids-limit=512 "$@" &
	job=$!
	wait $job
	cname=
	job=
}
contract=1
exec {answer}> >(head -c 16 >"$state/contract.txt")
reader=$!
start contract "$image" contract </dev/null >&"$answer" || true
exec {answer}>&-
wait "$reader"
got=$(<"$state/contract.txt")
[[ $got =~ ^[0-9]+$ ]] || got=none
[[ $got == "$contract" ]] || die "the image has the engine contract $got; this script needs $contract: use an image with contract $contract, or the rueckschau release that fits the image"

instanceid=$("$podman" exec -u www-data "$app" php /var/www/html/occ \
	config:system:get instanceid </dev/null)
[[ $instanceid =~ ^[a-z0-9]+$ ]] || die "bad instanceid"
previews="$data/appdata_$instanceid/preview"

echo "rueckschau: export $user"
mkdir -p "$state/export"
"$podman" exec -i -u postgres \
	-e PGOPTIONS='-c default_transaction_read_only=on' "$db" \
	psql -U "$db_user" -d "$db_name" -At -F $'\t' -v ON_ERROR_STOP=1 \
	-v uid="$user" <"$export_sql" >"$state/export/manifest.tsv.tmp" &
job=$!
wait $job
job=
mv "$state/export/manifest.tsv.tmp" "$state/export/manifest.tsv"
echo "rueckschau: $(wc -l <"$state/export/manifest.tsv") photos exported"

engine() {
	echo "rueckschau: engine $*"
	start "$1" --tmpfs /tmp:size=256m -e OMP_NUM_THREADS="$threads" -e HOME=/tmp \
		-v "$previews:/previews:ro" \
		-v "$state:/state:Z" -v "$state/export:/state/export:ro" \
		"$image" "$@"
	only_files
}
[[ $target != evaluate ]] || rm -f "$state"/evaluate/*.txt
engine index
if [[ $target == evaluate ]]; then
	engine evaluate
	verdicts=()
	shopt -s nullglob
	for report in "$state"/evaluate/*.txt; do
		variant=$(basename "$report" .txt)
		[[ $variant =~ ^[a-z0-9_-]+$ ]] || die "a report in $state/evaluate has no variant name"
		verdict=fail
		if "$bridge" report "$variant" "$report"; then
			[[ $(tail -n 1 "$report") == *": pass" ]] && verdict=pass
		else
			echo "rueckschau: cannot report $variant" >&2
		fi
		verdicts+=("$variant $verdict")
	done
	shopt -u nullglob
	detail=$(printf '%s, ' "${verdicts[@]}")
	trap - EXIT
	status "done" "${detail%, }"
	echo "rueckschau: done evaluate; results in $state/evaluate/"
else
	engine collection year "$target"
	engine collection trips "$target"
	year_files=$state/select/$target-year
	trip_files=$state/select/$target-trips
	[[ -f $year_files.txt ]] || die "$year_files.txt is missing"
	(($(wc -c <"$year_files.txt") <= $(wc -c <"$state/export/manifest.tsv"))) ||
		die "$year_files.txt is larger than the manifest"
	count=$(wc -l <"$year_files.txt")
	"$bridge" trips "$target" "$trip_files.trips.txt" ||
		echo "rueckschau: cannot report the trips" >&2
	"$bridge" photos "$target" "$year_files.photos.tsv" "$year_files.json" "$trip_files.photos.tsv" ||
		echo "rueckschau: cannot report the photos" >&2
	"$bridge" copies "$target" "$year_files.copies.tsv" ||
		echo "rueckschau: cannot report the copies" >&2
	trap - EXIT
	status ranked "$count suggestions"
	echo "rueckschau: done $target; $count suggestions"
fi
