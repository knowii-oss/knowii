# The film maker

The film maker makes one MP4 of a recorded session, from the files of [the recorder](recorder.md) ([ADR 0094](../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md), the [design](../design/rooms/design.md), section 7.5). It is a program of ours in Go with FFmpeg, in `media/`, and it is the second program of the image `knowii-media`: its service has the entrypoint `/films` ([#1939](https://github.com/knowii-oss/knowii/issues/1939)).

**An instance has it only with recordings**: `FILMS_URL` and `FILMS_SECRET` stay empty until then, together with the settings of the recorder.

This page is the contract between the film maker and the application. `media/internal/film/testdata/contract.json` holds the same contract as examples: a good order, the orders that are refused, the answers, and the refusals `busy`, `space` and `unknown`. The tests of both sides read this file.

## Who decides what

1. **The application decides who is in the film.** Its order names each file that may be opened, and until when. The film maker opens no other file and looks into no folder of the recorder, so a file that is not in the order is not in the film.
2. **The film maker decides who is seen when**, inside the order. It listens to the sounds by itself: the lines `speaking` of the list are not used.
3. It has no rights of its own and never calls the application. It makes one film at a time.

## The calls

HTTP and JSON on port 8091, inside the network `media` only. Every call needs `Authorization: Bearer <FILMS_SECRET>`, but `GET /health/live`. This secret is for the film maker alone: the recorder has another one, and the container of the film maker does not hold it. `{name}` is the name of the film and of its folder in the volume `media-films`: 10 to 40 small letters and digits.

| Call                              | Answers                                                                                                                                                                                     |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PUT /films/{name}` with an order | 201: it begins. 200: this order is being made, or its film is done already. 409 `busy`, with the name of the other film in `film`. 422 `field`, `version` or `file`. 507 `space`            |
| `GET /films/{name}`               | 200: the state. 404 `unknown`: it never had an order for it, the film was stopped, or the film maker began again while it made it                                                           |
| `DELETE /films/{name}`            | 204: nothing works on this film any more, and nothing writes in its folder. The pieces stay for the next order                                                                              |
| `GET /health`                     | 200: `version`, `order_version`, `free_bytes`, `busy` (the name of the film that is made, or empty), `disk_mark` of the volume `media-films`, `recordings_mark` of `media-work`. 500 `disk` |
| `GET /health/live`                | 200, without a content. For Docker                                                                                                                                                          |

1. A refusal is `{"error": "<word>"}`. Every call can also answer 401 `secret`, 400 `json` and 413 `size` (above 4 MB for an order).
2. `file`: a file of the order is not on the disk, or is a link. `space`: less than `min_free_bytes` is free. The folder of this film is emptied then, because its own pieces can hold the space.
3. Another order for the film that is being made ends the work on the first one, and begins.
4. A film that is done is known after a new start too. The same order then gives it at once.

The state:

| Field        | What it is                                                                                                                                                        |
| ------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `state`      | `making`, `done` or `failed`                                                                                                                                      |
| `order`      | The sum of the order that this is about. The application keeps the one of the answer to its order, and takes no answer with another one for this film             |
| `code`       | Only with `failed`: `disk` (too little space), `empty` (nothing that can be read, or less than 3 seconds) or `broken`: something failed, and another try can help |
| `done_ms`    | How much of the pictures is made. The sound and the joining come after it, about 6 % of the work                                                                  |
| `length_ms`  | How long the film is. 0 while the film maker still listens                                                                                                        |
| `bytes`      | The size of the film. This field and the next ones: only with `done`                                                                                              |
| `has_sound`  | Whether a sound of somebody is in it. The film has a track of sound in any case                                                                                   |
| `missing_ms` | The time in which something of the order is not in the film, because a file cannot be read. The gaps of the recorder do not count here                            |
| `recordings` | For each recording, its `folder` and `from_ms`: where it begins in the film                                                                                       |

`done` means that the film was counted: it has each of its pictures, 15 in a second, in H.264, and a sound in AAC of the same length. The film is `film.mp4` in the folder of its name, beside `film.json`, which holds the sum of the order and the numbers of the state. The application copies the film to its place, and deletes the folder.

## The order, version 1

| Field             | What it is                                                                                                                                                                                                                           |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `version`         | 1. A new field, or another meaning of a field, is a new version                                                                                                                                                                      |
| `min_free_bytes`  | So much must be free before each piece                                                                                                                                                                                               |
| `width`, `height` | 1600 and 900. Other sizes of 16:9 from 640 to 1920 work too                                                                                                                                                                          |
| `people`          | `key` (as in the list), `name` (the one of today) and `letters` (of the avatar). Nobody is here who has no file                                                                                                                      |
| `recordings`      | In the order of the film: `folder`, `end_ms` and `files`                                                                                                                                                                             |
| `files`           | `file`, `person`, `kind`, `codec`, `width` and `height` for a picture, `from_ms`, `to_ms`, and `off`: pairs of times in which a camera or a shared screen was off. For a sound `off` changes nothing: the film has what the file has |

All times are the milliseconds of the list. The application makes the order by these rules:

1. A recording is over, and its files are checked. A file has a proof of the yes of its person, asked again now.
2. `end_ms` is the end of the list, or an earlier moment when a no could not be confirmed. A track that a no ended goes until the moment when the no came in, and not until the recorder had it: the check of the files writes this end into the list.
3. **The last 0.5 seconds of each track are left out**, also at the end of the recording. A track is all files `t<n>-*.mkv` with one number: a new size of the picture begins a new file, and only the last files of a track lose this time. A file that has nothing left is not in the order.
4. A file between two sizes can be empty (`from_ms` is `to_ms`), when somebody changes what they share. It can be in the order: the film maker passes over it.
5. The limits of an order: 500 people, 20 recordings, 5,000 files and 20,000 times in all `off` together. A recording has 24 hours at most, a name 1,000 bytes, the letters 32 bytes, and a side of a picture 8,192 points. More is refused with `field`.

## How a film is made

1. **It looks at each file.** One that cannot be read is left out, and one that was cut ends there. A shared screen that was cut keeps its last picture (point 3).
2. **It listens.** It measures each sound in steps of 100 ms and compares a person with their own loud and quiet moments. A turn counts from 1.5 seconds on, and begins 0.3 seconds before its first word. Each person gets one gain, so that all are about as loud: −18 LUFS, by +15 dB at most.
3. **It decides who is seen** (`layout.go`, a function without a file or a clock): who spoke in the last minute, four at most. A shared screen is shown whole, and the people stand beside it. A picture stays four seconds at least, and only a person who goes or switches the camera off changes it at once. A camera that is off is a card with the letters. So is one that sends no picture for more than 2 seconds: the line of the person has no room for it, or their phone is in the background. The card stays four seconds too, so nothing flickers. Pictures that come back for less than four seconds after that count as none when the camera sends pictures for less than half of the time around them, from 10 seconds before to 10 seconds after. When it sends more, they have their four seconds: the last picture stays for the rest of them, and until the next one when that comes within four seconds. So a camera that works most of the time is seen about as long as it works. A shared screen keeps its last picture until the next one comes, or until it is off or over, because people read a slide and a card says nothing. So a time without a shared screen between two of its files is in the `off` of the first one too.
4. **A time of more than 5 seconds without anybody takes 2 seconds.** Between two recordings is one second of the ground color, without a sound, however many parts a session has. `recordings` in the state says where each one begins.
5. **It makes the pieces**: one layout in each, and 60 seconds at most. The name of a piece is the sum of all that it is made from. After a stop, the same pieces are not made again.
6. **It makes the sound** of the whole film, and joins the pieces.
7. **It counts the pictures** of each piece and of the film, because FFmpeg can leave a piece out and end without an error.

When a piece cannot be made two times, the film maker tries each file of it alone. When each one is good, it tries the whole piece once more. After that, a card stands in place of the file that cannot be shown. A piece with several people in which nobody can be shown is `broken`: that is the machine, and no damaged file. A file that spoils three pieces is not tried any more. The limit of a piece is the time of the processor that it takes: a machine that is busy makes the film later, or `broken`, and never a card.

Files that can be shown one by one can take too much memory together. Then the film maker leaves out the one for which FFmpeg took the most memory, and tries again, until the piece is made. So the others stay in the picture.

A picture has 14,000,000 points at most: a screen of 4K has 8,294,400. A larger one is left out. The rooms ask the browser for 640 by 360 for a camera, and for 1920 by 1080 at most for a shared screen, so a larger screen comes smaller.

A microphone that is off sends nothing. A pause of more than 10 seconds is never given to FFmpeg, which would hold it in its memory: the parts of the sound go into the film one by one.

While the film shows the last picture of a shared screen, FFmpeg takes the picture that it needs for each moment and repeats nothing before, so the memory does not grow with the length of a silence.

A session with more than 150 parts of sound takes more than one pass: the shortest ones are mixed first, into files without a loss, and the last pass adds the others. These files go as soon as the sound is made.

## What is left

1. A name is a file of text beside the pieces, never a part of a command. These files go at the end, at a stop, and at the start of the program.
2. When a film is done, its folder holds the film and `film.json`. After a stop it holds the pieces and the sound. After `disk`, `empty` and `space` it holds nothing.
3. **Another order deletes every piece that it does not need before the first new piece is made.** So nothing stays of a person who is not in the new order.
4. The log names nobody. It has the name of the film, what happened, and the reason of a failure. The next section says how.

## What the log says

One line of JSON for each event. `msg` is `start`, `done`, `stopped`, `failed` or `left out`: a piece was made without somebody, or a part of a sound is not in the film. The last one comes 20 times for a film at most. `failed` and `left out` say why:

| Field   | What it is                                                                                                                                           |
| ------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| `cause` | Only with `failed`: the `code` of the state                                                                                                          |
| `step`  | `look`, `listen`, `fonts`, `piece`, `sound`, `join`, `count`, or `program`: a defect of the film maker itself                                        |
| `end`   | How FFmpeg ended (`exit status 1`, `signal: killed`), what the file that it made holds, or the word of the system about a file (`permission denied`) |
| `said`  | The last line of FFmpeg, 300 signs at most. Empty when it said nothing, or when no FFmpeg ran                                                        |

`said` holds nothing of the order. `...` stands for each name, letter, key, folder and file of it, and for each text in quotes, because FFmpeg quotes what it read there. A sign outside ASCII becomes `?`. `clean` in `failure.go` does it, and `failure_test.go` holds it.

**The film maker does not start when it cannot read its fonts.** Each film needs them, so the start says it, and not the first film.

## FFmpeg

The film maker reads what browsers sent. So the image has a small build of our own, from fixed sources (`media/ffmpeg/build.sh`, `media/Dockerfile`): Matroska with VP8, H.264 and Opus, the files that the film maker writes itself, no network, and `file` as the only protocol. The film maker names the reader of each file, limits the size of a picture and stops a piece after 5 minutes of the processor. The container reads the recordings and cannot write them. The film maker keeps its settings to itself, and FFmpeg gets none.

FFmpeg is under the GPL 3 in this build, because of x264. The folder `/licenses` of the image has the text of each licence, and a file `SOURCE` with the address and the day of each source.

**How to find a new release.** Nothing tells it by itself, because Dependabot does not know these sources. The monthly update looks at them:

1. `bash tools/test/recorder.sh` prints each source with its age in days.
2. Compare FFmpeg with [its security page](https://ffmpeg.org/security.html) and [its releases](https://ffmpeg.org/download.html). A release that repairs a reader for Matroska, VP8, H.264 or Opus does not wait for the next month.
3. The others: [x264](https://code.videolan.org/videolan/x264) (the branch `stable`), [FreeType](https://freetype.org), [HarfBuzz](https://github.com/harfbuzz/harfbuzz/releases) and [FriBidi](https://github.com/fribidi/fribidi/releases). The C library comes with the Go image.

**How to take it.** Check the signature of the archive ([the key of FFmpeg](https://ffmpeg.org/ffmpeg-devel.asc)), write its address and its sum into `media/Dockerfile` (x264: into `media/ffmpeg/build.sh`), and raise `media/VERSION` and the version in `compose.media.yaml`. Two builds of the same sources give the same bytes, so `sha256sum /ffmpeg` in the stage `tools` tells whether something changed.

**A folder of the image that is copied with a mode needs one that opens it.** `COPY --chmod` gives its mode to the folder too with a newer Docker, and to the files alone with an older one. The programs run as the user 1000, so the mode is 755.

## What the application does with it

`App\Support\Films\FilmMaking` orders the films, in `rooms:settle`, each minute. `films:finish` stores the ones that are done.

1. **Who is in a film.** `FilmOrder` makes the order from the files that were checked, with the rules of version 1 above. Each file needs a proof of the yes of its person, asked again now. The row keeps `work_order`, the sum of the recordings and files that the order was made from, from the moment before the order goes out. A folder without it goes in the next minute. The transaction that stores the film computes it again under its locks. With another sum, the film is thrown away and made again. The replay keeps who is in the film and its recordings (`replay_people`, `replays.recordings`), so a film that is made again never takes in a later session. A later session comes in with a newer film (`is_next`), which the team asks for (`FilmMaking::nextOf`, `MakeNextReplay`). It gets its order after the films that members wait for.
2. **The live room comes first.** A session that opens anywhere on the instance stops the film. It goes on when no room is open. A film that waits for two hours is made beside the sessions, but never beside an open session of its own event.
3. **The tries.** `broken`, a film maker that forgot the film, and a file that is not there count as a try. The second try comes in the next minute, the third one after ten minutes, and then the replay is `failed`. Too little space, a film maker that does not answer, a place of the films that is away and files of the recording that are away count nothing: the film waits. The files are away when their list and the mark of the volume `media-work` are both not there. Then no check changes a row either. The same is true for a film maker that takes no order of this version. One that gives no answer is asked for one folder in a minute, and orders are given out for 20 seconds at most, because the live rooms wait for this step.
4. **`done` alone does not say that everybody is there.** With `missing_ms` over 2 % of the film or over 30 seconds, the application deletes the folder and orders the film once more, ten minutes later. The second film is stored, and its replay keeps `missing_ms`.
5. **The copy.** The film goes to its place in parts of 16 MB, and each part is on the disk before the next one is read. So an image that somebody adds at this moment does not wait for the whole film.
6. **The delete.** A replay that is removed takes the files of its recordings and the folder of its film with it. A folder that no replay waits for goes in the next minute. Without the settings, every folder goes.

## Change it

1. `bash tools/test/recorder.sh` runs the tests in the stage `tools` of `media/Dockerfile`, which has Go, this FFmpeg and the fonts.
2. **The heart of the tests** (`heart_test.go`): each person of a session has a color and a height of tone of their own. The test looks at each picture and at each tenth of a second of the finished film, and compares them with each yes and each no. After a no, nothing is tolerated. A change of the layout, the pieces or the sound keeps this test green.
3. A change of the order or of the answers changes this page, `contract.json`, the film maker and the application in one pull request.
4. The names have the fonts of Noto for Latin, Greek, Cyrillic, Arabic, Hebrew, Devanagari, Thai, Chinese, Japanese and Korean. A name gets one font, the one that has the most of its signs. A sign that this font does not have is left out.
