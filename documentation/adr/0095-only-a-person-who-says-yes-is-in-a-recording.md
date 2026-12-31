# 0095. Only a person who says yes is in a recording

- Status: Accepted (approved on 2026-12-27). Not built yet. Point 4 is superseded by [0101](0101-our-server-tells-the-recorder-who-may-be-stored.md), and point 8 by [0104](0104-a-person-can-take-themselves-out-of-a-replay.md) where they differ
- Date: 2026-12-27
- Issue: #1412, and #1928 for points 9 and 10 (added on 2026-12-28 after the written assessment)
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 7.2, 7.3 and 7.6

## Context

A voice and a picture are personal data. A yes counts only when it is given before, when a no costs nothing, and when it can be taken back. The owner decided that a person can always join without being recorded, and that no list of who came is stored.

## Decision

1. **A track is stored only while its person has said yes for this event. No answer is a no.** The recorder leaves the others out, so nobody is muted and nobody waits for an answer.
2. A person who said no speaks, shows the camera and shares like everybody else. The replay is silent there, and says that some people chose not to be recorded.
3. The notice comes before the answer, at the door or in the room: what is recorded and why, that a machine writes down what is said, who can watch and read, also later, how long the replay and the raw files stay. It has a version. A notice that changed asks again.
4. Our server writes the answer on the media server. The page cannot. After a new connection the page sends it again with the new place. (Superseded by [0101](0101-our-server-tells-the-recorder-who-may-be-stored.md): our server gives the answers to the recorder itself.)
5. The mark "Recorded" is on every screen before the first track is stored, and it goes only after the recorder said that it stopped.
6. A recording needs somebody in the room who can run the session.
7. The proof of a yes is kept with the recording, also after the account is deleted: the time and the version. A no is not kept.
8. The host publishes each replay by hand. A person can take themselves out: their parts and lines go at once, and the film is made again without them while the parts exist. After that, the host has 7 days to cut the passage or to delete the replay. Then the replay goes offline by itself until they do. (Superseded by [0104](0104-a-person-can-take-themselves-out-of-a-replay.md): the replay goes offline at once in both cases, and one that cannot be made again is deleted after the 7 days.)
9. A person who said no, or whom nobody asked, can say "I am in this replay and did not agree". The host has the same 7 days, and can also answer that the person is not in it, with a reason.
10. What was taken out stays out: the list of removals lives outside the backup of the database and is applied again after a restore.

## Consequences

1. The host cannot promise that the replay holds every voice, and reads how many people are in it before and during the recording. (Superseded by [0101](0101-our-server-tells-the-recorder-who-may-be-stored.md), consequence 4: the team reads no number.)
2. A loudspeaker can carry the voice of a person into the microphone of another one. The door says so.
3. A film that was given to somebody outside the platform is out of reach. Members cannot download it.

## Alternatives considered

1. A person who says no only listens: then the no has a price.
2. Mute everybody until they answer: a recording would stop the conversation.
3. A yes in the rules of the community: it is not given for this session, and it cannot be taken back alone.
4. Store the no and the time of each join: it is the list of who came.
