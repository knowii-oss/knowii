# The film maker

The film maker makes one MP4 of a recorded session, from the files of [the recorder](recorder.md) ([ADR 0094](../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md), the [design](../design/rooms/design.md), section 7.5). It is a program of ours in Go with FFmpeg, in `media/`, and it is the second program of the image `knowii-media`: its service has the entrypoint `/films` ([#1939](https://github.com/knowii-oss/knowii/issues/1939)).

**Nothing in the application orders a film yet.** That comes with the next slices.

This page is the contract between the film maker and the application. `media/internal/film/testdata/contract.json` holds the same contract as examples: a good order, the orders that are refused, and the answers. The tests of both sides read this file.

## Who decides what

1. **The application decides who is in the film.** Its order names each file that may be opened, and until when. The film maker opens no other file and looks into no folder of the recorder, so a file that is not in the order is not in the film.
2. **The film maker decides who is seen when**, inside the order. It listens to the sounds by itself: the lines `speaking` of the list are not used.
3. It has no rights of its own and never calls the application. It makes one film at a time.

## The calls

HTTP and JSON on port 8091, inside the network `media` only. Every call needs `Authorization: Bearer <MEDIA_SECRET>`, but `GET /health/live`. `{name}` is the name of the film and of its folder in the volume `media-films`: 10 to 40 small letters and digits.

| Call                              | Answers                                                                                                                                                                                     |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PUT /films/{name}` with an order | 201: it begins. 200: this order is being made, or its film is done already. 409 `busy`, with the name of the other film in `film`. 422 `field`, `version` or `file`. 507 `space`            |
| `GET /films/{name}`               | 200: the state. 404 `unknown`: it never had an order for it, the film was stopped, or the film maker began again while it made it                                                           |
| `DELETE /films/{name}`            | 204: nothing works on this film any more, and nothing writes in its folder. The pieces stay for the next order                                                                              |
| `GET /health`                     | 200: `version`, `order_version`, `free_bytes`, `busy` (the name of the film that is made, or empty), `disk_mark` of the volume `media-films`, `recordings_mark` of `media-work`. 500 `disk` |
| `GET /health/live`                | 200, without a content. For Docker                                                                                                                                                          |

1. A refusal is `{"error": "<word>"}`. Every call can also answer 401 `secret`, 400 `json` and 413 `size` (above 4 MB for an order).
2. `file`: a file of the order is not on the disk, or is a link. `space`: less than `min_free_bytes` is free.
3. Another order for the film that is being made ends the work on the first one, and begins.
4. A film that is done is known after a new start too. The same order then gives it at once.

The state:

| Field        | What it is                                                                                                                             |
| ------------ | -------------------------------------------------------------------------------------------------------------------------------------- |
| `state`      | `making`, `done` or `failed`                                                                                                           |
| `code`       | Only with `failed`: `disk` (too little space), `empty` (nothing that can be read, or less than 3 seconds) or `broken`                  |
| `done_ms`    | How much of the pictures is made. The sound and the joining come after it, about 6 % of the work                                       |
| `length_ms`  | How long the film is. 0 while the film maker still listens                                                                             |
| `bytes`      | The size of the film. This field and the next ones: only with `done`                                                                   |
| `has_sound`  | Whether a sound of somebody is in it. The film has a track of sound in any case                                                        |
| `missing_ms` | The time in which something of the order is not in the film, because a file cannot be read. The gaps of the recorder do not count here |
| `recordings` | For each recording, its `folder` and `from_ms`: where it begins in the film                                                            |

`done` means that the film was counted: it has each of its pictures, 15 in a second, in H.264, and a sound in AAC of the same length. The film is `film.mp4` in the folder of its name, beside `film.json`, which holds the sum of the order and the numbers of the state. The application copies the film to its place, and deletes the folder.

## The order, version 1

| Field             | What it is                                                                                                           |
| ----------------- | -------------------------------------------------------------------------------------------------------------------- |
| `version`         | 1. A new field, or another meaning of a field, is a new version                                                      |
| `min_free_bytes`  | So much must be free before each piece                                                                               |
| `width`, `height` | 1600 and 900. Other sizes of 16:9 from 640 to 1920 work too                                                          |
| `people`          | `key` (as in the list), `name` (the one of today) and `letters` (of the avatar). Nobody is here who has no file      |
| `recordings`      | In the order of the film: `folder`, `end_ms` and `files`                                                             |
| `files`           | `file`, `person`, `kind`, `codec`, `width` and `height` for a picture, `from_ms`, `to_ms`, and `off`: pairs of times |

All times are the milliseconds of the list. The application makes the order by these rules:

1. A recording is over, and its files are checked. A file has a proof of the yes of its person, asked again now.
2. `end_ms` is the end of the list, or an earlier moment when a no could not be confirmed.
3. **The last 0.5 seconds of each track are left out**, also at the end of the recording. A track is all files `t<n>-*.mkv` with one number: a new size of the picture begins a new file, and only the last files of a track lose this time. A file that has nothing left is not in the order.
4. A file between two sizes can be empty (`from_ms` is `to_ms`), when somebody changes what they share. It can be in the order: the film maker passes over it.

## How a film is made

1. **It looks at each file.** One that cannot be read is left out, and one that was cut ends there.
2. **It listens.** It measures each sound in steps of 100 ms and compares a person with their own loud and quiet moments. A turn counts from 1.5 seconds on, and begins 0.3 seconds before its first word. Each person gets one gain, so that all are about as loud: −18 LUFS, by +15 dB at most.
3. **It decides who is seen** (`layout.go`, a function without a file or a clock): who spoke in the last minute, four at most. A shared screen is shown whole, and the people stand beside it. A picture stays four seconds at least, and only a person who goes or switches the camera off changes it at once. A camera that is off is a card with the letters.
4. **A time of more than 5 seconds without anybody takes 2 seconds.** Between two recordings is one second of the ground color.
5. **It makes the pieces**: one layout in each, and 60 seconds at most. The name of a piece is the sum of all that it is made from. After a stop, the same pieces are not made again.
6. **It makes the sound**, in one pass, and joins the pieces.
7. **It counts the pictures** of each piece and of the film, because FFmpeg can leave a piece out and end without an error.

When a piece cannot be made, the second try shows a card in place of the file that cannot be shown.

## What is left

1. A name is a file of text beside the pieces, never a part of a command. These files go at the end, at a stop, and at the start of the program.
2. When a film is done, its folder holds the film and `film.json`. After a stop it holds the pieces and the sound.
3. **Another order deletes every piece that it does not need before the first new piece is made.** So nothing stays of a person who is not in the new order.
4. The log has the name of the film, a word and numbers. It never quotes FFmpeg.

## FFmpeg

The film maker reads what browsers sent. So the image has a small build of our own, from fixed sources (`media/ffmpeg/build.sh`, `media/Dockerfile`): Matroska with VP8, H.264 and Opus, the files that the film maker writes itself, no network, and `file` as the only protocol. The film maker names the reader of each file, limits the size of a picture and stops a piece after 5 minutes. The container reads the recordings and cannot write them.

FFmpeg is under the GPL 3 in this build, because of x264. The folder `/licenses` of the image has the text of each licence, and a file `SOURCE` with the address and the day of each source.

**How to find a new release.** Nothing tells it by itself, because Dependabot does not know these sources. The monthly update looks at them:

1. `bash tools/test/recorder.sh` prints each source with its age in days.
2. Compare FFmpeg with [its security page](https://ffmpeg.org/security.html) and [its releases](https://ffmpeg.org/download.html). A release that repairs a reader for Matroska, VP8, H.264 or Opus does not wait for the next month.
3. The others: [x264](https://code.videolan.org/videolan/x264) (the branch `stable`), [FreeType](https://freetype.org), [HarfBuzz](https://github.com/harfbuzz/harfbuzz/releases) and [FriBidi](https://github.com/fribidi/fribidi/releases). The C library comes with the Go image.

**How to take it.** Check the signature of the archive ([the key of FFmpeg](https://ffmpeg.org/ffmpeg-devel.asc)), write its address and its sum into `media/Dockerfile` (x264: into `media/ffmpeg/build.sh`), and raise `media/VERSION` and the version in `compose.media.yaml`.

## Change it

1. `bash tools/test/recorder.sh` runs the tests in the stage `tools` of `media/Dockerfile`, which has Go, this FFmpeg and the fonts.
2. **The heart of the tests** (`heart_test.go`): each person of a session has a color and a height of tone of their own. The test looks at each picture and at each tenth of a second of the finished film, and compares them with each yes and each no. After a no, nothing is tolerated. A change of the layout, the pieces or the sound keeps this test green.
3. A change of the order or of the answers changes this page, `contract.json`, the film maker and the application in one pull request.
4. The names have the fonts of Noto for Latin, Greek, Cyrillic, Arabic, Hebrew, Devanagari, Thai, Chinese, Japanese and Korean. A name gets one font, the one that has the most of its signs. A sign that this font does not have is left out.
