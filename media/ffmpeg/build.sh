#!/usr/bin/env bash
# Builds the FFmpeg of the film maker (#1939) as one static program, from the sources that media/Dockerfile put beside this file.
#
# A smaller program is a safer one: it reads Matroska with VP8, H.264 or Opus, which is all that the recorder writes, and the files that
# it made itself (MP4 with AAC, FLAC, raw pictures and sounds). It has no network code, and "file" is its only protocol. The Opus and
# the Matroska writers are for the tests, which make their recordings with the same program.
set -euo pipefail

x264_commit=b35605ace3ddf7c1a5d67a2eb553f034aef41d55 # the branch "stable"
x264_sum=e92edc35efe3f8c3effb0c04854de0f8428cc09a218b2062ec3fe44f8ad2aa4e # of the files of this commit
jobs="$(nproc)"
export PKG_CONFIG_PATH=/usr/local/lib/pkgconfig

# keep <name> <address> <when> <file>...: the licence of a part, and where its source is
keep() {
  mkdir -p "/out/licenses/$1"
  printf 'Source: %s\nDate: %s\n' "$2" "$3" >"/out/licenses/$1/SOURCE"
  cp "${@:4}" "/out/licenses/$1/"
}
day() { date --utc --date="@$(stat --format=%Y "$1")" +%Y-%m-%d; }

for archive in *.tar.xz; do
  tar --extract --file "$archive"
done

git init --quiet x264
(
  cd x264
  git fetch --quiet --depth 1 https://code.videolan.org/videolan/x264.git "$x264_commit"
  git checkout --quiet FETCH_HEAD
  [ "$(git archive HEAD | sha256sum | cut -d' ' -f1)" = "$x264_sum" ] || { echo 'x264 has another sum'; exit 1; }
  keep x264 "https://code.videolan.org/videolan/x264.git, commit $x264_commit" "$(git show --no-patch --format=%cs HEAD)" COPYING AUTHORS
  ./configure --enable-static --disable-cli --disable-opencl --disable-interlaced --bit-depth=8 --chroma-format=420 >/dev/null
  make -j"$jobs" >/dev/null 2>&1 && make install >/dev/null
)

(
  cd freetype-*/
  keep freetype "https://download.savannah.gnu.org/releases/freetype/$(basename "$PWD").tar.xz" "$(day LICENSE.TXT)" LICENSE.TXT docs/FTL.TXT
  ./configure --disable-shared --with-zlib=no --with-bzip2=no --with-png=no --with-brotli=no --with-harfbuzz=no >/dev/null
  make -j"$jobs" >/dev/null 2>&1 && make install >/dev/null
)

(
  cd fribidi-*/
  keep fribidi "https://github.com/fribidi/fribidi/releases/download/v${PWD##*-}/$(basename "$PWD").tar.xz" "$(day COPYING)" COPYING
  ./configure --disable-shared --enable-static >/dev/null
  make -j"$jobs" -C lib >/dev/null 2>&1 && make -C lib install >/dev/null && make install-pkgconfigDATA >/dev/null
)

(
  cd harfbuzz-*/
  keep harfbuzz "https://github.com/harfbuzz/harfbuzz/releases/download/${PWD##*-}/$(basename "$PWD").tar.xz" "$(day COPYING)" COPYING
  # One file holds the whole library. With FreeType, and nothing else around it. Without locks: one run of FFmpeg writes its names in one
  # thread (-filter_complex_threads 1)
  # shellcheck disable=SC2046
  g++ -std=c++17 -O2 -fno-exceptions -fno-rtti -fno-threadsafe-statics -DHAVE_FREETYPE -DHB_NO_MT $(pkg-config --cflags freetype2) -c src/harfbuzz.cc -o harfbuzz.o
  ar rcs /usr/local/lib/libharfbuzz.a harfbuzz.o
  mkdir -p /usr/local/include/harfbuzz && cp src/hb*.h /usr/local/include/harfbuzz/
  printf 'Name: harfbuzz\nDescription: text shaping\nVersion: %s\nRequires: freetype2\nLibs: -L/usr/local/lib -lharfbuzz -lm\nCflags: -I/usr/local/include/harfbuzz\n' "${PWD##*-}" \
    >/usr/local/lib/pkgconfig/harfbuzz.pc
)

(
  cd ffmpeg-*/
  keep ffmpeg "https://ffmpeg.org/releases/$(basename "$PWD").tar.xz" "$(day RELEASE)" COPYING.GPLv3 LICENSE.md
  ./configure --pkg-config-flags=--static --extra-ldflags=-static \
    --disable-everything --disable-autodetect --disable-network --disable-doc --disable-ffplay --disable-ffprobe --disable-debug \
    --enable-gpl --enable-version3 --enable-libx264 --enable-libfreetype --enable-libharfbuzz --enable-libfribidi \
    --enable-protocol=file \
    --enable-demuxer=matroska,mov,concat,flac,rawvideo,pcm_f32le \
    --enable-decoder=vp8,h264,opus,aac,flac,rawvideo,pcm_f32le \
    --enable-parser=vp8,h264,opus,aac,flac \
    --enable-bsf=extract_extradata,h264_mp4toannexb,aac_adtstoasc \
    --enable-encoder=libx264,aac,flac,opus,rawvideo,pcm_f32le,wrapped_avframe \
    --enable-muxer=mp4,flac,matroska,rawvideo,pcm_f32le,null \
    --enable-filter=color,scale,pad,crop,overlay,fps,trim,setpts,setsar,format,drawtext,drawbox,null \
    --enable-filter=aresample,aformat,atrim,asetpts,adelay,amix,alimiter,volume,apad,anull,anullsrc \
    >/tmp/configure.log 2>&1 || { tail -5 /tmp/configure.log; tail -40 ffbuild/config.log; exit 1; }
  make -j"$jobs" ffmpeg >/tmp/make.log 2>&1 || { tail -30 /tmp/make.log; exit 1; }
  strip ffmpeg
  cp ffmpeg /out/ffmpeg
)

# The C library is in the program too
libc="$(dpkg-query --show --showformat='${Version}' libc6-dev)"
keep glibc "https://snapshot.debian.org/package/glibc/$libc/" "$(day /usr/share/doc/libc6/copyright)" /usr/share/doc/libc6/copyright
/out/ffmpeg -version | head -1
