#!/bin/bash
set -euo pipefail
umask 077

(($# == 3)) || {
	echo "usage: move.sh check|switch|back USER FOLDER" >&2
	exit 2
}
step=$1 user=$2 folder=$3
here=$(dirname "$(readlink -f "$0")")

sql() {
	"${RUECKSCHAU_PODMAN:-podman}" exec -i "${RUECKSCHAU_DB_CONTAINER:-nextcloud-db}" \
		psql -U nextcloud -d nextcloud -qX -v ON_ERROR_STOP=1 -v user="$user"
}

table() {
	sql <<<"copy ($1) to stdout with (format csv, header, delimiter E'\t', quote E'\b')"
}

case $step in
check)
	rm -f "$folder"/{old,groups,new,doubts}.tsv
	table "select id, file_id, x, y, width, height, cluster_id, threshold from oc_recognize_face_detections where user_id = :'user' order by id" >"$folder/old.tsv"
	table "select id, nullif(title, '') as title from oc_recognize_face_clusters where user_id = :'user' order by id" >"$folder/groups.tsv"
	"$here/faces.py" "$folder/old.tsv" "$folder/groups.tsv" "$folder/faces.tsv" "$folder/new.part" "$folder/doubts.tsv"
	mv "$folder/new.part" "$folder/new.tsv"
	;;
switch)
	[[ -s $folder/new.tsv ]] || {
		echo "run check first: $folder/new.tsv is missing or empty" >&2
		exit 2
	}
	{
		echo "begin;"
		echo "create table rueckschau_new_faces (file_id bigint, x float, y float, width float, height float, cluster_id bigint, old_id bigint, reason text, sure float, vector text);"
		echo "copy rueckschau_new_faces from stdin with (null '');"
		cat "$folder/new.tsv"
		printf '%s\n' '\.'
		cat "$here/switch.sql"
		echo "commit;"
	} | sql
	;;
back) sql <"$here/back.sql" ;;
*) exit 2 ;;
esac
