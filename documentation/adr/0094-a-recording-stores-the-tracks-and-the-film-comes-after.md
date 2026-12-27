# 0094. A recording stores the tracks as they are, and the film is made after the session

- Status: Proposed. Not built yet
- Date: 2026-12-27
- Issue: #1412
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 2, 7.1, 7.3 to 7.5 and 7.7

## Context

The first version has recordings, and they run on the server of the application, which has 4 shared processors. The recorder of the media server films a page in a browser. That took 1.5 to 2 processors on a fast machine, up to 2.2 GB of memory and a Redis, and the film ends early when processors are missing. The same recorder stores single tracks with one job for each. One microphone took about 0.14 processor.

A small program with the official Go library of LiveKit entered a room of 10 cameras, 10 microphones and a shared screen and wrote every track without decoding it. It took 0.09 processor and 32 MB of memory for ten minutes, and its files played to the last second after a stop by force. The film of an hour then took 7 to 20 minutes on one processor of the same machine.

## Decision

1. The recorder is ours: a hidden participant that writes the tracks as they arrive, one file for each, and a list of what it wrote. It is a program in Go in one folder of the repository, in the image `knowii-media`, behind an HTTP interface that only the application reaches.
2. **During a session the server copies. After it, the server works.** The film (H.264 and AAC, 720p, 15 pictures a second) is made with FFmpeg on one processor at the lowest priority, when no session is open, after 2 hours of waiting at the latest.
3. The film is made in pieces of one layout, so a second try goes on where the first one stopped. The parts stay until 7 days after the publication, at most 30 days.
4. The application asks the recorder, never the other way. A recorder that is gone gives the state `lost`, and a new recording starts by itself.
5. The length that was stored is compared with the length of the recording, and a difference is told to the host and on the replay.
6. The parts and the film count in the storage of the community ([ADR 0089](0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)). The limit of the community never stops a recording that runs. The free space of the disk does.

## Consequences

1. No second server, no Redis and no browser on the server.
2. The replay comes later: about half an hour to an hour and a quarter for each hour, and it does not show the grid, the hands or the reactions.
3. A person can be left out or taken out while the parts exist, and each voice has its own file for the text.
4. The repository has a second language for the server, in one folder, with its tests, its audit of dependencies and its image.
5. An hour of ten cameras and a screen takes about 3.6 GB until the parts go.
6. With a larger server, the recorder of LiveKit can film live behind the same interface.

## Alternatives considered

1. A live film of the whole room: it needs a second server, which is a choice of the owner.
2. One job of the recorder of LiveKit for each track: about 20 jobs for ten people, and Redis.
3. The one file for all tracks of that recorder (MCAP): it leaves VP8 pictures out, which is what browsers send by default, and a forced stop loses its last block.
4. Sound and shared screen only: a replay without faces is below the bar, and it saves storage, not processors.
5. A recording in the browser of the host: it depends on one computer and one network, and one browser would hold the answers of all.
