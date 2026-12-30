# The film maker

The film maker makes one MP4 of a recorded session, from the files of [the recorder](recorder.md) ([ADR 0094](../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md), the [design](../design/rooms/design.md), section 7.5). It is a program of ours in Go with FFmpeg, in `media/` ([#1939](https://github.com/knowii-oss/knowii/issues/1939)). It comes in slices, and this page has the parts that are built.

## FFmpeg

The film maker reads what browsers sent. So the image has a small build of our own, from fixed sources (`media/ffmpeg/build.sh`, `media/Dockerfile`): Matroska with VP8, H.264 and Opus, the files that the film maker writes itself, no network, and `file` as the only protocol. The film maker names the reader of each file, limits the size of a picture and stops a piece after 5 minutes. The container reads the recordings and cannot write them.

FFmpeg is under the GPL 3 in this build, because of x264. The folder `/licenses` of the image has the text of each licence, and a file `SOURCE` with the address and the day of each source.

**How to find a new release.** Nothing tells it by itself, because Dependabot does not know these sources. The monthly update looks at them:

1. `bash tools/test/recorder.sh` prints each source with its age in days.
2. Compare FFmpeg with [its security page](https://ffmpeg.org/security.html) and [its releases](https://ffmpeg.org/download.html). A release that repairs a reader for Matroska, VP8, H.264 or Opus does not wait for the next month.
3. The others: [x264](https://code.videolan.org/videolan/x264) (the branch `stable`), [FreeType](https://freetype.org), [HarfBuzz](https://github.com/harfbuzz/harfbuzz/releases) and [FriBidi](https://github.com/fribidi/fribidi/releases). The C library comes with the Go image.

**How to take it.** Check the signature of the archive ([the key of FFmpeg](https://ffmpeg.org/ffmpeg-devel.asc)), write its address and its sum into `media/Dockerfile` (x264: into `media/ffmpeg/build.sh`), and raise `media/VERSION` and the version in `compose.media.yaml`.
