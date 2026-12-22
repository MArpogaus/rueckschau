#!/bin/bash
set -euo pipefail
shopt -s dotglob
umask 077

die() {
	echo "rueckschau: $*" >&2
	exit 2
}

target=${1:-}
case $target in
evaluate | feed | [0-9][0-9][0-9][0-9]) ;;
*) die "usage: rueckschau-run.sh <year>|evaluate|feed" ;;
esac
good_uid() {
	[[ $1 =~ ^[A-Za-z0-9_.@-]+$ && $1 != . && $1 != .. ]]
}
image=${RUECKSCHAU_IMAGE:?RUECKSCHAU_IMAGE is not set}
if [[ $target != feed ]]; then
	user=${RUECKSCHAU_USER:?RUECKSCHAU_USER is not set}
	good_uid "$user" || die "bad Nextcloud user id"
fi
budget=${RUECKSCHAU_FEED_BUDGET:-3600}
[[ $budget =~ ^[0-9]+$ ]] || die "bad RUECKSCHAU_FEED_BUDGET"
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
trap 'rm -f "$state"/export/manifest.tsv.tmp "$state"/users/*/export/manifest.tsv.tmp; status failed' EXIT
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
	local rc=0
	wait "$job" || rc=$?
	cname=
	job=
	return "$rc"
}
contract=4
exec {answer}> >(head -c 16 >"$state/contract.txt")
reader=$!
start contract "$image" contract </dev/null >&"$answer" || true
exec {answer}>&-
wait "$reader"
got=$(<"$state/contract.txt")
[[ $got =~ ^[0-9]+$ ]] || got=none
[[ $got == "$contract" ]] || die "the image has the engine contract $got; this script needs $contract: use an image with contract $contract, or the rueckschau release that fits the image"

occ() {
	"$podman" exec -u www-data "$app" php /var/www/html/occ "$@" </dev/null
}
instanceid=$(occ config:system:get instanceid)
[[ $instanceid =~ ^[a-z0-9]+$ ]] || die "bad instanceid"
previews="$data/appdata_$instanceid/preview"

mkdir -p "$state/index"

export_files() {
	echo "rueckschau: export $1"
	mkdir -p "$2/export"
	"$podman" exec -i -u postgres \
		-e PGOPTIONS='-c default_transaction_read_only=on' "$db" \
		psql -U "$db_user" -d "$db_name" -At -F $'\t' -v ON_ERROR_STOP=1 \
		-v uid="$1" -v shares="$3" <"$export_sql" >"$2/export/manifest.tsv.tmp" &
	job=$!
	local rc=0
	wait "$job" || rc=$?
	job=
	((rc == 0)) || return "$rc"
	mv "$2/export/manifest.tsv.tmp" "$2/export/manifest.tsv"
	echo "rueckschau: $(wc -l <"$2/export/manifest.tsv") photos exported"
}

engine_in() {
	local dir=$1
	shift
	echo "rueckschau: engine $*"
	start "$1" --tmpfs /tmp:size=256m -e OMP_NUM_THREADS="$threads" -e HOME=/tmp \
		-e PHOTOSIEVE_INDEX_DIR=/index -v "$state/index:/index:Z" \
		-v "$previews:/previews:ro" \
		-v "$dir:/state:Z" -v "$dir/export:/state/export:ro" \
		"$image" "$@" || return
	only_files
}

engine() {
	engine_in "$state" "$@"
}

evaluate_user() {
	local dir=$2 years last=$2/evaluate/years.json
	if ! years=$(python3 -I -c 'import json, sys
user = json.load(sys.stdin)
if not user.get("book_years"):
    sys.exit(1)
print(json.dumps([user["book_years"], user.get("assisted_years", [])]))' <"$dir/scopes.yaml"); then
		rm -rf "$dir/evaluate"
		return 0
	fi
	if [[ -f $last && $(<"$last") == "$years" ]]; then
		[[ -n $(find "$last" -mtime +6) ]] || return 0
	else
		rm -rf "$dir/evaluate"
	fi
	if ((SECONDS >= budget)); then
		echo "rueckschau: the backtest of $1 waits for the next night: the budget is spent"
		return 0
	fi
	rm -rf "$dir/evaluate"
	if engine_in "$dir" evaluate; then
		printf '%s\n' "$years" >"$last"
	else
		echo "rueckschau: no taste for $1: the backtest did not pass its checks" >&2
		rm -rf "$dir/evaluate"
	fi
}

export_user() {
	local uid=$1 dir=$state/users/$1
	mkdir -p "$dir"
	cp "$state/params.yaml" "$dir/params.yaml" || return 1
	occ rueckschau:user -- "$uid" >"$dir/scopes.yaml.tmp" || return 1
	mv "$dir/scopes.yaml.tmp" "$dir/scopes.yaml" || return 1
	export_files "$uid" "$dir" 1
}

feed_user() {
	local uid=$1 dir=$state/users/$1
	if [[ ! -s $dir/export/manifest.tsv ]]; then
		echo "rueckschau: $uid has no photos"
		return 0
	fi
	evaluate_user "$uid" "$dir"
	engine_in "$dir" feed || return 1
	"$bridge" feed "$uid" "$dir/feed/results.json" "$dir/feed/photos.tsv" || return 1
}

index_users() {
	local union=$state/union left
	mkdir -p "$union/export"
	cp "$state/params.yaml" "$union/params.yaml" || return 1
	awk -F '\t' '!seen[$1]++' "$@" /dev/null >"$union/export/manifest.tsv" || return 1
	[[ -s $union/export/manifest.tsv ]] || return 0
	left=$((budget - SECONDS))
	((left >= 60)) || left=60
	engine_in "$union" index --all-years --deadline "$left"
}

if [[ $target == feed ]]; then
	[[ -f $state/params.yaml ]] || die "$state/params.yaml is missing"
	list=$(occ rueckschau:users) || die "cannot list the users of the feed"
	users=()
	[[ -z $list ]] || mapfile -t users <<<"$list"
	declare -A feed_on=()
	for uid in "${users[@]}"; do
		feed_on[$uid]=1
	done
	for dir in "$state"/users/*/; do
		[[ -d $dir ]] || continue
		uid=$(basename "$dir")
		[[ -n ${feed_on[$uid]:-} ]] || rm -rf -- "${state:?}/users/$uid"
	done
	ready=()
	failed=()
	for uid in "${users[@]}"; do
		if ! good_uid "$uid"; then
			echo "rueckschau: a bad user id from occ rueckschau:users" >&2
			failed+=(bad-id)
		elif export_user "$uid"; then
			ready+=("$uid")
		else
			echo "rueckschau: the feed of $uid failed" >&2
			failed+=("$uid")
		fi
	done
	manifests=()
	for uid in "${ready[@]}"; do
		manifests+=("$state/users/$uid/export/manifest.tsv")
	done
	if ! index_users "${manifests[@]}"; then
		echo "rueckschau: the index of the users failed" >&2
		failed+=(index)
	fi
	done_users=0
	for uid in "${ready[@]}"; do
		if feed_user "$uid"; then
			done_users=$((done_users + 1))
		else
			echo "rueckschau: the feed of $uid failed" >&2
			failed+=("$uid")
		fi
	done
	detail="$done_users users in $((SECONDS / 60)) min"
	((done_users != 1)) || detail="1 user in $((SECONDS / 60)) min"
	((${#failed[@]} == 0)) || detail+=", failed: $(printf '%s ' "${failed[@]}")"
	trap - EXIT
	status "done" "${detail% }"
	echo "rueckschau: done feed; $detail"
	exit 0
fi

export_files "$user" "$state" 0
[[ $target != evaluate ]] || rm -f "$state"/evaluate/*.txt
engine index
if [[ $target == evaluate ]]; then
	engine evaluate
	verdicts=()
	shopt -s nullglob
	for report in "$state"/evaluate/*.txt; do
		variant=$(basename "$report" .txt)
		[[ $variant =~ ^[a-z0-9_-]+$ ]] || die "$report has no variant name"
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
	"$bridge" trips "$target" "$trip_files.trips.txt" ||
		echo "rueckschau: cannot report the trips" >&2
	"$bridge" photos "$target" "$year_files.photos.tsv" "$year_files.json" "$trip_files.photos.tsv" ||
		echo "rueckschau: cannot report the photos" >&2
	"$bridge" copies "$target" "$year_files.copies.tsv" ||
		echo "rueckschau: cannot report the copies" >&2
	trap - EXIT
	status ranked
	echo "rueckschau: done $target"
fi
