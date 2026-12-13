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
summary_max=1048576
photos_header=$'fileid\tevent\ttrip\tmoment\tmotive\tscene\tscore\tslot\treason'
target_re='^([0-9]{4}|evaluate)$'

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
	[[ $detail =~ ^[A-Za-z0-9\ ,.+_-]*$ ]] || die "bad detail"
	printf '{"target":"%s","state":"%s","time":%d,"detail":"%s"}\n' \
		"$target" "$word" "$(date +%s)" "$detail" |
		www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/status.json.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/status.json"' sh "$dir"
	;;
report)
	variant=${2:-} file=${3:-}
	[[ $variant =~ ^[a-z0-9_-]+$ ]] || die "bad variant"
	[[ -f $file ]] || die "$file is missing"
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/report-$2.txt.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/report-$2.txt"' sh "$dir" "$variant" <"$file"
	;;
trips)
	year=${2:-} file=${3:-}
	[[ $year =~ ^[0-9]{4}$ ]] || die "bad year"
	[[ -f $file && -s $file ]] || die "$file is missing or empty"
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/trips-$2.txt.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/trips-$2.txt"' sh "$dir" "$year" <"$file"
	;;
photos)
	year=${2:-} file=${3:-}
	[[ $year =~ ^[0-9]{4}$ ]] || die "bad year"
	[[ -f $file && -s $file ]] || die "$file is missing or empty"
	[[ $(wc -c <"$file") -le $photos_max ]] || die "$file is too large"
	[[ $(head -n 1 -- "$file") == "$photos_header" ]] || die "$file has a wrong header"
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/photos-$2.tsv.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/photos-$2.tsv"' sh "$dir" "$year" <"$file"
	;;
summary)
	year=${2:-} file=${3:-}
	[[ $year =~ ^[0-9]{4}$ ]] || die "bad year"
	[[ -f $file && -s $file ]] || die "$file is missing or empty"
	[[ $(wc -c <"$file") -le $summary_max ]] || die "$file is too large"
	python3 -I -c 'import json, sys
sys.exit(not isinstance(json.load(sys.stdin).get("trips"), list))' <"$file" ||
		die "$file is not a summary with a trips list"
	www sh -c 'umask 027 && mkdir -p "$1" && tmp=$(mktemp "$1/summary-$2.json.XXXXXX") &&
cat >"$tmp" && mv -f "$tmp" "$1/summary-$2.json"' sh "$dir" "$year" <"$file"
	;;
*) die "usage: rueckschau-bridge.sh request | status <target> <state> [detail] | report <variant> <file> | trips <year> <file> | photos <year> <file> | summary <year> <file>" ;;
esac
