#!/bin/bash
set -euo pipefail
umask 077

die() {
	echo "rueckschau: $*" >&2
	exit 2
}

year=${1:-}
if [[ $year == evaluate || $year == feed ]]; then
	echo "rueckschau: $year has nothing to apply"
	exit 0
fi
[[ $year =~ ^[0-9]{4}$ ]] || die "usage: rueckschau-apply.sh <year>|evaluate|feed"
bridge="$(dirname "$0")/rueckschau-bridge.sh"
status() {
	"$bridge" status "$year" "$@" || echo "rueckschau: cannot report the status" >&2
}
trap 'status failed' EXIT
user=${RUECKSCHAU_USER:-}
[[ -n $user ]] || die "RUECKSCHAU_USER is not set"
state=${RUECKSCHAU_STATE:-$HOME/data/photosieve}
podman=${RUECKSCHAU_PODMAN:-podman}
app=${RUECKSCHAU_APP_CONTAINER:-nextcloud-app}
tag="rueckschau-$year"
max_ids=500

declare -A known=()
while IFS=$'\t' read -r fileid _; do
	known[$fileid]=1
done <"$state/export/manifest.tsv"

manifest_bytes=$(wc -c <"$state/export/manifest.tsv")
manifest_lines=$(wc -l <"$state/export/manifest.tsv")
read_ids() {
	local -n ids=$1
	local file=select/$year-$2.txt id
	[[ -f $state/$file ]] || die "$file is missing or no regular file"
	(($(wc -c <"$state/$file") <= manifest_bytes)) || die "$file is larger than the manifest"
	(($(wc -l <"$state/$file") <= manifest_lines)) || die "$file has more lines than the manifest"
	mapfile -t ids <"$state/$file"
	for id in "${ids[@]}"; do
		[[ $id =~ ^[0-9]+$ ]] || die "bad fileid in $file"
		[[ -n ${known[$id]+x} ]] || die "fileid $id is not in the manifest"
	done
}
send() {
	(($# == 0)) || printf '%s\n' "$@"
}
year_ids=() trip_ids=()
read_ids year_ids year
read_ids trip_ids trips
((${#year_ids[@]} <= max_ids)) || die "${#year_ids[@]} suggestions, more than $max_ids"

out=$(send "${year_ids[@]}" | "$podman" exec -i -u www-data "$app" php /var/www/html/occ rueckschau:apply "$user" "$tag") ||
	die "occ rueckschau:apply failed: ${out:-no output}"
re='^([0-9]+) added, ([0-9]+) removed, ([0-9]+) not changed$'
[[ $out =~ $re ]] || die "unexpected output of rueckschau:apply: $out"
added=${BASH_REMATCH[1]} removed=${BASH_REMATCH[2]} failed=${BASH_REMATCH[3]}
echo "rueckschau: tag $tag set: $added added, $removed removed"
albums=$({ send "${year_ids[@]}"; echo; send "${trip_ids[@]}"; } | "$podman" exec -i -u www-data "$app" php /var/www/html/occ rueckschau:albums "$user" "$year") ||
	die "occ rueckschau:albums failed, the tag is set: ${albums:-no output}"
re='^([0-9]+) albums, ([0-9]+) added, ([0-9]+) removed, ([0-9]+) skipped$'
[[ $albums =~ $re ]] || die "unexpected output of rueckschau:albums: $albums"
trap - EXIT
summary="tag $added added, $removed removed"
if ((failed > 0)); then
	summary+=", $failed not changed"
fi
summary+=", ${#year_ids[@]} suggestions, albums ${BASH_REMATCH[1]}, ${BASH_REMATCH[2]} added, ${BASH_REMATCH[3]} removed, ${BASH_REMATCH[4]} skipped"
status "done" "$summary"
echo "rueckschau: done apply $tag: $summary"
