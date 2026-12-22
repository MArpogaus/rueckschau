#!/bin/bash
# shellcheck disable=SC2016
set -euo pipefail
umask 077

die() {
	echo "rueckschau: $*" >&2
	exit 2
}

podman=${RUECKSCHAU_PODMAN:-podman}
app=${RUECKSCHAU_APP_CONTAINER:-nextcloud-app}

www() {
	"$podman" exec -i -u www-data "$app" "$@"
}

config() {
	www php /var/www/html/occ config:system:get "$1" </dev/null
}

data=$(config datadirectory)
instanceid=$(config instanceid)
[[ $data =~ ^/[A-Za-z0-9/_.-]+$ ]] || die "bad datadirectory"
[[ $instanceid =~ ^[a-z0-9]+$ ]] || die "bad instanceid"
dir="$data/appdata_$instanceid/rueckschau"
text_max=1048576
feed_max=268435456
feed_header=$'result\tview\trank\tfileid\tscore\tkeeper\tetag\tkeeper_etag'

stage() {
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/$2.XXXXXX") && cat >"$tmp" && echo "$tmp"' sh "$1" "$2"
}

case ${1:-} in
status)
	word=${2:-} detail=${3:-}
	[[ $word =~ ^(running|done|failed)$ ]] || die "bad state"
	[[ $detail =~ ^[A-Za-z0-9\ ,.:+_@-]*$ ]] || die "bad detail"
	printf '{"state":"%s","time":%d,"detail":"%s"}\n' "$word" "$(date +%s)" "$detail" |
		www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/$2.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/$2"' sh "$dir" status-feed.json
	;;
feed)
	uid=${2:-} json=${3:-} tsv=${4:-}
	[[ $uid =~ ^[A-Za-z0-9_.@-]+$ && $uid != . && $uid != .. ]] || die "bad user id"
	[[ -f $json && -s $json ]] || die "$json is missing or empty"
	[[ $(wc -c <"$json") -le $text_max ]] || die "$json is too large"
	python3 -I -c 'import json, sys
sys.exit(not isinstance(json.load(sys.stdin).get("results"), list))' <"$json" ||
		die "$json is not a feed with a results list"
	[[ -f $tsv && -s $tsv ]] || die "$tsv is missing or empty"
	[[ $(wc -c <"$tsv") -le $feed_max ]] || die "$tsv is too large"
	[[ $(head -n 1 -- "$tsv") == "$feed_header" ]] || die "$tsv has a wrong header"
	new_json="" new_tsv=""
	trap 'if [[ -n $new_json$new_tsv ]]; then www rm -f -- ${new_json:+"$new_json"} ${new_tsv:+"$new_tsv"} </dev/null || true; fi' EXIT
	new_json=$(stage "$dir/users/$uid" results.json <"$json") || die "cannot copy $json"
	new_tsv=$(stage "$dir/users/$uid" photos.tsv <"$tsv") || die "cannot copy $tsv"
	www sh -c 'mv -f "$1" "$3/photos.tsv" && mv -f "$2" "$3/results.json"' sh \
		"$new_tsv" "$new_json" "$dir/users/$uid" </dev/null || die "cannot replace the files"
	new_json="" new_tsv=""
	;;
*) die "usage: rueckschau-bridge.sh status <state> [detail] | feed <user> <json> <tsv>" ;;
esac
