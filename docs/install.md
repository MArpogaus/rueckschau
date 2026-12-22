# Install

The steps put the app, the host scripts and the units on a Nextcloud
host. This is the one install guide of the Nextcloud side. Run the
commands on the host as `core`. They assume the service user `nextcloud`.
Test each command on the test VM first.

Nextcloud needs the Memories app, installed and indexed: the
`oc_memories` tables hold the photos. It also needs the Photos app for
the albums. The Recognize app is optional and adds the faces. The host
needs `python3` for the bridge and run scripts.

The engine runs from a container image of the repository
[photosieve](https://github.com/MArpogaus/photosieve).
Take its digest from the release notes of the tag of this repository
that you install. Always pin the image by digest.

## Before you start

Open the root gate and set the variables in each new shell. The gate
closes after the timer. Replace the placeholders in `<>` first.

```sh
root-gate on --timer 1h
SRC=$HOME/rueckschau
NCHOME=/var/services/nextcloud
IMAGE=ghcr.io/marpogaus/photosieve@sha256:<digest>
NC_USER=<your Nextcloud user id>
ncu() { run0 systemd-run --machine=nextcloud@ --user --wait --pipe --collect --quiet "$@"; }
```

Check out a release tag of this repository on the host once. The notes
of each release name the engine digest that it works with. Use that
digest in `IMAGE`.

```sh
git clone https://github.com/MArpogaus/rueckschau "$SRC"
git -C "$SRC" checkout <tag>
```

## State directory

Create the state directory as a Btrfs subvolume, so that it stays out of
snapshots and backups. The engine writes its manifest and results there.

```sh
run0 -u nextcloud btrfs subvolume create "$NCHOME/data/photosieve"
run0 -u nextcloud chmod 0700 "$NCHOME/data/photosieve"
```

## Parameters

Copy the parameter template of the engine out of the image into the
state directory. The first command also pulls the image, about 850 MB,
without progress output.

```sh
ncu sh -c 'podman run --rm --network=none --cap-drop=all --read-only --entrypoint cat "$1" /opt/photosieve/params.yaml \
  > ~/data/photosieve/params.yaml' sh "$IMAGE"
```

The section "Parameters" of the engine
[operations](https://github.com/MArpogaus/photosieve/blob/dev/docs/operations.md)
explains each key.

## Host scripts

Create `bin` in the home of the service user, then copy the scripts and
the export query into it.
The run script reads `rueckschau-export.sql` from the folder of the
script. Each copy replaces its file in one step, so a running script
keeps its old copy.

```sh
run0 -u nextcloud mkdir -p "$NCHOME/bin"
for f in rueckschau-run.sh rueckschau-apply.sh rueckschau-bridge.sh; do
  run0 install -o nextcloud -m 0755 "$SRC/host/$f" "$NCHOME/bin/$f.new" &&
  run0 mv -f "$NCHOME/bin/$f.new" "$NCHOME/bin/$f"; done
run0 install -o nextcloud -m 0644 "$SRC/sql/export.sql" "$NCHOME/bin/rueckschau-export.sql"
```

## Inventory

The inventory query prints photos, favorites and preview coverage per
year. It runs in a read-only database session.

```sh
run0 cat "$SRC/sql/inventory.sql" |
  ncu podman exec -i -u postgres -e PGOPTIONS="-c default_transaction_read_only=on" nextcloud-db \
  psql -U nextcloud -d nextcloud -v ON_ERROR_STOP=1 -v uid="$NC_USER"
```

- A favorite is a photo that you like. A year in which you marked all
  the photos that you like is a book year. The engine trains on its
  favorites.
- `no_exif_date` counts photos without an EXIF capture date, for example
  photos saved from messengers. Memories dates them by the file time,
  which can be years off.
- `with_gps` counts photos with a position; trip detection needs them.
  `with_place` counts photos with a Memories place.
- `no_1024` counts photos without a 1024 preview. The engine skips them,
  and a favorite without a preview loses its label. `no_1024_gb` is the
  size of the originals that a backfill reads.
- Backfill the previews of one folder before a run:
  `ncu podman exec -u www-data nextcloud-app php occ preview:generate-all --path="/<user>/files/<folder>"`.

## App

Copy `app/rueckschau` into `custom_apps`, upgrade and enable it.

```sh
tar -C "$SRC/app" -c rueckschau |
  ncu podman exec -i -u www-data nextcloud-app sh -c "rm -rf /var/www/html/custom_apps/rueckschau && tar -x -C /var/www/html/custom_apps && chmod -R o+rX /var/www/html/custom_apps/rueckschau"
ncu podman exec -u www-data nextcloud-app php occ upgrade
ncu podman exec -u www-data nextcloud-app php occ app:enable rueckschau
```

## Units

Write the 4 units with the instance id and reload systemd. Create
`/etc/rueckschau.env` from the template once; a second run
keeps it. The template sets the image, the user id and the limits.

```sh
ID=$(ncu podman exec -u www-data nextcloud-app php occ config:system:get instanceid) && test -n "$ID" &&
for f in rueckschau@.service rueckschau-request.service rueckschau-request.path rueckschau-feed.timer; do
  sed "s/INSTANCEID/$ID/" "$SRC/host/$f" | run0 tee "/etc/systemd/system/$f" >/dev/null
done
run0 systemctl daemon-reload
run0 test -e /etc/rueckschau.env || {
  run0 cp "$SRC/host/rueckschau.env.example" /etc/rueckschau.env
  run0 sed -i -e "s|^RUECKSCHAU_IMAGE=.*|RUECKSCHAU_IMAGE=$IMAGE|" -e "s|^RUECKSCHAU_USER=.*|RUECKSCHAU_USER=$NC_USER|" /etc/rueckschau.env; }
run0 systemctl --no-pager cat rueckschau@.service rueckschau-request.service rueckschau-request.path rueckschau-feed.timer
```

Read the units. Enable the path unit only after a backtest passed, as
"Step 1" of the engine
[operations](https://github.com/MArpogaus/photosieve/blob/dev/docs/operations.md)
describes:

```sh
run0 systemctl enable --now rueckschau-request.path
```

## Copies review

The page `Copies` of a year lists groups of strict copies, one group at
a time. The checked members go to the trash of the user, and the user can
restore them. The trash app must be on for the user. If it is off, the
page offers nothing. The page and the delete view of the feed keep a
photo that is in an album or larger than the trash takes. When the trash
app deletes a photo for good, for example because its move failed, the
page says so.

Set the protected folders in the administration settings of the app,
one folder per line, relative to the files of the user, for example
`/Documents`. The page and the delete view of the feed never move a
file in these folders or below them to the trash. The list is empty by default. Set it before the first review.

Nextcloud removes files from the trash after the retention time. Check
the setting of the host before you trust the trash:

```sh
ncu podman exec -u www-data nextcloud-app php occ config:system:get trashbin_retention_obligation
```

No output means that the default `auto` is in force: Nextcloud removes
files when the trash needs space, at any age. Set two numbers, for
example `30, 365`, if you want to review the trash later.

## Update

In a new shell, run the first block of "Before you start" again.
Update only while no run is active. Both commands must list nothing.

```sh
run0 systemctl list-units --state=active,activating,deactivating 'rueckschau@*'
run0 systemctl --machine=nextcloud@ --user list-units --state=active,activating,deactivating 'rueckschau-*'
```

Run `git -C "$SRC" fetch --tags && git -C "$SRC" checkout <tag>` and set `IMAGE` to the new digest.
A new engine digest alone works with the installed tag when its release
notes keep the contract number and the column list. Then only set the
new digest with the block below. The run script stops before the export
when the contract numbers differ. In that case, use an image with the
contract number in `test/golden/contract.txt` of the installed release.
Or check out the release of rueckschau that fits the image.
Copy the scripts again with the block "Host scripts". Run the blocks
"App" and "Units". Then set the new digest and restart the path unit:

```sh
run0 sed -i "s|^RUECKSCHAU_IMAGE=.*|RUECKSCHAU_IMAGE=$IMAGE|" /etc/rueckschau.env
run0 systemctl restart rueckschau-request.path
```

The run keeps the index in the folder `index/` of the state. A state of
an older release holds `index.sqlite` at its top. Move it once before
the next run:

```sh
ncu sh -c 'cd ~/data/photosieve && mkdir -p index && for f in index.sqlite index.sqlite-wal index.sqlite-shm; do [ ! -f "$f" ] || mv -n "$f" index/; done'
```

When the state holds the folders `embed/` and `quality/`, run the engine
target `import-npz` once before the next run. The section "Index" of
the engine
[operations](https://github.com/MArpogaus/photosieve/blob/dev/docs/operations.md)
shows the command.

## States

The page shows one of 4 states.

| State | Meaning |
|---|---|
| `running` | The engine works. |
| `ranked` | The run picked the suggestions, and the apply script sets the tag and the albums. |
| `done` | The tag and the albums hold the suggestions, the backtest finished, or the feed run ended. |
| `failed` | The journal of `rueckschau@<target>` holds the error. |

While a request waits or a run is `running` or `ranked`, the page offers
no new run. A `running` or `ranked` state older than 37 hours counts as
stale, and the page offers runs again. A request waits while a run is
active, also a backtest that you started by hand. It starts when that
run ends. "Withdraw the request" removes it.

A request that stays while no run is active means that the path unit
does not watch. Check it with
`run0 systemctl status rueckschau-request.path`. The run unit
skips while any `rueckschau-*` unit of the service user runs.

## Host scripts and variables

`rueckschau-run.sh <year>|evaluate|feed` first checks the contract of the
image. An image with another contract stops the run before the export.
Then the script exports the manifest. It runs the engine target `index`,
and then `collection year <year>` and `collection trips <year>`, or
`evaluate`. The `params.yaml` of the state must name the collections
`year` (filter `year`) and `trips` (filter `trips`), as in the template
of the engine. `rueckschau-apply.sh <year>` makes the tag hold exactly
the suggestions with one `occ rueckschau:apply` call, and touches no
other tag and no favorite. Then one `occ rueckschau:albums` call gets
the year picks and the trip picks. It makes the albums
`Rückschau <year>` and `Reise <start> bis <end>`. Each run resets these
albums to the picks. The user must have the Photos app enabled. The app
writes each run to `journal.tsv` in its app data.
`rueckschau-bridge.sh` reads a request of the app and writes its status.
It also writes the backtest reports, the trips tables, the photos tables
of both collections, the summaries and the copies tables. It writes the
feed files of each user too. All 3 run as
the service user. The bridge reads and writes the app's files inside
`nextcloud-app` as `www-data`. Without the bridge, the run script works
and the apply script sets the tag. The albums step then stops, because
it needs the photos tables and the summary that the bridge copies.

| Variable | Default | Read by | Meaning |
|---|---|---|---|
| `RUECKSCHAU_IMAGE` | required | run | Engine image, pinned by digest |
| `RUECKSCHAU_USER` | required for a year and `evaluate` | run, apply | Nextcloud user id |
| `RUECKSCHAU_STATE` | `~/data/photosieve` | run, apply | State directory, a 0700 subvolume |
| `RUECKSCHAU_DATA` | `~/data/data` | run | Nextcloud data directory on the host |
| `RUECKSCHAU_THREADS` | 3 | run | CPU threads of the engine |
| `RUECKSCHAU_PODMAN` | `podman` | run, apply, bridge | Container command |
| `RUECKSCHAU_APP_CONTAINER` | `nextcloud-app` | run, apply, bridge | Nextcloud container |
| `RUECKSCHAU_DB_CONTAINER` | `nextcloud-db` | run | Database container |
| `RUECKSCHAU_DB_USER` | `nextcloud` | run | Database user |
| `RUECKSCHAU_DB_NAME` | `nextcloud` | run | Database name |
| `RUECKSCHAU_FEED_BUDGET` | 3600 | run | Seconds for the index of a feed run, at least 60; a backtest starts only before the end |

The unit reads `RUECKSCHAU_SERVICE_USER`, `RUECKSCHAU_SERVICE_HOME`,
`RUECKSCHAU_IMAGE`, `RUECKSCHAU_USER`, `RUECKSCHAU_MEMORY` and
`RUECKSCHAU_CPU` from `/etc/rueckschau.env`. It passes only the
image and the user to the run script and the user to the apply
script; the other variables keep their defaults. A lower `RUECKSCHAU_CPU` slows the 3 engine threads down. For
the memory limit, see the peak memory in section 6 of the engine's
[design](https://github.com/MArpogaus/photosieve/blob/dev/docs/design.md).

## Backtest and yearly run

The backtest and the yearly run are in the
[operations](https://github.com/MArpogaus/photosieve/blob/dev/docs/operations.md)
of the engine.

## Feed

The feed run makes the results of each user who turns the feed on
(`docs/design.md` 2.6). It needs an image with the contract of `test/golden/contract.txt` and the
`params.yaml` of the state. `RUECKSCHAU_USER` does not apply to it.
Enable the nightly timer:

```sh
run0 systemctl enable --now rueckschau-feed.timer
```

To start a feed run now, for example after the install:

```sh
run0 systemctl start --no-block rueckschau@feed.service
```

Each user turns the feed on in the personal settings, section
"Rückschau". The same section holds the scopes and the years of the
user. `occ rueckschau:users` lists the users with the feed on, and
`occ rueckschau:user` prints the scopes file of a user.

```sh
ncu podman exec -u www-data nextcloud-app php occ rueckschau:users
ncu podman exec -u www-data nextcloud-app php occ rueckschau:user <user>
```

The first run indexes all years of all users, one hour each night.
The feed of a year appears once each photo of the year has its index
row. A backtest of a user runs only while the budget has time left.
Else it waits for the next night. The status of the admin page shows
the number of users and the minutes of the last run. It names the
failed users, `index` for a failed index and `bad-id` for a bad user id. The run deletes the state of each user who turned the
feed off.
