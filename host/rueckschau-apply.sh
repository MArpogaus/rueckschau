#!/bin/bash
set -euo pipefail
umask 077

die() {
	echo "rueckschau: $*" >&2
	exit 2
}

year=${1:-}
if [[ $year == evaluate ]]; then
	echo "rueckschau: evaluate has nothing to apply"
	exit 0
fi
[[ $year =~ ^[0-9]{4}$ ]] || die "usage: rueckschau-apply.sh <year>|evaluate"
bridge="$(dirname "$0")/rueckschau-bridge.sh"
status() {
	"$bridge" status "$year" "$@" || echo "rueckschau: cannot report the status" >&2
}
trap 'status failed' EXIT
state=${RUECKSCHAU_STATE:-$HOME/data/photosieve}
podman=${RUECKSCHAU_PODMAN:-podman}
app=${RUECKSCHAU_APP_CONTAINER:-nextcloud-app}
db=${RUECKSCHAU_DB_CONTAINER:-nextcloud-db}
db_user=${RUECKSCHAU_DB_USER:-nextcloud}
db_name=${RUECKSCHAU_DB_NAME:-nextcloud}
tag="rueckschau-$year"
max_ids=500

occ() {
	"$podman" exec -u www-data "$app" php /var/www/html/occ "$@" </dev/null
}

declare -A known=() want=() have=()
while IFS=$'\t' read -r fileid _; do
	known[$fileid]=1
done <"$state/export/manifest.tsv"

mapfile -t wanted <"$state/select/$year.txt"
((${#wanted[@]} <= max_ids)) || die "${#wanted[@]} suggestions, more than $max_ids"
for id in "${wanted[@]}"; do
	[[ $id =~ ^[0-9]+$ ]] || die "bad fileid in select/$year.txt"
	[[ -n ${known[$id]+x} ]] || die "fileid $id is not in the manifest"
	want[$id]=1
done

members=$("$podman" exec -i -u postgres \
	-e PGOPTIONS='-c default_transaction_read_only=on' "$db" \
	psql -U "$db_user" -d "$db_name" -At -v ON_ERROR_STOP=1 -v tag="$tag" <<'SQL'
SELECT m.objectid
FROM oc_systemtag_object_mapping m
JOIN oc_systemtag t ON t.id = m.systemtagid
WHERE t.name = :'tag' AND t.visibility = 1 AND t.editable = 0
	AND m.objecttype = 'files'
ORDER BY m.objectid;
SQL
)
current=()
[[ -n $members ]] && mapfile -t current <<<"$members"
for id in "${current[@]}"; do
	[[ $id =~ ^[0-9]+$ ]] || die "bad member id of $tag"
	have[$id]=1
done

added=0 removed=0 failed=0
for id in "${current[@]}"; do
	[[ -n ${want[$id]+x} ]] && continue
	if occ tag:files:delete "$id" "$tag" restricted >/dev/null; then
		removed=$((removed + 1))
	else
		echo "rueckschau: cannot untag $id (deleted file?)" >&2
		failed=$((failed + 1))
	fi
done
for id in "${wanted[@]}"; do
	[[ -n ${have[$id]+x} ]] && continue
	if occ tag:files:add "$id" "$tag" restricted >/dev/null; then
		added=$((added + 1))
	else
		echo "rueckschau: cannot tag $id (deleted file?)" >&2
		failed=$((failed + 1))
	fi
done
trap - EXIT
summary="$added added, $removed removed"
if ((failed > 0)); then
	summary+=", $failed not changed"
fi
summary+=", ${#wanted[@]} suggestions"
status "done" "$summary"
echo "rueckschau: done apply $tag: $summary"
