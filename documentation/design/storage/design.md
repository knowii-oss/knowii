# Storage of files: several places, and the move of a community (2026-12-30)

Status: Draft; not approved. Tracking issues: #1943 (the places), #1944 (the films), #1946 (the move). Decision record: [ADR 0100](../../adr/0100-a-community-has-a-place-for-each-kind-of-file-and-a-move-goes-file-by-file.md).

The files of an instance are on the disk of its server. This design lets an operator add other places, with settings only: another disk of the server, or a storage service with the interface of S3. Each community has one place for its course files and one for its films. An operator can move a community to another place while its members work. The images stay on the server in the first version (section 10).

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

**Who has these folders.** The services `app`, `queue`, `queue-mail`, `queue-captures`, `reverb` and `scheduler` mount the volume `storage`; `queue-captures` runs the captures, which write images (`ArticleImages.php:220`). The web server reads images from `public/files` and films from `storage/app/replays/films` only (`docker/production/Caddyfile`), and in the production image the application leaves every film to it (`FilmResponse.php:94`). `ChangeFileAddresses.php:50-60` reads the disks of the rows. The backup of `config/backup.php` takes `storage/app`.

**Other files.** They are no files of a member and stay on this server: the export files (`ExportCommunity::DISK`, `ExportUser::DISK`, deleted by `PruneExpiredData.php:178`), the legal texts, the file of the plans, the backup folder, the parts of a recording and the list of the recorder on `media-work` (`RecordingList.php:98`, read by `RecorderCheck.php:58`), and short-lived files in the temporary folder.

### 1.2 The columns that can hold an old address

`/storage/...` was the address of an image before ADR 0098. Read from `information_schema` of a database of the tests: every column of text or JSON, sorted by who writes it.

| Columns                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          | State                                                                                                                                    |
| ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `body` and `body_html` of `posts`, `comments`, `chat_messages`, `pages`, `events`, `space_lock_screens`; `events.notes`, `notes_html`; `quiz_questions.prompt`, `explanation` and their HTML; `resource_captures.markdown`; `moderation_cases.content_copy`                                                                                                                                                                                                                                                      | Changed by #1945, and each new text too. An address with the host in another spelling (capital letters, `//host`, `:443`) keeps its form |
| A field for an address: `replays.url`, `resources.url`, `course_materials.url`, `spaces.url`, `events.meeting_url`, `pages.video_url`, `program_steps.url`, `programs.way_in_url`, `space_lock_screens.ways_in` (JSON), the `social_link_*` of `user_profiles`                                                                                                                                                                                                                                                   | As a person wrote it                                                                                                                     |
| A field for words: `user_profiles.bio`, `headline`, `location`; `description` of `communities`, `spaces`, `resources`, `community_resources`, `access_groups`, `programs`; `resources.excerpt`; `events.place`; `programs.outcome`, `start_here_for`; `program_stages.text`, `result`; `quiz_choices.label`; `uploads.alt`, `events.cover_alt`, `space_lock_screens.image_alt`, `resources.cover_image_alt`; `reports.text`; `moderation_cases.note`; `community_plan_grants.reason`; `access_group_grants.note` | As a person wrote it. Shown as text, not as an image                                                                                     |
| Short-lived: `sessions.payload`, `cache.value`, `jobs.payload`, `failed_jobs.payload`                                                                                                                                                                                                                                                                                                                                                                                                                            | They end by themselves                                                                                                                   |

A column of a path (`uploads.path`, `users.avatar_path`, `resources.cover_image_path`, `favicon_path`, `course_materials.path`, `replays.path`) holds no address.

**What follows.** The link `public/storage` goes, and one small route takes its name: `/storage/<path of an image>` leads to `/files/<the same path>`, for good. A server does not read the spelling of its host, so every spelling works, in every column, and no text has to be found or changed. The count that #1943 asked for first is not needed any more. The route takes the four forms of an image only (`StoredFiles::PATTERN` and its folders).

### 1.3 The versions, and what their documentation says

`laravel/framework` 13.48.0, `league/flysystem` 3.36.0, `spatie/laravel-backup` 10.5.6. The library for S3 is not installed. The trial used `league/flysystem-aws-s3-v3` 3.35.3 with `aws/aws-sdk-php` 3.416.1. Links are in section 15.

1. The driver `s3` needs the package `league/flysystem-aws-s3-v3` [1]. Its library takes 82 MB; the vendor has a script that keeps the part for S3 only [2].
2. A write that fails gives `false`, or throws when the disk says `throw` [1].
3. Without a setting, a request waits without an end, for the connection and for the answer, and is tried again 3 times [3].
4. The adapter sends an ACL with each write (`x-amz-acl`), also for a private file [4]. A new bucket of AWS has no ACLs and refuses every write with an ACL other than "the owner has full control" [5]; another service takes no ACL at all [6]. The adapter takes a fixed ACL from the options of the disk [4].
5. Laravel reads a whole file from the service before it gives the first byte, unless the disk says `stream_reads` (`FilesystemManager.php:255`).
6. A signed address is made without a request to the service. It ends at a set time, 7 days at most, and also when its key goes. The service looks at the time when a request starts [7].
7. A large file goes in parts. The parts of an upload that never ended stay in the bucket and cost money until somebody ends it [8].

**What the trial of 2026-12-30 showed**, with two S3-compatible servers in containers (Versity S3 Gateway 1.12 and RustFS 1.1), the driver of Laravel, and two browsers:

1. Both servers did all that this design needs: write, read, a part of a file, list, delete, a folder, parts, the end of an unfinished upload, signed addresses. A signed address of 1 second answered 200, and 403 after 3 seconds. An address without a signature answered 403, also for a file that was written as "public".
2. A file of 200 MB from a stream took no memory. Its mark (`ETag`) is not the MD5 of the file, so it proves nothing about the content.
3. Two signatures with the same start time are the same address. So an image can keep one address for a day.
4. To sign takes 0.5 ms.
5. A service that does not answer: 3.0 s with `connect_timeout` 3 and no second try.
6. **A film behind a signed address.** Our address answered with a redirect to a signed address of 5 seconds. Chrome and WebKit asked our address once, and sent every later request to the signed address. They played on for 40 seconds, because one request runs for a long time. A jump after the end of the address got 403, and the player stopped with an error: code 2 in Chrome, code 3 ("failed to decode") in WebKit. A new address in the player, at the same second, played on in both. Firefox did not run in the trial: slice P4 tries it.
7. In the container of the application (PHP 8.5), `fsync` works on a file and on its folder.

## 2. The rule

**The community says where its new files go, the row of a file says where the file is, and `FilePlaces::forNew($community, $kind)` is the one function that a writer asks.**

1. `KnowiiFileKind` has four kinds:

   | Kind           | Files                                                             | Who has the place                                             |
   | -------------- | ----------------------------------------------------------------- | ------------------------------------------------------------- |
   | `course_files` | Files of courses                                                  | The community                                                 |
   | `films`        | Films of replays                                                  | The community                                                 |
   | `images`       | Images of texts, of covers, of lock screens, of captured articles | `public`. With slice P7, the community                        |
   | `pictures`     | Pictures of accounts, covers and icons of web pages               | `public`. With slice P7, the instance: communities share them |

2. **The first version moves course files and films.** They take almost all the space, and each one is one file with one row. Images are small, every page loads them, and they stay in `public` on the server. Section 10 designs them for another place, as a slice of its own. Question 3 asks for the yes.
3. `communities` gets two columns that are never empty: `course_files_place` and `films_place`. A new community gets the places of the settings, in `Community::creating`, so no writer of a community can forget them. **The communities that exist get the places of today (`local`, `replays`), whatever the settings say.** A later change of the setting is for new communities only. An existing community changes its place with `storage:move` and with nothing else.
4. A writer asks once, and keeps the answer until its row is written. A reader and a deleter never ask this function. They ask the row.
5. **The list of who can touch a disk is an allow list.** `FilePlaces`, `FileMover` and `StorageService` in `App\Support\Files` write, read, move and delete the files of the members. The test `FilesGoThroughOneDoorTest` reads the tokens of `app/`: the facade and the helper `Storage`, the classes `Filesystem` and `FilesystemManager`, `storeAs` and its family, `S3Client`, and `storage_path` or `public_path` in a file that also writes with a raw function of PHP. Each file that has one of them is in the list of the test with its reason (an export, the list of the recorder). A new file that is not in the list fails, with the words "Ask FilePlaces where this file goes".
6. A second test makes one file of each kind through the real actions, in a community with its own places, and finds each one at its place and nowhere else. A new case of `KnowiiFileKind` or `KnowiiStorageKind` without a line in it fails.

## 3. The places

### 3.1 The settings

Three places exist without a setting: `public` (images), `local` (course files) and `replays` (films), in the folders of today. An operator adds more:

```bash
# The names of more places: small letters and digits. Each one has its own settings
STORAGE_PLACES=archive,disk2

STORAGE_ARCHIVE_TYPE=s3
STORAGE_ARCHIVE_ENDPOINT=https://s3.example.com
STORAGE_ARCHIVE_REGION=eu-central
STORAGE_ARCHIVE_BUCKET=example-knowii-files
STORAGE_ARCHIVE_KEY=
STORAGE_ARCHIVE_SECRET=
STORAGE_ARCHIVE_PATH_STYLE=false # true when the service has no address for each bucket

# Another disk of the server. Its folder is storage/places/disk2, and it needs no more settings
STORAGE_DISK2_TYPE=local

# Where the files of a new community go. Empty: the places of today.
# The communities that exist stay where they are: storage:move moves them
STORAGE_COURSE_FILES=
STORAGE_FILMS=archive
```

1. These settings replace `UPLOADS_DISK`, `COURSE_MATERIALS_DISK`, the disk `s3` with `AWS_*`, `UPLOADS_PUBLIC_URL` and the planned `REPLAYS_DISK`. (`config/cache.php` and `config/queue.php` read `AWS_*` too, and keep them.)
2. **A wrong value closes its place, and never the site.** An unknown type, a missing bucket, a name that is taken, an address without `https`: the place is closed, as a service that does not answer (section 7), and `app:health` names the setting.
3. **A place opens after its check.** `storage:check archive` tries everything that the application needs from it (6.5). For a service of another company it also asks: "Is this company in your list of sub-processors, and did you tell your communities at least 14 days ago?" Both answers are stored with the place. Until then no file goes there: new communities get the places of today, `storage:move` refuses, and `app:health` says why.
4. The check runs before the restart, in a container of its own with the new settings. It starts nothing and changes no table: `docker compose -f compose.production.yaml run --rm --no-deps -T --entrypoint php app artisan storage:check archive --try`. Without `--try`, in the application that runs, it opens the place.
5. The policy of the pages (CSP) gets the origin of an open service by itself, for `media-src`. Without a service it stays as it is.
6. `disk` in a row holds the name of the place, as today. **The name of a place never changes, and its settings stay as long as something names it**: a row of a file, a line of `loose_files`, a community, an open move, or a setting for new communities. `storage:places` answers from all five, with the command that solves each one, and says when a place can go.

### 3.2 A place on another disk of the server

1. `compose.production.yaml` gives one more folder to each service that has the volume `storage`: `${KNOWII_PLACES_DIR:-places}:/app/storage/places`. Without the setting it is an empty volume that nothing uses. An operator with a second disk sets `KNOWII_PLACES_DIR=/srv/knowii-places` and mounts the disk at `/srv/knowii-places/disk2`, with user 1000 as its owner.
2. `storage:check` says when the folder is on the same disk as `storage`: "disk2 is not a disk of its own. Is it mounted?"
3. After a disk is mounted again, the containers are made again, because a running one keeps the folder that it saw at its start. The guide has the command.
4. The web server sends the films of these places too, as it does for `replays`: one more block in the Caddyfile and in the nginx guide reads `/_places/<place>/films/...` from `/app/storage/places`. PHP checks the right and sends no byte.

### 3.3 Images and private files never share a place

1. **An added place holds private files only** (courses, films), and `public` holds images only. No setting and no command can say anything else: `storage:move` has no word for images, and `public` is no target for a private kind.
2. An added place on this server is outside every folder that the web server sends. The check compares the real paths. Two places never have the same bucket or the same folder, and none is inside another one. (The three places of today are the one exception: `public` and `replays` are folders of `local`, with names that no course file can have.)
3. **No bucket is ever open to strangers.** A reader gets a signed address after a check of the right. `storage:check` asks the service for a file without a signature, and the place opens only when the service refuses.
4. Each write sends one fixed ACL, "the owner has full control". The word "public" of a writer reaches no service.
5. An image that asks for a right (#1289) belongs to a private place, never to `public`.

### 3.4 Each added place has a mark

`storage_places` holds, for each added place: a random mark, a number that goes up (7.4), when it answered last, its last problem, and the two answers of 3.1. The mark, the number and the address of the instance (`APP_URL`) are also in a small file at the place.

**Without the right mark, nobody writes to a place, nobody deletes there, and "the file is not there" is not believed.**

| What the file says                                         | What happens                                                                                                                                                                                                                                           |
| ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| The right mark                                             | Everything goes on                                                                                                                                                                                                                                     |
| Nothing, and the database has no mark either               | The first use: `storage:check` writes the mark and reads it back                                                                                                                                                                                       |
| Nothing, but the database has a mark                       | "This is not the place that holds your files: 1,204 files should be here." So a wrong bucket, or a disk that is not mounted, takes no new file and ends no delete                                                                                      |
| The mark of another place of this instance                 | Two names lead to one place. The second one stays closed: "archive and disk2 are the same place."                                                                                                                                                      |
| The address of another instance                            | It can be read, and nothing else: "This place belongs to https://example.org. When that instance is gone: `storage:check archive --take`." So a copy of an instance that somebody tries on another server changes nothing in the files of the real one |
| This instance, with a mark that the database does not know | The database is an older one. Section 7.4                                                                                                                                                                                                              |

1. On a disk of the server, the mark is read before each write, each delete and each list: one small file. At a service, `storage:settle` reads it at the start of the application and every 5 minutes, and the writers read that answer from the database.
2. The three places of today have no mark. They are folders of one volume, and an instance without settings stays as it is. The check looks for a new mark in these folders too: a place that leads back to them stays closed.
3. A trial copy that keeps the address of the real instance gets a key that can only read, or no settings for the place. The guide says it at "Restore".

## 4. How a reader gets a file

| Kind        | At a place on this server                                                                              | At a storage service                                                                                                                                                                                                         |
| ----------- | ------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Image       | As today, from `public`                                                                                | Section 10                                                                                                                                                                                                                   |
| Course file | As today: the application checks the right and sends the file. No address leads to it                  | The application checks the right and leads to a signed address of 5 minutes, always as an attachment, with the type and the name from our row. The name has a plain second one, as a film has today (`FilmResponse.php:128`) |
| Film        | As today: each part asks the right, and the web server sends it, from `replays` or from an added place | The application checks the right and leads to a signed address of 5 minutes                                                                                                                                                  |

**Why the service sends the bytes.** The application could fetch a file and pass it on. Then each film goes through the server twice, and each reader of a slow service holds a process of PHP. To sign needs no request. So a slow service makes its own files slow and nothing else. The price: the service sees the IP address of the reader (section 8).

The service must be open to the network of the members, with a valid certificate, not only to the server. So `storage:check` also shows a signed address: "Open this on your phone, without the network of the office. You must read the word Knowii."

### 4.1 A film that plays for an hour

Section 1.3 showed what a browser does: it follows the redirect once and then talks to the signed address.

1. The film plays on after 5 minutes, because the service looks at the time only when a request starts.
2. **The player renews the address by itself.** The first error, of any code, always asks for a new address: the player keeps the second, the speed and "playing", asks our address again and goes on from there. The person sees "The film is loading" for a moment. A second error within 10 seconds is a real one, with the words and the button of today. The same rule covers a film that changes its place while somebody watches it, in both directions.
3. The right is asked for each signed address, as ADR 0037 decided for a course file.
4. The answer with the redirect is never kept (`no-store`).
5. A download that breaks off after 5 minutes starts again from the page. The guide says it.

Refused: the web server of the instance fetches the film from the service and passes it on. No reader would talk to the service, but every film would pass the server twice, and each kind of web server needs its own rules for changing addresses. It can come later behind the same address, when an operator needs it.

### 4.2 The exports

The export of a community or of an account reads each file from the place of its row, so it is the same export. A film on a service is first copied to the work folder: `--with-films` then asks for the free space of these films two times (the copies and the file) before it starts. The refusal says how much is missing, and that the hosts can save each film alone.

## 5. No file is forgotten: `loose_files`

**A file is at a place only when a row names it there: the row of the file, or a line of `loose_files`.** The line is written and committed before the first byte, and it goes after the file is gone.

| Column                            | Meaning                                                                              |
| --------------------------------- | ------------------------------------------------------------------------------------ |
| `place`, `path`                   | Where. Unique together. A path that ends with `/` is a folder with all that is in it |
| `kind`, `community_id`            | Plain values without a foreign key: a line outlives its community                    |
| `state`, `until`                  | See below                                                                            |
| `bytes`, `checksum`               | Of a copy that is whole                                                              |
| `tries`, `next_try_at`, `problem` | After 1, 5 and 30 minutes, then each hour. The last problem in plain words           |

| State    | What is there                                              | What ends it                                                                                  |
| -------- | ---------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| `new`    | A file that somebody is adding. Its row is not written yet | The transaction of its row deletes the line. After an hour: `going`                           |
| `coming` | A copy, or a part of one, that nobody compared             | The comparison, or the next run                                                               |
| `ready`  | A whole copy, compared with the file                       | The switch                                                                                    |
| `kept`   | The old copy after the switch                              | `until`, or a delete                                                                          |
| `going`  | A file that has to go                                      | The place says "it is gone", two times with an hour in between, with the right mark each time |

**Who writes a file**

1. The writer commits the line `new`, writes the file, and then writes its row. The transaction of the row also deletes the line. When there is no line in the state `new` any more, the row is refused. So a file of a community or an account that goes at the same moment never stays.
2. After an error, a writer deletes no file. It sets its line from `new` to `going`. When the row was written after all, there is no such line, and the file stays.
3. On this server, the file and its folder are on the disk (`fsync`) before the row says so.

**Who deletes a file**

1. **A delete is finished, not only tried.** The transaction in which a row goes, or stops naming a file, writes the lines `going`: one for the place that the row names, and every line of this path at another place becomes `going` too.
2. One order for everybody: lock the row of the file, read its place, then the lines, each in the order of the id. So a delete always sees the last switch, and two processes never wait for each other.
3. After the commit, the files on this server go at once, and the ones at a service within 5 seconds for one item. What is left goes with `storage:settle`, each minute. A service that is down during a delete, or a server that stops after the commit, changes nothing about the end.
4. **Before a file goes, one question is asked again: does a row name this place and this path?** Then the line goes, the file stays, and the log says so.
5. The line stays for an hour after "it is gone", then the delete runs once more. That covers a write that a service ends late.
6. A folder goes only when its owner is gone for good: a community, an account, a web page, an article, a course file. Their names are never used again. **An article that lives** has its images deleted one by one: the transaction that stores a text, or takes one away, writes a line for each image that only the text before named.
7. A community that goes writes `course-materials/<community>/` and `films/<community>/` for **every** place of the settings and every place that a row or a line names, `uploads/<community>/` for the images, and one line for each article. Every line with its `community_id` becomes `going`, and its open move ends.
8. A web page that no community uses goes with its cover and its icon: `storage:settle` looks for such rows.

## 6. The move of a community

### 6.1 No pause

#1946 asks for a pause at the end of a move: for some minutes, nobody adds or deletes files. **This design needs none**, for two reasons that were not there when the ticket was written:

1. A course file and a film never change. A new one gets a new name (ADR 0098). So a copy is right for good.
2. Each file has its place in its own row. So each file can switch alone, at the moment when its copy is compared.

A move changes the place of the community first. From then on, every new file goes to the new place. Then the older files follow, one by one. A reader follows the row and gets the file at the old place or at the new one, always whole.

This gives more than a short pause: nothing to announce, no quiet hour to choose, no time limit that ends a move, and no moment in which 10,000 rows change together. The measure of the ticket ("the pause does not grow with the files that were copied before") becomes: an upload during a move takes as long as without one. Question 1 asks for the yes.

### 6.2 One file, step by step

Two commands run each minute, each with an advisory lock of PostgreSQL, so a second one ends at once and a lock never outlives its process:

- `storage:settle` is short. It ends the lines (section 5) and reads the marks. A move never holds up a delete.
- `storage:work` copies, in the background, so that no other task of the schedule waits for it. It takes a finished film first (section 9), then one file of an open move. After 10 minutes it starts no **new** file. A file that runs goes to its end, also when that takes an hour.

For a move, it takes the rows whose place is not the place of the community:

| Step | What it does                                                                                                                                                                                                                                                                           | A stop by force here                                                                                                                                                                     |
| ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1    | Ask the size of the file at the old place: it must be the size in the row. On this server: is there room for it and 15 GB more? Then one transaction: lock the row, and write the line `coming` for the new place. A line `going` with this place and path: the file waits             | Nothing is there yet. The next run starts the file again                                                                                                                                 |
| 2    | Copy the file as a stream, to a service in parts of 16 MB. Count the bytes and the checksum (SHA-256) on the way. The count must be the size of step 1. Then the line gets the checksum. Every 5 seconds: is the line still `coming`, is the lock still ours, is no live session open? | A part of a file, which no row names. The next run starts this file again                                                                                                                |
| 3    | Read the copy back from the new place, and compare the size and the checksum. Then the line is `ready`                                                                                                                                                                                 | The next run compares, and copies nothing                                                                                                                                                |
| 4    | **The switch, one transaction:** lock the row, then the line. The row still names the old place and this path, the line is still `ready`, the lock is still ours: the row gets the new place, and the line becomes the old place, `kept`, for 7 days                                   | All of it or nothing. Before: the next run starts here and copies nothing. After: the file is at the new place. After an error at the commit, the row is read again before anything else |
| 5    | When the 7 days are over: the checks of 6.3, then the line is `going`                                                                                                                                                                                                                  | The next run goes on with the delete. To delete what is not there is no error                                                                                                            |

1. **A copy on this server has another name until it is whole** (`.coming-<random>`, beside its target). After the comparison it is written to the disk (`fsync`), gets its real name, and its folder is written too. So a reader always gets a whole file, and a server without power keeps what the row says.
2. The switch changes no `updated_at`, sends no event and changes no address.
3. **Each run starts with the lines that have no work any more.** A line `coming` or `ready` becomes `going` when its row is gone, or when its community does not go to that place now.
4. **A file that a person adds during a move** can still get the old place, when its writer asked just before the change. Its row then names the old place, and the next run finds it. A move is not over before 24 hours after the change of the place.
5. **A file that a person deletes during a move, or in the 7 days,** goes at both places (section 5). When it is being copied, the copy stops within 5 seconds.
6. `storage:work` ends well when the container stops: it ends the upload in parts and gives its lock back. The service `scheduler` gets a `stop_grace_period` of 60 seconds.

### 6.3 What must be true before an old copy goes

1. The row of the file, read under its lock, names another place.
2. The file is at that place now, with its size.
3. Both places have their right mark, and they are two places (3.4).
4. The line is `kept` and its date is over.

When one of them is not true, nothing is deleted, and the operator reads which file it is. When the row of the file is gone, the old copy goes without them.

### 6.4 The states of a move

`storage_moves` has one row for each community and kind, with the old place, the new place, the speed, the number of days, who asked and when. One that is not over for each community and kind (unique index).

| State     | Meaning                                                                                                                                            | The next state                                                                                |
| --------- | -------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| `waiting` | It is behind another one, a live session is open on the instance, a place is silent, or a disk is full. `--status` says which, and since when      | `moving`, by itself. The place of the community changes now, after a test file at both places |
| `moving`  | Files are copied                                                                                                                                   | `moved` when no file is left, or only files with a problem                                    |
| `stopped` | `--stop`: new files go to the new place, the other ones stay where they are. The dates of the old copies stand still                               | `moving` with `--go-on`, or the way back                                                      |
| `moved`   | The files are at the new place. The old copies go one by one, each 7 days after its own switch                                                     | `over`                                                                                        |
| `over`    | The old place holds nothing of this community and kind: no row, no line, and the last switch and the change of the place are at least 24 hours old | -                                                                                             |

1. **The way back** (`--back`) is the same move in the other direction. The place of the community becomes the old one at once. A file with a `kept` copy needs no second transfer: its copy is compared by size and switches. Files that came after the move, or whose old copy is gone, are copied. Lines `coming` and `ready` at the new place become `going`. It works in `moving`, `stopped` and `moved`. When the move is over, it is a new move: `storage:move <community> --to=server`.
2. **A live session on the instance** has the network and the processors first. No file starts while one is open. A copy that runs ends, starts again later, and loses no try. A session that is open for more than 12 hours is a line of `app:health`. For an instance that has sessions most of the day, `--during-sessions` lets a move go on, with a speed that the operator chooses.
3. **A place that is silent.** After 3 failures of the connection in a row, everything that needs this place waits for a minute, and no file loses a try.
4. **A disk that gets full.** The room is asked before each file, not only before the move. After an error of the disk, the part goes at once and the move waits.
5. **A file with a problem** (it is not at its old place, its size is another one, or the copy differs two times) stays where its row says, and holds back only itself. `--status` names it. The operator deletes the item, or brings the file from the backup and says `--go-on`.
6. **Uploads in parts without an end** at a service are ended once a day when they are older than 24 hours and no line names their path.
7. During the 7 days, a community cannot go to a third place. The command says: "Go back first (`--back`), or let the old copies go (`--free-now`)."

### 6.5 The commands

| Command                                                            | What it does                                                                                                                                                                                                                                                                                                                                                                  |
| ------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `storage:places`                                                   | Each place: how many files and bytes the rows name there, the old copies and their dates, the free space when somebody knows it, if it answers, and what still names it. It says which communities send their new files where, and when that is not what the settings say for new ones                                                                                        |
| `storage:places --forget <place>`                                  | For a service that is gone for good: shows the files that are lost and the lines, asks for the name of the place, writes both to the log, and ends the lines                                                                                                                                                                                                                  |
| `storage:check <place>`                                            | Writes, reads, signs, lists and deletes a small file and one of 32 MB. Reads a part of a file, starts an upload in parts, lists it and ends it. Tries the signed address and the same one without a signature. Compares the clocks. It says in plain words what is wrong, which right the key does not have, and the speed. `--try`: without opening the place. `--take`: 3.4 |
| `storage:move <community> --to=<place>`                            | Moves the course files and the films. `<community>` is the slug, as in `communities:export`. `--to=server`: the places of today. `--kind=films` moves one kind, `--dry-run` changes nothing                                                                                                                                                                                   |
| `storage:move --all --to=<place>`                                  | One row for each community, one after the other. A community with a problem does not stop the next one. It also says when the setting for new communities is still another place                                                                                                                                                                                              |
| `storage:move <community> --status`, `--stop`, `--go-on`, `--back` | As in 6.4. Each one says in one sentence what happens next. Without a community, `--status` shows every open move                                                                                                                                                                                                                                                             |
| `storage:move <community> --mbits=100`, `--keep-days=14`           | Another speed, or more days for the old copies, also while the move runs                                                                                                                                                                                                                                                                                                      |
| `storage:move <community> --free-now`                              | Lets the old copies go before their date, after the checks of 6.3 and a question. A file that switched less than 10 minutes ago waits                                                                                                                                                                                                                                         |
| `storage:find`                                                     | Section 7.4                                                                                                                                                                                                                                                                                                                                                                   |

What an operator reads before the yes:

> The community "Acorn Garden" has 610 files for "archive": 212 course files (1.1 GB) and 398 films (198.9 GB). Its 4,120 images (0.9 GB) stay on this server.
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
2. With `--no-interaction`, the questions need `--yes`. The exit code is 0 when the move is `moved` or `over`, and 1 when a file has a problem.
3. The speed without `--mbits` is half of what the last check measured. `STORAGE_KEEP_DAYS` is 7, from 1 to 30.
4. For a server that is almost full, the guide gives an order: move one community, open two of its films, `--free-now`, then the next one.
5. One action, `MovesStorage`, does the work of the command, so that a page of the administration can use it later.

## 7. When something does not work

### 7.1 What a person sees

| What happens                                                             | What a member sees                                                                                                                                    |
| ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| The service is slow                                                      | Its files and films come later. Every page, text, chat and event is as fast as before                                                                 |
| The place is down, closed or not mounted, and somebody uploads           | "We cannot store files at the moment. Your text is safe. Try again in a few minutes." (503, reason `storage_unavailable`). The text stays in the form |
| The place is down, and somebody opens                                    | A course file: "We cannot open this file at the moment. Try again in a few minutes." A film: the words of the player, with "Try again"                |
| The place is down, and somebody deletes                                  | The item is gone at once. The file follows (section 5)                                                                                                |
| The service is full, or the limit of the plan at the provider is reached | As "down" for an upload                                                                                                                               |

1. A new file never goes to another place in silence. It goes to the place of its community, or it is refused.
2. **Every request to a service has an end.** 3 seconds for the connection, 30 seconds for a small file, 2 minutes for one part of a large one, one second try. After a failed connection, the next 30 seconds answer at once without a new try, for the place and for every process.
3. Before a download of a course file, the application asks the service if the file is there, for 3 seconds at most. A film costs no question.

### 7.2 What an operator reads

1. **An email to `MAIL_ALERT_TO`**, each one once: a place is silent for 15 minutes, refuses the key, or lost its mark. It answers again. A move needs a person. A move is over. `storage:move` says before the yes where these emails go, or that the setting is empty.
2. `app:health` gets the line `storage`, on an instance with a place of the settings or with something to say: a wrong setting, a place that waits for its check, a place that does not answer, a refused key, a full disk, a file of a move with a problem, a move that waits for a live session for 12 hours, a delete that is older than a day, a database that is older than the files, a place that something names and the settings do not have. It is a `WARN` and never a part of `/up`, as `rooms` and `media`.
3. **A changed key.** The service refuses it, and `storage:check` says 'The service does not accept the key of "archive".' Signed addresses of the old key end with it. So: make the new key, start the application with it, wait 10 minutes, then delete the old key.
4. **The clock.** A signed address needs the right time. `storage:check` compares the clock of the server with the one of the service.
5. **The free space** has three questions now. The limit of the plan counts the rows, so it is the same at every place, and a file that is being moved counts once. The server: a new film asks for 15 GB on the disk of `media-work`, where it is made, and on the disk of its place when that one is on this server. A service: nobody knows, so `storage:places` shows what the rows name there.

### 7.3 The comparison each night

`storage:compare` compares each place with the rows and with `loose_files`: a file with a line is no "file without a row". 100,000 files on a service are 100 requests a night. A place that does not answer, or has no right mark, is "not compared", never "all files are missing", and the exit code is 1.

### 7.4 A restored database

After the restore of an older database, a row can name a place that its file has left since, and a line can ask for work that was done long ago.

1. **The database can say that it is an older one.** Each run that switches a row or lets an old copy go first adds 1 to the number of the places that it uses, commits, writes the number into the mark file, and only then works. When the file has a higher number than the database, the database is older. (A stop between the two writes leaves a newer database, which is no alarm.) The start of the application asks this before it answers anybody, and each run asks it again. A place that is silent at the start is asked until it answers: before that, `storage:settle` ends no line.
2. **With an older database, no file is copied, switched or deleted** until `storage:find` ran. Uploads and reading go on, and a delete writes its lines. `app:health` and an email say it.
3. `storage:find` shows what it will do, asks, and then:
   - keeps the lines whose path no row names, and drops every other one;
   - looks at every place for each file: a path is the same at every place. It writes the right place into each row, and a line `kept` with a new date for each second copy;
   - says when communities had their files at another place than their row says: "11 communities had their films at archive. Send the new ones there too?";
   - writes the list of the files that no place has. The program of the backup can read that list and bring them back, also the files of a community that was deleted by mistake.
4. **The restore, as numbered commands in `SELF_HOSTING.md`:** start the database alone, load the dump, unpack the archive, run the migrations and `storage:find` in a container of their own (`run --rm --no-deps --entrypoint php`), bring back the files of the list, `replays:apply-removals` (rooms design, 7.6), and only then `up -d`.
5. An instance without an added place has one place for each kind, so it needs none of this.

## 8. Personal data

1. **The end of a community** deletes its files at every place, with their old copies. **The end of an account** deletes its picture in the same way, and the files of the content that goes with it. A test does both in the middle of a move, with the new place silent, then lets it answer, and lists both places: nothing is left.
2. `loose_files` holds identifiers, sizes and times. A line goes with its file.
3. **The backups.** The archive of the volume `storage` does not hold the files of a service, or of another disk. So the guide has one worked example, tried in slice P3:
   - each night, first the dump of the database, then a copy of the bucket to a place outside this account. A file never changes, so each file that the dump names is in the copy;
   - the copy keeps a deleted file for as many days as the other backups (`RETENTION_BACKUPS_*`), and no longer;
   - the versions of a service help against a mistake. They are in the same account, so they are not the backup. Where they are on, a rule of the bucket ends them after the same number of days.

   The parts of recordings are never in a backup, as today.

4. **A service of another company sees** the files, and the IP address of the person who opens one, with the time. It gets no name and no account. The path holds identifiers. Each request to it is with TLS.
5. The assessment of the recordings is made again before the first film goes to a service (rooms design, 12.4).

**The words that change** (proposed; each slice changes the hosted text and the template together). A new block `{{#feature storage_service}}` shows them when a place is a service.

| Text                          | Proposed words                                                                                                                                                                                                                   | Slice |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----- |
| Privacy policy, a new line    | "Some files are at a storage service, which is in the list of our sub-processors. When you open such a file, your browser loads it from there with an address that ends after 5 minutes. The service then sees your IP address." | P3    |
| Privacy policy, videos        | "A replay can also come from our own storage. Only the people who can open the event get the film, from our server or from our storage service. Your browser contacts no other video site."                                      | P4    |
| Privacy policy, 9 (backups)   | After the sentence of today: "The files at a storage service have backups of their own, for the same time."                                                                                                                      | P3    |
| Data processing, the deletion | "When the Controller deletes its community, the Processor deletes its data at once, including the uploaded files. When a storage service does not answer at that moment, its files are deleted as soon as it answers."           | P2    |
| Sub-processors                | The entry of the company gets the purpose "Storage of the files of courses and of the films of replays". A company that is new comes with 14 days of notice (data processing, 5), before the first file goes there               | P3    |

The hosted instance changes its texts only when it uses a service.

**The plan by days for a new company**, at the start of the guide: day 0, the notice and the list of sub-processors. Days 1 to 13: the bucket, the key with its rights, the check, the backup, and a trial with a community of your own. Day 14: the smallest community, then the others. **The end of the contract:** the settings for new communities back, `--all --to=server`, 7 days or `--free-now`, `storage:places` says "can go", then the settings, the bucket with its versions and its backup, and the contract.

## 9. The films (#1944)

1. **The film maker keeps no way to the internet.** The container `films` stays on the network `media`, which has no way out, and writes only to the volume `media-work`. It knows no place and no key.
2. A finished film is checked in `media-work`, as the rooms design says (7.5). Then **the application** brings it to its place: `storage:work` takes it before the files of a move, with the lines and the comparison of 6.2. There is no stop on the disk `replays` in between.
3. The last transaction locks the event and the replay, and asks: does this replay still wait for **this** film? The line holds the identifier of the attempt. Then the replay gets its film, the line goes, and a film of before gets its line `going`. When the answer is no (the replay was deleted, or a person was taken out and the film is made again), the line is `going` and the work file goes too.
4. The work file stays in `media-work` for one day after the film is at its place. `rooms:settle` leaves it alone for that day.
5. When the place is silent, the film stays in `media-work` with its parts, and the host reads "The replay is being made" and then the words for a server that has a problem (7.5). It goes on by itself.
6. The upload of a film (V3a) ends in the same way: its pieces are joined and checked in `media-work`, and the same action brings the film to its place.
7. `MediaDisk::assertRoom` asks for the disk of `media-work` always, and for the disk of the place when that one is on this server.
8. "A command that moves the films that exist" is `storage:move --kind=films`.
9. The parts of a recording stay on the server.

## 10. Images at another place (slice P7, later)

Images stay on the server in the first version. When an operator needs more, this slice adds to the design above:

1. **A third column, `images_place`**, a setting `STORAGE_IMAGES` for new communities, and `STORAGE_<NAME>_HOLDS=images` for a place. Such a place holds images only. Section 3.3 stays true: a place has one of the two groups, and never both.
2. **The address at a service.** `/files/...` leads to an address that is signed at the start of the day (UTC) and ends 2 days later, so it is the same all day (1.3). The browser keeps the redirect for 12 hours. A first view costs one small answer of the application, as each image outside `public` does today (240 to 330 ms for 50 images, ADR 0098). `img-src` gets the origin of the service, the old key stays for 2 days after a change, and an old copy stays for one day at least, also with `--free-now`.
3. **The unit is what one row holds, and it can change**: an image gets smaller sizes later, and an article gets another set of images. So the line holds the list of what was copied, with the sizes. The switch, the way back and 6.3 read the unit again under the lock of the row and compare the lists. Another list: the line is `coming` again.
4. **An article keeps its place.** A new capture writes where the row says, the text and the place are written in one transaction, and the move brings the whole article later, under the lock of a capture (`AdvisoryLocks::ARTICLE_CAPTURE`). It holds that lock for 30 seconds at most, so a capture never fails because of a move.
5. **The pictures** (accounts, covers and icons of web pages) belong to the instance: `storage:move --pictures`. The unit is one pair of columns, and the switch compares the place and the path.
6. No size is in the row of a picture. Its name is random and never used twice, so "it is there and not empty" is enough.
7. The legal words of section 8 get the 2 days of an image.

## 11. Cost and time

Estimates, to be replaced by the measures of slice P5.

| 200 GB, most of it films | The copy | The comparison | Together    |
| ------------------------ | -------- | -------------- | ----------- |
| 100 Mbit/s               | 4.4 h    | 4.4 h          | About 9 h   |
| 500 Mbit/s               | 53 min   | 53 min         | About 1.8 h |
| 1 Gbit/s                 | 27 min   | 27 min         | About 1 h   |

1. The comparison reads every byte back. It is the one proof that holds for each service: the mark of a file in parts is no checksum of the file (1.3), and not every service keeps the same checksums. It costs one full download, which some companies bill.
2. 200 GB in parts of 16 MB are about 13,000 write requests.
3. The old place and the new place hold a file twice for 7 days.
4. **What a service costs each month**, for the guide and as numbers in the text before the yes, so that an operator can multiply them with a price list: the space, the same space again for its backup, and the outgoing traffic. 100 members who watch a film of 0.5 GB are 50 GB. The way back is one more full download. Some services bill a deleted file for some weeks more.
5. The image of the application grows by the library for S3. The script of the vendor keeps the part for S3 only.
6. Each new file costs two small writes in the database more, for its line.

## 12. The rules that hold, and their tests

| #   | The rule                                                   | The test                                                                                                                                                                                     |
| --- | ---------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | One function says where a new file goes                    | `FilesGoThroughOneDoorTest`, and one file of each kind in a community with its own places                                                                                                    |
| 2   | Images and private files never share a place               | Each kind asks for each place, by the settings and by the command. A folder below `public/` stays closed                                                                                     |
| 3   | A file at a service opens with a signed address only       | On a real server: without a signature 403, after its end 403, another path with the same signature 403. Each kind, also a file written as "public"                                           |
| 4   | An instance without the settings works as before           | The whole suite runs without them. The headers, the health check and the answers are the same                                                                                                |
| 5   | A wrong setting closes its place, and nothing else         | Each wrong value: the site starts, the members read and write, and the place takes no file                                                                                                   |
| 6   | A file is where a row says                                 | After each test below: every file of both places has its row or its line, and every row has its file                                                                                         |
| 7   | A stop by force loses nothing, and the next run ends well  | `kill -9` before and after each step of 6.2, and in the middle of 2, in both directions. A second run copies no file that was whole. The same for each writer, between its file and its row  |
| 8   | Two processes at once do no harm                           | Two connections with a stop at each step: a switch and a delete of a space, two deletes, a way back and a delete that ends late, two runs, and one that lost its connection and still writes |
| 9   | An error at a commit deletes nothing that a row names      | The commit is done and the connection breaks before the answer: for each writer, for the switch and for a finished film                                                                      |
| 10  | People work during a move                                  | While 10,000 files move: uploads, deletes, a space that goes. No answer is slower than without a move by more than 100 ms, on a machine of 4 processors with a film that plays               |
| 11  | A deleted file is gone everywhere                          | A delete in each state of section 5, with the place silent, then not. The disk not mounted, then mounted again. A film whose replay was deleted, or made again, while it came                |
| 12  | An old copy goes only when the new one is there            | The four points of 6.3, one broken at a time. Two names for one bucket. A source that ends early                                                                                             |
| 13  | A place without its mark takes nothing and forgets nothing | An upload and a delete with an empty folder. Another bucket. A copy of the instance with another address                                                                                     |
| 14  | An older database deletes nothing                          | A dump from before a switch, with its lines, then from before a way back. The start, the runs, `storage:find`                                                                                |
| 15  | A large file arrives                                       | A file that needs longer than one run. A live session that opens in the middle                                                                                                               |
| 16  | A slow service makes no page slow                          | A server that answers after 20 seconds: the time of a page with 20 course files, and the number of processes that wait                                                                       |
| 17  | The film maker has no way out                              | The networks of the Compose file, and a request from the container that must fail                                                                                                            |
| 18  | A film plays for an hour                                   | The player with an address that ends after 5 seconds: it plays, jumps and goes on, in Chrome, Firefox and Safari. The film changes its place while it plays, in both directions              |

**The server in CI.** [Versity S3 Gateway](https://github.com/versity/versitygw), license Apache 2.0, image of 85 MB, pinned by its digest. It checks signatures and their end, and it did everything in the trial. A job of its own, "Storage service", starts it with `docker run` and runs the group `storage-service`; there a skipped test is a failure. Without the server, on the computer of a developer, the group is skipped. Not chosen: RustFS (Apache 2.0, passed the same trial, 811 MB; the documentation of Laravel names it), MinIO (AGPL 3.0, its repository is archived), S3Mock (Apache 2.0; it does not prove a signature).

## 13. The slices

One pull request each. **S** is a part of a day for one builder, **M** a full day.

| Slice   | Size | What a person or an operator has after it                                                                                                                                                                                                                                                                                                                                                      | Needs | Issue |
| ------- | ---- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----- | ----- |
| **P1**  | M    | **Each community has its places, on this server.** `KnowiiFileKind`, `FilePlaces::forNew`, the two columns, the settings for the type `local`, `KNOWII_PLACES_DIR`, the mark, `storage:places` and `storage:check`, the films of an added place through the web server, the test of the one door, `/storage/` as a redirect. An operator can put the films of new communities on a second disk | -     | #1943 |
| **P2a** | M    | **A delete is finished.** `loose_files`, `storage:settle` with `going`, every deleter of 1.1 in the order of section 5, the comparison, the health check, the words of the data processing                                                                                                                                                                                                     | P1    | #1943 |
| **P2b** | M    | **A new file is known before it is there.** The state `new`, every writer of 1.1, `fsync`, the tests with `kill -9` for each writer                                                                                                                                                                                                                                                            | P2a   | #1943 |
| **P3**  | M    | **A storage service for the files of courses.** The package, the type `s3`, the signed addresses, the policy of the pages, the time limits, the words of 7.1, the whole check, the emails, the job in CI, `SELF_HOSTING.md` with the plan by days, the rights of the key, the backup and the restore, the legal words. It closes #1943                                                         | P2b   | #1943 |
| **P4**  | M    | **Films on a service.** The copy with its comparison (`FileMover`, steps 1 to 3), `storage:work`, the action that brings a film to its place, the signed address, the player that renews it, `assertRoom`, the export with films. It closes #1944                                                                                                                                              | P3    | #1944 |
| **P5**  | M    | **The move and the way back.** `storage_moves`, steps 4 and 5, `--dry-run`, `--status`, `--stop`, `--go-on`, `--back`, `--mbits`, the old copies, the tests with `kill -9`, the measures with 10,000 files and with 20 GB                                                                                                                                                                      | P4    | #1946 |
| **P6**  | M    | **The whole instance, and the restore.** `--all`, `--free-now`, `--keep-days`, `--forget`, the number of 7.4, `storage:find` with the steps of the restore, the end of a contract in the guide. It closes #1946                                                                                                                                                                                | P5    | #1946 |
| **P7**  | M    | **Images at another place** (section 10). Only when somebody needs it                                                                                                                                                                                                                                                                                                                          | P6    | New   |

1. The order is one line, because each slice uses the one before. Two builders can share P3: the service, and the guide with the legal words.
2. **Where to cut.** P1 without the type `local`: then `KNOWII_PLACES_DIR`, the mark, the two commands and the web server are a slice P1b. P2a without the covers of web pages and the articles. In P5, `--mbits` and `--stop` can wait for P6. The tests with `kill -9` cannot, in no slice.
3. P5 is on `main` before P6, but the guide names `storage:move` only with P6: until then, a restored backup has no `storage:find`.
4. K2a and V3a call the action of P4. When K2a comes first, it writes to `replays` through `FilePlaces`, and P4 changes that one place.
5. What P2a and P2b bring into the order of section 5, from the tables of 1.1: `DeleteCourseMaterial`, `DeleteCommunityResource`, `UpdateCommunityResource`, `PruneUnusedUploads` (one transaction for each image, which asks again if something uses it), `ContentFiles` with the web pages, `Community::purge`, `DeleteUser`, and the writers `UploadImage`, `UploadSizes`, `BuildUploadSizes`, `CreateCourseMaterial`, `UpdateAvatar`, `ResourceImages`, `ArticleImages`.
6. The first slice changes the state of this design and its row in the list.

**The tickets that change**

| Ticket       | Change                                                                                                                                                                                                                                                                                                                              |
| ------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| #1943        | Slices P1 to P3. No count of old addresses: one redirect. "A public disk" goes: images stay on the server, and "Done when" 1 and 3 are about a course file. The settings of 3.1                                                                                                                                                     |
| #1944        | `STORAGE_FILMS` in place of `REPLAYS_DISK`. The film goes from `media-work` straight to its place. The player asks for a new address after an error. Size M, not S                                                                                                                                                                  |
| #1946        | No pause: "How it goes" 3 and 4, the rules 3, 4 and 7, `--pause-at`, the longest pause, the messages, and "Done when" 3 change as in 6.1. "Each kind of file" is course files and films. New: `--go-on`, `--free-now`, `--mbits`, `--keep-days`, `storage:find`, `storage:places --forget`. `storage:locations` is `storage:places` |
| A new ticket | Images at another place: section 10                                                                                                                                                                                                                                                                                                 |
| #1289        | An image that asks for a right belongs to a private place (3.3). That ticket adds its kind to `KnowiiFileKind`                                                                                                                                                                                                                      |
| Rooms design | 7.5, 7.6 point 1, 7.7 points 5 and 6, and the setting `REPLAYS_DISK` of section 10, with P4                                                                                                                                                                                                                                         |

## 14. Not in this version, and the questions

| What                                                        | Why, and where it attaches                                                     |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------ |
| Images on a service                                         | Section 10                                                                     |
| A page of the administration for the places and the moves   | The commands are enough for one operator. It calls `MovesStorage`              |
| An upload from the browser straight to the service          | The server checks each file. For films, with V3a, when the server is the limit |
| Files of one kind of one community at two places on purpose | Nobody asked for it                                                            |
| The parts of recordings on a service                        | They live for days and are read by the film maker, which has no way out        |

**Questions**, each with the answer that this design has now:

1. **No pause in a move** (6.1), so #1946 changes? _Yes. Files never change and each row has its place, so a pause protects nothing._
2. **The reader loads a file from the service itself**, with a signed address for 5 minutes, and the service sees the IP address? _Yes, with the words of section 8. The other way sends every film through the server twice._
3. **Images stay on the server in the first version**, for every instance, and #1943 closes without them? _Yes. They are small, every page loads them, and they are the hardest part of a move. Section 10 is ready when somebody needs it._
4. **The comparison reads every byte back** (section 11), which costs a full download? _Yes. A move is rare, and it deletes the old files at its end._
5. **7 days** for each old copy, from its own switch? _Yes, a setting from 1 to 30. A full server gets its space back file by file._
6. **Which company stores the files of the hosted instance, and who pays for how much space?** _For the owner. The company that hosts the servers already: no new sub-processor and no transfer outside the European Union. The first films go there before the instance sells storage in the size of its plans._
7. **What backs up the bucket of the hosted instance?** _For the owner. A nightly copy with the backup program of today, to the storage of the backups of today, with the same number of days. It costs about the size of the files once more._
8. **The assessment of the recordings** is made again before the first film leaves the server? _For the owner. Yes, with P4, as the rooms design says._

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
