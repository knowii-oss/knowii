# Storage of files: several places, and the move of a community (2026-12-30)

Status: Approved (2026-12-30). Built: P1a, P1b and P2a. Tracking issues: #1943 (the places), #1944 (the films), #1946 (the move). Decision record: [ADR 0100](../../adr/0100-a-community-has-a-place-for-each-kind-of-file-and-a-move-goes-file-by-file.md).

The files of an instance are on the disk of its server. This design lets an operator add other places, with settings only: another disk of the server, or a storage service with the interface of S3. Each community has one place for its images, one for its course files and one for its films. An operator can move a community to another place while its members work.

An operator who sets nothing notices nothing: the same folders, no new container, no new step.

Every text between quotes is a word of the screen or of a command. A **place** is a location of the tickets.

## 1. Facts about `main` at `3fc8453c`

### 1.1 Who writes, reads and deletes a file

Found with a search in `app/` for the facade `Storage`, the class `Filesystem`, every use of a disk and every raw file function of PHP.

**The files of the members.** The row of each one names its disk ([ADR 0098](../../adr/0098-a-file-has-one-address-and-its-row-says-where-it-is.md)).

| File                                                  | Path                                                              | Row                                                                   | Writer                                                                      |
| ----------------------------------------------------- | ----------------------------------------------------------------- | --------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| Image of a text, a cover, a lock screen, with 2 sizes | `uploads/<community>/<year>/<month>/<cuid>.webp`, `-640`, `-1280` | `uploads.disk`, `path`                                                | `UploadImage.php:50-58`, `UploadSizes.php:40`, `BuildUploadSizes.php:46-77` |
| Image of a captured article                           | `community-resources/<cuid>/images/<name>.webp`                   | `community_resources.captured_images_disk`: one for the whole article | `ArticleImages.php:101, 220`                                                |
| File of a course                                      | `course-materials/<community>/<cuid>/<name>`                      | `course_materials.disk`, `path`                                       | `CreateCourseMaterial.php:160-165`                                          |
| Film of a replay                                      | `films/<community>/<name>.mp4`                                    | `replays.disk`, `path`                                                | None yet: the film maker (K2a) and the upload of a film (V3a) are not built |
| Picture of an account                                 | `avatars/<user>/<name>.webp`                                      | `users.avatar_disk`, `avatar_path`                                    | `UpdateAvatar.php:40-44`                                                    |
| Cover and icon of a web page                          | `resources/<cuid>/cover-<name>.webp`, `favicon-<name>.webp`       | `resources.cover_image_disk`, `favicon_disk` and the two paths        | `ResourceImages.php:33-38, 102`                                             |

The disk of a new image comes from `FilePlaces::diskOfNewImages()` (`FilePlaces.php:21`), the one of a course file from `CourseMaterials::disk()` (`:51`), the one of a film from the constant `MediaDisk::DISK` (`:18`). All three are one value for the whole instance.

| Reader                                     | Where                                                                    | What it does with a file that is not on this server         |
| ------------------------------------------ | ------------------------------------------------------------------------ | ----------------------------------------------------------- |
| Image: the web server, from `public/files` | `docker/production/Caddyfile`, nginx of `SELF_HOSTING.md`                | Asks the application                                        |
| Image: the application                     | `StoredFileController.php:23`, `StoredFiles.php:57`                      | 404. #1943 adds it                                          |
| Course file                                | `CourseMaterials.php:118-145`                                            | Leads to a signed address of 5 minutes (`:134`)             |
| Film, to play and to download              | `EventReplayApiController.php:95`, `FilmResponse.php:77-123`, `FilmPart` | 404. #1944 adds it                                          |
| Export of a community, with its films      | `ExportCommunity.php:962-1005`, films at `:967`                          | Reads images and course files. A film counts as "not there" |
| Export of an account                       | `ExportUser.php:1092, 1402, 1409-1423`                                   | Reads it                                                    |
| The nightly comparison                     | `CompareStorage.php:42-154`                                              | Lists it, with 1,000 files for each request                 |
| Measure and sizes of older images          | `MeasureUploads.php:102-120`, `BuildUploadSizes.php:46`                  | Reads it                                                    |
| The images that a text of an article names | `ArticleImages.php:157-180`                                              | Lists the folder of one article                             |

| Deleter                                                           | Where                                                                                                                |
| ----------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| A community, a space, an event, a page, a course file, a resource | `ContentFiles.php:128-176`                                                                                           |
| An image that nothing uses                                        | `PruneUnusedUploads.php:41-47`, `Upload.php:129`                                                                     |
| The picture of an account, and an account                         | `UpdateAvatar.php:49, 91`, `DeleteUser.php:184`                                                                      |
| The cover and the icon                                            | `ResourceImages.php:59-84`                                                                                           |
| A captured article                                                | `ArticleImages.php:176-234`, `UpdateCommunityResource.php:52`, `ResourceCapture.php:92`, `CommunityResource.php:258` |
| A writer whose row was refused                                    | `UploadImage.php:77`, `CreateCourseMaterial.php:119`                                                                 |

All but `CreateCourseMaterial.php:119`, `UpdateAvatar.php:49` and `ResourceImages.php:59` go through `FilePlaces`, which logs a delete that a disk refuses (`:98-114`).

**Who has these folders.** The services `app`, `queue`, `queue-mail`, `queue-captures`, `reverb` and `scheduler` mount the volume `storage`; `queue-captures` runs the captures, which write images (`ArticleImages.php:220`). The web server reads images from `public/files` and films from `storage/app/replays/films` only (`docker/production/Caddyfile`), and in the production image the application leaves every film to it (`FilmResponse.php:94`). `ChangeFileAddresses.php:50-60` reads the disks of the rows. The backup of `config/backup.php` takes the whole folder of the application, so P1b leaves `storage/places` out (8, point 3).

**Other files.** They are no files of a member and stay on this server: the export files (`ExportCommunity::DISK`, `ExportUser::DISK`, deleted by `PruneExpiredData.php:178`), the legal texts, the file of the plans, the backup folder, the parts of a recording and the list of the recorder on `media-work` (`RecordingList.php:98`, read by `RecorderCheck.php:58`), and short-lived files in the temporary folder.

### 1.2 Old addresses

`/storage/...` was the address of an image before ADR 0098. #1945 changed it in the texts that the application writes. It can still be in every column that a person fills (an address, a word), with the host in any spelling.

**What follows.** The link `public/storage` goes, and one small route takes its name: `/storage/<path of an image>` leads to `/files/<the same path>`, for good. So every spelling works in every column, and no text has to be found or changed. The route takes the four forms of an image only (`StoredFiles::isAddress`).

### 1.3 The versions, and what a trial showed

`laravel/framework` 13.48.0, `league/flysystem` 3.36.0, `spatie/laravel-backup` 10.5.6. The library for S3 is not installed. The trial of 2026-12-30 used `league/flysystem-aws-s3-v3` 3.35.3 with `aws/aws-sdk-php` 3.416.1, two S3-compatible servers in containers, and two browsers. Links are in section 15.

1. The driver `s3` needs the package `league/flysystem-aws-s3-v3` [1]. Its library takes 82 MB; the vendor has a script that keeps the part for S3 only [2].
2. Without a setting, a request waits without an end and is tried again 3 times [3]. With `connect_timeout` 3 and no second try, a silent service costs 3.0 s.
3. The adapter sends an ACL with each write, also for a private file [4]. A new bucket of AWS refuses every ACL other than "the owner has full control" [5]; another service takes no ACL at all [6]. The adapter takes a fixed ACL from the options of the disk [4].
4. Laravel reads a whole file from the service before it gives the first byte, unless the disk says `stream_reads` (`FilesystemManager.php:255`).
5. A signed address is made without a request to the service, in 0.5 ms. It ends at a set time, 7 days at most, and also when its key goes. The service looks at the time when a request starts [7]. Two signatures with the same start time are the same address.
6. A large file goes in parts. The parts of an upload that never ended stay in the bucket and cost money until somebody ends it [8]. The mark (`ETag`) of a file in parts is no checksum of the file.
7. **A film behind a redirect to a signed address of 5 seconds.** Chrome and WebKit asked our address once, and sent every later request to the signed address. They played on. A jump after its end got 403, and the player stopped with an error (code 2 in Chrome, code 3 in WebKit). A new address in the player, at the same second, played on in both. Firefox did not run in the trial: slice P4 tries it.
8. In the container of the application (PHP 8.5), `fsync` works on a file and on its folder.

## 2. The rule

**The community says where its new files go, the row of a file says where the file is, and `FilePlaces::forNew($community, $kind, $path)` is the one function that a writer asks.** It gives the place and writes the line that announces the file (section 5).

1. `KnowiiFileKind` has four kinds:

   | Kind           | Files                                                             | Who has the place                                      |
   | -------------- | ----------------------------------------------------------------- | ------------------------------------------------------ |
   | `course_files` | Files of courses                                                  | The community                                          |
   | `films`        | Films of replays                                                  | The community                                          |
   | `images`       | Images of texts, of covers, of lock screens, of captured articles | The community                                          |
   | `pictures`     | Pictures of accounts, covers and icons of web pages               | The instance: communities share them (`forNewPicture`) |

2. **The order: course files, then films, then images.** All of them are part of the release 1.0. Until its slices (P7a, P7b), an image stays in `public`.
3. `communities` gets three columns that are never empty: `images_place`, `course_files_place` and `films_place`. A new community gets the places of the settings, in `Community::creating`, so no writer of a community can forget them. It gets a place that passed its check also while the disk of this place is away: its uploads wait for the disk. The defaults of the database are the places of today, for the version of before. **The communities that exist get the places of today (`public`, `local`, `replays`), whatever the settings say.** A later change of the setting is for new communities only. An existing community changes its place with `storage:move` and with nothing else.
4. A writer asks once, and keeps the answer until its row is written. A reader and a deleter never ask this function. They ask the row.
5. **The list of who can touch a disk is an allow list.** `FilePlaces`, `FileMover` and `StorageService` in `App\Support\Files` write, read, move and delete the files of the members. The test `FilesGoThroughOneDoorTest` reads the tokens of `app/`: the facade and the helper `Storage`, the classes `Filesystem` and `FilesystemManager`, `storeAs` and its family, `S3Client`, the facade `File`, and each function of PHP that writes, moves or deletes a file. Each file that has one of them is in the list of the test with its reason (an export, the list of the recorder). A new file that is not in the list fails, with the words "Ask FilePlaces where this file goes".
6. A second test makes one file of each kind through the real actions, in a community with its own places, and finds each one at its place and nowhere else. A new case of `KnowiiFileKind` or `KnowiiStorageKind` without a line in it fails.

## 3. The places

### 3.1 The settings

Three places exist without a setting: `public` (images), `local` (course files) and `replays` (films), in the folders of today. An operator adds more:

```bash
# The names of more places: small letters and digits, one letter at least. Each one has its own settings
STORAGE_PLACES=archive,disk2

STORAGE_ARCHIVE_TYPE=s3
STORAGE_ARCHIVE_HOLDS=private-files # private-files (courses, films), or images. Empty: private-files
STORAGE_ARCHIVE_ENDPOINT=https://s3.example.com
STORAGE_ARCHIVE_REGION=eu-central
STORAGE_ARCHIVE_BUCKET=example-knowii-files
STORAGE_ARCHIVE_KEY=
STORAGE_ARCHIVE_SECRET=
STORAGE_ARCHIVE_PATH_STYLE=false # true when the service has no address for each bucket

# Another disk of the server. Its folder is storage/places/disk2
STORAGE_DISK2_TYPE=local

# Where the files of a new community go. Empty: the places of today.
# The communities that exist stay where they are: storage:move moves them
STORAGE_IMAGES=
STORAGE_COURSE_FILES=
STORAGE_FILMS=archive
```

1. These settings replace `UPLOADS_DISK`, `COURSE_MATERIALS_DISK`, the disk `s3` with `AWS_*`, `UPLOADS_PUBLIC_URL` and the planned `REPLAYS_DISK`. (`config/cache.php`, `config/queue.php` and `config/services.php` read `AWS_*` too, and keep them.) An instance that gave one of them a value of its own reads at its update what to do, and nothing is changed until then.
2. **A wrong value closes its place, and never the site.** An unknown type, a missing bucket, a name that is taken, an address without `https`: the place is closed, as a service that does not answer (section 7), and `app:health` names the setting.
3. **A place opens after its check.** `storage:check archive` tries everything that the application needs from it (6.4). For a service of another company it also asks: "Is this company in your list of sub-processors, and did you tell your communities at least 14 days ago?" The answer is stored with the place. Until then no file goes there: new communities get the places of today, `storage:move` refuses, and `app:health` says why.
4. The policy of the pages (CSP) gets the origin of each service of the settings: `media-src`, or `img-src` when it holds images.
5. `disk` in a row holds the name of the place, as today. **The name of a place never changes, and its settings stay as long as something names it**: a row of a file, a line of `loose_files`, a community, an open move, or a setting for new communities. `storage:places` answers from all five, with the command that solves each one, and says when a place can go.

### 3.2 A place on another disk of the server

1. `compose.production.yaml` gives one more folder to each service that has the volume `storage`: `${KNOWII_PLACES_DIR:-places}:/app/storage/places`. Without the setting it is an empty volume that nothing uses. An operator with a second disk sets `KNOWII_PLACES_DIR=/srv/knowii-places` and mounts the disk at `/srv/knowii-places/disk2`, with user 1000 as its owner.
2. **Each place is a mount of its own.** `storage:check` compares the folder with `storage`, with `/app`, with `storage/places` itself and with the real folders of the places of today. On the same disk as one of them, the place stays closed: "disk2 is not a disk of its own. Is it mounted, and does your compose.production.yaml have the line for storage/places?"
3. After a disk is mounted again, the containers are made again, because a running one keeps the folder that it saw at its start. The guide has the command.
4. The web server sends the films of these places too, as it does for `replays`: one more block in the Caddyfile and in the nginx guide reads `/_places/<place>/...` from `/app/storage/places`. PHP checks the right and sends no byte. The web server sends the form `/_places/<place>/films/<community>/<name>.mp4` and nothing else: a matcher of Caddy for an answer knows no pattern, so the pattern is inside the block. The application saw the film a moment before, so a film that the web server does not find there is a disk that went away: 503, and never "not there". The application names no film behind a link.

### 3.3 Images and private files never share a place

1. **A place holds images, or private files (courses, films), and never both.** The first check writes the group into `storage_places`. After that, another `HOLDS` closes the place: a group never changes. `forNew`, `storage:move` and the settings for new communities refuse a kind that the place does not hold.
2. An added place on this server is outside every folder that the web server sends by itself. The check compares the real paths. Two places never have the same bucket or the same folder, and none is inside another one. (The three places of today are the one exception: `public` and `replays` are folders of `local`, with names that no course file can have.)
3. **No bucket is ever open to strangers**, also not one for images. `storage:check` asks the service for a file without a signature, and the place opens only when the service refuses.
4. Each write sends one fixed ACL, "the owner has full control". The word "public" of a writer reaches no service.
5. An image that asks for a right (#1289) belongs to a private place, never to `public`, and that ticket adds its kind to `KnowiiFileKind`.

### 3.4 Each added place has a mark

`storage_places` holds, for each added place: its group, a random mark, when it answered last with which endpoint and bucket, its last problem, and the answer of 3.1. The mark and the address of the instance (`APP_URL`) are also in a small file at the place, written once.

**The address of the instance is asked before the mark**, because a copy of the instance has the mark of the real one in its database. So after a change of `APP_URL`, an added place can only be read until `storage:check <place> --take`.

**Without its right mark, nobody writes to an added place, nobody deletes there, and "the file is not there" is not believed.** Every rule below that asks a place means this too.

| What the file says                              | What happens                                                                                                                                                           |
| ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The right mark                                  | Everything goes on                                                                                                                                                     |
| Nothing, and the database has no mark either    | The first use: `storage:check` writes the mark and reads it back                                                                                                       |
| Nothing, but the database has a mark            | Closed: "This is not the place that holds your files." A wrong bucket, a disk that is not mounted, or a new disk with files from the backup                            |
| The address of this instance, with another mark | Closed. Another place leads to the same folder or bucket, or the database is from before the first check                                                               |
| The address of another instance                 | It can be read, and nothing else: "This place belongs to https://example.org." So a copy of an instance on another server changes nothing in the files of the real one |

1. `storage:check archive --take` opens a place of the last three lines. It says first how many of the files that the rows name are there ("1,198 of 1,204"), and asks. It refuses when another place of this instance has the same mark.
2. On a disk of the server, the mark is read before each write, each delete and each list. At a service, `storage:settle` reads it every 5 minutes, and the writers use that answer when it is for the endpoint and the bucket of the settings. Another pair has no answer yet, so nothing is written.
3. The three places of today have no mark: they are folders of one volume, and an instance without settings stays as it is. The check compares the real folders and their disks, so a place that leads back to them stays closed.
4. A trial copy that keeps the address of the real instance gets a key that can only read, or no settings for the place. The guide says it at "Restore".

## 4. How a reader gets a file

| Kind        | At a place on this server                                                                              | At a storage service                                                                                                                                                                                                         |
| ----------- | ------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Course file | As today: the application checks the right and sends the file. No address leads to it                  | The application checks the right and leads to a signed address of 5 minutes, always as an attachment, with the type and the name from our row. The name has a plain second one, as a film has today (`FilmResponse.php:128`) |
| Film        | As today: each part asks the right, and the web server sends it, from `replays` or from an added place | The application checks the right and leads to a signed address of 5 minutes                                                                                                                                                  |
| Image       | The web server, from `public` or from an added place                                                   | `/files/...` leads to a signed address that stays the same all day (section 10)                                                                                                                                              |

The service sends the bytes, so a slow service makes its own files slow and nothing else. (ADR 0100 says why the application does not pass them on.) The service must be open to the network of the members, not only to the server. So `storage:check` also shows a signed address: "Open this on your phone, without the network of the office. You must read the word Knowii."

### 4.1 A film that plays for an hour

1. **An address that was given stays valid for 5 minutes**, for a film as for a course file (ADR 0037). The right is asked for each address. The answer with the redirect is never kept (`no-store`).
2. **The player renews the address by itself.** The first error, of any code, always asks for a new address: the player keeps the second, the speed and "playing", asks our address again and goes on from there. The person sees "The film is loading" for a moment. A second error within 10 seconds is a real one, with the words and the button of today. The same rule covers a film that changes its place while somebody watches it.
3. A download that breaks off after 5 minutes starts again from the page. The guide says it.

### 4.2 The exports

The export of a community or of an account reads each file from the place of its row, so it is the same export. The export of a community stops at a place that is closed, names it, and says what to do: a file that is only away is not gone. A film on a service is first copied to the work folder: `--with-films` then asks for the free space of these films two times (the copies and the file) before it starts. The refusal says how much is missing, and that the hosts can save each film alone.

## 5. No file is forgotten: `loose_files`

**A file is at a place only when a row names it there: the row of the file, or a line of `loose_files`.** The line is committed before the first byte, and it goes after the file is gone.

**One file, one line, with its whole path.** An image has a line for the original and one for each smaller size. An article has one for each image.

| Column                            | Meaning                                                                              |
| --------------------------------- | ------------------------------------------------------------------------------------ |
| `place`, `path`                   | Where. Unique together. A path that ends with `/` is a folder with all that is in it |
| `kind`, `community_id`            | Plain values without a foreign key: a line outlives its community                    |
| `state`, `until`                  | See below                                                                            |
| `bytes`, `checksum`               | Of a copy that is whole (SHA-256)                                                    |
| `gone_at`                         | When the place said "it is gone" for the first time                                  |
| `tries`, `next_try_at`, `problem` | After 1, 5 and 30 minutes, then each hour. The last problem in plain words           |

P2a has the columns that it reads: `place`, `path`, `state` with `going`, `gone_at`, `tries`, `next_try_at` and `problem`. The other ones and the other states come with the slice that reads them. P2b has the state `new`, with no column more: `next_try_at` has the hour.

| State    | What is there                                              | What ends it                                                                                      |
| -------- | ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| `new`    | A file that somebody is adding. Its row is not written yet | The transaction of its row deletes the line. After an hour, when the writer is not alive: `going` |
| `coming` | A copy, or a part of one                                   | The switch                                                                                        |
| `kept`   | The old copy after the switch                              | `until`: then `going`. Or a delete                                                                |
| `going`  | A file that has to go                                      | The place says "it is gone", and says it again an hour later, for a write that ended late         |

**Who writes a file**

1. `forNew` commits the line `new`. The writer writes the file, on this server with `fsync` for the file and its folder. Then one transaction writes the row, asks if the row still has the place that the writer used, and deletes the line. When there is no line in the state `new` any more, or another place, the row is refused. Built (P2b). A row at another place than the one of its writer comes with the move (P5): until then, only the smaller versions of an image ask for it.
2. After an error, a writer deletes no file. It sets its line from `new` to `going`. When the row was written after all, there is no such line, and the file stays.
3. A writer that is alive keeps its file for as long as it takes. Its line has a lock of the database that ends with its connection. When only the connection was lost, a byte that the disk took in the last hour says that the writer is alive. (Decided with P2b: a film can take longer than an hour.)

**Who deletes a file**

1. **The transaction in which a row goes, or stops naming a file, writes the lines `going`**: one for each file that the row can name, at the place of the row, and every line of these paths at another place becomes `going` too. The text of an article is such a row for its images.
2. **One order for everybody**: the community, the event, the row of the file, then the lines in the order of place and path. The insert of a new row counts as its lock.
3. After the commit, the files on this server go at once, and the ones at a service within 5 seconds for one item. The folder of a course file goes with it. The empty folder of a month of images stays until its community goes, because a writer makes the folder first and then its file. One request works 5 seconds on its files at most. `storage:settle` goes on with the rest each minute, and each open place has its part of the time. So a service that is down, or a server that stops after the commit, changes nothing about the end.
4. **Before a file goes, one question: where do the rows name this path?** (`StoredFiles::find`, with the course files and the films, and for an article also its text.)
   - Nowhere: the file goes.
   - Here: the line goes, and the file stays.
   - At another place: the file must be there, with its size. Then this copy goes. If it is not there, or that place is silent, the line waits, and the operator reads which file it is.
5. **A line for a folder** is only for an owner that is gone for good and whose name is never used again: a community, an account, a web page, an article. It turns every line below it into `going`. A community that goes writes its folders at each place that its rows and its three columns name, and at the place of today for each kind. P5 looks at this list again: its open move ends, with the copies.
6. A web page that no community uses goes with its cover and its icon: right after its last share, and `storage:settle` looks for such rows.
7. A place that is closed, or that only reads, is no try. "It is gone" counts only when it is sure: at an added place the folder above gave its list, and on the disk of the server the system says that there is no such file.

## 6. The move of a community

### 6.1 No pause

#1946 asked for a pause at the end of a move. **There is none.** A file never changes: a new one gets a new name (ADR 0098), so a copy is right for good. And each row has its own place, so it can switch alone.

A move changes the place of the community first. From then on, every new file goes to the new place. Then the older files follow, one by one. A reader follows the row and gets the file at the old place or at the new one, always whole.

### 6.2 One file, step by step

Two commands run each minute, each with an advisory lock of PostgreSQL, so a second one ends at once and a lock never outlives its process:

- `storage:settle` is short. It ends the lines (section 5) and reads the marks. A move never holds up a delete.
- `storage:work` copies, in the background, so that no other task of the schedule waits for it. It takes a finished film first (section 9), then a row of an open move. After 10 minutes it starts nothing new. What runs goes to its end, also when that takes an hour.

For a move, it takes the rows whose place is not the place of the community. For each one:

1. **Announce.** Ask the size of the file at the old place: it must be the one of the row. On this server: is there room for it and 15 GB more? Then one transaction locks the row and writes the line `coming` for the new place. When a line `going` has this place and path, the file waits.
2. **Copy** as a stream, to a service in parts of 16 MB. Count the bytes and the checksum on the way. The count must be the size of point 1. Then the line gets both. Every 5 seconds: is the line still `coming`, and is the lock still ours?
3. **Compare.** Read the copy back from the new place: the size and the checksum are the same.
4. **Switch**, in the same run and one transaction. Lock the row, then the lines. The row still names the old place, and this run compared each file that the row names now. The row gets the new place, and each line becomes the old place, `kept`, for 7 days. When the row names one more file, this one is copied first. After an error at the commit, the row is read again before anything else.
5. **After 7 days**, the line is `going`. The question of section 5 asks if the file is at the new place.

**A stop by force at any point:** the next run looks at the line. Without a checksum, it copies the file again. With one, it compares, and copies nothing. Before the commit of the switch the file is at the old place, and after it at the new one.

1. **A copy on this server has another name until it is whole**: `.coming-<id of the line>`, beside its target. A run deletes what is there under this name first, and makes a new file. After the comparison: `fsync`, the real name, `fsync` of the folder. A delete of the line takes both names. So a reader always gets a whole file, and a server without power keeps what the row says.
2. The switch changes no `updated_at`, sends no event and changes no address.
3. **Each run starts with the lines that have no work any more.** A line `coming` becomes `going` when no row names its path any more, or when its community does not go to that place now. (For a finished film, the row is the one of its recording, until the replay has it.)
4. **A file that a person adds at the moment of the change** can still get the old place. Its line `new`, and then its row, name that place, so the move finds it.
5. **A file that a person deletes during a move, or in the 7 days,** goes at both places. When it is being copied, the copy stops within 5 seconds.

### 6.3 The states of a move

`storage_moves` has one row for each community and kind: the old place, the new place, the speed, who asked, when, and when the place of the community changed. One that is not over for each community and kind (unique index). Three states are stored:

| State     | Meaning                                                                                                                                                                     |
| --------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `open`    | It works. `--status` says from the rows and the lines what it does now: it waits (and why, and since when), it copies, or it is done and the old copies wait for their date |
| `stopped` | `--stop`: new files go to the new place, the other ones stay where they are. `--go-on` goes on                                                                              |
| `over`    | No line of this community and kind is left at the old place, and no row but the ones with a problem, which the email names                                                  |

1. **The place of the community changes** when the turn of the move comes, after a test file at both places. A move behind another one, or with a silent place, changes nothing yet.
2. **The way back** (`--back`) is the same move in the other direction, while a move is not over. The place of the community becomes the old one at once. A file with a `kept` copy needs no second transfer: its copy is compared by size, and the row switches. All other files are copied. After the end it is a new move: `storage:move <community> --to=server`.
3. **A live session goes first**, as the rooms design says (7.1). When one opens, a copy stops and starts again later. After 2 hours of waiting, a copy runs beside the session to its end.
4. **A place that is silent.** After 3 failures of the connection in a row, everything that needs this place waits for a minute, and no file loses a try.
5. **A disk that gets full.** After an error of the disk, the part goes at once and the move waits.
6. **A file with a problem** (it is not at its old place, its size is another one, or the copy differs two times) stays where its row says, and holds back only itself. `--status` names it. The operator deletes the item, or brings the file from the backup and starts `storage:move` again: it takes this one file.
7. **Uploads in parts without an end** at a service are ended once a day when they are older than 24 hours and no line names their path.
8. During the 7 days, a community cannot go to a third place. The command says: "Go back first (`--back`), or let the old copies go (`--free-now`)."

### 6.4 The commands

| Command                                                            | What it does                                                                                                                                                                                                                                                                                                                                                            |
| ------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `storage:places`                                                   | Each place: how many files and bytes the rows name there, the old copies and their dates, the free space when somebody knows it, if it answers, and what still names it. It says which communities send their new files where, and when that is not what the settings say for new ones                                                                                  |
| `storage:check <place>`                                            | Writes, reads, signs, lists and deletes a small file and one of 32 MB. Reads a part of a file, starts an upload in parts, lists it and ends it. Tries the signed address (a wrong clock is a possible reason when it fails) and the same one without a signature. It says in plain words what is wrong, which right the key does not have, and the speed. `--take`: 3.4 |
| `storage:move <community> --to=<place>`                            | Moves each kind that this place holds, and says which ones stay. `<community>` is the slug, as in `communities:export`. `--to=server`: the places of today. `--kind=films` moves one kind                                                                                                                                                                               |
| `storage:move --all --to=<place>`                                  | One row for each community, one after the other, and the pictures of the instance. A community with a problem does not stop the next one. It also says when the setting for new communities is still another place                                                                                                                                                      |
| `storage:move <community> --status`, `--stop`, `--go-on`, `--back` | As in 6.3. Each one says in one sentence what happens next. Without a community, `--status` shows every open move                                                                                                                                                                                                                                                       |
| `storage:move <community> --mbits=100`                             | Another speed, also while the move runs. Without it: half of what the last check measured                                                                                                                                                                                                                                                                               |
| `storage:move <community> --free-now`                              | Lets the old copies go before their date, after a question. A file that switched less than 10 minutes ago waits                                                                                                                                                                                                                                                         |
| `storage:find`                                                     | Section 7.4                                                                                                                                                                                                                                                                                                                                                             |

What an operator reads before the yes. "No" changes nothing:

> The community "Acorn Garden" has 610 files for "archive": 212 course files (1.1 GB) and 398 films (198.9 GB). Its 4,120 images (0.9 GB) stay on this server, because "archive" holds private files.
>
> Your members can go on: they add, open and delete files during the move.
>
> At half the speed of the last check (420 Mbit/s to it, 510 back) this takes about 4 hours. The service gets about 13,000 write requests, and 200 GB are read back once to compare them.
>
> Each old file stays on this server for 7 days after it moved. The first space comes back on 6 January. This server has 24 GB free until then.
>
> From now on, each film that a member watches is outgoing traffic of "archive". The nightly archive of this server does not hold these files any more: did you set the backup of this place (SELF_HOSTING.md, "Backup of a storage service")? [yes/no]

What the operator reads with `--status`:

> Films of "Acorn Garden", to archive: 212 of 398 films, 104 of 199 GB, 210 Mbit/s. Done at about 21:40.
>
> 1 film has a problem: "Office hour 12" (5 March) was not on this server before the move. Nothing was changed.
>
> On this server: 24 GB free. The first space comes back on 6 January. To have it earlier: `storage:move acorn-garden --free-now`.

1. The command writes the move and then shows how far it is. Closing the window stops nothing: the work belongs to the scheduler, and it goes on after a restart of the server.
2. With `--no-interaction`, the questions need `--yes`. The exit code is 0 when all files are at the new place, and 1 when a file has a problem.
3. `STORAGE_KEEP_DAYS` is 7, from 1 to 30.
4. For a server that is almost full, the guide gives an order: move one community, open two of its films, `--free-now`, then the next one.
5. One action, `MovesStorage`, does the work of the command, so that a page of the administration can use it later.

## 7. When something does not work

### 7.1 What a person sees

| What happens                                                                           | What a member sees                                                                                                                                                     |
| -------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The service is slow                                                                    | Its files and films come later. Every page, text, chat and event is as fast as before                                                                                  |
| The place is down, closed or not mounted, or the service is full, and somebody uploads | "We cannot store files at the moment. Your text is safe. Try again in a few minutes." (503, reason `storage_unavailable`). The text stays in the form                  |
| The place is down, and somebody opens                                                  | A course file: "We cannot open this file at the moment. Try again in a few minutes." A film: the words of the player, with "Try again". An image: its alternative text |
| The place is down, and an article is captured                                          | The text is stored. The images become their alternative text                                                                                                           |
| The place is down, and somebody deletes                                                | The item is gone at once. The file follows (section 5)                                                                                                                 |

1. A new file never goes to another place in silence. It goes to the place of its community, or it is refused. The words of an upload came with P1b. The ones of a course file that somebody opens come with P3, because its link is a plain download.
2. **Every request to a service has an end.** 3 seconds for the connection, 30 seconds for a small file, 2 minutes for one part of a large one, one second try. After a failed connection, the next 30 seconds answer at once without a new try, for the place and for every process.
3. A reader costs no question to the service. When the last answer of the place was a failure, the application says so in place of the signed address.

### 7.2 What an operator reads

1. **An email to `MAIL_ALERT_TO`**, each one once: a place is silent for 15 minutes, refuses the key, or lost its mark. A move needs a person. A move is over. `storage:move` says before the yes where these emails go, or that the setting is empty.
2. `app:health` gets the line `storage`, on an instance with a place of the settings or with something to say: a wrong setting, a place that waits for its check or does not answer, a refused key, a full disk, a file with a problem, a line that waits for longer than a day, files that are at another place than their row says, a place that something names and the settings do not have, and a folder of the public disk that is not one of ours. It is a `WARN` and never a part of `/up`, as `rooms` and `media`.
3. **A changed key.** Signed addresses of the old key end with it. So: make the new key, start the application with it, wait 10 minutes (2 days for a place that holds images), then delete the old key.
4. **The free space** has three questions now. The limit of the plan counts the rows, so it is the same at every place, and a file that is being moved counts once. The server: a new film asks for 15 GB on the disk of `media-work`, where it is made, and on the disk of its place when that one is on this server. A service: nobody knows, so `storage:places` shows what the rows name there.

### 7.3 The comparison each night

`storage:compare` compares each place with the rows and with `loose_files`: a file with a line is no "file without a row". "Not compared" came with P1b, the lines with P2a. 100,000 files on a service are 100 requests a night. A place that does not answer is "not compared", never "all files are missing", and the exit code is 1. When a file is missing and lies at another place, it says "Run `storage:find`."

### 7.4 A restored database

After the restore of an older database, a row can name a place that its file has left since. **No last copy goes because of it**: the question before each delete (section 5) looks for the file at the place that the row names. But such a file does not open until `storage:find` ran.

1. `storage:find` holds the lock of `storage:work`. It lists every place, shows what it will do, asks, and then, for each row under its lock:
   - the file is at the place of the row, with its size: nothing. It is only at another one: the row gets that place;
   - a second copy that has no line gets one, `kept`, with the usual days;
   - a file that no row and no line names gets a line `kept` too. (Members added it after the backup, or deleted it.)
2. It says when communities had their files at another place than their row says: "11 communities had their films at archive. Send the new ones there too?"
3. It writes the list of the files that no place has. The program of the backup can read that list and bring them back, also the files of a community that was deleted by mistake.
4. A silent place is named, and the exit code is 1: run it again when the place answers. It can stop at any point and run again.
5. **The restore, as numbered commands in `SELF_HOSTING.md`:** start the database alone, load the dump, unpack the archive, run the migrations, `storage:check --take` when a place asks for it, and `storage:find`, in a container of their own (`run --rm --no-deps --entrypoint php`). Bring back the files of the list, `replays:apply-removals` (rooms design, 7.6), and only then `up -d`.

## 8. Personal data

1. **The end of a community** deletes its files at every place, with their old copies. **The end of an account** deletes its picture in the same way, and the files of the content that goes with it. A test does both in the middle of a move, with the new place silent, then lets it answer, and lists both places: nothing is left.
2. `loose_files` holds identifiers in paths, times, and what the disk said. A line goes an hour after its file.
3. **The backups.** The archive of the volume `storage` does not hold the files of a service, or of another disk, and `backup:run` leaves `storage/places` out. The guide has a worked example, tried in slice P3:
   - each night, first the dump of the database, then the files: `tar` for `KNOWII_PLACES_DIR`, and a copy of the bucket to a place outside this account. A file never changes, so each file that the dump names is in the copy;
   - the copy keeps a deleted file for as many days as the other backups (`RETENTION_BACKUPS_*`), and no longer;
   - the versions of a service help against a mistake. They are in the same account, so they are not the backup. Where they are on, a rule of the bucket ends them after the same number of days.

   The parts of recordings are never in a backup, as today.

   _Since #1182, `knowii-backup` takes the added disks of the server into each snapshot, and a run fails with the name of a place whose type it does not copy. P3 adds the copy of a bucket to that script._

4. **A service of another company sees** the files, and the IP address of the person who opens one, with the time. It gets no name and no account. The path holds identifiers. Each request to it is with TLS.
5. The assessment of the recordings is made again before the first film goes to a service (rooms design, 12.4).
6. The guide starts with a plan by days for a new company (the notice, 14 days for the check and the backup, then the smallest community first), and has the steps for the end of a contract.

**The words that change** (proposed: the owner reads them with P3; each slice changes the hosted text and the template together). A new block `{{#feature storage_service}}` shows them when a place is a service.

| Text                          | Proposed words                                                                                                                                                                                                                                                                                        | Slice       |
| ----------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------- |
| Privacy policy, a new line    | "Some files are at a storage service, which is in the list of our sub-processors. When you open such a file, your browser loads it from there with an address that ends after 5 minutes. The service then sees your IP address." With P7a: "after 5 minutes, or after 2 days for an image"            | P3, P7a     |
| Privacy policy, videos        | "A replay can also come from our own storage. Only the people who can open the event get the film, from our server or from our storage service. Your browser contacts no other video site."                                                                                                           | P4          |
| Privacy policy, 9 (backups)   | After the sentence of today: "The files at a storage service have backups of their own, for the same time."                                                                                                                                                                                           | P3          |
| Data processing, the deletion | "When the Controller deletes its community, the Processor deletes its data at once, including the uploaded files. When the storage of some files is away or refuses at that moment, the Processor tries again until these files are gone." In both texts since P2a, because it is true for a disk too | P2a         |
| Sub-processors                | The entry of the company gets the purpose "Storage of the files of courses, of the films of replays and of images", each kind with its slice. A company that is new comes with 14 days of notice (data processing, 5), before the first file goes there                                               | P3, P4, P7a |

The other texts of this table change on the hosted instance only when it uses a service.

## 9. The films (#1944)

1. **The film maker keeps no way to the internet.** The container `films` stays on the network `media`, which has no way out, and writes only to the volume `media-work`. It knows no place and no key.
2. A finished film is checked in `media-work`, as the rooms design says (7.5). Then **the application** brings it to its place: `storage:work` takes it before the files of a move, with the points 1 to 3 of 6.2. There is no stop on the disk `replays` in between.
3. The row of the recording holds the path of the film that it makes. The last transaction locks the community, the event and the replay, and asks: does this recording still wait for **this** path? Then the replay gets its film, the line goes, and a film of before gets its line `going`. When the answer is no (the replay was deleted, or a person was taken out and the film is made again), the line is `going`. After the commit, the work file goes in both cases.
4. When the place is silent, the film stays in `media-work` with its parts, and the host reads "The replay is being made" and then the words for a server that has a problem (7.5). It goes on by itself.
5. The upload of a film (V3a) ends in the same way: its pieces are joined and checked in `media-work`, and the same action brings the film to its place.
6. `MediaDisk::assertRoom` asks for the disk of `media-work` always, and for the disk of the place when that one is on this server.
7. The parts of a recording stay on the server.

## 10. Images at another place (slices P7a and P7b)

Everything above holds for images. They need these rules more:

1. **The advice for operators:** keep the images on the server when it has the space, because every page loads them. The films take almost all of it.
2. **The address at a service.** `/files/...` leads to an address that is signed at the start of the day (UTC) and ends 2 days later, so it is the same all day. The browser keeps the redirect for 12 hours. A first view costs one small answer of the application, as each image outside `public` does today (240 to 330 ms for 50 images, ADR 0098). So an old copy at a service stays for one day at least, also with `--free-now`.
3. **What a row names can change**: an image gets smaller sizes later, and an article gets other images. Each file has its own line, and the switch asks for each file that the row, or the stored text, names now (6.2, point 4).
4. **An article keeps its place.** A new capture writes where the row says, and the transaction of the text writes the place too. The move copies without a lock. Its switch asks for the lock of a capture (`AdvisoryLocks::ARTICLE_CAPTURE`, only in its transaction) and does not wait for it: when a capture runs, the switch comes with a later run.
5. **The pictures** (accounts, covers and icons of web pages) belong to the instance: `storage:move --pictures`. One pair of columns, the place and the path, is what a picture switches. Their rows have no size: the line has it for a copy, and else "there and not empty" is enough, because a name is random and never used twice.

## 11. Cost and time

Estimates, until the measures of slice P5.

| 200 GB, most of it films | The copy | The comparison | Together    |
| ------------------------ | -------- | -------------- | ----------- |
| 100 Mbit/s               | 4.4 h    | 4.4 h          | About 9 h   |
| 500 Mbit/s               | 53 min   | 53 min         | About 1.8 h |
| 1 Gbit/s                 | 27 min   | 27 min         | About 1 h   |

1. The comparison reads every byte back. It is the one proof that holds for each service. It costs one full download, which some companies bill, and the way back costs one more.
2. **What a service costs each month**, for the guide, so that an operator can multiply it with a price list: the space, the same space again for its backup, and the outgoing traffic. 100 members who watch a film of 0.5 GB are 50 GB.
3. 10,000 images are 30,000 small files, each with a write and a read: about 25 minutes at 50 ms for both.

## 12. The rules that hold, and their tests

| #   | The rule                                                   | The test                                                                                                                                                                                                                                                         |
| --- | ---------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | One function says where a new file goes                    | `FilesGoThroughOneDoorTest`, and one file of each kind in a community with its own places                                                                                                                                                                        |
| 2   | Images and private files never share a place               | Each kind asks for each place, by the settings and by the command. Another `HOLDS` for a place with files. A folder below `public/` stays closed                                                                                                                 |
| 3   | A file at a service opens with a signed address only       | On a real server: without a signature 403, after its end 403, another path with the same signature 403. Each kind, also a file written as "public"                                                                                                               |
| 4   | An instance without the settings works as before           | The whole suite runs without them. The headers, the health check and the answers are the same                                                                                                                                                                    |
| 5   | A wrong setting closes its place, and nothing else         | Each wrong value: the site starts, the members read and write, and the place takes no file                                                                                                                                                                       |
| 6   | A file is where a row says                                 | After each test below: every file of both places has its row or its line, and every row has its file                                                                                                                                                             |
| 7   | A stop by force loses nothing, and the next run ends well  | `kill -9` before and after each point of 6.2, in the middle of a copy, and between the real name and the switch, in both directions. The same for each writer, between its file and its row                                                                      |
| 8   | Two processes at once do no harm                           | Two connections with a stop at each point: a switch and a delete of a space, two deletes, a new file and a delete of its community, new sizes and a switch, a way back and a delete that ends late, and a run that lost its connection and still writes          |
| 9   | An error at a commit deletes nothing that a row names      | The commit is done and the connection breaks before the answer: for each writer, for the switch and for a finished film                                                                                                                                          |
| 10  | People work during a move                                  | While 10,000 files move: uploads, deletes, a space that goes. No answer is slower than without a move by more than 100 ms, on a machine of 4 processors with a film that plays                                                                                   |
| 11  | A deleted file is gone everywhere                          | A delete in each state of section 5, with the place silent, then not. The disk not mounted, then mounted again. A film whose replay was deleted, or made again, while it came                                                                                    |
| 12  | A last copy never goes                                     | The file is not at the place of its row, has another size there, or that place is silent. A source that ends early. A dump from before a switch, one from before a way back, and one from before `--free-now`, with their lines, with and without `storage:find` |
| 13  | A place without its mark takes nothing and forgets nothing | An upload and a delete with an empty folder. Another bucket in the settings, in the first minute. A copy of the instance with another address. An old Compose file without the new line                                                                          |
| 14  | A large file arrives                                       | A file that needs longer than one run. A live session that opens in the middle, and one that stays open                                                                                                                                                          |
| 15  | A slow service makes no page slow                          | A server that answers after 20 seconds: the time of a page with 20 course files, and the number of processes that wait. With P7a: a page with 50 images                                                                                                          |
| 16  | The film maker has no way out                              | The networks of the Compose file, and a request from the container that must fail                                                                                                                                                                                |
| 17  | A film plays for an hour                                   | The player with an address that ends after 5 seconds: it plays, jumps and goes on, in Chrome, Firefox and Safari. The film changes its place while it plays, in both directions                                                                                  |
| 18  | An image moves with all that its row names (P7a, P7b)      | New sizes, and a capture that runs, stops or is killed, between the copy and the switch, and before a way back                                                                                                                                                   |

**The server in CI** is [Versity S3 Gateway](https://github.com/versity/versitygw), license Apache 2.0, image of 85 MB, pinned by its digest. It checks signatures and their end, and did everything in the trial. A job of its own, "Storage service", starts it with `docker run` and runs the group `storage-service`; there a skipped test is a failure. Without the server, on the computer of a developer, the group is skipped.

## 13. The slices

One pull request each, all of them for the release 1.0, in this order: each one uses the one before. **M** is a full day for one builder.

| Slice   | Size | What a person or an operator has after it                                                                                                                                                                                                                                                                                                                                                                                                  | Issue |
| ------- | ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----- |
| **P1a** | M    | **Each community has its places.** `KnowiiFileKind`, `FilePlaces::forNew`, the three columns, the test of the one door, `/storage/` as a redirect, the settings of before with what an operator does at the update                                                                                                                                                                                                                         | #1943 |
| **P1b** | M    | **Another disk of this server.** The settings for the type `local`, `KNOWII_PLACES_DIR`, the group and the mark of a place, `storage:places`, `storage:check`, the line of `app:health`, the places of a new community, "not compared" in the comparison, the export of a community that stops at a closed place. The films of an added place go through the web server. An operator can put the files of new communities on a second disk | #1943 |
| **P2a** | M    | **A delete is finished.** `loose_files`, `storage:settle`, every deleter of 1.1 in the order of section 5, the comparison, the words of the data processing. Built                                                                                                                                                                                                                                                                         | #1943 |
| **P2b** | M    | **A new file is known before it is there.** The state `new`, every writer of 1.1, `fsync`, the tests with `kill -9` for each writer. Built                                                                                                                                                                                                                                                                                                 | #1943 |
| **P3**  | M    | **A storage service for the files of courses.** The package, the type `s3`, the signed addresses, the policy of the pages, the time limits, the words of 7.1, the whole check, the emails, the job in CI, `SELF_HOSTING.md` with the plan by days, the rights of the key, the backup and the restore, the legal words                                                                                                                      | #1943 |
| **P4**  | M    | **Films on a service.** `FileMover` (6.2, points 1 to 3), `storage:work`, the action that brings a film to its place, the signed address, the player that renews it, `assertRoom`, the export with films. It closes #1944                                                                                                                                                                                                                  | #1944 |
| **P5**  | M    | **The move and the way back.** `storage_moves`, the switch and the old copies, `--status`, `--stop`, `--go-on`, `--back`, the tests with `kill -9`, the measures with 10,000 files and with 20 GB                                                                                                                                                                                                                                          | #1946 |
| **P6**  | M    | **The whole instance, and the restore.** `--all`, `--free-now`, `--mbits`, `storage:find` with the steps of the restore, the end of a contract in the guide. It closes #1946                                                                                                                                                                                                                                                               | #1946 |
| **P7a** | M    | **Images of texts, covers and lock screens at another place.** `HOLDS=images`, `STORAGE_IMAGES`, the address of a day, the web server for another disk, the move of an image with its sizes, the legal words                                                                                                                                                                                                                               | #1943 |
| **P7b** | M    | **Images of articles, and the pictures of the instance.** Points 4 and 5 of section 10. It closes #1943                                                                                                                                                                                                                                                                                                                                    | #1943 |

1. **Where to cut.** P1 was cut in P1a and P1b on 2026-12-30. P2a without the covers of web pages and the articles. In P5, `--stop` can wait for P6. The tests with `kill -9` can wait in no slice.
2. **What is ready for the images before P7a**, so that P7a adds and takes nothing apart. P1: the column `images_place` with `public`, `forNew` for images, and the group of a place, where P1 accepts `private-files` only. P2a and P2b: one line for each file, for every writer and deleter of images. P4 and P5: the mover asks the row for the list of its files, also when it has one, and `storage_moves` has the kind.
3. P2a also changes `PruneUnusedUploads`: one transaction for each image, which locks the row and asks again if something uses it.
4. P5 is on `main` before P6, but the guide names `storage:move` only with P6: until then, a restored backup has no `storage:find`.
5. K2a and V3a call the action of P4. When K2a comes first, it writes to `replays` through `FilePlaces`, and P4 changes that one place. P4 also changes the rooms design: 7.5, 7.6 point 1, 7.7 points 5 and 6, and the setting `REPLAYS_DISK` of section 10.

## 14. Not in this version, and the decisions

| What                                                        | Why, and where it attaches                                                                                                                                    |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A page of the administration for the places and the moves   | The commands are enough for one operator. It calls `MovesStorage`                                                                                             |
| A command that forgets a service that is gone for good      | `--all --to=server` sends the new files home. The lost files stay in the list of problems, with a warning of `app:health`. It can come when somebody needs it |
| An upload from the browser straight to the service          | The server checks each file. For films, with V3a, when the server is the limit                                                                                |
| Files of one kind of one community at two places on purpose | Nobody asked for it                                                                                                                                           |
| The parts of recordings on a service                        | They live for days and are read by the film maker, which has no way out                                                                                       |

**Decided on 2026-12-30:** no pause in a move (6.1). Signed addresses of 5 minutes from the service itself (section 4). A full comparison (section 11). 7 days for an old copy, a setting from 1 to 30. Images and course files at a service are both part of the release 1.0, for each community (owner, 2026-12-28). The assessment of the recordings is made again with P4, before the first film of the hosted instance goes to a service.

**Open, for the owner of the hosted instance. No slice waits for it:** which company stores its files, who pays for how much space, and what backs up the bucket.

## 15. Sources

1. Laravel 13, File storage: <https://laravel.com/docs/13.x/filesystem>
2. AWS SDK for PHP, removing unused services: <https://github.com/aws/aws-sdk-php/tree/master/src/Script/Composer>
3. AWS SDK for PHP, options of a client (`connect_timeout`, `timeout`, `retries`): <https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_configuration.html>
4. Flysystem, adapter for S3: <https://flysystem.thephpleague.com/docs/adapter/aws-s3-v3/> and its code, `upload()`, `determineAcl()`, `readObject()`: <https://github.com/thephpleague/flysystem-aws-s3-v3/blob/3.x/AwsS3V3Adapter.php>
5. Amazon S3, object ownership and ACLs: <https://docs.aws.amazon.com/AmazonS3/latest/userguide/about-object-ownership.html>
6. Cloudflare R2, which parts of the interface of S3 it has: <https://developers.cloudflare.com/r2/api/s3/api/>
7. Amazon S3, signed addresses and their end: <https://docs.aws.amazon.com/AmazonS3/latest/userguide/using-presigned-url.html>
8. Amazon S3, uploads in parts without an end: <https://docs.aws.amazon.com/AmazonS3/latest/userguide/mpu-abort-incomplete-mpu-lifecycle-config.html>
9. The servers for the tests: <https://github.com/versity/versitygw>, <https://github.com/rustfs/rustfs>, <https://github.com/minio/minio>, <https://github.com/adobe/S3Mock>
