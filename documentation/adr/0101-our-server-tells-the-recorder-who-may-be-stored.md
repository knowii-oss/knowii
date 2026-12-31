# 0101. Our server tells the recorder who may be stored

- Status: Accepted
- Date: 2026-12-30
- Issue: #1939
- Replaces: point 4 of [ADR 0095](0095-only-a-person-who-says-yes-is-in-a-recording.md). Its other points stay
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 3.2, 7.2, 7.3 and 14

## Context

A track is stored only while its person has said yes ([ADR 0095](0095-only-a-person-who-says-yes-is-in-a-recording.md)). The recorder has to know the answers. ADR 0095 planned to bring them there through the media server, as an attribute of each participant.

Two things are wanted: a person who says no gets a confirmation from the recorder itself, and an answer is only for the person who gave it. An attribute is made for everybody in the room, and the media server cannot confirm something for the recorder.

## Decision

1. **Our server gives the recorder the list of who may be stored, in a call of its own**: `PUT /recordings/{id}/people`. The list is always whole. Who is not in it is not stored, and a recording begins with an empty one.
2. **An entry is one connection of one person**, with what may be stored of it: the microphone, the camera, and each track of a shared screen by its own id. A yes never goes over to another connection, and never to the next screen.
3. **Each list has a number, and the highest number of an id counts**, in whatever order the calls arrive, also after a start that failed. `store` names the number of the list that the recording begins with, and this number is taken after `start` has answered.
4. **The answer of the recorder is the confirmation of a no.** It comes after the files of everybody who is not in the list are closed. The page says "You are not in the recording any more" only then.
5. The list holds no answer. A person who said no and a person who did not answer are both only absent. The recorder says nothing about people who are not stored: not in its state and not in its files.
6. The answers are not on the media server. A person reads their own answer from our server, and nobody else's.
7. The application decides the sentence "Some people chose not to be recorded." from its own answers. It is there when somebody was in the room while it recorded and had no yes at the end of their place. The application keeps one yes or no for the recording, without a name and without a number.
8. A list never keeps a recording alive. Only the question for the state does, because it comes from the part that can stop it.
9. **A no that nobody could confirm ends the recording.** Our server takes the recorder out of the room, and the row keeps the moment of the first such no, without a name (`recordings.unconfirmed_at`). The film ends at this moment (slice K2a). Until then, nothing uses the raw files.
10. **A no counts from the moment when it comes in**, and not from the moment when the recorder has it. The row keeps both moments without a name until the files are checked (`recordings.noes`), and the check ends each track at the no. A yes after a no is another yes: a list without the person goes to the recorder before the first list with the new yes, so no track goes over a no.

## Consequences

1. The recorder needs no attribute, and the media server knows nothing of a yes or a no.
2. After a new connection a person is not stored until our server has sent the next list. About a second is missing in the film.
3. Our server sends a list when an answer, a connection or a shared screen changes. The proof of a yes has the numbers of the first and the last list that held it. A yes that was taken back never comes again, so the person had said yes for every list between the two.
4. The team reads "The people who said yes are in the recording." and no number: a number that changes when a person comes in would say what that person answered. Consequence 1 of ADR 0095 changes with it: the team sees who is in the replay before it is published.
5. The application needs the recorder 0.2.1 or newer, and `app:health` says so. The line `track` of the list of files has the number of the list that allowed it, so each stored track can be compared with the proof of its yes. That comparison needs the person, the kind and this number, and nothing about anybody else.
6. The hour with twelve people (#1955) is measured again with this recorder before the hosted instance records.

## Alternatives considered

1. The attribute of ADR 0095: it is for everybody in the room, and it has no confirmation of the recorder.
2. An attribute that only the recorder can read: the media server has none.
3. The recorder asks our server for each person: then the recorder calls the application, and a no waits for the next question.
4. One call for each person, without a whole list: a call that is lost stays lost, and two calls need an order.
