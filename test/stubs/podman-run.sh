#!/bin/bash
echo "$*" >>"$CALLS"
if [[ $1 == stop ]]; then
	[[ -f $CALLS.pid ]] || exit 1
	[[ -f $CALLS.stopped ]] || kill "$(cat "$CALLS.pid")"
	touch "$CALLS.stopped"; exit 0
fi
if [[ $1 == exec && $2 == -u ]]; then
	case "$*" in
	*rueckschau:users*) printf '%s' "${FEED_USERS-}"; exit "${USERS_RC-0}" ;;
	*"rueckschau:user "*)
		[[ ${*: -1} != "${USER_FAIL-}" ]] || exit 1
		printf '%s\n' "${USER_FILE-"{}"}"; exit 0 ;;
	esac
	echo abc123; exit 0
fi
if [[ $1 == exec ]]; then
	cat >"$CALLS.sql"; sleep "${EXPORT_SLEEP-0}"
	[[ -n ${EXPORT_EMPTY-} ]] || printf '1\tx\n2\tx\n'
	exit "$EXPORT_RC"
fi
if [[ ${*: -1} == contract ]]; then
	[[ $ENGINE == contract-block ]] && { echo $$ >"$CALLS.pid"; exec sleep 60; }
	[[ $ENGINE == contract-flood ]] && { yes 1 | head -c 100000000; exit 0; }
	[[ ${CONTRACT-1} == fail ]] && exit 1
	echo "${CONTRACT-1}"; exit 0
fi
st=$STATE
for a in "$@"; do [[ $a != *:/state:Z ]] || st=${a%:/state:Z}; done
case $ENGINE in
block) echo $$ >"$CALLS.pid"; exec sleep 60 ;;
late) sleep 1; echo $$ >"$CALLS.pid"; exec sleep 60 ;;
link) ln -s /etc/hostname "$st/link"; exit 0 ;;
feed-link) [[ $st == */union ]] || { ln -s /etc/hostname "$st/link"; exit 0; } ;;
fifo) mkfifo "$st/fifo"; exit 0 ;;
esac
[[ -z ${FEED_FAIL-} || $st != */"$FEED_FAIL" ]] || exit 1
if [[ " $* " == *" img feed "* ]]; then
	mkdir -p "$st/feed"; echo '{"results": []}' >"$st/feed/results.json"
	echo header >"$st/feed/photos.tsv"
fi
exit 0
