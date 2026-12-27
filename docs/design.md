# Rückschau: design of the Nextcloud side

The engine [photosieve](https://github.com/MArpogaus/photosieve) reads a
table of photos and writes tables with groups, grades and faces. It knows
nothing about Nextcloud. This repository holds all that connects it: the
app, one host script and one timer. Install steps: `docs/install.md`.

## 1. One night

The timer starts `host/rueckschau-run.sh` as the service user. For each
user who turned Rückschau on, the script runs these steps:

| Step | Runs in | Reads | Writes |
|---|---|---|---|
| `occ rueckschau:export` | Nextcloud | Memories, favorites, named faces | `photos.tsv`, `named.tsv`, `previews/` |
| `photosieve extract` | engine | `photos.tsv`, `previews/` | `store.sqlite` |
| `photosieve fit` | engine | `store.sqlite` | `taste.json`, only when it helps |
| `photosieve rate` | engine | `store.sqlite` | `grades.tsv` |
| `occ rueckschau:import` | Nextcloud | `grades.tsv` | table `rueckschau_photos` |
| `photosieve people` | engine | `store.sqlite`, `named.tsv` | `faces.tsv` |

At the end, `occ rueckschau:faces` answers the open face tasks of
Recognize. A failed step ends the night of that user only. When it
fails before the import, the app keeps the old grades. The script skips a
user without photos. When the step for the faces fails, the face
tasks of that user wait for the next night.

The files are in `appdata_<id>/rueckschau/<user>` of the data directory.
The engine container runs as the web server user, without network, without
capabilities and with a read-only root. It sees the folder of one user, and it
cannot change what the app wrote there.
It runs without an SELinux label, because the folder has the label of the
Nextcloud container.

The export makes previews only for new and changed photos, at most
3,000 per night. Previews come from the public preview interface of Nextcloud.
The import deletes them, and it deletes the old `faces.tsv`. A large library
needs several nights, the newest photos first. When the store is missing, all
photos count as new, and the older ones have no grades until their night.

## 2. The app

### Data

| Place | Holds |
|---|---|
| `rueckschau_photos` | one row per user and photo: groups and grades of the last night |
| `rueckschau_decisions` | what the user decided: my picks, rejected and seen photos, confirmed dates, kept scenes, hidden and saved collections, photos offered for a saved album, photos in the trash |
| user settings | collections to make, people, chosen folders, taste, uncertain photos |

The app computes collections and picks when a page opens. So a decision
shows at once, and a night never overwrites it.

### Collections

`Grouping` splits the photos into years, trips, places and people. The user
sets the rows in the settings. A trip has the names of the countries with
at least 20 % of its photos. A trip inside an everyday country has the name
of its main town.

A photo without a capture time is uncertain. It joins the collection of the
day in its file name, or the collection of a similar photo. It joins no
album until the user confirms it.

### Picks

`Selection` takes the photos of a collection by motif:

1. The best shot of a motif is a favorite, else the shot with the highest
   grade. The taste decides only between shots within 3 points.
2. **Best** shows the best shot of every motif.
3. **Picks** shows a share of the motifs, at least 10 and at most 500.
   Motifs with a favorite come first. A trip takes one motif per day before
   a second one. For people, the years take turns.
4. A shot that the user picked replaces the suggestion. Several can stand
   side by side. A rejected shot makes room for the next best one.

### Clean up

- **Duplicates**: an identical file, or a version with fewer pixels. Frames
  of one burst can look the same, so files of one size must have the same
  content. The app compares the content right before the trash.
- **Similar shots**: shots of one scene with a clear flaw. The app compares
  each shot with the best one. A flaw is a sharpness more than 30 points lower, or an exposure below
  60 and more than 20 points lower. Eyes at least 20 points lower count too.

`FileActions` checks each file again before it moves. A file stays when it is
in an album or a protected folder, or is a favorite of someone. It stays
when it has a share, or when somebody can open only this copy. It also
stays when it changed since the last night, or when its better photo is
gone. The trash deletes a file for good when it is larger than the trash
takes, so such a file stays too. When a copy is a favorite, the file that
stays gets the mark. An undo takes all of this back.

### Pages

The page is plain JavaScript in modules, without a build step. PhotoSwipe
is the only library and lies in `js/vendor`. The API answers errors with
the status 200 and the key `error`. A proxy can replace the content of an
error status, and it can block a user after some of them. The page starts at most
50 previews per second for the same reason.

## 3. Recognize

Recognize can ask a provider for faces and objects instead of its built-in
models. It has one switch for both.

- `FaceProvider` takes the face tasks. Its answers come from the last
  `faces.tsv`, once per night. A photo without grades waits for at most
  3 nights.
- `ObjectProvider` passes the object tasks back to the built-in model of
  Recognize. That model is no public interface, so the provider registers
  only for the versions of Recognize that it fits.
- Faces below 3 % of the photo stay out, because Recognize never groups
  them. Faces turned by more than 50 degrees stay out too.

Recognize keeps the groups and the names. The app only reads them.

## 4. Public interfaces and exceptions

The app uses the public interfaces of Nextcloud. These exceptions exist,
because no interface offers the data:

- It reads the file cache and the tables of Memories (`memories`,
  `memories_places`, `memories_planet`) and of Recognize (faces and groups).
- It uses the album class of Photos and the trash manager of the trash app.
- It uses the built-in object model of Recognize.

The app writes no SQL to a table of another app. It changes albums, tags,
favorites and the trash only through the classes of Nextcloud and its apps.
The scripts in `migration/` are the one exception.
