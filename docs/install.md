# Install

The steps put the app, the host scripts and the units on a Nextcloud
host. This is the one install guide of the Nextcloud side. Run the
commands on the host as `core`. They assume the service user `nextcloud`.
Test each command on the test VM first.

Nextcloud needs the Memories app, installed and indexed, and the Photos app
for the albums. The Recognize app gives the names of people. Without it,
there are no collections of people.

The engine runs from a container image of the repository
[photosieve](https://github.com/MArpogaus/photosieve). Always pin the
image by digest.

## Before you start

Open the root gate and set the variables in each new shell. The gate
closes after the timer. Replace the placeholders in `<>` first.

```sh
root-gate on --timer 1h
SRC=$HOME/rueckschau
NCHOME=/var/services/nextcloud
IMAGE=ghcr.io/marpogaus/photosieve@sha256:<digest>
ncu() { run0 systemd-run --machine=nextcloud@ --user --wait --pipe --collect --quiet "$@"; }
```

Check out a release tag of this repository on the host once. The notes
of each release name the engine digest that it works with. Use that
digest in `IMAGE`.

```sh
git clone https://github.com/MArpogaus/rueckschau "$SRC"
git -C "$SRC" checkout <tag>
```

## Engine folder

The engine reads its configuration and the model for faces from one folder.
Copy `host/config.yaml` into it. Download `w600k_r50.onnx` of the model pack
`buffalo_l` from [InsightFace](https://github.com/deepinsight/insightface)
and put it next to the file. Its license allows only non-commercial use.
To run without it, delete the lines in `config.yaml`. Then Rückschau shows
collections, but the step for the faces fails and the unit ends with an error.

```sh
run0 install -d -o nextcloud -m 0755 "$NCHOME/data/photosieve"
run0 install -o nextcloud -m 0644 "$SRC/host/config.yaml" "$NCHOME/data/photosieve/config.yaml"
run0 install -o nextcloud -m 0644 w600k_r50.onnx "$NCHOME/data/photosieve/w600k_r50.onnx"
```

The grades and the decisions of each user are in the database, in the
tables `rueckschau_photos` and `rueckschau_decisions`. The store and the
tables that the engine exchanges are in the app data of Nextcloud.

## Image

Pull the engine image once. It has about 850 MB, and podman prints no
progress.

```sh
ncu podman pull "$IMAGE"
```

## Host script

Copy the script into `bin` of the service user. The copy replaces the file in
one step, so a running script keeps its old copy.

```sh
run0 -u nextcloud mkdir -p "$NCHOME/bin"
run0 install -o nextcloud -m 0755 "$SRC/host/rueckschau-run.sh" "$NCHOME/bin/rueckschau-run.sh.new" &&
run0 mv -f "$NCHOME/bin/rueckschau-run.sh.new" "$NCHOME/bin/rueckschau-run.sh"
```

## App

Copy `app/rueckschau` into `custom_apps`, upgrade and enable it.

```sh
tar -C "$SRC/app" -c rueckschau |
  ncu podman exec -i -u www-data nextcloud-app sh -c "rm -rf /var/www/html/custom_apps/rueckschau && tar -x -C /var/www/html/custom_apps && chmod -R o+rX /var/www/html/custom_apps/rueckschau"
ncu podman exec -u www-data nextcloud-app php occ upgrade
ncu podman exec -u www-data nextcloud-app php occ app:enable rueckschau
```

A page loads up to 50 previews per second. A proxy with a request limit must
let them through. For BunkerWeb, allow `100r/s` for `/core/preview` and set
`LIMIT_CONN_MAX_HTTP2: 300` for the site. A lower limit shows empty tiles.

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

## First nights

Each user turns Rückschau on in the personal settings. The command lists
these users:

```sh
ncu podman exec -u www-data nextcloud-app php occ rueckschau:users
```

A run takes up to 3,000 new photos of each user, the newest first. The
other photos follow in the next nights.

## Faces for Recognize

This step is optional. Recognize then takes its faces from the engine, and
Rückschau passes the object tags back to the model of Recognize. Turn it on
only on a server where Recognize has no named people yet. The new faces do
not match groups of the old model. For a user with named people, do the
steps in [migration/README.md](../migration/README.md) together with the switch.
Each user who wants faces must turn Rückschau on first. Photos of other users
get no faces.

Wait until the nights took all photos. A task waits three days for a photo
without grades, then the photo stays without faces. `occ recognize:recrawl`
asks for such photos again.

```sh
ncu podman exec -u www-data nextcloud-app php occ config:app:set recognize taskprocessing.enabled --value=true --type=string
```

The type must be `string`: Recognize ignores the value of a boolean.
Then restart each long worker of the Recognize jobs, because it keeps the old
setting:

```sh
ncu systemctl --user restart nextcloud-recognize.service
```

## Trash

The page "Clean up" moves the files that the user checked to the trash of
the user. An undo restores them. The trash app must be on for
the user, else nothing goes. A photo stays when it has a share, is in an album or
is larger than the trash takes. When the trash app
deletes a photo for good, for example because its move failed, the
page says so.

Set the protected folders in the administration settings of the app,
one folder per line, relative to the files of the user, for example
`/Documents`. The page "Clean up" never moves a file in these
folders or below them to the trash. The line `/` protects all photos,
and so does a line with `.` or `..` as a folder. The list is empty by
default. Set it before the users open the page.

Nextcloud removes files from the trash after the retention time. Check
the setting of the host before you trust the trash:

```sh
ncu podman exec -u www-data nextcloud-app php occ config:system:get trashbin_retention_obligation
```

No output means that the default `auto` is in force: Nextcloud removes
files when the trash needs space, at any age. Set two numbers, for
example `30, 365`, if you want to review the trash later.

## Update

Fetch and check out the new release tag in `$SRC` and set `IMAGE` to its engine digest.
Write the digest to `RUECKSCHAU_IMAGE` in `/etc/rueckschau.env`. Then repeat the
sections "Engine folder", "Image", "Host script", "App" and "Units". Copy the model
only when it is new, and keep your own lines in `config.yaml`.

## Variables

`rueckschau-run.sh` takes no argument. The journal of
`rueckschau-feed.service` shows each run and names each failed user. The
unit skips while another `rueckschau-*` unit of the service user runs.

| Variable | Default | Meaning |
|---|---|---|
| `RUECKSCHAU_IMAGE` | required | Engine image, pinned by digest |
| `RUECKSCHAU_ENGINE` | `~/data/photosieve` | Folder with `config.yaml` and the model |
| `RUECKSCHAU_DATA` | `~/data/data` | Nextcloud data directory on the host |
| `RUECKSCHAU_LIMIT` | 3000 | New photos of a user per run |
| `RUECKSCHAU_THREADS` | 3 | CPU threads of the engine |
| `RUECKSCHAU_PODMAN` | `podman` | Container command |
| `RUECKSCHAU_APP_CONTAINER` | `nextcloud-app` | Nextcloud container |

The unit reads `RUECKSCHAU_SERVICE_USER`, `RUECKSCHAU_SERVICE_HOME`,
`RUECKSCHAU_IMAGE`, `RUECKSCHAU_MEMORY` and `RUECKSCHAU_CPU` from
`/etc/rueckschau.env`. It passes only the image to the run script; the other
variables keep their defaults.
