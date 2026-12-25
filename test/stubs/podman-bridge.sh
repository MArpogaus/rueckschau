#!/bin/bash
if [[ $6 == php ]]; then
	case $9 in datadirectory) echo "$DATADIR" ;; instanceid) echo abc123 ;; esac
	exit 0
fi
[[ -z ${FAIL_MV:-} || $8 != *"mv -f"* ]] || exit 1
shift 5
exec "$@"
