# 0094. A recording stores the tracks as they are, and the film is made after the session

- Status: Accepted (approved on 2026-12-27). Built: the recorder (#1938). [ADR 0104](0104-a-person-can-take-themselves-out-of-a-replay.md) replaces how long the parts stay (point 5)
- Date: 2026-12-27
- Issue: #1412
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 2, 7.1, 7.3 to 7.5 and 7.7

## Context

The first version has recordings, and they run on the server of the application, which has 4 shared processors. The recorder of the media server films a page in a browser. That took 1.5 to 2 processors on a fast machine, up to 2.2 GB of memory and a Redis, and the film ends early when processors are missing. The same recorder can store single tracks: one microphone took about 0.14 processor.

A small program with the official Go library of LiveKit entered a room of 10 cameras, 10 microphones and a shared screen and wrote every track without decoding it. It took 0.09 processor and 32 MB of memory for ten minutes, and its files played to the last second after a stop by force. The film of an hour then took 7 to 20 minutes on one processor of the same machine. The people were simulated. A trial, K0, comes before the build: real browsers, lost packets and a full hour.

## Decision

1. The recorder is ours: a hidden participant that writes the tracks as they arrive, one file for each, and a list of what it wrote. Each file holds the time of each picture. It is a program in Go in one folder of the repository (`media/`), behind an HTTP interface that only the application reaches, on a network without a way out. It gets a token that is ready to use, never the secret of the media server.
2. **The list and the files are our format**, described in [recorder.md](../architecture/recorder.md). The application knows only `start`, `store`, `state`, `stop` and the list, so another recorder that writes the same list can take its place. The media server and the library change in one pull request, and the CI job "Rooms" decides. Only one file of the recorder imports the library of LiveKit and the one below it.
3. **The way back.** When K0 fails, or the first five sessions lose a part, the recording goes to the recorder of LiveKit on a larger server. That is the choice of the owner.
4. **During a session the server copies. After it, the server works.** The film (H.264 and AAC, 720p, 15 pictures a second) is made with FFmpeg on one processor. A session comes first, then the application, then the film, then the text: the last two stop when a session opens and go on later. After 2 hours of waiting the film runs beside a session, with the lowest weight. The weight is on the container, so the film maker is a container apart from the recorder.
5. The film is made in pieces of one layout, so a second try goes on where the first one stopped. The parts stay 30 days, also after the publication ([ADR 0104](0104-a-person-can-take-themselves-out-of-a-replay.md)), on a volume that is in no backup.
6. The application asks the recorder, never the other way. A recorder that is gone gives the state `lost`, and a new recording starts by itself.
7. The list is compared with the length of the recording, and a difference is told to the host.
8. The parts and the film count in the storage of the community ([ADR 0089](0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)). The limit of the community never stops a recording that runs. The free space of the disk does. The films of several communities need a storage service.

## Consequences

1. No second server, no Redis and no browser on the server.
2. The replay comes later: about half an hour to an hour and a quarter for each hour, and it does not show the grid, the hands or the reactions.
3. A person can be left out or taken out while the parts exist, and each voice has its own file for the text.
4. The repository has a second language for the server, in one folder, with its tests, its audit of dependencies and its image. The library changes each month: about half a day for each update, and one or two days a year when its interface breaks.
5. An hour of ten cameras and a screen takes about 3.6 GB until the parts go.

## Alternatives considered

1. A live film of the whole room, made in a browser: it needs a second server.
2. The same film without a browser (`enable_template_sdk` of the recorder of LiveKit, since 1.15.0): it still encodes live and needs Redis, and its fixed layouts know no choice of a person. Nobody measured it. It is the first thing to try on a larger server.
3. The tracks as they are, by the recorder of LiveKit: one microphone took 0.14 processor, and it needs Redis.
4. One file for all tracks of that recorder (MCAP): with H.264 from our own page it would hold the pictures. The microphones alone took 0.35 to 0.49 processor, a forced stop loses the last block, it needs Redis, and no written way changes the choice of a person during the job.
5. The element `livekitwebrtcsrc` of GStreamer: nobody proved that it follows many people and a change of the yes, and it saves little of a small program.
6. Sound and shared screen only: a replay without faces is below the bar, and it saves storage, not processors.
7. A recording in the browser of the host: it depends on one computer and one network, and one browser would hold the answers of all.
