# Rückschau: design of the Nextcloud side

The engine in the repository
[photosieve](https://github.com/MArpogaus/photosieve)
makes the feed of each user. This repository is its Nextcloud adapter:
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
- F2: `occ` starts one PHP process per call. So the run reads the list
  of users with one call, and the scopes of each user with one call.
- F3: One SELECT over `oc_memories`, `oc_filecache`, `oc_storages`
  (`home::<uid>`), `oc_previews`, the favorites in
  `oc_vcategory_to_object` and the feed favorites in
  `oc_rueckschau_decisions` gives the manifest. `datetaken` is local
  time, `epoch` is UTC. Memories filters `orphan = 0`.
- F4: Recognize keeps face boxes in `oc_recognize_face_detections`. The
  user names the groups of faces in Memories
  (`oc_recognize_face_clusters`).

## 2. Architecture

```
rueckschau-feed.timer, each night at 03:30
 └─ rueckschau-feed.service (root unit, C2)
     └─ systemd-run --machine=nextcloud@ --user (limits) rueckschau-run.sh
         0 check : podman run --network=none … contract -> test/golden/contract.txt, else stop
         1 users : occ rueckschau:users; per user occ rueckschau:user and the export
         2 index : podman run … index on union/, the manifests of all users
         3 feed  : per user podman run … feed, with --check while the budget lasts
         4 copy  : rueckschau-bridge.sh feed <user> -> appdata_<id>/rueckschau/users/<user>/
     └─ rueckschau-bridge.sh status -> appdata_<id>/rueckschau/status-feed.json
user: page Rückschau -> results -> save, hide, favorites, albums, trash
```

### 2.1 The app and its bridge

- The app (`app/rueckschau`) has an admin settings section, a personal
  settings section and the feed pages (2.5). It uses plain HTML and plain
  JavaScript, with no build. It reads `status-feed.json` and the feed files
  of each user from `<datadirectory>/appdata_<instanceid>/rueckschau`.
  The app writes no file there that a host script reads.
- The admin section shows the status of the last run and the protected
  folders (2.4). A `running` status older than 4 h (the 3 h run limit
  plus 1 h) is stale, for example after a power loss. The page says so.
- The run script reports `running`, `done` or `failed` through
  `rueckschau-bridge.sh status`. The bridge writes the file as
  `www-data` inside the container (umask 027), so no host process
  opens a file of the web user. The status detail passes a character
  allowlist; the page escapes all output.
- `ExecStopPost` of the run unit reports `failed`, also after a
  SIGKILL. It stops the inner unit `rueckschau-run`, when it still runs,
  for every result except a skip. A manual stop of the run unit ends with result
  `success`. `ExecCondition` skips the run unit while any
  `rueckschau-*` unit of the service user is active, active also means
  activating or deactivating. A run started by hand is such a unit.
  `ExecStopPost` leaves a skipped run alone.
- Proven on the dev stack (NC 35, nginx, PHP-FPM): the pages, the
  endpoint codes and the forms with their token in a browser. Also
  proven: the stale rule and the bridge. Not proven: the units on the host with SELinux
  and the rootless user namespace. The test VM must check this before
  a release.

### 2.2 Export

`docs/install.md` copies `sql/export.sql` as `rueckschau-export.sql` next to the host
scripts. The run script pipes it into `psql` in `nextcloud-db` with `PGOPTIONS='-c
default_transaction_read_only=on'`, `-v ON_ERROR_STOP=1` and `-v uid=`
(quoted by psql as `:'uid'`). The read-only session guards against
mistakes, not against hostile SQL; the installed file is the anchor.
Output: TSV with the columns of `test/golden/columns.txt`, `ORDER BY
fileid`. `preview` is the F1 path relative to the preview root (extension from the
mimetype), empty when missing. `own` is `t` for a file in the home
storage of the user and `f` for a shared file. `place` is the local name of
the town, because the engine makes the id of a place from it. `country` is
in the language of the user, else in English. `people` is the JSON list of
the names in the photo, `[]` without one. Filters: `home::<uid>`, `files/%`,
`isvideo = 0`, `orphan = 0`. The export also takes the files below a
share with the user (2.5).
The script writes to a `.tmp` file and moves it; `set -euo pipefail`.

The contract with the engine is `test/golden/columns.txt`, a copy of
the engine's file. It names the manifest columns in order. The alias test
checks that the top-level aliases of `sql/export.sql` equal it. A change
of a column starts in the engine: copy the file again. The value formats of the SQL output have no offline test: the
host tests on the dev stack (`test/test_host.py`) check them.

### 2.3 Host script and run unit

`rueckschau-run.sh` (`set -euo pipefail`) takes no argument. Each engine
call runs `podman run --rm --cgroups=split --network=none
--cap-drop=all --security-opt=no-new-privileges --read-only
--tmpfs /tmp:size=256m --pids-limit=512` with `OMP_NUM_THREADS=3`,
`HOME=/tmp` and the preview root `:ro`. The folder of the call is
`/state:Z`: `union/` for the index, `users/<uid>/` for a user. Its
`export/` is again `/state/export:ro`, so the engine cannot change its
manifest. `data/photosieve/index` is `/index:Z`, and
`PHOTOSIEVE_INDEX_DIR=/index` puts the index there (2.5). The
preview root comes from `occ config:system:get
instanceid`. `data/photosieve` is one nested Btrfs subvolume (like
`custom_apps`), owned by the service user, mode 0700. So manifest,
features and results stay out of snapshots and backups.

Before the export, the script runs the image with the target `contract`,
without mounts, as a named container like the engine calls. The image
prints the number of its contract: the targets, the names of the files
that the script uses and the keys of a scope. It also covers the columns
of the manifest and of the output files. The script keeps only the
first 16 bytes of the answer, in `contract.txt` of the state. A contract
number has far fewer digits. The script drops the trailing newlines of
the answer. Any character other than a digit gives no number. The script
holds the number that it needs, a copy of `test/golden/contract.txt`. If
the numbers differ, the script exits 2 before the export. Thus an older
or a newer image cannot write files that the script does not expect.

After each engine call the script checks the state. It stops when a
file is no regular file and no directory, for example a symlink or a
FIFO. So no script reads a link or waits on a FIFO of the engine.

The host files (`rueckschau-run.sh`, `rueckschau-bridge.sh`, the units)
and the app come from a checkout of this repository, as
`docs/install.md` shows. The units read an environment file (image and
limits). Root unit `rueckschau-feed.service` as in C2,
`TimeoutStartSec=3h`, nested `systemd-run -p KillMode=mixed -p
RuntimeMaxSec=3h -p MemoryMax=… -p OOMPolicy=continue -p CPUQuota=… -p
CPUWeight=20`. When one feed needs too much memory, the kernel stops only
that engine, and the run goes on with the next user. The timer
`rueckschau-feed.timer` starts it. `ExecStopPost` stops the inner unit, also after a manual stop (result `success`), and reports `failed`
to the app on failure. The run script holds a `flock` on the state
directory, so a run by hand and a unit run cannot overlap. The script
gives each container a name (`rueckschau-<engine target>-<pid>`) and
starts it in the background. When the unit stops, the script gets TERM
and runs `podman stop -t 30` on the container. While the stop fails,
for example before the container exists, it tries again every second.
It exits with 143 only when the container is gone. The target `index`
finishes its batch, commits and exits 0, and the next run goes on from
there. The stop of `feed` takes up to 30 s, because it does not handle
TERM and podman kills it after 30 s. The lock stays
held until the container is gone, also during start-up.

Role changes in the deployment: the subvolume, the copy of the host
files, the environment file and an image pull at deploy. The role
README lists the variables `nextcloud_service_rueckschau_image`,
`_memory` (2G) and `_cpu` (300%). The limits are not in the role's
memory and CPU dicts, because the role asserts that their keys equal
the containers. A log alert rule reports a failed
`rueckschau-feed.service`.

### 2.4 Trash

The page "Clean up" (2.5) is the only path to the trash.
`FileActions::trash` is the write path. It checks each id again
when the user clicks:

- The id is a candidate of the scene that the user clicked: the view
  `delete` of the library names the keeper of the click for it.
- The feed files are those of the page. After a newer run, nothing goes.
- The file exists in the files of the user, and the user owns it.
- The file is not a favorite of any user, also not of a user who sees it
  through a share. After a database error, nothing goes.
- The file is not in a protected folder. The admin setting
  `protected_folders` holds them: an app value, a JSON list of path
  prefixes relative to the files of the user, empty by default. The
  comparison ignores case and surplus slashes, and the app reads a
  decomposed umlaut as Nextcloud stores it (Unicode NFC). The entry `/`
  protects all files. So does an entry that is empty or no text, and an
  entry with `.` or `..` as a folder. A value that is no JSON list also
  protects all files. The admin page then shows `/`. It also names each folder
  that no user has, since a typing error protects nothing. The class
  `Folders` reads the value. When the app cannot read it, the check
  fails and nothing goes to the trash.
- The keeper file of the candidate exists. The engine gives each
  candidate a keeper with at least as many pixels.
- The keeper is no candidate of the same click. So no engine fault takes
  both photos of a pair.
- The candidate and its keeper have the etags of the export. The columns
  `etag` and `keeper_etag` of `photos.tsv` hold them. Nextcloud gives a
  file a new etag with each new content, also when a sync client keeps
  the old time. The service refuses a changed file with the reason
  "changed since last night".
- The trash app is on for the user. If it is off, the service refuses
  every id and deletes nothing.
- The file is in no album of Photos, of any user. If the service cannot
  read the albums (Photos is off), it refuses every id.
- The file is smaller than the trash size limit: the user value
  `trashbin_size` of `files_trashbin`, else its app value. The trash
  refuses a larger file, and the delete then removes it for good.

A file that passes goes through the normal delete of Nextcloud
(`Node::delete()`). So the trash app and the listeners of other apps,
such as Photos and Activity, see the delete. The service then
reads where the file went:

- The file is still in the files of the user: the service refuses the
  id with the reason "the trash did not take the file".
- Nextcloud still holds the file: it is in the trash, and the user can
  restore it.
- The file is gone: the trash app deleted it for good. It does that
  when its move fails, or when another app keeps the file out of the
  trash. The page names the number of such files.

The trash names a file by its name and the second of the delete. A
second file with the same name in this second would delete the first one
for good. So the service waits for the next second while the trash holds
such a file. Nextcloud deletes the video of a Live Photo with the photo,
so the service checks the name of the video too. Two clicks at the same
time could both find a name free. So the service takes a lock of
Nextcloud for each user, and a second click gets an error while the
first one runs.

The trash retention of the host (`trashbin_retention_obligation`) also
removes trashed files after its time. With the default retention,
Nextcloud also removes the oldest trashed files when the trash needs
space, at any age. With a quota, the trash can fill half of the free
space of the user. The page says so. A delete for good adds a warning
with the file id to the log of Nextcloud.

### 2.5 Feed for each user

The feed shows the results of the engine target `feed` (photosieve
`docs/design.md` 3.3) to each user who turns the feed on.

Settings: the section "Rückschau" of the personal settings holds a
switch and a form with one row per scope. A row has a name, a grouping (year, trip, place or people), a
minimum of photos and a share in percent. "Add a row" adds an
empty row, and "Remove" takes a row away. A row with an empty name
does not count. The page
sends the form with `fetch`. The app checks each value with the rules of
the engine (`ScopeRules`). A failed check stores nothing and answers with
the errors by row. The page shows each error next to its row and keeps
all entered values. A message tells the user what happened, and a screen
reader announces it. When the user ticks a new group, the page loads again
after the save, so that the group shows in the list. The app stores the switch (`feed`, `1` for
on) and the JSON list `scopes` as user values of the app. The app stores `scopes` only when they differ
from the scopes of the engine template. A user without own scopes gets
the template scopes, and the form shows them. `test/golden/scopes.json`
is a copy of the engine file with the cases that both checks share.

Below the rows, the form lists the people that the user named in
Memories, with the number of their photos. A tick makes a collection of
the person over all years. "New group" makes a collection of the photos
that show each of some people. The app stores the groups as the JSON list
`people`. It keeps names, not the ids of Recognize, so a new scan of all
faces keeps the collections. A person with a new name needs a new tick. A
name that Recognize no longer has stays in the list with 0 photos until the
user removes its tick. The export writes the names in each photo to the
column `people`. People need a row with the grouping people. The form
adds this row when the stored rows lack it.

Run: the timer `rueckschau-feed.timer` starts `rueckschau-feed.service`
each night at 03:30. `rueckschau-run.sh` checks the contract (2.3).
`occ rueckschau:users` lists the enabled users with the switch on and
the app enabled for them. The script first deletes `users/<uid>/` of each
other user in the state. For each listed user, `occ rueckschau:user
<uid>` prints the user values as JSON, and the script writes them to
`users/<uid>/scopes.yaml`. The export (2.2) writes
`users/<uid>/export/manifest.tsv`. The column `feed_favorite` marks a
favorite that the user made in the feed: the action "favorite" records
each photo that was no favorite before (decision `favorite-feed`). Then
the engine runs:

1. Once: `index` on `union/`, whose manifest joins the
   manifests of all users, each file once. The budget of a run is one
   hour (`RUECKSCHAU_FEED_BUDGET`, seconds). The index ends after 3
   quarters of it, counted from the start of the run, but it gets at
   least 60 seconds. The last quarter is for the feeds. The newest year
   of all users goes first. A first index can take several nights. Until
   then a photo without an index row drops out of its year, and the
   results of the year show "Still growing".
2. For each user, with `/state` on `users/<uid>`: `feed`. The user with
   the oldest taste check goes first (the time of `feed/taste.json`), so
   the check reaches each user in turn. While the budget has time left,
   the script adds `--check`, and the engine runs the taste check when
   it is due (photosieve `docs/design.md` 4.3). Else the feed keeps the
   last verdict, and the check waits. The engine fails when the index
   lost a year of the last feed. Then the app keeps the last feed, and
   the status names the user. A user without photos gets a
   feed without results. So the shared photos of another user leave the
   feed after the share ends.

All engine calls share one index in `index/` (`PHOTOSIEVE_INDEX_DIR`),
so a shared file gets its features once. The bridge verb `feed <uid>`
copies `feed/results.json` and `feed/photos.tsv` (each at most 256 MiB) into `users/<uid>/` of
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
`/feed` lists the results of the user as cards, grouped by the year of the
end date. In a year, the year comes first, then the trips, then the places.
The people come after all years, the one with the most photos first.
With only years or only people, the page has no headings. A filter keeps the results of one
scope. A card shows the cover, the title, the dates and
the number of photos. The cover is the best photo of the view `best` that no
earlier card shows.

The page `/feed/{result}/{view}` shows one view by date, oldest day
first, with a heading for each day. The column `taken` of `photos.tsv`
gives the local time of each photo. The page holds 120 photos and a link
to the next ones. The link names the last photo of the page (`after`),
so the next page skips no photo when others leave the view. A script loads the
next photos before the user reaches the end.

The previews have 1024 pixels: the smaller ones of Nextcloud look
blurred on a dense screen. A click opens the photo in the Viewer app,
which also loads the next photos at its end. The page gives the Viewer
no permission to edit or delete, since the trash checks of 2.4 must
run. Without the Viewer, the click opens the Files app.

"Select all" also loads the rest of the view and
selects each new photo. An empty selection or an action on photos stops it.
The user can select photos and then add them to the favorites, add them to
an album by name or hide them. An album takes only the files that the user
owns, as an album of the Photos app does. The page sends the ids in parts
of 50, so a large selection meets no limit of PHP or the proxy. Hidden and
trashed photos leave the page. Each refused photo counts with its reason.

The section "Whole library" stands first on the page `/feed`. It shows the
result `library:all` of the engine as two cards:

- "Best of everything" opens the views `picks` and `best` like those of
  the other results.
- "Clean up" opens the page `/cleanup`. It shows the view `delete` by
  scene: the candidates of one keeper beside this keeper. The largest
  scene comes first. A page holds at most 12 scenes and a link to the next ones.
  No other result has this view.

A scene of the page "Clean up" has one button for the trash and one to
keep all. The page checks each candidate, and the user unchecks the ones
to keep. A candidate that must stay shows the reason and has a locked
checkbox. A scene without a photo that can go does not show, and no
candidate in a protected folder does. One call handles one scene and
names its keeper and the time of the feed files. So an old page or a
fault of the script moves no photo of another scene.

After a click, the keeper and the kept candidates get the decision
`photo-hidden` for the view `delete`. So they never come back as weak
shots, also when a later run names another keeper. The scene becomes one
line with an undo. The undo restores the files with the trash app, which
gives a file another name when a new file has the old one. It also
removes the new decisions.

The user can narrow the library to folders. The user value `folders`
holds them, and an empty list means all files. It applies when a page
opens and needs no new run. The picks are then the first 500 photos of
the view `best` in these folders. A folder that does not exist gives an
error, and the app stores nothing.

An open result (key `open` of the engine) shows "Still growing". Its
period has not ended, or the index lacks photos of its year. The user
can save it and later add its new picks, but the app refuses to hide it.
People and the library always stay open. The user removes one in the settings. The
actions on its photos work. A hidden result leaves the feed. The filter
"Hidden" lists these results, and "Show again" brings one back.

A saved result becomes a new album of the Photos app with the picks that
the user owns and did not hide. The album name is the title of the result.
A trip adds its dates, and a growing trip its year. A number follows when
another album has the name. The run never changes it.
The result stays in the feed with the name of its album. The app stores the
id of the album, so the link stays when the user renames the album.
A later run can find other picks, for example after new photos. Then the
result shows "Add 3 new picks". The click adds only picks that no
earlier click offered to this album (kind `album-offered`). So a photo that the user
took out of the album does not come back, and no photo leaves the album.
"Unlink album" cuts the link and keeps the album. When the user deletes
the album, the result is no longer saved.

Decisions: the table `rueckschau_decisions` holds the hides and the
saved results, per user. A hidden photo stays hidden in the same view
of each result. A photo that went to the trash is hidden in each view
until the next run (kind `photo-trashed`, with the time of the feed
files). The export of that run knows whether the user restored it. The
next trash deletes the records of older feed files. A photo that goes to
the trash during a run can show once more until the next night. The
trash refuses it then.
A result stays saved or hidden while its id stays (photosieve design 3.3). The
id of a trip holds its first date, and an earlier photo moves it. So a
trip also takes a decision of its scope whose date lies in the trip. When an admin
deletes a user, the app deletes the decisions and the feed files of the
user. When Nextcloud makes an account, the app deletes them too. Thus a
new account never sees the feed of an old account with the same id.
This also holds when a run wrote the files after the deletion. An
account can go and come back with the same id while a run is running.
Then the run can write the feed of the old account once, and the next
night replaces it.

Checks: each page reads the files of the session user only. An action
takes only the ids of the view of a live result. It reads each file
through the user folder of the session user. The trash runs the checks
of 2.4. Each delete candidate names its keeper in the column `keeper`
of `photos.tsv`. The keeper is the top own photo of the scene, or the
larger copy of a strict copy. A candidate goes only while its keeper
exists with the content of the run, so no scene loses its last own
photo. The favorites
take only files that the user can read.

## 3. Usability

- Install: copy the host files, the app and the units, set the
  environment file and enable the timer (`docs/install.md`). The admin
  page shows the state of the last run. A failed unit
  alerts through ntfy. When the feed of a user fails, only the status
  names the user.
- Each user turns the feed on in the personal settings and sets the
  scopes. A book year is a year with at least 50 favorites that the
  user made outside the feed. With 3 book years, the taste check of
  the engine decides the order.
- Stop a run with `run0 systemctl stop rueckschau-feed.service`. The
  next night starts a new run, and the index goes on from its last
  batch.

Style of the pages:

- The photos have the most space. A page has at most one primary button,
  and red marks only the move to the trash.
- The page "Clean up" opens with each candidate checked. The button of a
  scene names the number of photos, and an undo follows each click.
- Rules in long texts stay closed until the user opens them. The words
  are those of the user. A result is a "collection", and a motive of the
  engine is a "motif". A burst is a "scene", and a delete candidate is a
  "weak shot".
- Colors come only from the variables of Nextcloud, so each theme works.
  A color never carries a meaning alone: an icon or a word is with it.
- A control is 36 pixels high, and 44 on a touch screen. On a phone, the
  actions on selected photos stand at the bottom of the screen.
- Each page works at a width of 360 pixels and with the keyboard. Motion
  stops when the user asks for less motion. Nextcloud needs JavaScript,
  so the actions on photos need it too.

## 4. Tests

- Host scripts and units with stand-ins for podman, the bridge and
  systemd (`test/test_scripts.py`, `test/test_units.py`). The tests
  check the order of the calls, the contract check, the locks, the
  stops and the failure of one user.
- Feed pages on the dev stack (`test/test_app.py`): the tests make a
  user with own files and feed files. They check the order, the views,
  each action, the CSRF check and the settings form. Deleting the user
  deletes its decisions.
- Trash on the dev stack (`test/test_app.py`): a click moves only the shots
  of its scene, and an undo replaces no file. A trashed candidate is
  in the trash and restores, and the next feed files show it again. A
  favorite stays, and so does a candidate
  in a protected folder or in an album. Photos of one name, Live Photos
  with a video of one name and a double click lose no file. A file larger than the trash
  takes stays, and so does a candidate or keeper changed since last night. Nothing goes while
  the trash app is off.
- Scope rules (`test/test_scopes.py`): the app agrees with the engine
  on each case of `test/golden/scopes.json`. The default scopes are
  the template of the engine.
- Pure logic with the php command and stand-ins for the types of
  Nextcloud: the reader of `photos.tsv` (`test/test_feed_files.py`) and
  the protected folders (`test/test_folders.py`). They run in CI.
- The settings form and the page "Clean up" in a browser
  (`test/test_personal_js.py`, `test/test_library_js.py`): the templates
  and the scripts with a mocked answer. The tests skip without Playwright.
- CI compares the golden files with the files of the engine tag in
  `test/golden/ENGINE`.
- `export.sql` against the dev stack, per NC major.
- The alias test checks that the aliases of `sql/export.sql` equal
  `test/golden/columns.txt`, the copy of the engine file.

## 5. Failure modes

| Failure | Handling |
|---|---|
| NC upgrade changes a table | `export.sql` test per NC major |
| The export or the engine fails for one user | the other users go on; the status names the user |
| The index fails or its time ends | each feed runs with the index rows that exist; the status names a failed index |
| Run killed without its traps (power loss) | `running` until 4 h old, then the page calls it stale; the next night runs |
| Unit run while a run started by hand runs | `ExecCondition` skips the unit; the other run goes on |

## 6. Security

- DB: read-only session, uid quoted by psql.
- App bridge: the app writes no file that a host script reads. The host
  writes the status and the feed files as `www-data` in the container.
  Status details pass a character allowlist.
- Trash: a file goes only after the checks of 2.4. It goes to the trash
  of its owner. The owner must click, with the CSRF token.
- Feed: the routes need a login and no admin. Each POST needs the CSRF
  token. A user reads and changes only the own results and decisions.
  The protected folders need an admin and the CSRF token.
- Host data stays in the 0700 subvolume, out of backups.
