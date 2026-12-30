# The film maker

The film maker makes one MP4 of a recorded session, from the files of [the recorder](recorder.md) ([ADR 0094](../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md), the [design](../design/rooms/design.md), section 7.5). It is a program of ours in Go with FFmpeg, in `media/` ([#1939](https://github.com/knowii-oss/knowii/issues/1939)). It comes in slices, and this page has the parts that are built.

`media/internal/film/testdata/contract.json` holds the contract with the application as examples: a good order, the orders that are refused, and the answers. The tests of both sides read this file.

## Who decides what

1. **The application decides who is in the film.** Its order names each file that may be opened, and until when. The film maker opens no other file and looks into no folder of the recorder, so a file that is not in the order is not in the film.
2. **The film maker decides who is seen when**, inside the order. It listens to the sounds by itself: the lines `speaking` of the list are not used.
3. It has no rights of its own and never calls the application. It makes one film at a time.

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

## FFmpeg

The film maker reads what browsers sent. So the image has a small build of our own, from fixed sources (`media/ffmpeg/build.sh`, `media/Dockerfile`): Matroska with VP8, H.264 and Opus, the files that the film maker writes itself, no network, and `file` as the only protocol. The film maker names the reader of each file, limits the size of a picture and stops a piece after 5 minutes. The container reads the recordings and cannot write them.

FFmpeg is under the GPL 3 in this build, because of x264. The folder `/licenses` of the image has the text of each licence, and a file `SOURCE` with the address and the day of each source.

**How to find a new release.** Nothing tells it by itself, because Dependabot does not know these sources. The monthly update looks at them:

1. `bash tools/test/recorder.sh` prints each source with its age in days.
2. Compare FFmpeg with [its security page](https://ffmpeg.org/security.html) and [its releases](https://ffmpeg.org/download.html). A release that repairs a reader for Matroska, VP8, H.264 or Opus does not wait for the next month.
3. The others: [x264](https://code.videolan.org/videolan/x264) (the branch `stable`), [FreeType](https://freetype.org), [HarfBuzz](https://github.com/harfbuzz/harfbuzz/releases) and [FriBidi](https://github.com/fribidi/fribidi/releases). The C library comes with the Go image.

**How to take it.** Check the signature of the archive ([the key of FFmpeg](https://ffmpeg.org/ffmpeg-devel.asc)), write its address and its sum into `media/Dockerfile` (x264: into `media/ffmpeg/build.sh`), and raise `media/VERSION` and the version in `compose.media.yaml`.
