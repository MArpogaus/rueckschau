# Install

The steps put the app, the host scripts and the units on a Nextcloud
host. This is the one install guide of the Nextcloud side. Run the
commands on the host as `core`. They assume the service user `nextcloud`.
Test each command on the test VM first.

Nextcloud needs the Memories app, installed and indexed: the
`oc_memories` tables hold the photos. It also needs the Photos app for
the albums. The Recognize app is optional and adds the faces. The host
needs `python3` for the bridge script.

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
snapshots and backups. The engine writes its index and the results there.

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
for f in rueckschau-run.sh rueckschau-bridge.sh; do
  run0 install -o nextcloud -m 0755 "$SRC/host/$f" "$NCHOME/bin/$f.new" &&
  run0 mv -f "$NCHOME/bin/$f.new" "$NCHOME/bin/$f"; done
run0 install -o nextcloud -m 0644 "$SRC/sql/export.sql" "$NCHOME/bin/rueckschau-export.sql"
```

## Inventory

The inventory query prints photos, favorites and preview coverage per
year of one user. It runs in a read-only database session.

```sh
run0 cat "$SRC/sql/inventory.sql" |
  ncu podman exec -i -u postgres -e PGOPTIONS="-c default_transaction_read_only=on" nextcloud-db \
  psql -U nextcloud -d nextcloud -v ON_ERROR_STOP=1 -v uid="$NC_USER"
```

- A favorite is a photo that the user likes. A year with at least 50
  favorites that the user made outside the feed is a book year. The
  engine learns the taste of the user from the book years.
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

Copy the 2 units and reload systemd. Create `/etc/rueckschau.env` from
the template once; a second run keeps it. The template sets the image
and the limits.

```sh
for f in rueckschau-feed.service rueckschau-feed.timer; do
  run0 install -m 0644 "$SRC/host/$f" "/etc/systemd/system/$f"
done
run0 systemctl daemon-reload
run0 test -e /etc/rueckschau.env || {
  run0 cp "$SRC/host/rueckschau.env.example" /etc/rueckschau.env
  run0 sed -i "s|^RUECKSCHAU_IMAGE=.*|RUECKSCHAU_IMAGE=$IMAGE|" /etc/rueckschau.env; }
run0 systemctl --no-pager cat rueckschau-feed.service rueckschau-feed.timer
```

Read the units, then enable the nightly timer:

```sh
run0 systemctl enable --now rueckschau-feed.timer
```

To start a run now, for example after the install:

```sh
run0 systemctl start --no-block rueckschau-feed.service
```

## Feed

The run makes the results of each user who turns the feed on
(`docs/design.md` 2.5). Each user turns the feed on in the personal
settings, section "Rückschau". The same section holds the scopes of the
user. `occ rueckschau:users` lists the users with the
feed on, and `occ rueckschau:user` prints the scopes file of a user.

```sh
ncu podman exec -u www-data nextcloud-app php occ rueckschau:users
ncu podman exec -u www-data nextcloud-app php occ rueckschau:user <user>
```

The first run indexes all years of all users, 45 minutes each night.
The last quarter of the hour is for the feeds. A photo joins the feed
once it has its index row. Until a year has all rows, its results show
"so far", and the user cannot save or hide them. While the budget has
time left, the feed of a user runs its taste check when the check is
due. Else the check waits for the next night. The run deletes the state
of each user who turned the feed off.

A lost index would empty the feeds. In that case the engine stops with
an error, the app keeps the last feed, and the status names the user.
The next nights build the index again.

## Trash

The view `delete` of the feed moves the checked photos to the trash of
the user, and the user can restore them. The trash app must be on for
the user. If it is off, the page says so at each photo, and nothing goes. The view keeps a photo
that is in an album or larger than the trash takes. When the trash app
deletes a photo for good, for example because its move failed, the
page says so.

Set the protected folders in the administration settings of the app,
one folder per line, relative to the files of the user, for example
`/Documents`. The delete view of the feed never moves a file in these
folders or below them to the trash. The line `/` protects all photos,
and so does a line with `.` or `..` as a folder. The list is empty by
default. Set it before the users see the feed.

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
run0 systemctl list-units --state=active,activating,deactivating 'rueckschau-feed.service'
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
"App" and "Units". Then set the new digest and restart the timer:

```sh
run0 sed -i "s|^RUECKSCHAU_IMAGE=.*|RUECKSCHAU_IMAGE=$IMAGE|" /etc/rueckschau.env
run0 systemctl restart rueckschau-feed.timer
```

## Update from an install with the year run

An earlier install also had a run for one year, with a tag, albums, a
copies page and run requests from the app. This release has only the
feed. Remove the parts of the year run by hand, once, after the update.

Remove the old units, the apply script and the user variable:

```sh
run0 systemctl disable --now rueckschau-request.path
run0 rm -f /etc/systemd/system/rueckschau@.service /etc/systemd/system/rueckschau-request.service /etc/systemd/system/rueckschau-request.path
run0 systemctl daemon-reload
run0 sed -i '/^RUECKSCHAU_USER=/d' /etc/rueckschau.env
run0 rm -f "$NCHOME/bin/rueckschau-apply.sh"
```

Remove the files of the year run from the app data and from the state.
The run keeps the index in the folder `index/` of the state, so move an
older `index.sqlite` there first. The next run then indexes only new
photos.

```sh
ncu podman exec -u www-data nextcloud-app sh -c 'cd "$(php /var/www/html/occ config:system:get datadirectory)/appdata_$(php /var/www/html/occ config:system:get instanceid)/rueckschau" &&
  rm -f status.json request report-*.txt trips-*.txt photos-*.tsv summary-*.json tripphotos-*.tsv copies-*.tsv'
ncu sh -c 'cd ~/data/photosieve && mkdir -p index && for f in index.sqlite index.sqlite-wal index.sqlite-shm; do [ ! -f "$f" ] || mv -n "$f" index/; done'
ncu sh -c 'cd ~/data/photosieve && rm -rf export select evaluate split embed quality'
```

Remove the values of the app for the user of the year run. List them
first, then delete `albums` and each `skipped-<year>`:

```sh
ncu podman exec -u www-data nextcloud-app php occ user:setting "$NC_USER" rueckschau
ncu podman exec -u www-data nextcloud-app php occ user:setting "$NC_USER" rueckschau albums --delete
```

The tag `rueckschau-<year>` of each year stays in Memories. Find its id
with `occ tag:list` and delete it with `occ tag:delete <id>`. The albums
`Rückschau <year>` and `Reise <start> bis <end>` now belong to the user.
The app never changes them again.

## States

The administration page shows the state of the last run.

| State | Meaning |
|---|---|
| `running` | The run works. |
| `done` | The run ended. The detail counts the users and names each failed user. |
| `failed` | The journal of `rueckschau-feed.service` holds the error. |

A `running` state older than 37 hours counts as stale: the host
stopped the run without a report, for example after a power loss. The
run unit skips while any `rueckschau-*` unit of the service user runs,
for example a run that you started by hand.

## Host scripts and variables

`rueckschau-run.sh` takes no argument. It first checks the contract of
the image. An image with another contract stops the run before the
export. Then the script runs the feed of each user with the feed on.
`rueckschau-bridge.sh` writes the status and the feed files of each
user. Both run as the service user. The bridge writes the app's files
inside `nextcloud-app` as `www-data`.

| Variable | Default | Read by | Meaning |
|---|---|---|---|
| `RUECKSCHAU_IMAGE` | required | run | Engine image, pinned by digest |
| `RUECKSCHAU_STATE` | `~/data/photosieve` | run | State directory, a 0700 subvolume |
| `RUECKSCHAU_DATA` | `~/data/data` | run | Nextcloud data directory on the host |
| `RUECKSCHAU_THREADS` | 3 | run | CPU threads of the engine |
| `RUECKSCHAU_PODMAN` | `podman` | run, bridge | Container command |
| `RUECKSCHAU_APP_CONTAINER` | `nextcloud-app` | run, bridge | Nextcloud container |
| `RUECKSCHAU_DB_CONTAINER` | `nextcloud-db` | run | Database container |
| `RUECKSCHAU_DB_USER` | `nextcloud` | run | Database user |
| `RUECKSCHAU_DB_NAME` | `nextcloud` | run | Database name |
| `RUECKSCHAU_FEED_BUDGET` | 3600 | run | Seconds of a run: the index ends after 3 quarters (it gets at least 60 seconds), and a taste check starts only before the end |

The unit reads `RUECKSCHAU_SERVICE_USER`, `RUECKSCHAU_SERVICE_HOME`,
`RUECKSCHAU_IMAGE`, `RUECKSCHAU_MEMORY` and `RUECKSCHAU_CPU` from
`/etc/rueckschau.env`. It passes only the image to the run script; the
other variables keep their defaults. A lower `RUECKSCHAU_CPU` slows the
3 engine threads down. Section 6 of the engine's
[design](https://github.com/MArpogaus/photosieve/blob/dev/docs/design.md)
has the peak memory for `RUECKSCHAU_MEMORY`. Above the limit, a user
gets no new feed.
