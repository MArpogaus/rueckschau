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
photos_max=4194304
copies_max=4194304
text_max=1048576
photos_header=$'fileid\tevent\ttrip\tmoment\tmotive\tscene\tscore\tslot\treason'
copies_header=$'group\tfileid\tkeeper\tcos\tw\th'
target_re='^([0-9]{4}|evaluate|feed)$'
feed_max=67108864
feed_header=$'result\tview\trank\tfileid\tscore'

case ${1:-} in
request)
	target=$(www sh -c 'test -f "$1/request" || exit 0
head -c 16 -- "$1/request"
rm -f -- "$1/request"' sh "$dir" </dev/null)
	target=${target%$'\n'}
	[[ $target =~ $target_re ]] || die "no valid request"
	echo "$target"
	;;
status)
	target=${2:-} word=${3:-} detail=${4:-}
	[[ $target =~ $target_re ]] || die "bad target"
	[[ $word =~ ^(running|ranked|done|failed)$ ]] || die "bad state"
	[[ $detail =~ ^[A-Za-z0-9\ ,.:+_@-]*$ ]] || die "bad detail"
	printf '{"target":"%s","state":"%s","time":%d,"detail":"%s"}\n' \
		"$target" "$word" "$(date +%s)" "$detail" |
		www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/status.json.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/status.json"' sh "$dir"
	;;
report)
	variant=${2:-} file=${3:-}
	[[ $variant =~ ^[a-z0-9_-]+$ ]] || die "bad variant"
	[[ -f $file ]] || die "$file is missing"
	[[ $(wc -c <"$file") -le $text_max ]] || die "$file is too large"
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/report-$2.txt.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/report-$2.txt"' sh "$dir" "$variant" <"$file"
	;;
trips)
	year=${2:-} file=${3:-}
	[[ $year =~ ^[0-9]{4}$ ]] || die "bad year"
	[[ -f $file && -s $file ]] || die "$file is missing or empty"
	[[ $(wc -c <"$file") -le $text_max ]] || die "$file is too large"
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/trips-$2.txt.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/trips-$2.txt"' sh "$dir" "$year" <"$file"
	;;
photos)
	year=${2:-} tsv=${3:-} json=${4:-} trip_tsv=${5:-}
	[[ $year =~ ^[0-9]{4}$ ]] || die "bad year"
	for file in "$tsv" "$trip_tsv"; do
		[[ -f $file && -s $file ]] || die "$file is missing or empty"
		[[ $(wc -c <"$file") -le $photos_max ]] || die "$file is too large"
		[[ $(head -n 1 -- "$file") == "$photos_header" ]] || die "$file has a wrong header"
	done
	[[ -f $json && -s $json ]] || die "$json is missing or empty"
	[[ $(wc -c <"$json") -le $text_max ]] || die "$json is too large"
	python3 -I -c 'import json, sys
sys.exit(not isinstance(json.load(sys.stdin).get("trips"), list))' <"$json" ||
		die "$json is not a summary with a trips list"
	stage='umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/$2.XXXXXX") && cat >"$tmp" && echo "$tmp"'
	new_tsv="" new_json="" new_trips=""
	trap 'if [[ -n $new_tsv$new_json$new_trips ]]; then www rm -f -- ${new_tsv:+"$new_tsv"} ${new_json:+"$new_json"} ${new_trips:+"$new_trips"} </dev/null || true; fi' EXIT
	new_tsv=$(www sh -c "$stage" sh "$dir" "photos-$year.tsv" <"$tsv") || die "cannot copy $tsv"
	new_json=$(www sh -c "$stage" sh "$dir" "summary-$year.json" <"$json") || die "cannot copy $json"
	new_trips=$(www sh -c "$stage" sh "$dir" "tripphotos-$year.tsv" <"$trip_tsv") || die "cannot copy $trip_tsv"
	www sh -c 'mv -f "$1" "$4/photos-$5.tsv" && mv -f "$2" "$4/summary-$5.json" && mv -f "$3" "$4/tripphotos-$5.tsv"' sh \
		"$new_tsv" "$new_json" "$new_trips" "$dir" "$year" </dev/null || die "cannot replace the files"
	new_tsv="" new_json="" new_trips=""
	;;
copies)
	year=${2:-} tsv=${3:-}
	[[ $year =~ ^[0-9]{4}$ ]] || die "bad year"
	[[ -f $tsv && -s $tsv ]] || die "$tsv is missing or empty"
	[[ $(wc -c <"$tsv") -le $copies_max ]] || die "$tsv is too large"
	[[ $(head -n 1 -- "$tsv") == "$copies_header" ]] || die "$tsv has a wrong header"
	new=""
	trap 'if [[ -n $new ]]; then www rm -f -- "$new" </dev/null || true; fi' EXIT
	new=$(www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/$2.XXXXXX") && cat >"$tmp" && echo "$tmp"' sh "$dir" "copies-$year.tsv" <"$tsv") || die "cannot copy $tsv"
	www sh -c 'mv -f "$1" "$2/copies-$3.tsv"' sh "$new" "$dir" "$year" </dev/null || die "cannot replace the copies file"
	new=""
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
	stage='umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/$2.XXXXXX") && cat >"$tmp" && echo "$tmp"'
	new_json="" new_tsv=""
	trap 'if [[ -n $new_json$new_tsv ]]; then www rm -f -- ${new_json:+"$new_json"} ${new_tsv:+"$new_tsv"} </dev/null || true; fi' EXIT
	new_json=$(www sh -c "$stage" sh "$dir/users/$uid" results.json <"$json") || die "cannot copy $json"
	new_tsv=$(www sh -c "$stage" sh "$dir/users/$uid" photos.tsv <"$tsv") || die "cannot copy $tsv"
	www sh -c 'mv -f "$1" "$3/photos.tsv" && mv -f "$2" "$3/results.json"' sh \
		"$new_tsv" "$new_json" "$dir/users/$uid" </dev/null || die "cannot replace the files"
	new_json="" new_tsv=""
	;;
*) die "usage: rueckschau-bridge.sh request | status <target> <state> [detail] | report <variant> <file> | trips <year> <file> | photos <year> <tsv> <json> <trip tsv> | copies <year> <file> | feed <user> <json> <tsv>" ;;
esac
