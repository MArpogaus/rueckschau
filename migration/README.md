# Move the faces of Recognize

These files move the people of one user from the old face model of Recognize
to the vectors of photosieve. They run one time per user and are not part of
the app. The people keep their names, their groups and their covers.

## Before you start

1. A nightly run with Rückschau on for the user must be complete. It writes
   `faces.tsv` with the named people of Recognize.
2. Stop the worker and the cron of Nextcloud, so Recognize adds no faces.
3. Copy `faces.tsv` of the user from the app data into a new folder with
   `podman unshare cp`. Only the web server can read the app data.

## Steps

Run the script as the user of the containers.

```sh
./move.sh check USER FOLDER
```

This step changes nothing. It prints how many faces each reason has. The
line `lost with a name` counts the named faces that would lose their person.
`doubts.tsv` lists the faces that keep their person although similar faces
name another one.

```sh
./move.sh switch USER FOLDER
```

This step replaces the faces in one transaction and keeps the old rows in the
tables `rueckschau_old_faces`, `rueckschau_old_groups` and `rueckschau_old_covers`. Move one user at a
time: drop these tables and `rueckschau_new_faces` before the next user. After
that, the way back is gone. Then turn on the
provider mode of Recognize, as `docs/install.md` says. Start the worker and
the cron again.

```sh
./move.sh back USER FOLDER
```

This step restores the old faces and covers. Set `taskprocessing.enabled` to
`false` and restart the worker after it. The old model must then crawl the
photos that came after the switch: `occ recognize:recrawl`.
