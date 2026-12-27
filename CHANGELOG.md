## v0.6.0 (2026-12-27)

### Feat

- add the move of the faces to the new model
- share a folder between the app and the engine
- compute the collections in the app

### Fix

- count each photo as new when the store is missing
- stay on the photo when taking back a rejection fails
- use a folder of its own for each user in the move
- take one decision at a time in the full screen
- show the picks of the server after each decision
- save the groups of the faces for the way back
- count no pick of the user as new
- remove the old faces with each import
- answer face tasks only after a complete step for the faces
- ignore the taste everywhere when the user turned it off
- import the grades before the step for the faces
- apply the findings of the third review
- move the faces in one transaction
- find the taste of a user in the folder of the web server
- apply the findings of the second review
- apply the findings of the first review
- give the engine the files of the app read only

### Refactor

- ask the server for the collection after each decision

## v0.5.0 (2026-12-26)

### BREAKING CHANGE

- the run script needs an image with engine contract 12.

### Feat

- add clean up and best of the whole library

### Fix

- move the focus to the link of the next scenes
- let a failed undo run again
- keep Enter from moving a scene and show the save result
- send names with umlauts as plain text

### Refactor

- follow engine contract 12
- send the settings form with fetch
- hide an empty view tab instead of testing for people
- move the album code to Albums and split act
- move the protected folders to Folders
- read photos.tsv once per request

## v0.4.0 (2026-12-25)

### Feat

- add collections of people and groups

### Fix

- **app**: keep the day headings narrow
- **app**: show the year in the day headings
- **app**: show the row per people also after a save
- **app**: keep groups without names and add the row per people

## v0.3.1 (2026-12-25)

### Feat

- **app**: save a collection that still grows

### Fix

- **app**: select the photos of each page as it loads
- **app**: stop select all when the selection becomes empty
- **app**: select all photos of a view, not only the loaded ones
- **app**: show a different cover on each card
- **app**: name the album of a growing trip by its year

## v0.3.0 (2026-12-24)

### BREAKING CHANGE

- contract 7. The run script needs an engine image with
contract 7, and photos.tsv has the new last columns etag and
keeper_etag.
- contract 6. The run script needs an engine image with
contract 6, and the manifest has the new last column feed_favorite.
- rueckschau-run.sh takes no argument and needs the
engine contract 5. The units rueckschau@.service,
rueckschau-request.path and rueckschau-request.service go, and so do
rueckschau-apply.sh and RUECKSCHAU_USER. The routes /, /year/{year},
/run and /withdraw go, and so do the commands rueckschau:apply and
rueckschau:albums. The bridge verb status takes no target.
- the page /copies/<year>, the bridge verb copies and the
user values skipped-<year> go. The app no longer reads an old
copies-<year>.tsv in its app data.
- the run needs an engine image with contract 4.
- the run script needs an engine image with contract 3.
- the state needs the collections `year` and `trips` of
the engine template, and an image with contract 1.
- needs a photosieve image with the targets index and
collection. Set the year and the output of the collection book to the
year of the run, and run the engine target import-npz once.

### Feat

- keep saved results linked to their album
- group the photos by place instead of home
- **app**: show each view by date with endless scrolling
- show trips and homes with sharp previews and a viewer
- **run**: print the exit code of the engine
- compare the etags of the run before a delete
- book years come from the favorites
- **feed**: record the favorites that the feed makes
- run the feed only
- drop the copies page
- **feed**: show a result of an open period as so far
- **feed**: trash a delete candidate only while its keeper exists
- **export**: mark own files in the export and need contract 3
- **app**: add the feed pages and the scopes form
- **app**: check the scopes with the rules of the engine
- **app**: keep the feed decisions of each user
- **run**: run the feed for each user on one shared index
- **app**: list the users of the feed and print their scopes
- **export**: add the files shared with the user on request
- run the year and trips collections of engine contract 1
- run index and collection book in the engine step
- review strict copies and move them to the trash
- keep a year album and trip albums of the picks
- show a year's photos with slot and reason
- apply a year's tag in one occ call
- **motives**: merge copies of a photo across events
- **motives**: fix tau at 0.9 in the config instead of a fit
- **engine**: replace DVC by a driver with a per-photo cache
- **app**: show the trips of each year run
- **engine**: detect trips per year, report them and add the event variant
- **app**: withdraw a waiting request and tell write errors from a busy run
- **app**: admin section with the last run, the backtest and a run request
- **host**: bridge requests and status between the app and the host runs
- add the host run and apply scripts and the run unit
- add the manifest export and the S1 inventory queries

### Fix

- **app**: keep the scroll position on the way back
- **app**: refuse new picks of a growing collection in plain words
- **app**: act on the first review of the linked albums
- **app**: refuse a delete whose better photo would go too
- **app**: raise the version so that browsers load the new pages
- **app**: build the list of the viewer in one pass
- **app**: keep the place in the viewer at a repeated photo
- **app**: load the next photos before the user reaches the end
- **app**: keep the page steady and the focus on the notice
- **host**: stop a hung run after 3 hours
- **trash**: keep each photo that any user marked as favorite
- **feed**: say which files the trash loses
- **app**: protect all files when a folder is no plain path
- **run**: go on after a feed that needs too much memory
- **app**: read each protected folder with one rule
- **feed**: name the right reason why the trash loses files
- **feed**: correct the text of a second click
- **run**: take a results file above 1 MiB
- **app**: protect a folder that occ sets with JSON escapes
- **feed**: say that a full storage can empty the trash
- **app**: read each protected folder in Unicode NFC
- **feed**: lose no photo in a double click or a Live Photo
- **bridge**: take a photos.tsv of up to 256 MiB
- **run**: empty the feed of a user who has no photos left
- **app**: protect a folder with a decomposed umlaut
- **feed**: keep each photo of one name in the trash
- **feed**: show a photo again after it leaves the trash
- **feed**: say why a result still gets photos
- **run**: keep a quarter of the budget for the feeds
- **trash**: delete through Nextcloud and report where files go
- **feed**: state the taste rule once and right
- **admin**: keep the status of a year run beside the feed status
- **feed**: clear an old feed when Nextcloud makes an account
- **feed**: put only own files in albums and the trash
- **run**: index once on all exports and keep the verdict
- **feed**: answer each action with a notice and offer undo
- **settings**: check scope names like the engine
- **export**: count only shares below the files of the owner
- **bridge**: take only a year or evaluate as a request
- **run**: drop stale user state and wait with the backtest
- **app**: drop feed results with an id over 120 characters
- **run**: name the report without a variant name
- **run**: read a verdict only from a report that the bridge takes
- **run**: check the year picks against the manifest
- **run**: cap the contract answer while the image writes it
- **app**: name the files in the albums errors
- **app**: make trip albums only for dates of the year
- **app**: check the type and size of every bridge file
- **apply**: cap the pick files at the lines of the manifest
- **run**: name both remedies of a contract mismatch
- **run**: stop the run on a report without a variant name
- **run**: start the contract call like the engine calls
- **run**: refuse special files from the engine
- **run**: name the contract file as the next step
- **apply**: read only a regular file as a pick file
- **run**: name the next step when the contract differs
- **apply**: send year and trip picks apart, no cap on trip picks
- **bridge**: cap the trips and report files at 1 MiB
- **apply**: check the trip picks against the manifest
- describe the albums and the favorites on the settings page
- make Skip the default button of the copies form
- narrow the missing-group error and keep a trash on log failure
- offer only open groups and say why a copy stays
- trash copies only through a move that can fail
- label the tag and album counts in the status
- name the albums on the admin page
- clean bridge temp files on every path
- build albums only from the picks of the applied tag
- albums keep files of others and skip bad trips
- copy the photos table and summary as one pair
- lay out the year page as a Nextcloud app page
- skip rows with an infinite score and align the grid
- anchor the year check at the end of the string
- year page without CSRF token and with a smaller cap
- log the message of a failed apply command
- keep requested ids, journal partial runs, reject empty input
- point the app's bug link to rueckschau
- require the engine image and install from a release tag
- **test**: accept an empty preview in the manifest check
- **metrics**: assisted years later than the test year do not train it
- **host**: clear the job pid after each wait
- **host**: stop the inner units also after a manual stop
- **host**: send TERM only to the run script (KillMode=mixed)
- **host**: retry the stop until the container is gone
- **host**: stop the named engine and export containers on TERM
- **run**: keep cached rows outside a window, load the model lazily
- **host**: check for symlinks before the export too
- **host**: check for symlinks before the engine run too
- **host**: count a failed tag add and go on in apply
- **sql**: count only favorite images and videos as not indexed
- **host**: follow no symlink from the engine's state
- **host**: refuse an empty trips table
- **app**: tell a refused link from a busy run and show the detail in parentheses
- **host**: keep the failed trap until the last step and write with mktemp
- **host**: let a request wait while any run is active and name inner units per instance
- **app**: treat ranked as busy, publish requests with link and explain each state
- **host**: read the verdict from the report and word the apply summary
- **host**: skip a unit run while a run of the service user is active
- **host**: mount the manifest read-only into the engine
- **host**: use the service home of the host in the example

### Refactor

- drop the journal file of the app
- **app**: drop dead code of the scopes form
- **app**: store the scopes as an array of Nextcloud
- **run**: let the engine empty the feed of a user
- drop the leftovers of the year run
- name the file service after what it does
- **run**: report ranked without reading the year picks
- **app**: drop the extra dedup of the year picks
- **test**: build the id lines without named lambdas
- **app**: check the trip count first and name its cap
- **bridge**: name the cap of the text files text_max
- **run**: merge the two branches of the evaluate target
- rename the Nextcloud side to rueckschau
- rename the engine package to photosieve
- **run**: build the embedder up front, require keep
