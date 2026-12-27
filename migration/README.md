# Move the faces of Recognize

These files move the people of one user from the old face model of Recognize
to the vectors of photosieve. They run one time per user and are not part of
the app. The people keep their names, their groups and their covers.

Run the commands on the host as `core`. Open the root gate and set the variables
as `docs/install.md` says in "Before you start". The script needs `python3` on
the host.

## Before you start

1. The nights must have graded all photos of the user. The last night writes
   `faces.tsv` with the named people of Recognize.
2. Stop the worker and the cron of Nextcloud, so Recognize adds no faces:

   ```sh
   ncu systemctl --user stop nextcloud-recognize.service nextcloud-cron.service
   ```

3. Copy the scripts and `faces.tsv` of the user into a new folder. Only the
   web server can read the app data, so `podman unshare` makes the copy.

   ```sh
   run0 install -d -o nextcloud "$NCHOME/move" "$NCHOME/move/<user>"
   run0 install -o nextcloud -m 0755 "$SRC"/migration/{move.sh,faces.py} "$NCHOME/move/<user>/"
   run0 install -o nextcloud -m 0644 "$SRC"/migration/{switch.sql,back.sql,names.py} "$NCHOME/move/<user>/"
   ncu podman unshare sh -c "cp $NCHOME/data/data/appdata_*/rueckschau/<user>/faces.tsv $NCHOME/move/<user>/"
   ```

4. Take back the new names that also fit another person. Recognize then
   groups these faces, or the user names them. `IMAGE` is the engine image.
   The command prints how many names it took back.
   Keep `--log-driver=none`: without it, podman writes the table to the journal.

   ```sh
   ncu sh -c "cd $NCHOME/move/<user> && podman run --rm -i --log-driver=none --network=none --security-opt label=disable -v .:/move:ro --entrypoint python $IMAGE /move/names.py < faces.tsv > clear.tsv && mv clear.tsv faces.tsv"
   ```

## Move

```sh
ncu "$NCHOME/move/<user>/move.sh" check <user> "$NCHOME/move/<user>"
```

This step changes nothing. It prints how many faces each reason has. The
line `lost with a name` counts the named faces that would lose their person.
`doubts.tsv` lists the faces that keep their person although similar faces
name another one.

```sh
ncu "$NCHOME/move/<user>/move.sh" switch <user> "$NCHOME/move/<user>"
```

This step replaces the faces in one transaction. The tables
`rueckschau_old_faces`, `rueckschau_old_groups` and `rueckschau_old_covers`
keep the old rows. Then set `taskprocessing.enabled` to `true`, as
`docs/install.md` says, and start the containers again:

```sh
ncu systemctl --user start nextcloud-cron.service nextcloud-recognize.service
```

Move one user at a time. Drop the tables of the move before the next user.
After that, the way back is gone.

```sh
ncu podman exec nextcloud-db psql -U nextcloud -d nextcloud -c 'drop table rueckschau_old_faces, rueckschau_old_groups, rueckschau_old_covers, rueckschau_new_faces'
```

## Way back

1. Stop the worker and the cron as above.
2. Give the faces back to the old model:

   ```sh
   ncu podman exec -u www-data nextcloud-app php occ config:app:set recognize taskprocessing.enabled --value=false --type=string
   ```

3. Restore the old faces, groups and covers. This step also takes back each
   name that the user gave after the move.

   ```sh
   ncu "$NCHOME/move/<user>/move.sh" back <user> "$NCHOME/move/<user>"
   ```

4. Start the containers again. The old model must then search the photos that
   came after the move:

   ```sh
   ncu podman exec -u www-data nextcloud-app php occ recognize:recrawl
   ```
