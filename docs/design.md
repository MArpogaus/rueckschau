# Rückschau: design of the Nextcloud side

The engine in the repository
[photosieve](https://github.com/MArpogaus/photosieve)
ranks the photos of a year. This repository is its Nextcloud adapter:
the export query, the host scripts, the units and the app. The contract
with the engine (manifest columns, preview root, outputs) is in the
engine's `docs/design.md`, section 3.1. Install steps: `docs/install.md`.

## 1. Constraints and facts

### Constraints from the host

- C1: Every `.container` file of the deployment joins the pod and gets
  the role drop-ins. A changed quadlet file restarts
  the pod at the next deploy.
- C2: The role runs one-shot jobs outside the quadlets:
  `pg-dumpall.service.j2` is a root unit with `systemd-inhibit …
  systemd-run --machine=<svc>@ --user --wait --pipe --collect <script>`.
  This design reuses that pattern.
- C3: The host policy rejects images by default and admits
  `ghcr.io/marpogaus/*` only with a signature from the one cosign key.
  A local `podman build` on the host cannot pull its base image.
- C4: The pod is a trust boundary. Services in it connect to each other
  without extra authentication. The database role that the export uses
  can have more rights than it needs; the session is read-only.
- C5: The data directory is `0770 33:33` in the user namespace. Preview
  files are world-readable. A container that runs as root without
  capabilities can read a bind-mounted preview directory. Writable
  volumes carry an SELinux label (`:z` or `:Z`).
- C6: previewgenerator makes square 64 and 256 and fill and cover 256,
  1024 and 4096 every 10 minutes. `preview:pre-generate` covers new or
  changed files only.
- C7: Staged reboot at 03:00 (`--check-inhibitors=yes`), snapshots with
  `pg_dumpall` at 00:00, nightly backup. Recognize has a 300 % CPU
  quota, the preview container 100 %; the memory ceilings already add
  up to more than the RAM.

### Facts (dev stack, NC 35.0.4)

- F1: Previews live at
  `<datadir>/appdata_<instanceid>/preview/<c1>/…/<c7>/<fileid>/<W>-<H>[-crop][-max].<ext>`,
  `c1…c7` = first 7 hex characters of `md5(fileid)`. JPEG sources give
  JPEG, PNG and GIF sources give PNG. "The 1024 preview" is the
  `oc_previews` row with `cropped = false`, `max = false`,
  `greatest(width, height) = 1024`, `version_id = -1` (one row per file).
  Photos with a long side under 1024 have only a `max` preview.
- F2: `occ` starts one PHP process per call, so the app has its own
  command that sets a whole tag in one call.
- F3: Memories lists tags with `visibility = 1` (restricted tags
  included) and sorts a tag's photos by date.
- F4: One SELECT over `oc_memories`, `oc_filecache`, `oc_storages`
  (`home::<uid>`), `oc_previews` and the favorites in
  `oc_vcategory_to_object` gives the manifest. `datetaken` is local
  time, `epoch` is UTC. Memories filters `orphan = 0`.
- F5: Recognize keeps face boxes in `oc_recognize_face_detections`.

## 2. Architecture

```
Step 1: backtest (the user starts it once on the host)
Step 2: yearly run, after the backtest passes
  run0 systemctl start --no-block rueckschau@2026.service   (root unit, C2)
   └─ systemd-run --machine=nextcloud@ --user (limits) rueckschau-run.sh <year>
       0 check  : podman run --network=none … contract -> test/golden/contract.txt, else stop
       1 export : rueckschau-export.sql | podman exec nextcloud-db psql (read-only) > export/manifest.tsv
       2 engine : podman run --network=none … index, collection year and trips -> select/<year>-*
   └─ rueckschau-apply.sh <year>: occ rueckschau:apply (one call)   -> tag rueckschau-<year>
                                  occ rueckschau:albums (one call)  -> albums of the picks
  user: Photos -> albums Rückschau 2026 and Reise … -> copy the photos to keep to own albums
```

Step 1 runs the same chain with `index` and `evaluate`, and no apply.
The feed (2.6) runs the chain for each user who turns it on.

```
App, year run: Administration settings -> Rückschau -> Suggest photos
  app writes appdata_<id>/rueckschau/request (target only)
   └─ rueckschau-request.path (root) -> .service:
       rueckschau-bridge.sh request (www-data in nextcloud-app), regex, no active run
       -> systemctl start --no-block rueckschau@<target>.service
  run and apply scripts -> rueckschau-bridge.sh status|report|trips|photos|copies|feed -> status.json, status-feed.json, report-<variant>.txt, ...
```

### 2.1 The app and its bridge

A Nextcloud app is feasible, but it is not the more maintainable route
for this job. The app is the engine plus a PHP app. It buys a settings
page and a status view. It costs a second language and a `max-version`
bump per NC major.

- The app (`app/rueckschau`) has an admin settings section, a personal
  settings section and the feed pages (2.6), with plain HTML forms and
  no JavaScript build. It reads `status.json` (year runs and
  backtests), `status-feed.json` (the nightly feed) and
  `report-<variant>.txt` from `<datadirectory>/appdata_<instanceid>/rueckschau`
  and writes `request`. A request holds the target only: a year or
  `evaluate`; no size and no uid. The route needs an admin and the CSRF
  token (AppFramework defaults). "Withdraw the request" removes a
  waiting request.
- The year page is for admins, and the feed (2.6) links to it for an
  admin. It has 2 routes: `/` shows the newest year whose file is
  valid, `/year/{year}` shows one year. The routes have no
  `NoAdminRequired`, so a user outside the admin group gets 403. A year run copies
  `select/<year>-year.photos.tsv`, `select/<year>-year.json` and
  `select/<year>-trips.photos.tsv` through
  `rueckschau-bridge.sh photos`. They become `photos-<year>.tsv`,
  `summary-<year>.json` and `tripphotos-<year>.tsv`, as one set. The
  bridge checks the year and the sizes. A photos table has at most
  4 MiB: a row has about 100 bytes, so the cap holds about 40,000 photos
  of a year. The summary has at most 1 MiB. It holds at most 366 trips
  and the ids of the photos without a preview: about 0.5 MiB for 40,000
  photos. The bridge checks the header lines against the engine columns
  and the `trips` list of the JSON. It checks all 3 files before it
  replaces them: if one file is bad, the old files stay. The verbs
  `trips` and `report` copy text files of at most 1 MiB. A trips table
  has at most 366 rows, and a report has a few KB. A failed copy does
  not fail the run. The app checks again that each file is a regular
  file within its cap. It checks the header and skips malformed lines.
  The page shows the years that have a file, the photo count per slot
  and the photos in motive groups. It orders the groups by their best
  score, and the photos in a group by score. Each photo shows a 256 px
  preview from the core preview route, its slot, score and reason. The
  query `?slot=` keeps one slot on the server. A year without a valid
  file gives 404.
- The app refuses a request while one waits or a run is `running` or
  `ranked`. Such a status older than 37 h (the 36 h run limit plus 1 h)
  is stale, for example after a power loss. The page says so. The app
  publishes a request with `link()` from a unique temporary file, so of
  2 concurrent requests exactly one wins.
- A root `.path` unit (`PathExists`) starts the fixed
  `rueckschau-request.service`. Its inline shell leaves the
  request unread while a `rueckschau@` unit or a `rueckschau-*`
  unit of the service user is active, activating or deactivating. It
  checks again after 30 s, so the request starts when that run ends. Else it
  reads the request through `rueckschau-bridge.sh request` in the service
  user's manager. The bridge reads and deletes the file inside
  `nextcloud-app` as `www-data`, so no host process opens a file of the
  web user. Root checks the target again by regex and starts
  `rueckschau@<target>` with `--no-block`. Root runs no file
  that the service user or the web user can write. A failed read waits
  30 s, so a request that cannot be read (container down) does not spin
  the path unit.
- The run and apply scripts report `running`, `ranked`, `done` or
  `failed` and the backtest tables. They use `rueckschau-bridge.sh status`
  and `report`, again as `www-data` inside the container (umask 027).
  The status detail passes a character allowlist; the page escapes all
  output. `ExecStopPost` of the run unit reports `failed`, also after a
  SIGKILL. The inner units carry the instance (`rueckschau-run-<target>`,
  `rueckschau-apply-<target>`), so `ExecStopPost` stops only its own.
  A manual stop of the run unit ends with result `success`, so
  `ExecStopPost` stops the inner units for every result except a skip.
  `ExecCondition` skips the run unit while any `rueckschau-*` unit of the
  service user is active. A backtest started by hand is `rueckschau-run`.
  `ExecStopPost` leaves a skipped run alone.
- Proven on the dev stack (NC 35, nginx, PHP-FPM): endpoint codes (303,
  400, 409, 412) and the form with its token in a browser. Also proven:
  the stale rule, the page, the bridge, and a backtest and a yearly run
  that report through it. Not proven: the path unit on the host with
  SELinux and the rootless user namespace. The test VM must check this before a release.

### 2.2 Export

`docs/install.md` copies `sql/export.sql` as `rueckschau-export.sql` next to the host
scripts. The run script pipes it into `psql` in `nextcloud-db` with `PGOPTIONS='-c
default_transaction_read_only=on'`, `-v ON_ERROR_STOP=1` and `-v uid=`
(quoted by psql as `:'uid'`). The read-only session guards against
mistakes, not against hostile SQL; the installed file is the anchor.
Output: TSV with the columns of `test/golden/columns.txt`, `ORDER BY
fileid`. `preview` is the F1 path relative to the preview root (extension from the
mimetype), empty when missing. `own` is `t` for a file in the home
storage of the user and `f` for a shared file. Filters: `home::<uid>`, `files/%`,
`isvideo = 0`, `orphan = 0`. With `-v shares=1`, the export also takes
the files below a share with the user (2.6). The year run passes
`-v shares=0`.
The script writes to a `.tmp` file and moves it; `set -euo pipefail`.

The contract with the engine is `test/golden/columns.txt`, a copy of
the engine's file. It names the manifest columns in order. The alias test
checks that the top-level aliases of `sql/export.sql` equal it. A change
of a column starts in the engine: copy the file again. The value formats of the SQL output have no offline test: the
host tests on the dev stack (`test/test_host.py`) check them.

### 2.3 Write-back (`rueckschau-apply.sh <year>`)

1. Year matches `^[0-9]{4}$`.
2. `select/<year>-year.txt` and `select/<year>-trips.txt`: each file is
   a regular file. It has at most as many lines and bytes as the
   manifest, because a pick is one manifest id, each once. Every line
   matches `^[0-9]+$` and every id is in `export/manifest.tsv`; else
   stop. The year file has at most 500 lines, the largest `size` of the
   engine. The trips file has no line cap of its own, because the
   collection `trips` picks its size per trip.
3. One call: `occ rueckschau:apply <user> rueckschau-<year>` with the
   ids of `select/<year>-year.txt` on stdin. The tag name must match
   `^rueckschau-[0-9]{4}$`; the command takes at most 500 digit-only
   lines, else it exits 2.
4. `ApplyService` makes the restricted tag (visible, not assignable by
   users) hold exactly these ids. It creates the tag when it is missing.
   A new id that is not a file of the user at this time counts as "not
   changed". Empty input exits 2. The tag id stays; re-runs touch only
   changed files. No other tag and no favorite change.
5. The service adds one line per run to `journal.tsv` in the app data
   (time, tag, added ids, removed ids), also when a run stops part way.
   Use it to undo a run by hand.
6. Then the script calls `occ rueckschau:albums <user> <year>` once, with
   the year ids, an empty line and the trip ids on stdin (see "Albums").
   A failure of this step leaves the tag as it is, but the status is
   `failed`. The status is `done` only when both steps succeed.

#### Albums

The albums are a start for albums of the year and of its trips. Each run
resets them to the picks: the app removes the photos that the user added
and adds again the picks that the user removed. So the user copies the
photos to keep into an album of their own. After the tag, the app makes
albums in the Photos app: `Rückschau <year>` holds the picks of the
collection `year`, the rows of `photos-<year>.tsv` with a slot other
than `empty`. Each trip in the collection `trips` gets one album
`Reise <start> bis <end>`, with ` (<place>)` when the trip has a place.
It holds the picks of the trip, the rows of `tripphotos-<year>.tsv`.
These picks need not be picks of the year. The `trips` list of
`summary-<year>.json` gives start, end and place of the trip numbers.
Both collections rank the same year, so they have the same trip list.
The app skips a trip whose start or end is not a date `YYYY-MM-DD` of
the year and counts it as "skipped". It replaces control characters and
`/` in the place by a space, collapses spaces and cuts the place to 64
characters. A trip over New Year becomes two albums, one for each year,
because each year run has its own trip list. The administration page
shows `trips-<year>.txt`, a copy of `select/<year>-trips.trips.txt`. Its
column `suggested` counts the picks of each trip album.

The command reads two blocks of file ids on stdin with the rules of
`rueckschau:apply`. The first block holds the year ids (at most 500). An
empty line follows, then the trip ids. The trip block has no line cap,
because the collection `trips` picks its size per trip. The command
stops with exit 2 and changes nothing unless these things hold. The
picks of `photos-<year>.tsv` must be exactly the year ids. The picks of
`tripphotos-<year>.tsv` must be exactly the trip ids, each id once. The
summary must have at most 366 trips, because a trip lasts at least one
day. So a changed engine cannot put other photos into the albums or make
an album for each line of a large file. The trip number of each pick of
`tripphotos-<year>.tsv` must exist in the summary. So tables and a
summary that do not belong together, or a half copied set, make the
albums step fail, and the status is `failed`. The app counts a pick that
the user does not own as "skipped".

The app uses the album classes of the Photos app in the same process.
It stops with a message when the user has not enabled the Photos app.
It stores the id of each album that it made in the user value `albums`
of the app. It changes only albums with a stored id. If the user renames
such an album, the app finds it by its id and still updates it. If the
user deletes it, the app makes it again. If an album with the same name
exists and has no stored id, the app leaves it alone and logs a warning.
It counts this album as "skipped".
The app checks the owner of each new file as `setTag` does.
It removes only files of the user from an album, so files that others
added to a shared album stay. A trip album of the year that has no
picks any more loses the files of the user and stays. The app never deletes an album and never changes a file. Each
change of an album adds a line to `journal.tsv` (time, `album:<name>`,
added ids, removed ids).

### 2.4 Host script and run unit

`rueckschau-run.sh <year>` (`set -euo pipefail`) does the export (2.2).
Then it runs `podman run --rm --cgroups=split --network=none
--cap-drop=all --security-opt=no-new-privileges --read-only
--tmpfs /tmp:size=256m --pids-limit=512` with `OMP_NUM_THREADS=3`,
`HOME=/tmp`, the preview root `:ro`, `data/photosieve` as `/state:Z` and
`data/photosieve/export` again as `/state/export:ro`. The engine therefore cannot change the
manifest that the apply script checks the suggestions against.
`data/photosieve/index` is `/index:Z`, and `PHOTOSIEVE_INDEX_DIR=/index`
puts the index there (2.6). The
preview root comes from `occ config:system:get
instanceid`. `data/photosieve` is one nested Btrfs subvolume (like
`custom_apps`), owned by the service user, mode 0700. So manifest,
features and results stay out of snapshots and backups.

Before the export, the script runs the image with the target `contract`,
without mounts, as a named container like the engine calls. The image
prints the number of its contract: the targets, the names of the files
that the script uses and the largest `size`. The script keeps only the
first 16 bytes of the answer, in `contract.txt` of the state. A contract
number has far fewer digits. The script drops the trailing newlines of
the answer. Any character other than a digit gives no number. The script
holds the number that it needs, a copy of `test/golden/contract.txt`. If
the numbers differ, the script exits 2 before the export. Thus an older
or a newer image cannot write files that the script does not expect.

Then the script starts the engine with these flags. The first call runs
`index`. A year run then runs `collection year <year>` and
`collection trips <year>`; step 1 runs `evaluate`. The script reads the
verdict of an `evaluate` report only when the bridge takes the report; a
refused report counts as fail. A failed call stops the run. After each
call the script checks the state. It stops when a file is no regular
file and no directory, for example a symlink or a FIFO. So no script
reads a link or waits on a FIFO of the engine. The engine writes the
files `select/<year>-year.*` and `select/<year>-trips.*`. The year comes
from the run, so the files of another year cannot replace the picks of
the year.

The host files (`rueckschau-run.sh`, `rueckschau-apply.sh`,
`rueckschau-bridge.sh`, the units) and the app come from a checkout of
this repository, as `docs/install.md` shows. The units read an
environment file (image, uid, limits). Root unit
`rueckschau@.service` as in C2, `TimeoutStartSec=36h`, nested
`systemd-run -p KillMode=mixed -p RuntimeMaxSec=36h -p MemoryMax=…
-p CPUQuota=… -p CPUWeight=20`, `ExecStartPost` the apply script.
`ExecStopPost` stops the inner units, also after a manual stop (result
`success`), and reports `failed` to the app on failure. The run
script holds a `flock` on the state directory, so a manual step 1 run
and a unit run cannot overlap. The script gives each container a name
(`rueckschau-<target>-<engine target>-<pid>`) and starts it in the
background. When the unit stops, the script gets TERM and runs
`podman stop -t 30` on the container. While the stop fails, for example
before the container exists, it tries again every second. It exits with 143
only when the container is gone. The target `index` finishes its batch,
commits and exits 0, and the next run goes on from there. The stop of
`collection`, `evaluate` or `feed` takes up to 30 s, because they do not handle
TERM and podman kills them after 30 s. The lock stays
held until the container is gone, also during start-up.

Role changes in the deployment (step 2): the subvolume, the copy of the
host files, the environment file and an image pull at deploy. The role
README lists the new variables: `nextcloud_service_rueckschau_image`,
`_user` (`^[A-Za-z0-9_.@-]*$`, empty allowed), `_memory` (2G) and `_cpu`
(300%). The limits are not in the role's memory and CPU dicts, because
the role asserts that their keys equal the containers. A log alert rule
reports a failed `rueckschau@` unit.

### 2.5 Copies review

The run script copies `select/<year>-year.copies.tsv` of the engine through
the bridge verb `copies <year> <file>`. The verb checks the header
against `test/golden/copies_columns.txt` and accepts at most 4 MiB. A
photo is in at most one row, and a row has about 50 bytes. So the cap
holds the copies of about 80,000 photos. The verb replaces
`copies-<year>.tsv` in one step. The run script logs a failure
and the run goes on. The engine lists only members that reach
`copies.cos` to the keeper.

The page `/copies/<year>` needs an admin. It shows the number of groups
that have a photo that can go to the trash, and the number of these
photos. Then it shows the first such group that the user did not skip:
the keeper and its members with size and `cos`. The members start
checked. "Move to trash" and "Skip group" are POST requests with the
CSRF token. The app stores a skipped group per user and year in the lazy
user value `skipped-<year>`.

`ApplyService::trashCopies` is the write path. It checks each id again
when the user clicks:

- The id is a member of the group in the copies file, and not the keeper.
- The file exists in the files of the user, and the user owns it.
- The file is not a favorite of the user.
- The file is not in a protected folder. The admin setting
  `protected_folders` holds them: an app value, a JSON list of path
  prefixes relative to the files of the user, empty by default. The
  comparison ignores case.
- The keeper file exists, and the member has fewer pixels than the keeper
  (width and height from the copies file).
- Neither the member nor the keeper is newer than the copies file (the
  time when the bridge copies it, at the end of the run). The check does
  not see a change during the run. The service refuses a changed file with the reason
  "changed since the run".
- The trash app is on for the user. If it is off, the service refuses
  every id and deletes nothing.
- The file is in no album of Photos, of any user. If the service cannot
  read the albums (Photos is off), it refuses every id.
- The file is smaller than the trash size limit: the user value
  `trashbin_size` of `files_trashbin`, else its app value. The trash
  refuses a larger file, and the delete then removes it for good.

A file that passes goes through the normal delete of Nextcloud
(`Node::delete()`). So the trash app and the listeners of other apps,
such as Photos and Activity, see the delete. Then the service reads
where the file went:

- The file is still in the files of the user: the service refuses the
  id with the reason "the trash did not take the file".
- Nextcloud still holds the file: it is in the trash, and the user can
  restore it.
- The file is gone: the trash app deleted it for good. It does that
  when its move fails, or when another app keeps the file out of the
  trash. The page names the number of such files.

The trash retention of the host (`trashbin_retention_obligation`) also
removes trashed files after its time. Each call adds one line to
`journal.tsv`: time, `trash:<year>:<group>`, the trashed ids and the
refused ids. A delete for good adds the line `deleted:<year>:<group>`
with the ids of the deleted files.

### 2.6 Feed for each user

The feed shows the results of the engine target `feed` (photosieve
`docs/design.md` 3.4) to each user who turns the feed on. The year run,
its tag and its albums stay as they are.

Settings: the section "Rückschau" of the personal settings holds a
switch, a form with one row per scope, the book years and the assisted
years. A row has a name, a grouping (year, trip, month or place), a
minimum of photos, a size and a spread. "Add a scope" adds an
empty row, and "Remove" takes a row away. A row with an empty name
does not count, so the form also works without JavaScript. The app
checks each value with the rules of the engine (`ScopeRules`) and shows
each error next to its row. A failed check stores nothing, and the form
keeps the entered values. The app stores the switch (`feed`, `1` for
on) and the JSON lists `scopes`, `book_years` and `assisted_years` as
user values of the app. The app stores `scopes` only when they differ
from the scopes of the engine template. A user without own scopes gets
the template scopes, and the form shows them. `test/golden/scopes.json`
is a copy of the engine file with the cases that both checks share.

Run: the timer `rueckschau-feed.timer` starts `rueckschau@feed.service`
each night at 03:30. `rueckschau-run.sh feed` checks the contract (2.4).
`occ rueckschau:users` lists the enabled users with the switch on and
the app enabled for them. The script first deletes `users/<uid>/` of each
other user in the state. For each listed user, the script copies
`params.yaml` of the state into `users/<uid>/`. `occ rueckschau:user
<uid>` prints the user values as JSON, and the script writes them to
`users/<uid>/scopes.yaml`. The export (2.2) with shares writes
`users/<uid>/export/manifest.tsv`. With the user file, the engine
ignores the `window` and the `trips` block of `params.yaml`. Thus a
home of the host user does not apply to other users. Then the engine runs:

1. Once: `index --all-years` on `union/`, whose manifest joins the
   manifests of all users, each file once. The deadline is the rest of
   one hour since the start (`RUECKSCHAU_FEED_BUDGET`, seconds), at
   least 60 seconds. The newest year of all users goes first. A first
   index can take several nights. Until then the feed leaves out the
   years with photos without an index row.
2. For each user, with `/state` on `users/<uid>`: `evaluate`. It runs
   only for a user with book years. It runs only when the year lists
   changed or the last backtest is older than 7 days. The script keeps the year lists
   of the last backtest in `evaluate/years.json`. A backtest starts only
   while the budget has time left. Else it waits for the next night.
   When `evaluate` exits with an error, the script deletes its verdict,
   so the feed takes the quality score.
3. For each user: `feed`.

All runs share one index in `index/` (`PHOTOSIEVE_INDEX_DIR`), so a
shared file gets its features once. The year run and `evaluate` use it
too. The bridge verb `feed <uid>` copies `feed/results.json` (at most
1 MiB) and `feed/photos.tsv` (at most 64 MiB) into `users/<uid>/` of
the app data. It checks the header of `photos.tsv` first. A failed user
does not stop the others, and the status names it. A user id outside
`[A-Za-z0-9_.@-]+`, and the ids `.` and `..`, get no run, and the
status names `bad-id`. When the index fails, each feed still runs with
the index rows that exist, and the status names `index`.

Export: the files of a user are the files in the home storage of the
user and the files below a share with the user. A share counts when
the user accepted it, can read it and it did not expire. Its folder
must be below `files/` of the owner, so a shared folder in the trash
does not count. A share with a group counts for each member. The favorites and the faces are those of the
user.

Pages: "Rückschau" is a navigation entry for all users. The feed
`/feed` lists the live results of the user as cards, newest first by
the end date, 24 on a page. A filter keeps the results of one scope. A
card shows the cover, the title, the dates and the counts of the views.
The page `/feed/{result}/{view}` shows one view as a grid of previews,
60 on a page, in the order of the engine. A star marks a favorite. The
user can mark photos and then add them to the favorites, add them to an
album by name or hide them. An album takes only the files that the
user owns, as an album of the Photos app does. On the view `delete`, the user can move
marked photos to the trash. Each refused photo counts with its reason.
A result of a period that has not ended (key `open` of the engine) shows
"so far" next to its title. It has no buttons "Hide" and "Save the picks
as album", and the app refuses both, since a later night still adds
photos. The actions on its photos work. Else a result has the buttons
"Hide" and "Save the picks as album". A saved result
becomes a new album of the Photos app with the picks that the user
owns and did not hide. Its name is the title of the result, with a number when another
album has the name. The run never changes it. A saved or hidden result
leaves the feed. The notice after it has the button "Undo". Undo brings
the result back and keeps the album.

Decisions: the table `rueckschau_decisions` holds the hides and the
saved results, per user. A hidden photo stays hidden in the same view
of each result. A photo that went to the trash is hidden in each view.
A result stays saved or hidden while its id stays. A trip keeps its
id while its first day keeps its photos (photosieve design 3.4). When an admin
deletes a user, the app deletes the decisions and the feed files of the
user. When Nextcloud makes an account, the app deletes them too. Thus a
new account never sees the feed of an old account with the same id.
This also holds when a run wrote the files after the deletion. An
account can go and come back with the same id while a run is running.
Then the run can write the feed of the old account once, and the next
night replaces it.

Checks: each page reads the files of the session user only. An action
takes only the ids of the view of a live result. It reads each file
through the user folder of the session user. The trash takes only files
that the user owns and that are no favorite. It refuses files in a
protected folder, files in an album, files larger than the trash takes
(2.5) and files changed after the run. Each delete
candidate names its keeper, the top own photo of its burst (column
`keeper` of `photos.tsv`). A candidate goes only while its keeper
exists and is not newer than the run. The copies review (2.5) uses the
same check, so the two pages never empty a burst. The page shows the
keeper beside each candidate. The journal
line of the trash has the label `trash:feed:<user>:<result>`; a delete
for good (2.5) adds the line `deleted:feed:<user>:<result>`. The line of
an album add has the label `album:feed:<user>:<name>`. The favorites take only
files that the user can read.

## 3. Usability

- Step 1: the agent hands over exact commands. They are `root-gate on
  --timer 1h`, one-time setup, start, stop
  (`run0 systemctl --machine=nextcloud@ --user stop rueckschau-run`),
  status, log and result. The run script logs "done evaluate" and the
  folder of the results. Step 1 has no alert; the user checks the log.
- Step 2: set the variables and run the playbook once. Each year, add
  the new year to `years`. When its favorites are complete, add it to
  `book_years` and `assisted_years`, because some favorites came from
  the suggestions. A favorite is a photo that the user likes. Start with
  "Suggest photos" in the app, or with
  `run0 systemctl start --no-block rueckschau@2026.service`. The app
  shows the state and the backtest tables. A failure alerts through
  ntfy. Review in Memories → Tags → `rueckschau-2026`, or in the albums
  of the Photos app; favorites stay in the tag. A re-run changes the tag
  only after new photos, a new size or a new variant. Remove the tag
  when you do not need it with `occ tag:delete <id>`.

## 4. Tests

- Apply script on the dev stack: favorites unchanged; only
  `rueckschau-<year>` changes; a second run changes nothing.
- Albums on the dev stack: the year album and the trip album hold the
  picks. A second run changes nothing. The app still updates a renamed
  album and makes a deleted album again. It skips an album of the user
  with the same name.
- Copies review on the dev stack (`test/test_copies.py`): the tests
  upload files. A trashed member is in the trash and restores. A
  favorite, a member in a protected folder, a larger member and the
  keeper stay. A POST without the CSRF header gets refused. "Skip group"
  hides the group. Nothing goes while the trash app is off.
- Feed pages on the dev stack (`test/test_app.py`): the tests make a
  user with own files and feed files. They check the order, the views,
  each action, the CSRF check and the settings form. Deleting the user
  deletes its decisions.
- Scope rules (`test/test_scopes.py`): the app agrees with the engine
  on each case of `test/golden/scopes.json`. The default scopes are
  the template of the engine.
- `export.sql` against the dev stack, per NC major.
- The alias test checks that the aliases of `sql/export.sql` equal
  `test/golden/columns.txt`, the copy of the engine file.

## 5. Failure modes

| Failure | Handling |
|---|---|
| NC upgrade changes a table | `export.sql` test per NC major |
| Apply fails halfway | re-run; the diff finishes it |
| Request while a run is active | waits unread; starts when the run ends; the page can withdraw it |
| Host does not read a request | the page shows it and names the path unit |
| Run killed without its traps (power loss) | `running` until 37 h old, then the page calls it stale and accepts requests |
| Unit run while a backtest started by hand runs | `ExecCondition` skips the unit; the backtest goes on |

## 6. Security

- DB: read-only session, uid quoted by psql.
- Apply: validated ids; only `rueckschau-<year>` and the albums with a
  stored id change.
- App bridge: the app writes only the target. The host reads it as
  `www-data` in the container, root checks it by regex and starts only
  `rueckschau@<year|evaluate>`. Status details pass a
  character allowlist. The route needs an admin and the CSRF token.
- Trash: a file goes only after the checks of 2.5. It goes to the trash
  of its owner. An admin must click, with the CSRF token. In the feed,
  the owner must click, with the CSRF token.
- Feed: the routes need a login and no admin. Each POST needs the CSRF
  token. A user reads and changes only the own results and decisions.
- Tags: visible to everyone who can see the file; one activity stream
  entry per assignment and user with access, no mail by default.
- Host data stays in the 0700 subvolume, out of backups.
