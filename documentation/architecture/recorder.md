# The recorder

The recorder stores the voices, the cameras and the shared screens of a live room, for the people who said yes ([ADR 0094](../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md), [ADR 0095](../adr/0095-only-a-person-who-says-yes-is-in-a-recording.md), [ADR 0101](../adr/0101-our-server-tells-the-recorder-who-may-be-stored.md), the [design](../design/rooms/design.md), section 7). It is a program of ours in Go, in `media/`, and it runs beside the media server from `compose.media.yaml` with the profile `recordings` ([#1938](https://github.com/knowii-oss/knowii/issues/1938)).

**An instance does not switch the recorder on yet** (`RECORDER_URL`). The application records a session, makes its film (#1939) and has "Take me out", which the notice names (#1941). The whole way was not tried on a real server yet.

This page is the contract between the recorder and the application: the calls, the list and the files. Another recorder that keeps it can take the place of this one.

## What it does and what it does not

1. It enters a room as a hidden participant, with a place that the application signs (`MediaServer::signRecorder`). It never has the secret of the media server. Nobody in the room gets its name or what it writes on its own place. The media server tells everybody one thing: that a recorder is in the room (`active_recording`, `isRecording` in the browser). This is so from `start` on, also while nothing is stored, so the mark "Recorded" never follows it.
2. It stores a track only while the last list of our server has it (`people`, below). A recording begins with an empty list, so nobody is stored without one. A new list counts at once: every packet of somebody who is not in it is thrown away on arrival. The recorder reads no answer from the media server. When the connection to the media server is away, nobody is stored until it is back and the recorder knows again who is in the room. It takes a list in that time too. The state says `away`, and the list has a `gap`. The recorder notices a silent connection within about 5 seconds, and within about 15 when only one direction is silent. A new list counts at once in that time too. **The recorder says nothing about people who are not stored**: not in its state, not in its log and not in its files. The application knows the answers, and decides what the replay says.
3. It writes the tracks as they arrive and decodes nothing. The film is made after the session, by [the film maker](film-maker.md).
4. It decides nothing else. The application starts it, asks it and stops it. The recorder never calls the application.
5. It knows a person by the identifier in the room only, and its log names nobody: a line has the identifier of the recording and what happened.

## The parts of the program

| Folder                     | What it does                                                                                                  |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `media/cmd/recorder`       | The program: its settings, its start and its end, `recorder health` for Docker                                |
| `media/internal/api`       | The calls of this page                                                                                        |
| `media/internal/recording` | One recording: who is stored, the list, the disk, the reasons to stop                                         |
| `media/internal/room`      | The connection to the media server. Its file `livekit.go` is the only one that imports the library of LiveKit |
| `media/internal/track`     | One track: lost packets, full pictures, pauses, sizes                                                         |
| `media/internal/clock`     | The times of all tracks on one clock                                                                          |
| `media/internal/codec`     | Opus, VP8 and H.264: what a packet holds                                                                      |
| `media/internal/matroska`  | The files                                                                                                     |
| `media/internal/disk`      | The free space and the mark of the volume                                                                     |
| `media/internal/web`       | What the calls of the recorder and of the film maker share                                                    |

## The calls

HTTP and JSON on port 8090, inside the network `media` only. Every call needs `Authorization: Bearer <MEDIA_SECRET>`, but `GET /health/live`. `{id}` is the identifier of the recording: 10 to 40 small letters and digits. It is the name of the folder too.

| Call                                                                           | Answers                                                                                                                                                                             |
| ------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `POST /recordings/{id}/start` with `token`, `min_free_bytes` and `max_seconds` | 201: in the room, and nothing is stored. 200: it is there already, and the new token is not used. 409 `ended`, 422 `field`, 502 `refused` or `unreachable`, 503 `busy`, 507 `space` |
| `PUT /recordings/{id}/people` with `number` and `people`                       | 200 with `number`: this list counts, and the files of everybody else are closed. 404 `unknown`, 409 `newer`, `number` or `ended`, 422 `field`                                       |
| `POST /recordings/{id}/store` with `list`                                      | 200: it stores from now on. This moment is the time zero of the recording. A second call changes nothing. 404 `unknown`, 409 `ended` or `list`, 422 `field`                         |
| `GET /recordings/{id}`                                                         | 200: the state. 404 `unknown`                                                                                                                                                       |
| `POST /recordings/{id}/stop`                                                   | 200: the last state, after every file is closed. A second call gives the same. 404 `unknown`                                                                                        |
| `GET /health`                                                                  | 200: `version`, `list_version`, `free_bytes`, `running`, `disk_mark`. 500 `disk`: it cannot write                                                                                   |
| `GET /health/live`                                                             | 200, without a content. For Docker                                                                                                                                                  |

1. A refusal is `{"error": "<word>"}`. Every call can also answer 401 `secret`. `start`, `people` and `store` can answer 400 `json` (the body is not JSON), 413 `size` (above 16 KB, and 64 KB for `people`) and 422 `field`.
2. `ended`: a recording with this identifier ran before. No file is ever written over. `refused`: the media server does not take the token, or has no such room. `unreachable`: the media server does not answer. `busy`: four recordings run. `space`: less than `min_free_bytes` is free.
3. `unknown`: the recording never began, or the recorder started again since. Then the list says what is there.
4. **`start` and `store` are two calls**, so that the application shows the mark "Recorded" between them. A recorder that does not come never shows a mark, and nothing is stored before the mark.
5. The answers are small. The application takes no answer above 16 KB.
6. **`people` is the whole list, each time.** An entry has `session` (the connection on the media server, its `sid`), `person`, `microphone` and `camera` (true or false), and `screens`: the ids of the tracks of a shared screen and of its sound. The connection and the person must both be the ones of the room. An entry that nobody in the room has yet is kept, and changes nothing.
7. **The highest `number` of an identifier counts**, in whatever order the lists come, also after a `start` that failed: the next `start` of this identifier begins with the last list. The recorder keeps it for ten minutes after the failure. `newer`: a list with a higher number counts already. `number`: this number belongs to another list. The same list with the same number can come twice, and the order of its people and of their screens says nothing. `field`: a number below 1, a connection that is there twice, a name that is not 1 to 64 letters, digits, `_` or `-`, more than 200 connections, more than 4 tracks in `screens`, a field that the recorder does not know. After 400, 413 and 422 the list of before counts.
8. After 200, `newer`, `number`, `ended` and `unknown`, nothing is stored of a person who is not in the list that counts, and their files are closed. No answer, or another answer, confirms nothing.
9. `people` does not wait until the recorder is in the room, and it is no call that keeps the recording alive.
10. `store` names the number of the list that the application begins with. **This number is taken after `start` has answered**, so that the recording begins with the answers of that moment. `list`: the recorder does not have it yet, or a newer one. The application never sends 0, and never a number that it took before `start` answered. `{"list": 0}` means "without a list": it stores from now on, and nobody until the first list.
11. `disk_mark` is the content of the file `.mark` in the volume. The application reads the same file, and so knows that both have the same volume.

The state:

| Field        | What it is                                                                                                |
| ------------ | --------------------------------------------------------------------------------------------------------- |
| `state`      | `ready` (in the room, nothing is stored), `recording` or `stopped`                                        |
| `why`        | Why it stopped (below). Only with `stopped`                                                               |
| `at_ms`      | How long it stores, or stored, in milliseconds                                                            |
| `bytes`      | What the files take                                                                                       |
| `free_bytes` | The free space of the disk, at the last look                                                              |
| `people`     | How many people are stored now                                                                            |
| `away`       | The recorder has no connection to the media server, or does not know again who is there. Nobody is stored |

It stops by itself, and says why:

| `why`        | When                                                                                                                              |
| ------------ | --------------------------------------------------------------------------------------------------------------------------------- |
| `asked`      | The application called `stop`                                                                                                     |
| `room_ended` | The room ended, or the application removed the recorder from it                                                                   |
| `connection` | The media server was away for more than 30 seconds                                                                                |
| `disk`       | Less than `min_free_bytes` is free. It looks every 5 seconds                                                                      |
| `write`      | A file could not be written                                                                                                       |
| `too_long`   | It stored for `max_seconds`                                                                                                       |
| `not_asked`  | No `store` within a minute after `start`, or no call but `people` during 4 minutes: the application that decides about it is away |
| `shutdown`   | The recorder itself was stopped, for example by an update                                                                         |

**The application asks the state each minute.** It is also how the recorder knows that somebody still decides about the recording. Four minutes without this question end it: the files are closed and whole up to that moment, the state says `not_asked`, and the recorder leaves the room.

The time is as short as an update of the application allows. The scheduler asks at the start of a minute, and it is away while the application starts again and runs its migrations. Measured with `compose.production.yaml` on 2026-12-30, with 2 and with 8 processors:

| What happens                                        | The scheduler is away | The longest time between two questions |
| --------------------------------------------------- | --------------------- | -------------------------------------- |
| An update without a long migration                  | 13 and 18 seconds     | 120 seconds                            |
| An update with a migration of 75 seconds            | 94 and 96 seconds     | 179 seconds                            |
| Every container is made again (the age of the logs) | 27 to 55 seconds      | 183 seconds                            |

So a recording goes on over an update whose migrations take about a minute. Do a longer one while no live room is open: `php artisan rooms:idle` says so. The recorder counts these minutes without the time of day, so a clock that is set again does not change them.

## The files

The volume `media-work` holds the folder `recordings/<id>/` with the list, `list.jsonl`, and one file for each part of a track, `t<track>-<part>.mkv`.

1. A file is Matroska with one track: Opus for a sound, VP8 or H.264 for a picture. It holds the time of each picture and each sound, so nothing has to be a constant number of pictures a second.
2. A new file begins when the picture gets another size: a phone turns, a window is resized, the browser sends less.
3. A picture file starts with a full picture. At least one full picture a minute follows, so that the film maker can begin near every moment.
4. The files and the folder belong to the user 1000, as the application, which reads and deletes them. Nothing in the volume belongs in a backup.
5. After a stop by force, a file plays to about its last two seconds. After a loss of power, it plays to the last line `stored` of the list: the files go to the disk every 5 seconds.

## A person with a weak connection

A trial of 2026-12-31, with the real recorder and film maker and a line of 100 and then 40 kbit/s (#1934, [rooms design 6.1](../design/rooms/design.md)):

| In the room                                                                       | In the list and the files                                                                                                              | In the film                                                                                                      |
| --------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| Somebody **sees** no pictures: the page stopped them for the sound, or the person | Nothing. The recorder takes each picture over a connection of its own                                                                  | Everything, as before                                                                                            |
| The line of somebody who **sends** has no room for the picture                    | The file ends, and nothing comes for a while: 18 seconds in the trial. No line says so. Then a new file begins, with a smaller picture | The last picture stands until the next one comes, and is not sharp after it. The sound goes on. No black picture |
| Their page stops the camera, because of the line or with "Stop the pictures"      | `off`, and `on` when it comes back. A camera that the person turned off ends its track                                                 | The card with the letters, and the picture again when it comes back                                              |

## The list, version 1

`list.jsonl` is one JSON object on each line, and lines are only added. A time is in whole milliseconds since `store`.

| `type`      | Fields                                                                                                                                             | When                                                                                      |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------- |
| `start`     | `version`, `recording`, `started_at` (UTC)                                                                                                         | The first line                                                                            |
| `track`     | `track`, `person`, `kind` (`microphone`, `camera`, `screen` or `screen_sound`), `at`, `list`: the number of the list of our server that allowed it | The first packet of a track that is stored                                                |
| `file`      | `file`, `track`, `codec` (`opus`, `vp8` or `h264`), `width` and `height` for a picture, `from`                                                     | A file begins                                                                             |
| `file_end`  | `file`, `from`, `to`, `bytes`                                                                                                                      | A file is closed                                                                          |
| `stored`    | `at`, `files`: a list of `file`, `to` and `bytes`                                                                                                  | Every 5 seconds: what is safe on the disk. It is the end of a file that has no `file_end` |
| `off`, `on` | `track`, `at`                                                                                                                                      | A microphone or a camera goes off, and on again                                           |
| `speaking`  | `at`, `people`                                                                                                                                     | Who speaks from this moment on. Only people who are stored                                |
| `gap`       | `from`, `to`                                                                                                                                       | The recorder had no connection to the room, and stored nobody                             |
| `refused`   | `person`, `kind`, `cause`, `at`                                                                                                                    | A track that it cannot store: another codec, or too many tracks                           |
| `track_end` | `track`, `at`, and numbers about the connection                                                                                                    | A track ends                                                                              |
| `stop`      | `at`, `why`                                                                                                                                        | The recording ends. A line `stored` can still follow                                      |

1. A new type or a new field keeps the version, and a reader passes over what it does not know. When a line gets another meaning, the version changes.
2. **No line says that a person said no, came or left**, and none says that a list came or that somebody is not stored. A person who takes the yes back is a `track_end`, like a person who turns the camera off.
3. The list names the people who are stored, so it lives and goes with the files.

The list of four hours with twelve people who talk, mute and share takes about 9 MB in 47,000 lines. `App\Support\Rooms\RecordingList::read()` reads it, and never fails because of what a list holds:

| The list                                                      | What the reader says                                             |
| ------------------------------------------------------------- | ---------------------------------------------------------------- |
| Is not there, or is empty                                     | `isMissing`                                                      |
| Has no `stop`, or a file without a `file_end`                 | `isComplete()` is false. The file ends at its last line `stored` |
| Has a line that is cut, or that says something that cannot be | `isDamaged`. The line is left out, the rest stays                |
| Has another version                                           | `isNewer`. The lines that the reader knows are there             |
| Has a line above 64 KB, more than 150,000 lines or 27 MB      | `isDamaged`. The reader stops there                              |

## One clock for all tracks

Each track counts its own time from a number of its own. The media server passes on the reports of each sender, which say the clock of the sender for a count. The recorder brings them to its own clock:

1. The reports of the last 60 seconds with the smallest delay place the clock of a person. All tracks of one connection share one value, so a voice and its picture stay together.
2. A track without a report starts with the arrival of its packets, and goes over to the reports when two of them agree. Later, two reports that agree can still say that the count became another one. Two are not enough when the sound still comes as much later than the pictures of the same person as before: a browser can send wrong reports after two pauses in one second. Then it takes five, because the pictures can also have become late.
3. A sound waits 0.8 seconds before it is written. A browser stops the count of a microphone that is off, or lets it jump, and the wait shows this before a sound gets a wrong time.
4. A packet that is missing can still come for 1.5 seconds. Then a picture waits for the next full one, which the recorder asks for. A sound goes on.

## Known limits

1. When a web page makes the sound itself and is silent to the last bit between two sounds, Chromium sometimes stops its samples there: the last 5 to 40 ms of a sound then leave the browser with the next one, up to a second late, and the recording has them where they came. A person at a microphone does not have this, because the samples of a microphone go on in the silence (17 of 3,500 test tones in an hour, none through a microphone and none with a very quiet noise under the tones).

## Change it

1. `bash tools/test/recorder.sh` runs the checks and the tests of `media/` and looks at the image. It needs Docker and no Go.
2. `bash tools/test/rooms.sh` starts the media server and the recorder from `compose.media.yaml` and runs `tests/Unit/RecorderContractTest.php` against them: the same cases as for `Tests\Fakes\FakeRecorder`. A new rule goes into that test first. Then it stops the recorder by force and plays what is left.
3. **A change of what the image holds needs a new version**, in `media/VERSION` and in `compose.media.yaml`. The CI job "Rooms" says so. The workflow `media-image.yml` publishes a version once, after the merge into `main` ([the runbook](../runbooks/publish-the-media-image.md)).
4. A change of the calls or of the list changes this page, the recorder and the application in one pull request.
