# 0096. A replay is one film with its transcript, whatever its source

- Status: Accepted (approved on 2026-12-27). The table, the link and its publication are built (#1936), and so are the stored film and its player (#1937). The upload of a film, the recording and the transcript are not built yet
- Date: 2026-12-27
- Issue: #1412
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 7.6, 8, 9 and 11

## Context

An event has a replay link today. Communities use other meeting tools, their films wait on a disk, and the rooms make films too. #1334 decided to store video in a storage service first, behind a setting. The transcript is what makes a film of an hour useful, and people who do not hear need it.

## Decision

1. An event has one replay, a row of `replays`: a film from a recording, a film from a file, or a link. The page, the player, the text and the publication are the same for all. It exists without rooms. `replays` is the one place that says if there is a replay: `events.replay_url` moves there.
2. A film is one private file on a disk of its own, `replays`: the films are large, they go to a storage service alone, and an operator can put them on another volume. Each request asks `EventPolicy::viewReplay`. The web server sends the file from the local disk (`X-Accel-Redirect`), or the application does when no web server can. Later the player follows a signed address of a storage service. Amended on 2026-12-30 (#1943, [ADR 0100](0100-a-community-has-a-place-for-each-kind-of-file-and-a-move-goes-file-by-file.md)): the row of the community names the place of its new films, `replays` today, and there is no setting `REPLAYS_DISK`.
3. A large file comes in pieces through the API. Its whole size is reserved in the storage by the first request. The pieces are in no backup.
4. The transcript is a list of lines with a start, an end, a speaker and a text. The captions are made from the lines, and nothing else holds the text.
5. The speech model runs on the server of the instance, behind an interface, after the session. The name of a speaker comes from the file of their microphone. No voice is compared with another one.
6. The text says that a machine wrote it. A person can correct each line, and a corrected line is not overwritten.
7. An event that promised a replay says "not available" 7 days after its end. A cancelled event gives no replay to its readers: the people who run it keep it, and it is back when the event is.
8. The feature `recordings` holds the stored films, the text by a machine and the recording of rooms. It does not need `rooms` any more, which amends the list of [ADR 0087](0087-one-class-answers-which-features-an-instance-has.md). A link needs no plan.
9. An act on a replay names the version that the person saw (`expected_version`), as a save of a program does. When another replay is there, the server changes nothing, answers 409 and says what is there now.

## Consequences

1. A community can change its meeting tool, and its members see no difference.
2. The page of the replay is built without the rooms. The text and the upload of a film come after the first community has its rooms.
3. No company outside the instance receives a voice.
4. The backups of the instance grow with the films.

## Alternatives considered

1. A player that plays the stored tracks together: a second player, many downloads for one session, and nothing for a file of another tool.
2. A video service from the start: decided against in #1334, and it can come behind the same interface (#1365).
3. The captions as a file and the lines in the database: two texts that would differ after the first correction.
4. The films on the disk of the uploads: one setting less, but the move to a storage service would then move or split all files.
