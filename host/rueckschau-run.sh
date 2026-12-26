#!/bin/bash
set -euo pipefail
umask 077

die() {
	echo "rueckschau: $*" >&2
	exit 2
}

(($# == 0)) || die "usage: rueckschau-run.sh"
image=${RUECKSCHAU_IMAGE:?RUECKSCHAU_IMAGE is not set}
podman=${RUECKSCHAU_PODMAN:-podman}
app=${RUECKSCHAU_APP_CONTAINER:-nextcloud-app}
data=${RUECKSCHAU_DATA:-$HOME/data/data}
engine=${RUECKSCHAU_ENGINE:-$HOME/data/photosieve}
[[ -f $engine/config.yaml ]] || die "$engine/config.yaml is missing"
exec 9<"$engine"
flock -n 9 || die "another run holds the lock on $engine"

occ() {
	"$podman" exec -u www-data "$app" php /var/www/html/occ "$@" </dev/null
}
instance=$(occ config:system:get instanceid)
[[ $instance =~ ^[a-z0-9]+$ ]] || die "bad instanceid"

photosieve() {
	local dir=$1 command=$2
	shift 2
	"$podman" run --rm --cgroups=split --user=33:33 --network=none --cap-drop=all \
		--security-opt=no-new-privileges --security-opt=label=disable --read-only \
		--pids-limit=512 --tmpfs /tmp:size=256m -e HOME=/tmp \
		-e OMP_NUM_THREADS="${RUECKSCHAU_THREADS:-3}" \
		-v "$engine:/engine:ro" -v "$dir:/work" -v "$dir/previews:/work/previews:ro" \
		-v "$dir/photos.tsv:/work/photos.tsv:ro" -v "$dir/named.tsv:/work/named.tsv:ro" "$image" \
		"$command" /work/photos.tsv --store /work/store.sqlite --config /engine/config.yaml "$@"
}

night() {
	local uid=$1 dir="$data/appdata_$instance/rueckschau/$1" taste=()
	[[ $uid =~ ^[A-Za-z0-9_.@-]+$ && $uid != . && $uid != .. ]] || return 1
	occ rueckschau:export --limit "${RUECKSCHAU_LIMIT:-3000}" -- "$uid" || return $(($? == 3 ? 0 : 1))
	photosieve "$dir" extract || return 1
	photosieve "$dir" fit --out /work/taste.json || return 1
	"$podman" unshare test ! -f "$dir/taste.json" || taste=(--taste /work/taste.json)
	photosieve "$dir" rate "${taste[@]}" --out /work/grades.tsv || return 1
	occ rueckschau:import -- "$uid" || return 1
	photosieve "$dir" people --known /work/named.tsv --out /work/faces.tsv
}

list=$(occ rueckschau:users) || die "cannot list the users"
users=()
[[ -z $list ]] || mapfile -t users <<<"$list"
failed=0
for uid in "${users[@]}"; do
	night "$uid" || {
		echo "rueckschau: the run of one user failed: ${uid//[^A-Za-z0-9_.@-]/?}" >&2
		failed=1
	}
done
occ rueckschau:faces || failed=1
exit "$failed"
