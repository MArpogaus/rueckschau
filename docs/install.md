# Install

The steps put the app, the host scripts and the units on a Nextcloud
host. The engine image and the one-time state setup are in the engine
repository, `docs/operations.md`. Run the commands on the host as `core`.
Test each command on the test VM first.

```sh
SRC=<path of a checkout of this repository on the host>
IMAGE=ghcr.io/marpogaus/nextcloud-photobook@sha256:<digest>
ncu() { run0 systemd-run --machine=nextcloud@ --user --wait --pipe --collect --quiet "$@"; }
```

## Host scripts

Copy the scripts and the export query into `~/bin` of the service user.
The run script reads `photobook-export.sql` from the folder of the
script. Each copy replaces its file in one step, so a running script
keeps its old copy.

```sh
for f in photobook-run.sh photobook-apply.sh photobook-bridge.sh; do
  run0 install -o nextcloud -m 0755 "$SRC/host/$f" "/var/services/nextcloud/bin/$f.new" &&
  run0 mv -f "/var/services/nextcloud/bin/$f.new" "/var/services/nextcloud/bin/$f"; done
run0 install -o nextcloud -m 0644 "$SRC/sql/export.sql" /var/services/nextcloud/bin/photobook-export.sql
```

## Inventory

```sh
run0 cat "$SRC/sql/inventory.sql" |
  ncu podman exec -i -u postgres -e PGOPTIONS="-c default_transaction_read_only=on" nextcloud-db \
  psql -U nextcloud -d nextcloud -v ON_ERROR_STOP=1 -v uid="$NC_USER"
```

## App

Copy `app/photobook` into `custom_apps`, upgrade and enable it.

```sh
tar -C "$SRC/app" -c photobook |
  ncu podman exec -i -u www-data nextcloud-app sh -c "rm -rf /var/www/html/custom_apps/photobook && tar -x -C /var/www/html/custom_apps"
ncu podman exec -u www-data nextcloud-app php occ upgrade
ncu podman exec -u www-data nextcloud-app php occ app:enable photobook
```

## Units

Write the 3 units with the instance id, reload systemd and read them.
Then create `/etc/nextcloud-photobook.env` from
`host/nextcloud-photobook.env.example`. Set `PHOTOBOOK_IMAGE` to the
image digest and `PHOTOBOOK_USER` to your user id.

```sh
ID=$(ncu podman exec -u www-data nextcloud-app php occ config:system:get instanceid) && test -n "$ID" &&
for f in nextcloud-photobook@.service nextcloud-photobook-request.service nextcloud-photobook-request.path; do
  sed "s/INSTANCEID/$ID/" "$SRC/host/$f" | run0 tee "/etc/systemd/system/$f" >/dev/null
done
run0 systemctl daemon-reload
run0 test -e /etc/nextcloud-photobook.env || run0 cp "$SRC/host/nextcloud-photobook.env.example" /etc/nextcloud-photobook.env
run0 vi /etc/nextcloud-photobook.env
run0 systemctl enable --now nextcloud-photobook-request.path
```

## Update

Update only while no run is active. Copy the scripts again, run the
blocks "App" and "Units", set `PHOTOBOOK_IMAGE` to the new digest and
restart the path unit.

## Host scripts and variables

`photobook-run.sh <year>|evaluate` exports the manifest and runs the
engine. `photobook-apply.sh <year>` makes the tag hold exactly the
suggestions. `photobook-bridge.sh` reads a request of the app and writes
its status, the backtest reports and the trips tables.

| Variable | Default | Read by | Meaning |
|---|---|---|---|
| `PHOTOBOOK_IMAGE` | required | run | Engine image, pinned by digest |
| `PHOTOBOOK_USER` | required | run | Nextcloud user id |
| `PHOTOBOOK_STATE` | `~/data/photobook` | run, apply | State directory, a 0700 subvolume |
| `PHOTOBOOK_DATA` | `~/data/data` | run | Nextcloud data directory on the host |
| `PHOTOBOOK_THREADS` | 3 | run | CPU threads of the engine |
| `PHOTOBOOK_PODMAN` | `podman` | run, apply, bridge | Container command |
| `PHOTOBOOK_APP_CONTAINER` | `nextcloud-app` | run, apply, bridge | Nextcloud container |
| `PHOTOBOOK_DB_CONTAINER` | `nextcloud-db` | run, apply | Database container |
| `PHOTOBOOK_DB_USER` | `nextcloud` | run, apply | Database user |
| `PHOTOBOOK_DB_NAME` | `nextcloud` | run, apply | Database name |
