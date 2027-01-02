# Live rooms, recordings and replays design for the Knowii Platform (2026-12-27)

Status: Approved (2026-12-27). Built: R1a (#1930), the media server beside the application, R1b (#1931), a session by the API, R1c (#1932), the booking of the rooms, and R2a (#1933), the form of an event with a live room, the number of cameras, the door and the room on the page of the event, and R2b (#1934), the shared screen, what the team does to a person in the room, a lost connection, a weak connection (6.1), a second device and the end of an access at the door, not yet tried on a real phone; K1a (#1938), the recorder, and the first part of K1b (#1939), the recording of a session with its notice, and what the room says while nothing is recorded (7.3, points 3 to 5), without the new start after a loss, the gap and the check of the length (7.4, points 2 and 3); R4a, R4b and R4c (#1935), the chat of a session, in the room and on the page of the event, and the raised hand; K2a (#1940), the film of a recording and what the people who run the event read about it, and K2b (#1941, ADR 0104), "Take me out", "I did not agree", the list of removals and a newer replay with a later session; V1a (#1936), the replay with its publication; V1b (#1937), a stored film with its player. Tracking issue: #1412, with #1334 (stored video), #1388 (events) and #1835 (cohorts). Decision records: [ADR 0092](../../adr/0092-a-live-room-is-the-place-of-an-event.md) (the room and its session), [ADR 0093](../../adr/0093-a-place-in-a-room-ends-with-the-access.md) (the end of an access), [ADR 0094](../../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md) (the recording), [ADR 0095](../../adr/0095-only-a-person-who-says-yes-is-in-a-recording.md) (the yes of a person) and [ADR 0096](../../adr/0096-a-replay-is-one-film-with-its-transcript-from-any-source.md) (the replay). The small groups (section 18, #2047) are decided since 2027-01-01 and built in part: the first part of G1 (#2048), and G2a (#2049).

A host opens a room on the page of an event. The people see, hear and write to each other there. Afterwards the same page shows the replay and its text. It serves a session of 2 to 30 people. Most sessions have fewer than 10.

Decided by the owner, and respected here:

1. The rooms are inside the platform, with recordings, before the first real community uses it, and in the paid plans only.
2. The recording has to run on the server that exists, without a measure on rented servers. A second server is a later choice of the owner.
3. A person can always join without being recorded. The host publishes each replay. No list of who came is stored.
4. The bar is a world class experience. The scope gets smaller before the quality gets lower.

Every text between quotes is a word of the screen.

## 1. How it fits together

**The platform decides who can be in a room. The media server carries the voices and the pictures. It knows no name and decides nothing.**

```mermaid
flowchart LR
    B["Browser of a member"]
    subgraph app ["The application"]
        P["Policy: who can join, who can run it"]
        S["Session, recording and replay rows"]
        Q["Jobs"]
    end
    subgraph media ["Optional containers"]
        L["Media server (LiveKit)"]
        R["Recorder, then film maker"]
        T["Speech service"]
    end
    B -- "1. may I join?" --> P
    P -- "2. a place for 2 minutes" --> B
    B -- "3. voice, picture, screen" --> L
    P -- "4. remove, mute" --> L
    L -. "look again" .-> Q
    R -- "5. the tracks of those who said yes" --> L
    R -- "6. parts, then one film" --> F["Private files"]
    F -- "7. sound" --> T
    T -- "8. lines of text" --> S
    F -- "9. replay, after publication" --> B
```

An example. Ben hosts "Office hour" on Tuesday at 17:00. At 16:50 he opens the event and presses "Open the room". Ana sees "The room is open", checks her camera and presses "Join". Ben presses "Record". Ana agreed at the door, so she is in the recording. Cem chose "Join without being recorded": everybody hears him, and the replay does not. At 18:00 Ben presses "End for everyone". The film is made while nobody uses a room. At 19:10 Ben reads "The replay is ready to check", watches it and presses "Publish". Everybody who answered "Replay only" is told.

**The words**

| Word       | Meaning                                                                                                                          |
| ---------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Room       | The place of an event where people see and hear each other. An event has a room, an address elsewhere, or a place in the world   |
| Session    | One run of the room, from "Open the room" to its end. An event can have several, for example after a break                       |
| Host       | The member who is named as host of the event. The owner and the admins can run a session too                                     |
| Place      | The right of one person to be in one session on one device.                                                                      |
| Track      | One stream of one person: the microphone, the camera or the shared screen                                                        |
| Recording  | What was stored between "Record" and "Stop". Its files are the **parts**. No person gets them                                    |
| Replay     | What people watch afterwards: one film or one link, with its text. It comes from recordings, from a file or from another service |
| Transcript | The text of a replay, line by line, with the time and the speaker. Captions are the same lines, shown on the film                |
| Notice     | The sentences that say what is recorded, who can watch it and how long it stays. A person reads them before the answer           |

Five questions, and one place that answers each:

| Question                                  | The one place                                                                                                             |
| ----------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| Does this instance have rooms?            | `Features::exists`: built, not switched off, and `ROOMS_URL` is set. A recording needs `RECORDER_URL` and `FILMS_URL` too |
| Can this community open one?              | `Features::allows(community, rooms)`, and `recordings` for a recording                                                    |
| Can this person be in it now?             | `EventPolicy::joinRoom`, for the door and for every later check                                                           |
| Can this person run it?                   | `EventPolicy::runRoom`                                                                                                    |
| Who is in it, and what is recorded there? | The media server and the recorder. Our rows follow their answers                                                          |

## 2. Facts

The code, `main` at `5516430a`:

1. An event lasts 24 hours at most and has one host. "Past" comes from `ends_at` ([ADR 0053](../../adr/0053-events-a-space-type-with-its-own-table.md)). `EventPolicy::viewLocation` says who gets the meeting address (every member who sees the event, or the ones who said Yes). `viewReplay` says who gets the replay link.
2. Every change that ends or shrinks an access calls `App\Support\LiveConnections` ([ADR 0075](../../adr/0075-live-connections-end-with-the-access.md)): 20 classes today, with the end of a dated access (`access:settle`, each minute). It also runs for changes that take no right to a room away: a block, the online status. An answer to an event, its state and a delete do not call it.
3. The storage of a community is a sum over its rows, `StorageUse::of`. A new file asks `StorageUse::reserve` ([ADR 0089](../../adr/0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)), which also tells the managers.
4. The files of a course are private and read through the API ([ADR 0037](../../adr/0037-course-materials.md)). No video. A request holds 55 MB at most. The backup of an instance holds the whole volume of the files.
5. The production stack has no Redis. The update script starts one project from one Compose file and removes every other container of that project.
6. `KnowiiFeature` has the names `rooms` and `recordings`. `recordings` is off with `rooms` today.

Measured on 2026-12-27 on a development machine (LiveKit 1.14.1, simulated people, one Docker network). One processor of a shared cloud server is about 2 to 3.5 times slower (an estimate).

| What                                                                                    | Result                                                                                   |
| --------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- |
| A person is removed                                                                     | Out after 0.03 seconds at most, ten times of ten                                         |
| Media server, 10 cameras and 10 viewers                                                 | 0.2 to 0.7 processor                                                                     |
| Media server, 30 cameras and 30 viewers, one large picture and a few small ones         | 1.6 processors                                                                           |
| Film of the whole room, live, by the recorder of LiveKit                                | 1.5 to 2 processors, up to 2.2 GB of memory. Not beside the application                  |
| **Our recorder: 10 cameras, 10 microphones and a 1080p screen, stored as they are**     | **0.09 processor and 32 MB of memory, for ten minutes, with no hole in a constant tone** |
| The same recorder, stopped by force                                                     | The files play up to about the last two seconds                                          |
| **Film from the parts, 720p, on one processor**: a screen with the speaker              | 7 seconds for each minute, 0.26 GB for an hour                                           |
| The same, nine pictures                                                                 | 20 seconds for each minute, 0.73 GB for an hour                                          |
| Transcript                                                                              | 12 to 15 minutes for an hour of speech, on 2 to 4 processors                             |
| A piece of a private film through our web server (`X-Accel-Redirect`, a `Range` header) | 206 with the right bytes, 404 for the direct address                                     |

Not measured, and tried by the first step, **K0** (section 16): a real browser with picture and sound together, lost packets, silence, a phone that turns, a full hour. The prototype stored the shared screen without the time of each picture, and 4 of about 11,000 pictures did not decode: 7.1 has a rule for both. Not measured either: a cloud server, strict networks, a session of real people.

## 3. The life of a session, at one address

All happens on the page of the event, `/community/{communitySlug}/space/{spaceSlug}/event/{eventSlug}`. The address never changes, so the link in a calendar or a program step is always right.

### 3.1 Before

1. The host chooses "Where" in the form of the event: "Here, in a live room", "At another address" or "In a place". With a room, "A replay will exist" becomes "This session will be recorded", on the same field (`replay_expected`). When the plan of the community has no rooms, the first choice stays visible and says so to the people who can change the plan. "Duplicate" keeps the choice. An event that has its room keeps it, and its form says to the host that the room cannot open. The form of an event with a room of its own size (point 2) says this size, also when the operator lowered `ROOMS_MAX_PEOPLE` since.
2. **Nobody with a "Yes" stands before a closed door.** The form fills in the size: "This room holds 12 people: the host and 11 more." More places than that are refused with these words. An event for the ones who said Yes takes no more answers than that and keeps a place for each of them, and one place is always kept for the people who run the session. In a full one, the first of them who comes takes it. The room of such an event is as large as its Yes answers and the people without a Yes who are in it, up to 100: so a member who says Yes later, or before the operator lowers the size, finds a place too. The door of our server counts the people. The media server keeps the size that a room was made with, so each room is made for 110: the ten more are for participants that nobody sees, as the recorder, and the door never counts them. A member who was removed from the session keeps no place in it. In an event for every member, the page says before: "The first 12 people get in." With a recording: "Everybody can watch the replay."
3. The page says when the room opens and, when it will be recorded: "This session will be recorded. You can join without being recorded." When the storage of the community is full, the host reads it in the form, in the reminder of 1 hour and at "Open the room": "Your storage is full. This session cannot be recorded. Free some space first.", with a link to the largest files.
4. The host opens the room from 60 minutes before the start until 2 hours after the planned end. Outside the slot of the event (section 10), it opens only when the rooms are free: "The rooms are free at 16:30. You can open this one then." The time is in the zone of the person. After the end, free means free for the next 15 minutes.
5. Until then a member reads "The room is not open yet. This page tells you when it opens." At the start time it becomes "Ben is not here yet." The page changes by itself, and "Join" gets a polite announcement, not the focus. After a session that ended before the start: "This session is over. This page tells you when the room opens again."
6. When the plan of the community has no rooms any more, the page says so in the place of the sentence and of "Open the room". The owner and the admins: "The room of this event cannot open: live rooms are in the plan Standard. Choose an address or a place, so that people know where to go.", with "See the plans". The host: "... this community has no live rooms at the moment. Choose an address or a place, or ask the owner or an admin." A member reads no word about the community: "The room cannot open at the moment. The host can choose another place for this event." The answers and the reminders of the event stay.

### 3.2 The door

"Join" opens the door, in the same page. Nothing is sent yet.

1. My own picture, the level of my microphone, "Test the sound", and the choice of the devices. The browser asks for the camera and the microphone only after "Use my camera" or "Use my microphone".
2. Who is there now, by name and picture, and who hosts.
3. The recording, in one block that is never folded:
   - It runs: "This session is recorded: the voices, cameras and shared screens of the people who say yes. Why: so that members who could not come can watch it. A machine on our server writes down what is said. The members who can open this event can watch the replay and read the text. Members who join later can watch it too. The host and the team of the community can also download it. The replay stays until the host deletes it, or until a person takes themselves out and we cannot make it again. The raw files go after 30 days at most. You can stop at any time. You can take yourself out later, under the replay or in your profile. When we cannot make it again without you, for example because the raw files are gone, the whole replay goes." The sentence about the machine shows only when the instance has one. Two buttons of the same size: "Join and be recorded" and "Join without being recorded".
   - It is planned, and nothing runs: the same notice and the same two buttons, and it begins with "The host plans to record this session:". The yes is asked before anything is recorded. In the room, when no recording runs and none is planned, it begins with "A recording of this session holds:". The notice has one version for all of them: a person says yes to what is stored, who can watch it, how long it stays and how they take it back, and that is the same.
   - Below the notice, the link "More about recordings" opens the part of the privacy policy on recordings in a new tab, so nobody loses the door. It names the community that is responsible, the ways to take a yes back, and how long the backups keep a film.
   - It is not planned, or the team said "Not this time" (7.3): one button "Join", and "If the host wants to record, you are asked first."
4. "What you write in the chat stays on the page of the event, for everybody who can open it." When the session is not recorded, "We keep no list of who came." stands before it. Who says yes to a recording is kept.
5. The door remembers on this device: the devices, microphone off, camera off. It never remembers the answer about the recording. An answer belongs to one connection: a second device asks again, and a new connection of the same page sends it again.
6. A refused permission shows the steps for this browser. A device that another program uses is named. A person can always join without both.
7. The session is full: "12 of 12 places are taken." with "Try again". While the page is visible, it looks for a place each 30 seconds, and says "There is a place for you now." The place is kept for three minutes, the time that a place opens the room. Only a press on "Join" goes in: the person can be away from the screen with the camera on. A place that nobody used is free again when the person goes back to the event or closes the page. When the page closes while the person goes in, it can take the three minutes.

From the 9th person on, a person joins with the microphone off. The door says so before.

### 3.3 During, and the end

1. The host has "Leave" and "End for everyone". "Leave" asks when nobody else can run the session: "Nobody else can run this session. It closes 10 minutes after you leave." When a replay is planned, nothing was recorded and nobody said "Not this time", the question says it first, for both ways out: "Nothing was recorded. A replay was planned, and without a recording the members get none, unless you add a link later." When only an earlier session has a recording, for example a test: "This session was not recorded. The replay will have only what you recorded in an earlier session."
2. **A session without a person who can run it**: after 60 seconds the recording stops. After 10 minutes the session ends. Everybody reads the time: "The host left. The room closes at 18:12 unless a host comes back." A host who comes back reads "The recording stopped while you were away." with "Record again".
3. After the planned end, the session goes on as long as the rooms are free. When the slot of another event comes, everybody in the room reads 15 minutes before: "This room closes at 18:20. The rooms are booked after that." It closes then. A new event is booked beside a late session only from 15 minutes later on, so this warning always comes. With several sessions at the same time, only as many close as the slots need, and the one that is over for the longest time closes first. A session ends after `ROOMS_MAX_MINUTES` (240), with a warning 10 minutes before, and never before the end of its own slot: a room that opens 50 minutes early lasts 4 hours and 50 minutes at most.
4. An empty session ends after 5 minutes.
5. Everybody comes back to the page of the event: "This session is over." The people who run it read what happens with the replay (7.5). A member reads "The host plans a replay" when the event promised one and it can still come, and nothing about the film: it can fail, and nobody outside the team waits for a state.

### 3.4 After

The place of the room becomes the place of the replay (section 9): for the people who can publish "The replay is being made", then "The replay is ready to check", and for everybody the player, the text and the chat of the session once it is published.

**The honest end.** 7 days after the end of an event that promised a replay, a page without one says "The replay is not available for this session." The host can say it earlier with "There will be no replay".

**A session that nobody recorded** has no replay to wait for. When it is over, without a recording, a link or a film, the page says nothing about a replay to the members. After "Not this time" (7.3) it says "The replay is not available for this session." The team reads "This session was not recorded, so no replay comes by itself. To give the members one, add its link here." The same is true for an event whose room nobody opened. After a recording to which nobody said yes, the members read nothing too, and the team reads that the recording is empty. A link that is not published changes nothing for the members. When the team deleted the film, the session was recorded all the same. `Event::isWithoutRecording()` holds the rule. An event at another address, or on an instance without a recorder, waits for its link as before.

## 4. Who can do what

`EventPolicy::runRoom` is `EventPolicy::view` and `EventPolicy::update`, for a published event: the host, and the owner and the admins who can see it. `EventPolicy::joinRoom` is `EventPolicy::viewLocation` for a published event. Both also ask "was this person removed from the open session?", and then the answer is no. So a room of a "Yes" event is for the ones who said Yes, and the others read "The room is for the members who answer Yes." This table is an allow list: what is not in it is refused.

| Act                                                       | Owner, admin | Host         | Moderator with "delete content" | Member       | Visitor, outsider           |
| --------------------------------------------------------- | ------------ | ------------ | ------------------------------- | ------------ | --------------------------- |
| Know that the event has a room                            | yes          | yes          | yes                             | yes          | no                          |
| Know if it is open, who is there, what is recorded        | yes          | yes          | `joinRoom`                      | `joinRoom`   | no                          |
| Join, listen, speak, share, write, react                  | yes          | yes          | `joinRoom`                      | `joinRoom`   | no                          |
| Turn their own microphone or camera on                    | yes          | yes          | `joinRoom`                      | `joinRoom`   | no                          |
| Turn the microphone of another person off                 | yes          | yes          | `joinRoom`                      | no           | no                          |
| Turn the microphone of another person on                  | nobody       | nobody       | nobody                          | nobody       | nobody                      |
| End the shared screen of another person                   | yes          | yes          | `joinRoom`                      | no           | no                          |
| Remove a person from the session                          | rank below   | members      | rank below, never the host      | no           | no                          |
| Open the room, end it for everyone                        | yes          | yes          | no                              | no           | no                          |
| Record, stop recording                                    | yes          | yes          | no                              | no           | no                          |
| Say yes or no to being recorded                           | themselves   | themselves   | themselves                      | themselves   | no                          |
| Watch a replay that is not published                      | yes          | yes          | no                              | no           | no                          |
| Upload, publish, take back, correct, delete a replay      | yes          | yes          | no                              | no           | no                          |
| Watch a published replay, read the chat after the session | `viewReplay` | `viewReplay` | `viewReplay`                    | `viewReplay` | no                          |
| Take themselves out of a replay                           | themselves   | themselves   | themselves                      | themselves   | themselves, with an account |

1. **No right to act is in the browser.** The token of a place can send and receive only. To mute or to remove, the page calls our API.
2. A removal by hand asks first and lasts until the end of the session: "Ana cannot come back to this session." The person reads "The team removed you from this session." Until that end, they neither join the session, nor run it, nor act on somebody in it, whoever they are: also the host, or an admin whom the owner removed. Every route of the room answers them 404, with these words while they still see the event.
3. "Rank below" is `CommunityRoles::ranksAbove`. A host who is a member removes only people whose role is member. **Only the owner and the admins remove the host.**
4. A block between two members does not close a room, as it does not hide an event. Their messages in the chat follow the rule of the chat of a space.

### 4.1 A person who loses the access leaves at once

One function does it: `App\Support\Rooms\RoomPlaces::check(session)`. It takes the people who are in the session (the media server says who) and the ones who got a place or were there in the last 12 minutes (a note in the cache, session and account, which then goes). It asks `EventPolicy::joinRoom` for each of them, and removes the ones for whom it is false. The recorder is known by its identity in the row of the recording, and only by it. It is never counted as a person, and the check leaves it.

| When                                          | How                                                                                                                                                                                                                                               |
| --------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| An access changed                             | `LiveConnections` sends the job `CheckRoomPlaces` to the queue `broadcasts` after the commit, one for each open session. Jobs that wait for the same session become one, so a change for a whole community asks only for the people who are there |
| The event changed                             | `AnswerEvent`, `UpdateEvent` (who gets in, another host) and `SetEventState` send the same job. `DeleteEvent`, `DeleteSpace`, `DeleteCommunity` and the removal of the event by the team end the session itself                                   |
| Somebody entered, or the media server says so | The webhook asks for a new check of that session                                                                                                                                                                                                  |
| Each minute                                   | `rooms:settle` checks every open session                                                                                                                                                                                                          |

1. The removal is called also when the person is not in the session. The call makes the earlier tokens of that person for this session worthless, so a place that was given and not used yet does not open.
2. The check asks for the right again and never removes "because something changed". When it took somebody out, it looks once more a second later.
3. **A sign-out, a new password, "Log out other browsers" and a deleted account** end the sign-in of a device, not a right. For these, `LiveConnections` says so, and the job ends every place of the account. The person joins again with "Join" on the device where they are signed in.
4. **When the media server does not answer**, the job tries again after 1, 5 and 15 seconds, then `rooms:settle` each minute until it answers. **When it refuses the call for good**, the session gets a new room under another name, for which nobody holds a place, and the others come back with a new place.
5. `rooms:settle` ends each session of the media server that has no open row here, for example after a cascade.
6. **A place that a program got with an API token** ends also when the token is deleted, expires or loses `rooms:join`.
7. **A person who was removed by hand** does not count as somebody who runs the session. When nobody else who runs it is there, it ends after 10 minutes, as every session without a person who runs it.

## 5. A room belongs to an event only

An event has everything that a session needs: a host, a date, its readers, reminders, a page for the replay, an end. A room of a space has none of them. A quick talk is a new event that starts now, in two fields.

So there is no table of rooms: a room is a mark on the event, and a session is a row. A room of a space can come later as a second owner of the session, one nullable key and a check ([ADR 0014](../../adr/0014-explicit-foreign-keys-instead-of-polymorphic-relations.md)).

## 6. The room on the screen

1. **One view chooses for the person.** A shared screen is large, with the speaker beside it. Without one, the speaker is large. With 2 to 4 people, equal pictures. "Show everybody" gives a grid of 12 at most, and of 4 on a phone. A person can pin one picture, and it stays: for an interpreter of sign language, for example.
2. The large picture changes after two seconds of speech, so a cough moves nothing. A picture without a camera is the avatar and the name.
3. **Seven buttons at the bottom**: microphone, camera, share, raise a hand, chat, more, leave. Each has its word under the icon from 600 px, with the state: "Microphone off".
4. "You are muted" shows when a muted person speaks. Holding the space bar speaks while it is held, when the focus is not in a text field.
5. **The shared screen.** One at a time. A second person who shares reads "Ben is sharing. Share your screen instead?", and any member can take the place that way. Beside the screen stands the speaker, or the person whose picture is kept large. It goes out in one full size, at 15 pictures a second at most, so that small text stays sharp. The sound of a shared browser tab goes with it. A person can enlarge it, on a phone too. The button is there only when the browser can share.
6. **The chat is the chat of the session**, in the parts that the chat of a space has: Markdown, replies in place, reactions, images, links, mentions, reports, deletion by the team. It is open for writing while a session is open, for the people in the room ([ADR 0103](../../adr/0103-the-chat-of-a-session-belongs-to-the-event.md)). It opens beside the pictures, under them on an upright phone, and over them where large text leaves no room for both. A person who shares a screen reads the last three messages in its card and hears a soft sound. Afterwards it stays on the page of the event, folded, for everybody in `viewReplay`: from the first message on, with a line for each session. A link to a message opens it there. What a person typed when the session ended stays on the page for them, to copy. It is not the comments: a comment tells the host and stays as an answer to the event, and "can you hear me?" is neither.
7. **A raised hand** has an order, by the time of our server. Everybody sees it on the picture and in the list of the people. The people who run or moderate the session see the line, "1. Ana, 2. Cem", on top of that list, and lower one hand or all of them. A hand that came after the last one they saw stays up. A person who shares their screen has the first three in the card in its place. The hand goes with the place of the person: it is still up after a lost connection or on another device, and "Leave", a removal, the end of the access and the end of the session take it away. Nothing lowers it by itself. A person who spoke for five seconds with the hand up, without a pause of three, is asked one time, in the next pause: "You spoke, and your hand is still up." A page that lowered it would take the place of somebody who only said "I cannot hear you". Six reactions pass over the picture for some seconds and are stored nowhere.
8. **Another page.** The room goes on when the person opens another page of the platform: it becomes a small window in a corner, with the speaker, microphone, camera and "Back to the room". Until slice R3, the page asks "Leave the session?" and opens links in a new tab. After a full reload, the page offers "Come back to the session".
9. **A phone** has the picture, the four first buttons and "More". The screen stays on. A call or a change of app stops the camera and often the microphone: the page takes them again when it is visible, and says "Nobody hears you" until it works.
10. **A bad network.** The sound comes first. The pictures get smaller, then stop, the own picture last: "Your connection is weak. We stopped the pictures to keep the sound." A network that lets nothing through: "Your network blocks the session. Try your phone with mobile data." How, and what was measured: 6.1.
11. **A lost connection.** The room stays on the screen with "Connecting again". A change from Wi-Fi to the mobile network keeps the session. The time counts from these words on, by the clock of the wall. Up to 15 seconds, also after a restart of the media server, everything that was on comes back: "You are connected again. Your microphone is on.", and somebody hears the person only after these words. Up to 60 seconds the person and the camera come back: "You are connected again. Your microphone is off." After 60 seconds: "You are not connected." with "Join again", and the door turns no microphone on. A full new connection takes a new place, and the page sends the answer about the recording with it: a muted person stays muted, and who said yes is in the recording again.
12. **A second device.** A person has one place. The second device asks "You are in this session on another device. Move it here?" and the question of the recording. The first one then says "You went on with another device." and never joins again by itself. A device that stays at the door changes nothing for a person who said yes on both: the first one stays in the recording. A no on one device counts at once for each of them, and a device that comes in after it asks again.
13. Leaving stops the camera before the page changes.

A clickable prototype of the door and the room comes before the build of slice R2a, with real people on two phones.

### 6.1 A weak connection

1. **What the browser and the media server do by themselves.** They make a camera smaller when the line is slow, and a picture that goes off the screen comes no more. They never stop a picture for the sound. The media server has a setting for it (`allow_pause`). In a trial with 6 people on 500, 250 and 100 kbit/s the sound was not better with it, so it stays off. A shared screen has one size only, so nothing makes it smaller.
2. **The page listens.** Each second it reads how much of a voice the browser had to invent. When more than 5 % is invented in two of three seconds, one more thing stops: the small pictures, then the large one, then the shared screen, then the own camera. After each step it waits 2 seconds, because the line needs them to get empty. A step that has nothing to stop is passed over. **Only the own line counts**: a voice also breaks when the person who speaks has a weak line, and then nothing stops for the others. The own line is the cause when each packet waits in it (0.2 seconds longer than at its best, there and back), when nothing at all comes for 4 seconds, or when what the other people send does not come whole either. When nobody can say it, because only one person sends something, the page waits up to 6 seconds for the measure of the browser, and brings nothing back meanwhile.
3. **It comes back in the other order, one thing at a time**, after 10 seconds with a whole sound on a line that is not full. When the sound breaks within a minute after that, or the line is full for 5 seconds, this thing came too early: it stops again, and waits twice as long the next time, 2 minutes at most. So a room in which nobody speaks does not fill the line either, and the connection does not break off. After 5 good minutes, the page forgets it.
4. **The words: one message about the line at a time**, for the eye and for a screen reader in the same second. The first of these that is true stands on the page:

   | What is true                                                                                 | What the page says                                                                                                              |
   | -------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
   | Nothing at all came for 4 seconds                                                            | "Nothing comes through at the moment. We keep trying."                                                                          |
   | The microphone is on and gives sound, and nothing of it goes out for 5 seconds               | "The others do not hear you. If this stays, leave and join again." It goes 3 seconds after the voice goes out again             |
   | The page stopped pictures                                                                    | "Your connection is weak. We stopped some pictures to keep the sound.", or "the pictures" when no other person is seen any more |
   | The line is full for 5 seconds, and pictures of people with a good line stand still          | "Your connection is weak. Some pictures do not come."                                                                           |
   | More than 5 % of the own voice does not reach the media server, for 10 seconds               | "The others may not hear you well." It goes after 10 good seconds                                                               |
   | A voice breaks for 10 seconds, each packet of it came, and the person who speaks is not weak | "This device is very busy. To help it, stop the pictures or close other programs.", with the button "Stop the pictures"         |

   The same message does not come again within 2 minutes. "Connecting again" says more than each of them, and then only the one about the stopped pictures stays. None of them takes the place of another message of the room, as the one about a recording that begins. The message about the stopped pictures stays for 20 seconds after everything is back, or longer when the connection goes up and down. Then comes "Your connection is good again. The pictures are back." In place of a shared screen stands "We stopped this picture to keep the sound. It comes back by itself."

5. **Nobody looks frozen.** A picture that stopped is the avatar and the name, and a screen reader reads "picture stopped". The same is true for the picture of another person that shows less than 2 pictures a second for 3 seconds, because their connection is weak. It is back when it moves again. The sign for a weak connection stands beside the name, with its words, and a small picture has "!" beside the sign. When the page stops the own camera, the others see a camera that is off.
6. **"Stop the pictures"** is a switch in "More", for a person who pays for their data or has a slow computer. They see no pictures and send none, and their shared screen ends. No picture comes over their line, also after a lost connection or when somebody new comes in. It holds until they turn it off or the session is over for them. What the line had stopped before comes back one at a time after it, because a line without pictures does not say if it has room for them. After 5 minutes the page knows nothing about the line any more, and everything comes back at once. After it, the camera stays off until they turn it on. It takes the place of "Save data" (section 17).
7. **"Your network blocks the session"** comes only when the browser found no way, and our server says at this moment that the media server answers. A second sentence says what the page tried: "Our server reaches the rooms, and your browser does not." or "We reached the rooms, and no sound and no picture came through." While the media server is away, the door says that the rooms do not answer.
8. **What the others hear** of this person, the page learns from the media server, which counts what does not arrive of the own voice. When nothing goes out at all, the media server has nothing to count: the browser says then that the microphone gives sound and that no packet of it leaves. A microphone that gives nothing is not meant, and in a browser that does not measure what a microphone gives, the page says nothing about it. The browser keeps the own sound before the own pictures by itself, so nothing stops for it. A computer that is very busy breaks the sound too. The page says so, and nothing about the connection. A browser that is so busy that it looks late at its own line does not blame the line either.
9. **The recording** goes on: [the recorder](../../architecture/recorder.md) says what a weak connection means for the files and the film.

**What was measured** (2026-12-31). A media server 1.14.1 with the settings of `compose.media.yaml`, and Chrome in containers, on one computer that did other work too. The line of one person was made slow in both directions with `tc netem` for about 25 seconds, and was good again after it. In each cell: the part of the voice that the browser had to invent in the first 10 seconds and after them, what stood on the screen for most of the time after these 10 seconds, and how long after the end of the weak line everything was back. The cells of 6 people on 500, 250 and 100 kbit/s and with 15 % lost, and of 12 people on 500 and 250 kbit/s, are from 2027-01-01, after the page began to count only the own line.

| The line        | 2 people                       | 6 people                          | 12 people                                              |
| --------------- | ------------------------------ | --------------------------------- | ------------------------------------------------------ |
| 1,000 kbit/s    | 0.1 %, 0.0 %. All              | 0.1 %, 0.0 %. All                 | 8.4 %, 1.3 %. All                                      |
| 500 kbit/s      | 0.4 %, 0.1 %. All              | 2.0 %, 0.2 %. Large and own. 8 s  | 0.8 %, 0.0 %. Large and own, small half the time. 13 s |
| 250 kbit/s      | 3.4 %, 0.2 %. All              | 2.1 %, 0.0 %. Large and own. 11 s | 2.1 %, 0.0 %. Own. 9 s                                 |
| 100 kbit/s      | 11.2 %, 4.4 %. Own, slow. 16 s | 5.4 %, 1.4 %. None. 41 s          | 22.3 %, 8.8 %. None. 36 s                              |
| 5 % is lost     | 0.1 %, 0.1 %. All              | 0.2 %, 0.7 %. All                 | 1.8 %, 0.6 %. All                                      |
| 15 % is lost    | 2.2 %, 1.7 %. All              | 1.6 %, 1.4 %. Large and own. 8 s  | 2.2 %, 2.4 %. Own, large half the time. 12 s           |
| 300 ms of delay | 0.0 %, 0.0 %. All              | 0.3 %, 0.0 %. All                 | 2.2 %, 0.3 %. All                                      |

- **The sound is whole down to 250 kbit/s for 6 people, and to 500 for 12.** On 100 kbit/s people understand each other, with holes. The first seconds are the worst: the line is full of pictures until the page stopped them.
- **What the others hear** of this person: 0.6 % invented at most after the first 10 seconds, on each of these lines, and 1.6 % with 15 % lost.
- **Before this change**, with 6 people: on 250 kbit/s the voice was invented by 8.9 % and then 4.4 %, and all five pictures of the others stood still. On 100 kbit/s by 24.8 % and 5.3 %, the others heard this person worse (3.5 % in place of 0.6 %), and the connection broke off after 26 seconds. On the other five lines the voice was as whole as now.
- **A shared screen** with 6 people stood all the time on 1,000 and 500 kbit/s, and half of the time on 250. The computer was busy in these three runs, so their sound says little.
- **Up and down**, 250 kbit/s three times for about 17 seconds within 2 minutes: the words came once.
- **When much is lost, fewer pictures do not help.** With 15 % lost the voice was as good before, and the pictures moved on. A voice breaks there by about 3 % in most seconds and by 7 or 8 % in some. That is close to the limit of 5 %, so the page sometimes stops pictures for nothing. A higher limit would not notice a line of 250 kbit/s, which stays between 5 and 9 %. To look at again with a real phone.

**A camera of 1280 by 720 for up to 4 people: no.** Measured on 2026-12-29 with films of people in a call. With 2 people, one sends 2.4 Mbit/s in place of 0.7, the computer works 15 ms for each picture in place of 7 (the limit that we set before was 12, because a small laptop is about three times slower), and the media server takes 0.12 processor in place of 0.05. With 4 people in a window of 1920 px, each one gets 4.4 Mbit/s in place of 1.5. In a window of 1280 px the four pictures are too small for it, and the larger one is not even sent: we measured that again with 4 people, 0.7 Mbit/s up and 1.5 down for both. It looks a little sharper, and a weak connection begins much earlier.

## 7. The recording

### 7.1 The way, and why

| Way                                                                      | On the server that exists                                                                                   | Quality of the replay                                                                                                                       |
| ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| (a) A film of the whole room, live, by the recorder of LiveKit           | No. 1.5 to 2 processors measured, 4 advised by its makers, up to 2.2 GB of memory, a browser and Redis      | As the room looked, some seconds after the end. When processors are missing, the film ends early                                            |
| **(b) The tracks as they are, by a small recorder of ours. Then a film** | **Yes. 0.09 processor measured for a session of 10. The film takes one processor, when no session is open** | A quiet picture: the shared screen, the speakers, the names. Ready about half an hour to an hour and a quarter after the end, for each hour |

**The choice is (b)**, and K0 proves it with real browsers before anything is built on it. During the session the server only copies. The heavy work comes when the server is quiet, and it can be done again. ADR 0094 compares six more ways, and says what happens when K0 fails.

What it costs: the replay comes later, without reactions, hands or the grid, and a camera is at most 640 by 360 in it (K0 compares 1280 by 720 for 4 people). What it gives that (a) cannot: a person can be left out without cutting the others, the film can be made again without somebody, and each voice has its own file for the transcript.

**The recorder** enters the room as a hidden participant with the official library of LiveKit for Go, chooses the tracks of the people who said yes, and writes what arrives. It does not decode, so it is small.

1. Every track is stored in a container that holds the time of each picture (Matroska), H.264 too. The times of all tracks are brought to one clock with the reports of the senders, and only a report moves that clock. A track without a report starts with the arrival of its packets, and goes over when two reports agree.
2. A sound waits 0.8 seconds before it is written: K0 showed that a browser stops the count of a sound that is off, or lets it jump.
3. A lost packet can still come for 1.5 seconds. Then the recorder asks for a new full picture, and stores no picture until it comes. A picture that changes its size (a phone that turns, a window that is resized) starts a new file.
4. Its list and its files are our format, described in [recorder.md](../../architecture/recorder.md). The application knows only `start`, `store`, `state`, `stop` and the list, so another recorder that writes the same list can take its place. `start` enters the room, and `store` begins to store: the mark comes between the two.

**What gives way, in this order: a session, then the application, then the film, then the text.** When a session opens, the film and the text stop at once and go on later where they were. `rooms:settle` checks it. Only one of the two runs at a time. After 2 hours of waiting the film may run beside a session, with the lowest weight. The text never does. After a restart of the server, both go on by themselves. An estimate: 15 to 25 minutes for an hour with a shared screen, 40 to 70 minutes with many pictures.

### 7.2 Yes, no, and the notice

**A track is stored only while its person has said yes for this event. No answer is a no.**

1. The answer comes from the door, or from a question in the room: when the host presses "Record" and the recording was not announced, or when a person joined before it, each person gets "Ben wants to record this session", the notice, "Be in the recording" and "Stay without being recorded". Until the answer, the person is not recorded. To close the question without a button is no answer. It stays easy to find: "Be in the recording" in "More", and the line "You are not in it."
2. The host reads "The people who said yes are in the recording.", without a number and without a name: a number that changes when a person comes in would say what that person answered. When nobody said yes: "Nobody is in the recording. Go on without it, or record your own voice and screen." Before the publication the host sees who is in the replay (7.6).
3. **A person who said no takes part like everybody else.** They speak, and the replay is silent then. The door says the limit of it: "When somebody uses loudspeakers, their microphone can pick up your voice." The replay says "Some people chose not to be recorded." when somebody was in the room while it recorded and had no yes at the end of their place. Our server decides this from its own answers, and keeps one yes or no for the recording, without a name and without a number. The recorder says nothing about people who are not stored.
4. A person changes the answer at any moment, in "More": "Stop recording me" works at once. The page sends nothing of the person until the recorder confirmed that it does not store them. "Leave" closes the camera and the microphone on the page at once, also when our server or the recorder does not answer. What was stored before stays until they take themselves out (7.6).
5. The screen that a person shares follows the same answer. A person who said no reads before they share: "Your screen will not be in the recording." A shared screen can show the room itself. So while a recording runs, the page of a person who said yes and shares shows the names of the others and not their pictures, with letters in place of the photos of their profiles. The person reads why before the pictures close, and they come back by themselves when the sharing or the recording stops.
6. **Our server gives the recorder the list of who may be stored** ([ADR 0101](../../adr/0101-our-server-tells-the-recorder-who-may-be-stored.md)). Who is not in it is not stored. The recorder answers after the files of the others are closed, and only then the page says "You are not in the recording any more." Nothing of an answer is on the media server, so nobody in the room can read the answer of somebody else.
7. The proof of a yes is a row of `recording_people`: the time, and the version of the notice. A no is stored nowhere after the session.

### 7.3 Start, stop, and the mark

1. "Record" says what will happen, then a countdown of 5 seconds for everybody. The recorder enters the room during the countdown (`start`) and gets the first list of who may be stored, then the mark "Recorded" is on the screen of everybody, and only then the first track is stored (`store`). It is a word with a sign, in the room, in the full view of a shared screen, in the small window and at the door. In the room it is a button that opens the own part (7.2, point 1), and it says "Recorded, not you" to a person who is not in the recording. While the question waits, the tab of the browser has its title.
2. A sound and an announcement tell the start and the stop. For the eyes, a line says for some seconds that the recording stopped.
3. **Not recorded yet.** While a replay is planned and nothing runs, everybody reads "Not recorded yet" in the place of the mark. After a recording of this event, also in an earlier session, it is "Not recorded now". When the team said "Not this time", or nobody can record at this moment, it is "Not recorded". There is one mark at most, and a screen reader says each change once. A page that is "Connecting again" says nothing about it, because a recording can begin meanwhile. The people who can record have a large "Record" beside it, also on a phone, and then it is not in the bar or in "More". Nothing records by itself: a person presses.
4. **The reminder.** One minute after the first two people are together, and nothing runs: "Nothing is recorded yet, and a replay is planned.", with "Record" and "Not this time". After a recording of an earlier session, for example a test, it is "This session is not recorded yet, and a replay is planned." It stays until one of them is pressed, and comes one time in a session. One person of the team reads it: the host, or another one without the host. It does not come while another message waits for an answer, and a recording that did not begin asks the same in its own line. A person who comes back to the session finds it again. "Not this time" is kept with the session, without a name (`room_sessions.recording_skipped_at`), and the next "Record" takes it back.
5. **Why nobody can record** is said before the press: to the people who run the session, in a line of the room. `rooms:settle` asks the recorder each minute while a session is open, and the page reads what it said last, so to read the room asks the recorder nothing. The others read "Not recorded" then, and never "yet".
6. The mark goes when the recorder says that it stopped. A mark without a recording is possible for a moment, a recording without a mark is not. After "Stop recording", the button says "Stopping" until then. At the end, our server notes whether the replay says "Some people chose not to be recorded." (7.2, point 3).
7. "Stop recording" and "Record" again make a second recording. The film holds all of them, one after the other.
8. The recording stops by itself: at the end of the session, 60 seconds after the last person who can run it left, and when the disk of the server has less than `MEDIA_MIN_FREE_GB` (5) left. The host then reads why. The recorder also stops when the application did not ask for it during 4 minutes, because then nobody can stop it.
9. **A no that nobody could confirm** ends the recording. Its row keeps the moment of the first one, without a name (`unconfirmed_at`), and the film ends there (K2a). Nothing uses the raw files after it. The person who said it read that we could not take them out yet. When the recording stopped and our server has the answer, they read that nothing more of them is recorded, until they close the line.

### 7.4 What can go wrong while it runs

1. **Our server asks, the recorder answers.** `rooms:settle` asks each minute, and the webhook "the recorder left" asks at once.
2. A recorder that stopped by force leaves files that play to about the last two seconds. The recording gets the state `lost`, and a new one starts by itself with the same answers. The host reads "The recording has a gap of 40 seconds." A gap can take up to 2 minutes.
3. The recorder writes in a list what it stores, with its times. After the session, the list is compared with the time between "Record" and "Stop". The files alone say too little: silence sends almost nothing. A difference above 10 seconds is told to the host: "The recording holds 58 of 60 minutes. A part from 17:32 is missing."
4. The recorder does not come into the room in 15 seconds: "The recording did not start. The session goes on." with "Try again". The mark never showed.

### 7.5 The film

1. A film is H.264 and AAC in an MP4 of 1280 by 720 at 15 pictures a second, which every browser plays.
2. The layout is computed from the list: the shared screen with the speaker in a corner. Without a screen, the people who spoke in the last minute, four at most. A speaker without a stored camera, or whose camera sends nothing for more than 2 seconds, is a card with the name. A picture stays 3 seconds at least.
3. The film is made in pieces of one layout each, then joined. A second try goes on with the pieces that are missing.
4. The states that the host sees. After three tries that failed, "Try again" stays for the life of the parts:

| State       | The words                                                                                                                                                                                                                                                                          |
| ----------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `uploading` | "Uploading: 214 of 512 MB." With "Go on" after a lost connection, and "Cancel"                                                                                                                                                                                                     |
| `waiting`   | "We make the replay when the live rooms are quiet. You do not have to wait here." No time: nobody knows it. When something does not work, the reason: "There is too little space for the replay at the moment. We try again by ourselves. The recording is safe until 23 January." |
| `making`    | "The replay is being made: 40 %. You do not have to wait here." At 100 %: "The replay is made. We store it now."                                                                                                                                                                   |
| `ready`     | "The replay is ready to check." With "Publish", once the event is over, and what the members read now. When more than 10 seconds or 2 % are missing: "For about 3 minutes, a voice or a picture is missing in the film."                                                           |
| `failed`    | "The replay could not be made. The recording is safe until 23 January, so you can try again." With "Try again". Or why there will be none: the recording has nothing that we can use, or its time is over. With "Remove"                                                           |
| `none`      | "There is no replay for this session."                                                                                                                                                                                                                                             |

Before the first state, while the files of the session are looked at: "We look at the recording of this session now. Its replay comes next if there is something in it. You do not have to wait here." When nobody said yes, there is no state, and the host reads why there is no replay, with a place for a link.

The day is the last whole day before the first files go, in the zone of the reader: files that go on 24 January at 09:00 are safe until 23 January. On the last day no day is named.

A cancelled event keeps its film. The host can download and delete it, and reads: "The event is cancelled, so members do not see it. When the event is published again, the replay is as it was." "Delete the replay" says that the film and everything that was recorded at the event go for good.

A link stays when the session is recorded, and the host reads: "This session was recorded too. Remove the link to use the recording in its place." It comes once something is in the recording.

A published replay is `ready` with a date of publication. The transcript has its own state (section 8) and never holds the film back.

A film never changes its parts. The new file is checked (it opens, it has sound, its length is right by 2 seconds) before the row points to it, and only then the old film goes.

### 7.6 How long it stays, and who takes something out

| What                                 | How long                                                                                                         |
| ------------------------------------ | ---------------------------------------------------------------------------------------------------------------- |
| The parts                            | `RETENTION_RECORDING_PARTS_DAYS` (30) after the end of the session. **They are never in a backup**               |
| The film, its text and the chat      | With the event, or until the host deletes them. The backups keep the film until they expire, as every other file |
| The row of a person in the recording | With the recording                                                                                               |
| The list of what was taken out       | As long as the oldest backup (`backups_longest`). It holds identifiers and times only (point 9)                  |
| An upload that nobody finished       | 24 hours                                                                                                         |
| Hands, reactions, who is in the room | They are never stored. The notes of 4.1 and of the hands are in the cache, for 12 minutes                        |

1. The parts, the pieces of a film and the pieces of an upload are on a volume of their own, `media-work`, outside the folder that the guide for backups names. Only a film that is finished goes to the disk of the replays.
2. **"Take me out"** is on the replay for a person who is in it. While the parts exist: their tracks and their lines go at once, the replay is offline, the film is made again without them, and it is published again by itself, or by a person when nobody has watched a session of it. The whole decision, with who can do it, is [ADR 0104](../../adr/0104-a-person-can-take-themselves-out-of-a-replay.md).
3. After that: their lines go at once, and **the replay is offline at once too**. The host has 7 days to cut the passage with another tool (later with "Cut a passage", from one time to another, picture, sound and text). **Then the replay is deleted by itself.** The person reads that date.
4. The host sees before the publication who is in the replay, by name (`replay_people`, from the order that made the film). Nobody else reads a name or a number.
5. Deleting a replay deletes the film, the parts and the text at once. The delete of an event, a space or a community does the same (`ContentFiles`, with a new `ofEvent`), and the question before it names the replay. It stops the recorder first, and goes on when it does not answer. `rooms:settle` deletes each folder of `media-work` that has no row and is older than 10 minutes.
6. A person who leaves the community stays in a film, as their posts stay. A deleted account becomes "Deleted member" in the text, and its parts go. Before the deletion, the page asks a person who is in a film: "Take me out" or "Leave me in them". A person finds every recording that they said yes to on their profile, also in a community that they left.
7. A report about the event covers its replay.
8. **"I am in this replay and did not agree"** is on each replay with a film of a recording or of a file, for each member who can watch it. A voice can come through the loudspeaker of somebody else, and a file of another tool asked nobody here. The person gives the time in the film, and can add a sentence. The host gets it as a request and has 7 days, with the replay online: it is a claim. They take a person out, delete the replay, or say "This person is not in it", with a reason that the person reads. Without an answer the replay goes offline until they answer. That answer closes the request, and the person can report the replay. One open request for each person and each replay. The team reads who asks, and no other member does.
9. **What was taken out stays out after a restore.** Each "Take me out", each replay that was deleted while its event stayed, each answer to "I did not agree" and each account that was deleted writes a small file outside the database: identifiers, choices and the time. A passage that was cut gets one too, when K3 builds it. A restore takes the newest ones, whatever day the database is from. `removals:apply` does each of them again at every start, before the site opens. A line changes only what was there at its time, so it gives the same result when it runs twice.
10. **Once a year, the host looks at the old replays.** The host reads which replays are older than 2 years, with "Keep" and "Delete" for each one. "Keep" asks again a year later. Nothing is deleted without an answer.

### 7.7 The storage of the community

1. The parts and the films count in the sum: `recordings.size_bytes` and `replays.size_bytes`, a new kind `replays` in `StorageUse`, in the list of the largest files, in `storage:compare` and in `ContentFiles`.
2. An hour takes 3.6 GB of parts with ten simulated cameras and a screen, about 0.3 GB for each camera and 0.7 GB for the screen. The film takes 0.3 to 0.8 GB.
3. An upload asks `StorageUse::reserve`, as every new file. A recording and its film use a second function, `StorageUse::record`: it writes the size and tells the managers, and it never refuses. So **the limit of the community never stops a recording that runs**, and the film of it is always made. The community can go over its limit by one recording. The next new file is refused.
4. "Record" is refused only when the community is full already. When the room that is left looks shorter than the session, the host reads "There is room for about 20 minutes." and can go on.
5. **The disk of the server is another thing.** The films are on a private disk of their own, `replays` (`storage/app/replays`), apart from the uploads, so that V5 can move them alone. Every writer of large files asks `MediaDisk::assertRoom(bytes)` before it starts: an upload for two times its size, a film for two times its estimated size. It refuses when less than 15 GB would stay free: "The server has not enough space for this film. Ask the person who runs the instance." The health check warns the operator at the same number, when `recordings` is on or a film is stored. Only a recording goes on, down to the 5 GB of 7.3.
6. **A server has a disk of its own size, and the operator sets the limits below it.** The films of several communities need a storage service (`REPLAYS_DISK`). Slice V5 brings it, before the instance sells storage in the size of the plans.

## 8. The transcript and the captions

1. **One line** has a start, an end, a speaker and a text. The lines are the transcript and the captions (WebVTT). There is no second copy.
2. A transcript comes from a machine (the speech service) or from a file (`.vtt` or `.srt`) that the host uploads. A file gives the names as they are in it.
3. The speech service runs on the server of the instance, without a connection to another company. The first model is Parakeet TDT 0.6B v3 (25 European languages, times for each word, CC BY 4.0). It is behind an interface.
4. A session has one sound file for each person, so the name of the speaker is known. **No voice is compared with another one.** The lines of a film from a file have no name, and the host can add names.
5. It runs after the film, with 2 processors, and gives way as 7.1 says. An estimate: 15 to 45 minutes for an hour of speech.
6. The state is beside the film: "The text is being written", "The text is ready", "The text could not be written: this language is not known", with "Try again" and the choice of the language.
7. **Correction.** The people who can publish press "Edit the text": one field for each line, the film plays from the line, and a save sends the lines that changed. A corrected line is never overwritten: "Write the text again" asks first.
8. The text says how it was made: "A machine wrote this text. It can hold mistakes." After a check: "Checked by Ben."
9. A session without any speech says "No speech found".

## 9. The replay page needs no room

A replay is the same thing for the reader, wherever it comes from.

| Source                                                | What the host does                      | What the members get                           |
| ----------------------------------------------------- | --------------------------------------- | ---------------------------------------------- |
| A recording of a room                                 | "Publish"                               | Film, captions, text, names, chat              |
| A file of another tool (MP4 with H.264 and AAC first) | Chooses the file, watches it, "Publish" | Film, captions, text                           |
| A link (YouTube, Vimeo or another address), as today  | Pastes the link. It shows at once       | The player or the link, and the text of a file |

1. An event has one replay. A new source replaces the old one after a question. When a session is recorded after the film, the host can make a newer one, look at it and publish it in the place of the old one ([ADR 0104](../../adr/0104-a-person-can-take-themselves-out-of-a-replay.md), point 19).
2. **An upload** goes in pieces of 8 MB through the API, so it stays inside the limits of a request, shows its progress and goes on after a lost connection or a reload. The first request names the whole size, and `StorageUse::reserve` takes it in one step. A piece beyond it is refused. The pieces have a limit of requests of their own, 120 a minute. `REPLAY_MAX_GB` (10) limits one file.
3. With the service `films`, the file is checked and made smaller when it is not H.264 with AAC, larger than 1080p or above 3 Mbit/s. The film that people watch then replaces the file that was sent, and the row keeps the larger size until the old file is gone. Without the service, only an MP4 passes, and it stays as it is.
4. **The files are private.** `GET .../replay/film` asks `viewReplay` for each request. On the local disk, the web server then sends the file with `X-Accel-Redirect`, which holds no PHP process and answers a part of a file. The image does it (`REPLAYS_SENT_BY=web-server`), and the guide has the block for nginx. The address inside the web server holds the name of the file only, and it reaches nothing outside the folder of the films. Without the setting, the application sends the film itself, in parts of 2 MB when the player names no end. One person can ask for 300 parts a minute. On a storage service, a signed address of 5 minutes follows, and the player asks for a new one when it needs it. A job of the application copies a finished film there, because `films` has no way to the internet.
5. The player has play, a bar with the time, captions, speed, volume, full screen, and "Go on at 24:10" on this device. The controls are below the picture and never cover it. The place in a film stays in the browser: 100 films, 90 days, and it goes at the sign-out. The text is beside the film from 960 px and below it on a phone. It follows the film until the person scrolls, and a press on a line goes there.
6. The download of a film ("Download the film") is for the people who can publish: a film with the voices of others stays on its page.
7. The plan: a stored film, its text by a machine and a recording need `recordings`. A link and its text from a file need no plan, as today. So `recordings` does not need `rooms`. It is a feature that exists with the first slice that lets a host make or send a film (K1b or V3a). A film that is stored can be watched whatever the plan says.

## 10. The containers

An operator who wants none of this has no new container, port, header, script or button. **`compose.media.yaml` is a project of its own**, `<project>-media`, which joins the network and the volumes of the application by name. It has a folder and an `.env` of its own: the trial of R1a showed that the `COMPOSE_PROJECT_NAME` in the `.env` of the application wins over the name in the file. The volume `media-work` and the network `media`, which has no way out, come with `compose.production.yaml`, because the application uses both. The recorder is on that network only: it reaches the media server and the application, and nothing else. The media server is on both networks and tells its address inside too (`advertise_internal_ip`), and its relay leads to no address inside: the CI job "Rooms" checks it. An update of the application never touches it, and a session goes on during one.

| Service    | Profile      | Setting that turns it on | What it is                                           | Limits and weight                        |
| ---------- | ------------ | ------------------------ | ---------------------------------------------------- | ---------------------------------------- |
| `livekit`  | `rooms`      | `ROOMS_URL`              | The media server, version pinned                     | 2 processors, 1 GB, `cpu_shares: 2048`   |
| `recorder` | `recordings` | `RECORDER_URL`           | Our image `knowii-media`, the recorder               | 0.5 processor, 256 MB, the normal weight |
| `films`    | `films`      | `FILMS_URL`              | The same image, FFmpeg behind a small HTTP interface | 1 processor, 1 GB, `cpu_shares: 2`       |
| `speech`   | `speech`     | `SPEECH_URL`             | The speech model behind a small HTTP interface       | 2 processors, 3 GB, `cpu_shares: 2`      |

The weight is on the container, because a priority inside a container counts only there. No service needs Redis. The last three have no published port, and accept the application only (`MEDIA_SECRET`). The application gives the recorder a token that is ready to use, for one session. The secret of the media server stays with the application.

**What our server asks of the media server** is one contract, `App\Contracts\Rooms\MediaServer`, with a client of our own over HTTP and JSON: make a room, end it, list the rooms, list the people, remove, mute, say what a person may send, ask the time, sign a place. A place is a signed token of 2 minutes for one session and one person, with the cuid as the only name. The media server takes it for one minute more, for the clock of another server, so a place that is not used yet counts as a person for 3 minutes, and for nobody any more when the person gives it back. Nobody can open a room there but our server (`room.auto_create: false`). `departure_timeout` is 300, so that 3.3 decides when an empty session ends, and its log level is `fatal`: the trial of R1a showed the cuid of a person at every other level. So the health check says what is wrong, and an operator raises the level for a short time only.

**Ports**

| Port     | For                                                                                         |
| -------- | ------------------------------------------------------------------------------------------- |
| 443 TCP  | The connection of the page, through the proxy, on a name of its own (`rooms.example.org`)   |
| 7882 UDP | All voices and pictures                                                                     |
| 7881 TCP | The same, for a network that blocks UDP                                                     |
| 443 UDP  | The relay of the media server, for strict networks. It is free when the proxy has no HTTP/3 |

A few company networks let only TCP on port 443 through. On one server the proxy has that port, so these people read the sentence of 6, point 10. A second server, or a second address, closes this gap, with the relay over TCP: the trial of R1a showed that the media server gives the browsers port 443 for it, whatever port it listens on, so another port is of no use. The relay works only when the ports are on the public address of the server itself. The relay is on, so that no browser asks another company for its address. The name of the rooms points to the server itself: a content network does not carry this traffic.

**Headers.** With `ROOMS_URL`: `connect-src` gets the `wss://` and the `https://` form of it, and the permissions `display-capture` and `screen-wake-lock` open for the site. The client of LiveKit is in our build and loads with the room only.

**The settings**

| Setting                                   | Default       | Meaning                                                                                                                                                               |
| ----------------------------------------- | ------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ROOMS_URL`, `ROOMS_API_URL`              | Empty         | The public address, and the internal one                                                                                                                              |
| `ROOMS_API_KEY`, `ROOMS_API_SECRET`       | Empty         | 32 characters at least for the secret. An address without them stops the start                                                                                        |
| `ROOMS_MAX_PEOPLE`                        | 12            | In one session                                                                                                                                                        |
| `ROOMS_MAX_CAMERAS`                       | 12            | In one session. Our server gives the right to send a camera. The next person reads "12 cameras are on, and that is the most. You can still speak and see the others." |
| `ROOMS_MAX_SESSIONS`                      | 1             | Planned at the same time on the instance                                                                                                                              |
| `ROOMS_MAX_MINUTES`                       | 240           | One session, and one slot. 30 at least                                                                                                                                |
| `ROOMS_MAX_BOOKED`                        | 30            | Future slots of one community                                                                                                                                         |
| `RECORDER_URL`, `FILMS_URL`, `SPEECH_URL` | Empty         | The three services                                                                                                                                                    |
| `MEDIA_SECRET`, `MEDIA_MIN_FREE_GB`       | Empty, 5      | Their secret, and where a recording that runs ends: 1 to 14 GB                                                                                                        |
| `REPLAYS_SENT_BY`                         | Empty         | `web-server` when it sends the films. The image sets it                                                                                                               |
| `REPLAYS_DISK`, `REPLAY_MAX_GB`           | `replays`, 10 | Where the films are (V5), and the size of one file (V3a)                                                                                                              |

1. **The rooms of an instance are booked, not lucky.** An event with a room keeps a slot from 10 minutes before its start to 10 minutes after its end, so there are 20 minutes between two events, and an event lasts 3 hours and 40 minutes at most. A draft and a cancelled event have no slot. A new one beyond `ROOMS_MAX_SESSIONS` is refused when it is published, published again after a cancel, moved, made longer or gets a room: "The rooms are not free at this time. The next free times: Tuesday 17 November at 18:30, Wednesday 18 November at 16:00 (Europe/Brussels)." The first one is the next quarter of an hour that fits, the second one the same time on the next free day, both in the zone of the event. Nobody reads who has the rooms. An event that has its slot opens in it, because a late session closes for it (3.3). When an operator lowers a setting, every event that is booked keeps its slot.
2. What an operator reads in `SELF_HOSTING.md`: for a server with 4 shared processors, one session at a time with 12 people. For 30 people, 4 processors more. Both are estimates. The page says how to read the load, and to look at the free memory and disk before a service is switched on.
3. **The health check** gets `rooms` (the media server answers, its clock agrees), `media` (the recorder and the film maker answer, the space that is free) and `speech`. They are never a part of `/up`. The page of the event says "The rooms do not answer at the moment. We try again."
4. **An update of the media project** is a second run of `knowii-update.sh` with settings of its own. It asks the application first and waits while a session is open. After a restart of the media server, `rooms:settle` and each new place make the room again, under a new name, and the people come back by themselves with a new place.
5. **Two servers.** `livekit` moves alone: `ROOMS_URL` and `ROOMS_API_URL` change, nothing else. The recorder reaches it over the network, so the files stay beside the application.

## 11. The data

New tables. Each has `id`, `cuid`, timestamps and `community_id` (cascade).

**`room_sessions`**

| Column                  | Rule                                                                                       |
| ----------------------- | ------------------------------------------------------------------------------------------ |
| `event_id`              | Not null, cascade. Unique where `ended_at` is null: one open session for an event          |
| `room_name`             | Unique, random. The media server knows only this. A room that is made again gets a new one |
| `opened_by_id`          | Null on delete                                                                             |
| `opened_at`, `ended_at` | `ended_at` null: open                                                                      |
| `end_reason`            | `host`, `no_host`, `empty`, `too_long`, `booked`, `event`, `team` or `off` (check)         |
| `without_host_since`    | Null, or since when nobody there can run it                                                |
| `empty_since`           | Null, or since when nobody is there                                                        |

`room_session_removals` holds the session and the person whom the team removed. The rows go when the session ends.

**`recordings`**

| Column                                                   | Rule                                                                                                                                                            |
| -------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `room_session_id`, `event_id`, `community_id`            | Not null, cascade                                                                                                                                               |
| `room_name`                                              | The room of the start. A room that is made again is another one, and the recording ends                                                                         |
| `state`                                                  | `starting`, `running`, `stopping` (the recorder has not said yet that it stopped), `stopped`, `lost` or `failed` (check). One that is not over for each session |
| `started_by_id`, `started_at`, `ended_at`, `stop_reason` | As above                                                                                                                                                        |
| `first_list`                                             | The number of the list that it begins with, taken after `start` has answered. Null until then                                                                   |
| `unconfirmed_at`                                         | Null, or the moment of the first no that nobody could confirm. The film ends there. No name                                                                     |
| `noes`                                                   | Null, or when each no came in and when the recorder had it, until the files are checked. A track ends at the no. No name                                        |
| `unanswered_since`                                       | Null, or since when the recorder does not answer                                                                                                                |
| `size_bytes`                                             | What the parts take. Index `(community_id)` with the size. The folder of the parts is the `cuid`                                                                |
| `stored_seconds`                                         | What the list of the recorder says, for the check of the length                                                                                                 |
| `had_people_left_out`                                    | Somebody was there while it recorded, without a yes at the end of their place. No name, no number                                                               |
| `parts_checked_at`                                       | Null until the files are compared with the list of the recorder and with the yes of each person                                                                 |
| `parts_deleted_at`                                       | Null while the parts exist. `size_bytes` is 0 after                                                                                                             |

`recording_people`: the recording, the person (null on delete, so the proof stays as long as the recording), `agreed_at`, `notice_version`, and the numbers of the first and the last list that held the yes, so that a row never grows. `taken_out_at`: since when this yes does not count any more, and `taken_out_by_team`. `recording_tracks`: the recording, the person (null on delete), the kind (`microphone`, `camera`, `screen`, `screen_sound`), the start and the end in milliseconds, the file and its size.

**`replays`**, one for each event, and one newer film beside it (unique `event_id` and `is_next`)

| Column                                                               | Rule                                                                         |
| -------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `source`                                                             | `recording`, `file` or `link` (check)                                        |
| `url`                                                                | The address of a link, else null                                             |
| `state`, `failed_reason`, `progress`                                 | 7.5. `none` when the host said that there is no replay                       |
| `disk`, `path`, `size_bytes`, `duration_ms`                          | Null for a link                                                              |
| `published_at`, `published_by_id`                                    | Null: only the people who run the event see it                               |
| `recordings`                                                         | Which recordings its film has, and where each begins. Null: all of the event |
| `is_next`                                                            | The newer film, until the team publishes or deletes it                       |
| `taken_out_at`                                                       | Since when a film that cannot be made again is for the team only, else null  |
| `goes_at`                                                            | When a film that cannot be made again is deleted (7.6), else null            |
| `transcript_state`, `transcript_source`, `language`, `checked_by_id` | Section 8                                                                    |

**`replays` is the one place that says if there is a replay.** A migration moves `events.replay_url` there, and the column goes. One scope `Event::withPublishedReplay()` and one method `hasPublishedReplay()` answer for all who read the column today: `StepsOnHold`, `ProgramStepView`, `ProgramPaths` and `ProgramStepResource` (a step of a program), `EventAnswerFanOut` and `UpdateEvent` (who is told, once), `EventResource`, `ReportableItems` and `ExportCommunity`.

`replay_people`: the replay (cascade) and the person (null on delete): who is in the stored film. `replay_requests`, for "I did not agree": the event (cascade), the person (cascade), the time in the film, the sentence, `due_at`, the answer with its reason and its time. The time in the film and the sentence go with the answer. Unique on the event and the person while there is no answer. The list of 7.6 point 9 is in files, and no table: it has to outlive a restore.

`transcript_lines`: the replay, `position`, `start_ms`, `end_ms`, the person (null on delete) or a name from a file, the text (1,000 characters), `corrected_at`. Unique `(replay_id, position)`.

`events.has_room` (boolean) is new, with a check: a room has no meeting address. `chat_messages.event_id` is the third owner of a message, with exactly one of the three set.

**The webhook changes nothing by itself.** The signature of a message and the hash of its raw body are checked before any reading. Then it says one thing: look at this session again. Our server asks the media server and settles its rows by the answer. So a message that comes late, twice or in another order gives the same result, and `rooms:settle` replaces one that never comes. No message is stored or written to a log.

`rooms:settle`, each minute, for each session that is open here or there: check the places, count the people and the ones who can run it, end what has to end (3.3), make a room again that the media server lost, ask for the state of the recording and its size, hold the film and the text back, delete folders without a row, and end a room there that has no open row here.

## 12. The API, the messages, the personal data

### 12.1 The API

Under `/api/v1/communities/{community}/spaces/{space}/events/{event}`. Each act of the screens is here.

| Route                                                                 | Ability                       | What                                                                                                                                                                                                                                                         | Slice         |
| --------------------------------------------------------------------- | ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------- |
| `GET /room`                                                           | `events:read`                 | Open or not, since when, when it closes and why, the notice, the recording, the people who are there, what the team turned off for the reader, when their access ends. `place`: their answer from there. 404 without `joinRoom` or `runRoom`                 | R1b           |
| `POST /room/sessions`, `POST /room/end`                               | `rooms:run`                   | Open the room; end it for everyone                                                                                                                                                                                                                           | R1b           |
| `POST /room/place`                                                    | `rooms:join`                  | `{recorded, notice_version, device, again}`. Gives the address and the token of a place. 409 when the notice changed, or when a device comes back by itself and the person went on with another one                                                          | R1b           |
| `PATCH`, `DELETE /room/place`                                         | `rooms:join`                  | `{hand, camera}` (the camera with R2a); leave                                                                                                                                                                                                                | R1b, R4       |
| `DELETE /room/place/unused`                                           | `rooms:join`                  | `{expires_at}`, which says the place. Give a place back that was not used                                                                                                                                                                                    | R2a           |
| `PATCH`, `DELETE /room/people/{user}`                                 | `rooms:run`                   | Microphone or shared screen off, lower the hand; remove                                                                                                                                                                                                      | R1b, R4       |
| `DELETE /room/hands`                                                  | `rooms:run`                   | Lower every hand, or every one up to `until`                                                                                                                                                                                                                 | R4c           |
| `GET`, `POST /messages`, and one message                              | `chat:read`, `chat:write`     | The chat of the sessions, as the chat of a space. Not an address of the room: it is read also when no room is open (ADR 0103)                                                                                                                                | R4a           |
| `POST`, `DELETE /room/recording`                                      | `rooms:run`                   | Start; stop. A second start answers 200 with the recording that runs                                                                                                                                                                                         | K1b           |
| `PUT /room/answer`                                                    | `rooms:join`                  | `{place, number, recorded, notice_version, again, screen}`. What a person says about being recorded, per place. 200 for a no comes after the recorder confirmed it, 503 before. 409 when the notice changed, or when a newer answer or another device counts | K1b           |
| `GET`, `PATCH`, `DELETE /replay`                                      | `events:read`, `events:write` | State, link, publish, take back, "there is no replay", try again; delete                                                                                                                                                                                     | V1a, V1b, K2a |
| `DELETE /replay/people/{user}`                                        | `events:write`                | Take a person of the replay out, who asked the team to                                                                                                                                                                                                       | K2b           |
| `GET /replay/film`, `GET /replay/captions`                            | `events:read`                 | The film, with parts of it; the captions as WebVTT                                                                                                                                                                                                           | V1b, V2       |
| `GET /user/recordings`, `DELETE /user/recordings/{event}` (`/api/v1`) | `user:read`, `user:write`     | The recordings that I said yes to; take me out                                                                                                                                                                                                               | K2b           |
| `POST /user/recordings/{event}/requests`, `PATCH …/requests/{id}`     | `user:write`, `events:write`  | "I am in this replay and did not agree"; the answer of the host                                                                                                                                                                                              | K2b           |
| `GET`, `PUT`, `PATCH /replay/transcript`                              | `events:read`, `events:write` | The lines; a file; the lines that changed                                                                                                                                                                                                                    | V2            |
| `POST /replay/uploads`, `PUT .../parts/{number}`, `POST .../complete` | `events:write`                | An upload in pieces                                                                                                                                                                                                                                          | V3a           |
| `POST /replay/cut`                                                    | `events:write`                | Cut a passage                                                                                                                                                                                                                                                | K3            |

`rooms:join` and `rooms:run` are abilities of their own. A token with `rooms:join` is in the room as its member, by name, for everybody to see. The two are in `FeatureParts` with the feature `rooms`.

### 12.2 The messages

1. The reminder of 1 hour (its line, its button "Join" and its email) and the calendar file show a meeting address today. With a room they lead to the page of the event. The room opens: the people who said Yes get one line, once, "Office hour is open", with no email.
2. The publication uses the kinds that exist, `event_replay` and `event_replay_yes`, once.
3. New kind `event_recording`, level 1, for the host and the person who recorded: the replay is ready to check, it failed, somebody went out of it or did not agree, or old replays wait for a look (7.6). No email, except for a film that a person went out of and that has a last day (#1941), and for a person who did not agree: at once, and two days before that day, then to everybody who runs the event. Built (#1940): the film is ready, or there is none, one time. When the host does not run the event any more, the owner and the admins get it. It has no switch of its own: a person who mutes the space gets none (the emails about a last day and about a person who did not agree come all the same), and it goes with the decision (published, removed, tried again). When a person went out of a film that the team could download, each person who can publish the replay gets a line without the name and without an email: "Delete each copy that you downloaded". Also when one of them did it, who gets none. One such line for an event waits for each of them.
4. Kind `replay_out`, level 0, for a person whom the team took out of a replay. It leads to the event, or to "Recordings" in the profile without access to it. Whoever asked for it with "I did not agree" has the answer, and no line.
5. The line that a replay is ready says "You are in it" or "You are not in it" to a person who was there, when the server knows it ([ADR 0104](../../adr/0104-a-person-can-take-themselves-out-of-a-replay.md), point 20).

### 12.3 Exports

The export of a person: the replays that they are in, with the time of their yes, their lines of the transcripts, and their messages in the chats of sessions. The export of a community: the texts, the chats and the list of the films. The films are added only with `--with-films`, straight from their place and without a second copy on the server, after a check of the free disk. The `README.txt` names a film that is not there any more. The parts are in none of them.

### 12.4 Personal data and legal texts

Each slice changes the hosted texts and the templates together (data rules 8 to 10).

| Text                     | Change                                                                                                                                                                                                                                                       | Slice         |
| ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------- |
| Privacy policy, 2        | "We do not record who attends a meeting" becomes: while a session runs, the server knows who is in the room, to let people in and out. 12 minutes after that, this is gone. We keep no list of who came                                                      | R1b           |
| Privacy policy, 2        | Voices and pictures are not kept, unless the session is recorded and you said yes. What is then kept, why, who watches it, also members who join later. Who is responsible, how you take a yes back, how long the backups keep a film. The chat of a session | R2a, R4a, K1b |
| Privacy policy, videos   | A replay can come from our own storage. Films that a host uploads: the host confirms that the people in them agreed                                                                                                                                          | V1b, V3a      |
| Privacy policy, periods  | `RETENTION_RECORDING_PARTS_DAYS`, `RETENTION_REPLAY_UPLOADS_HOURS`, through their placeholders, each with a step of `retention:prune`                                                                                                                        | K1b, K2b, V3a |
| Privacy policy, machines | A machine writes the text on our server. No voice is used to recognize a person                                                                                                                                                                              | V4            |
| Data processing          | Section 2 names live rooms, recordings, replays and transcripts                                                                                                                                                                                              | R1b, V1b      |
| Sub-processors           | None is new. When the films go to a storage service, its entry gets the new purpose                                                                                                                                                                          | V5            |
| Privacy policy, 2        | "I am in this replay and did not agree", and the list of what was taken out, with its period                                                                                                                                                                 | K2b           |
| Privacy policy, 2        | While a session runs, the server knows who is in the room, and in which small group. It goes with the session                                                                                                                                                | G1            |
| Terms                    | Who records is the community. A member records nobody with another tool without asking. A company that records its staff here makes sure that it has the right to do so, because a yes to an employer is often not free                                      | K1b           |

Blocks with `{{#feature rooms}}` and `{{#feature recordings}}` hold the words. The owner accepted four points as this design has them (2026-12-28): the basis for a recording and the words of the notice, a community that accepts minors, the label of a text that a machine wrote, and a written assessment of recordings on a regular basis. The assessment is written and accepted (2026-12-28, #1928). It is made again when a storage service holds the films (V5), when the machine writes the text (V4), when a room holds more than 30 people, and once a year. It asked for points 8 to 10 of 7.6, two sentences and a link in the notice (3.2), and one sentence in the terms.

## 13. Accessibility and the keyboard

1. Everything works with the keyboard, without dragging, at 320 px and at 400 % zoom, in both themes and in forced colors. Targets are 44 px on a phone.
2. Keys: `Ctrl+D` microphone, `Ctrl+E` camera, the space bar to speak while it is held. No single letter. No `Ctrl+Alt`: many keyboards write with it. A key that a text field, a dialog, a menu or a list uses is no key of the room. A list of the keys, and a switch that turns them off.
3. A screen reader hears, once and calmly: the recording starts and stops, somebody shares, "You are muted", the connection is lost and back. Joins and leaves are not read above 8 people, reactions never. The chat says how many messages came and who raised a hand, each at most every 30 seconds, and "Settings" has the choice of each of them or nothing.
4. Every picture has the name, "speaking", "microphone off" and "weak connection" as words. The speaker has a border and a sign, not a color only.
5. A person who signs keeps 20 pictures a second at 640 by 360, can press "I am speaking" to be the large picture, and can be pinned.
6. Reactions and moving parts stop with `prefers-reduced-motion`.
7. The page tells the host when a replay has no captions: "People who do not hear it cannot follow."
8. The accessibility page says what is missing: live captions, and text that appears while a person types (EN 301 549 asks for it where there is voice). Until both are there, the rooms are not called fully accessible.

## 14. The hard cases

The sections above hold the main ones. These are the others.

| The case                                                               | What happens                                                                                                                                                                                                                                                             | Section  |
| ---------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------- |
| A member is removed from the community while they speak                | They are out in about a second (0.3 and 0.6 seconds in the trial of R1b, with a queue worker that looks for a job each second), and an earlier place does not open. Their tracks up to then stay in the recording                                                        | 4.1      |
| A dated access ends at 18:00, the session at 18:30                     | They are out at 18:01 at the latest. The door has said it before: "Your access ends at 18:00."                                                                                                                                                                           | 4.1      |
| The event is cancelled or deleted while people talk                    | The page asks first. The session ends at once, and everybody reads why                                                                                                                                                                                                   | 4.1      |
| The application restarts                                               | The voices go on. "Record", "Mute" and "Join" say for some seconds what did not work, as "We could not join the room. Try again."                                                                                                                                        | 10       |
| The host changes during the session                                    | The rights follow the event at once                                                                                                                                                                                                                                      | 4        |
| The event is moved to another day while a session is open              | The session goes on. The new date gets a new slot, or the move is refused                                                                                                                                                                                                | 10       |
| Two hosts press "Open the room" together                               | One session: the second one joins it                                                                                                                                                                                                                                     | 11       |
| Two people press "Record" together                                     | One recording. The second one gets the same answer, not an error                                                                                                                                                                                                         | 12.1     |
| A person has a phone and a laptop                                      | One place. The second device asks the question of the recording again                                                                                                                                                                                                    | 6        |
| Somebody joins while the countdown runs                                | The door shows the notice first. Without an answer they are not recorded                                                                                                                                                                                                 | 7.2      |
| The connection of a person who said yes breaks off and comes back      | The page sends the answer again with the new place. They are not stored until the recorder has the new list: about a second is missing                                                                                                                                   | 7.2      |
| A person says no while the recorder or our server does not answer      | The page sends nothing of them, says "We could not take you out of the recording yet." and tries again. The film ends at the moment of the no. "Leave" works at once                                                                                                     | 7.2      |
| The recorder starts again                                              | It stores nobody until it has a new list. The session goes on                                                                                                                                                                                                            | 7.3      |
| A person who said yes shares a window with the face of one who said no | The door and the share window warn: a shared screen shows what is on it. The host can cut the passage                                                                                                                                                                    | 7.2, 7.6 |
| A person who said no hears themselves in the replay                    | They press "I am in this replay and did not agree". The host cuts the passage, deletes the replay or answers. After 7 days without one of them, it goes offline                                                                                                          | 7.6      |
| The server is restored from an older backup                            | The newest list of removals is applied before the site opens                                                                                                                                                                                                             | 7.6      |
| A person takes themselves out while the film is made                   | The film starts again without them                                                                                                                                                                                                                                       | 7.6      |
| The plan of the community ends                                         | Until day 14 nothing changes. Then no new room and no new recording. A session that runs goes on, also for a person who joins it again. An event keeps its room, its answers and its reminders, and its page says that the room cannot open. Every replay stays readable | 3.1, 9   |
| The operator switches `rooms` off                                      | After the start, open sessions end. The replays and the texts stay                                                                                                                                                                                                       | 10       |

## 15. The rules that hold, and their tests

| #   | The rule                                                                                                    | The test                                                                                                                                                                                                                                                                |
| --- | ----------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Only `EventPolicy::joinRoom` opens a place, and only `runRoom` runs a room                                  | Each role, a manager who does not read a group space, a "Yes" event, a draft, a cancelled event, a removed person. An architecture test: one caller of the signature                                                                                                    |
| 2   | Every end of an access reaches the rooms                                                                    | A test walks each caller of `LiveConnections` and each action of 4.1 with a person in a room: out, or still there when the right holds. The recorder stays                                                                                                              |
| 3   | A removal is tried until it is answered                                                                     | The false server fails 3 times, then `rooms:settle` removes                                                                                                                                                                                                             |
| 4   | A place gives no right to act on others                                                                     | The content of the token, field by field                                                                                                                                                                                                                                |
| 5   | A person without `joinRoom` or `runRoom` does not learn if a room is open, who is there or what is recorded | The page and the API of a visitor, an outsider and a member without the group or the Yes hold no field of it                                                                                                                                                            |
| 6   | No track of a person without a yes is stored                                                                | The recorder with people who say yes, no, nothing, and change it, camera, voice, screen and its sound. The same after a new connection                                                                                                                                  |
| 7   | The mark is there before the first track is stored                                                          | The order of the calls, also when the media server refuses the mark: no recording                                                                                                                                                                                       |
| 8   | A webhook changes nothing by itself                                                                         | The same message twice, late, for an ended session, and none at all: the same rows. A wrong signature: 401, and nothing is asked                                                                                                                                        |
| 9   | Nobody unmutes another person                                                                               | No route, and the setting of the media server in the file of Compose                                                                                                                                                                                                    |
| 10  | A replay that is not published is for the people who run the event                                          | The page, the API, the film, the captions, a program step, the exports                                                                                                                                                                                                  |
| 11  | A film has no public address                                                                                | The direct path is 404. The film asks the policy for each part                                                                                                                                                                                                          |
| 12  | Every stored byte of a recording is in the sum, once, and goes with its event                               | `StorageUse`, `storage:compare`, a delete while the recorder writes, a folder without a row, an upload that is not finished                                                                                                                                             |
| 13  | A recording that runs is not stopped by the limit of the community                                          | The limit is passed in the middle: the state stays `running`, the managers are told, the film is made, the next image is refused                                                                                                                                        |
| 14  | The host reads when a film is shorter than its recordings                                                   | A list with a hole, a film that is cut                                                                                                                                                                                                                                  |
| 15  | "Take me out" leaves nothing of the person in the parts, the lines and the film                             | The files, the rows and the list of the new film. Without parts: offline at once, deleted after 7 days. A person who did not agree: online for 7 days, then offline until the host answers. A database of before the removal, then `removals:apply`: they are out again |
| 16  | Who was in a room is stored nowhere                                                                         | After a session without a recording and 12 minutes: no row and no line of our log or of the log of the media server with a cuid of a person who joined                                                                                                                  |
| 17  | Without the settings, nothing of it exists                                                                  | `FeatureSwitchTest`, the headers, the build without a request to a media server                                                                                                                                                                                         |
| 18  | An event with a slot opens, and nobody with a "Yes" is refused                                              | Two events at the same time with one slot: the second publication is refused. A session that runs late closes. A slot that is too long, one slot too many for a community, a full "Yes" event                                                                           |
| 19  | A corrected line is not overwritten                                                                         | A second run of the machine                                                                                                                                                                                                                                             |
| 20  | Each task gives the same result when it runs twice, and goes on after a restart                             | `rooms:settle`, the film, the transcript, the prune                                                                                                                                                                                                                     |
| 21  | One place says if there is a replay                                                                         | An architecture test: only `Event` asks it. A film and a link give the same answer in a program, a report, an export and a message                                                                                                                                      |
| 22  | The film and the text give way                                                                              | The weights in the Compose file, as `ComposeLogLimitTest` reads the logs. A session that opens stops both                                                                                                                                                               |
| 23  | An update of the application leaves the media containers                                                    | `ServerUpdateScriptTest` with both projects                                                                                                                                                                                                                             |

**How CI tests a room without a media server.** `FakeMediaServer` implements the contract in memory: rooms, people, tokens with a clock, and failures on demand. The page talks to an interface of its own, `RoomConnection`, with a false one that plays a list of events. The recorder has tests in Go with stored packets, and a stop by force. One more job, "Rooms", starts the real media server and the real recorder in containers. It runs when one of them or the contract changes, and each week. It proves that a removed person is out, both of their tokens are refused, a person without a yes has no file, and a film comes out of a session of one minute. People try two phones, a strict network and a screen reader.

## 16. The slices

One pull request each, in this order. **S** is about one part of a day for one builder, **M** a full day. Each has its API, OpenAPI, Bruno requests, roles, exports and legal words, and leaves an application that works.

| Slice  | Size | What                                                                                                                                                                                                                                                  | Needs         |
| ------ | ---- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------- |
| **K0** | S    | **A trial that is not merged**: the recorder with Chromium, Firefox and Safari, 3 % loss, mute, silence, a window that is resized, a real phone that turns, and one full hour. It passes when picture and sound differ by less than 100 ms at the end | -             |
| R1a    | M    | **The media server beside the application**: the contract and its false server, `compose.media.yaml`, the update of the media project, the settings, the health check, the CI job "Rooms"                                                             | -             |
| R1b    | M    | **A session by the API**: `has_room`, `room_sessions`, places, the check of the places, mute and remove, the webhook, `rooms:settle`                                                                                                                  | R1a           |
| R1c    | S    | **The booking**: the slot, the next free times, the size of an event with a room, the late session                                                                                                                                                    | R1b           |
| R2a    | M    | **The door and the room**: "Where" in the form, camera, microphone, the views, leave, end, the headers. A clickable prototype first                                                                                                                   | R1c           |
| R2b    | M    | **The room under real conditions**: the shared screen, mute and remove, a lost connection, a second device, a phone                                                                                                                                   | R2a           |
| R4a    | M    | **The chat of a session, on the server**: writing, rights, live channel, mentions, reports, exports                                                                                                                                                   | R2a           |
| R4b    | M    | **The chat in the room and on the page of the event**                                                                                                                                                                                                 | R4a           |
| R4c    | S    | **The raised hand**                                                                                                                                                                                                                                   | R2a           |
| V1a    | M    | **One place for a replay**: `replays`, the link moves there, all its readers, publish and take back, "not available"                                                                                                                                  | -             |
| V1b    | M    | **A stored film**: the private film with parts of it, the player, delete, storage, the guard of the disk, the feature `recordings` without `rooms`                                                                                                    | V1a           |
| K1a    | M    | **The recorder**: the service, its image, its list and files, its tests                                                                                                                                                                               | K0, R1a       |
| K1b    | M    | **The recording**: the yes, the notice, the mark, start, stop, gap, storage, deletes that stop it                                                                                                                                                     | K1a, R2b, V1b |
| K2a    | M    | **The film from the parts**: the service `films`, the layout, the pieces, the states, what gives way, the message to the host                                                                                                                         | K1b           |
| K2b    | M    | **Taking out**: "Take me out", "I am in this replay and did not agree", the 7 days of the host, "my recordings", the list of removals and its restore                                                                                                 | K2a           |
|        |      | **Here the first real community can come**                                                                                                                                                                                                            |               |
| V2     | M    | **The text beside the film**: `transcript_lines`, a file as source, captions, a press on a line, the correction                                                                                                                                       | V1b           |
| V4     | M    | **The text by a machine**: the speech service, its queue, the languages, the label                                                                                                                                                                    | V2, K2a       |
| R3     | S    | **The small window** on another page, the reactions                                                                                                                                                                                                   | R2b           |
| V3a    | M    | **A film of another tool**: the upload in pieces                                                                                                                                                                                                      | V1b           |
| V3b    | S    | **Its check**, and making it smaller                                                                                                                                                                                                                  | V3a, K2a      |
| K3     | S    | **"Cut a passage"**                                                                                                                                                                                                                                   | K2b           |
| K4     | S    | **Names in the text**: one voice file for each person                                                                                                                                                                                                 | K1b, V4       |
| R5     | S    | **The page for operators** in full, with the numbers of the first sessions                                                                                                                                                                            | K2b           |
| K5     | S    | **The yearly look** at replays older than 2 years                                                                                                                                                                                                     | K2b           |
| V5     | S    | **Films on a storage service** (`REPLAYS_DISK`). At the latest before the instance sells storage in the size of the plans                                                                                                                             | V1b           |
| G1     | M    | **A round of small groups by the API** (18): the three tables, the split, the places, the check and the rules of the session over all its rooms, the late people, the end, the recording that stops and starts again                                  | R4c, K1b      |
| G2a    | M    | **Going and coming back**: `RoomSession` with two connections, the question, the lines of a group, the last minute, the return, the chat in a group                                                                                                   | G1            |
| G2b    | M    | **The host**: the setup with two people who stay together, the board, a visit, "Ask them again", more time, "Bring everybody back". From here on a host can use it, and real people try it                                                            | G2a           |
| G3     | M    | **Help**, the line to all groups, another group, moving a person, and "Everybody chooses"                                                                                                                                                             | G2b           |
| G4     | S    | **Prepared before**, and "The same groups again" in one session                                                                                                                                                                                       | G2b           |

1. After R4a, R4b and R4c, a community can hold sessions without a recording. V1a, V1b and K1a need no room, so a second builder can start with them.
2. `RECORDER_URL` stays empty on each instance until K2b is in, so that no recording waits for a film maker, or for "Take me out", which the notice promises.
3. Until the later slices, a link works for a film of another tool, and the host deletes a replay in place of a cut. The text and the captions come first, because people who do not hear need them.
4. After each of the first five real sessions, the operator reads the load and the losses, and changes the limits.
5. No slice waits for the plans (#1910): V1b adds `Features::allows` with the answer of `Features::exists`, and the plans give it theirs later.
6. The first slice changes the state of this design and its row in the list.

## 17. What is not in the first version

| What                                                                                                          | Why, and where it attaches                                                              |
| ------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| A grid with pages, two pins, "Save data", picture in picture, a bar on a phone, the choice of the loudspeaker | 10 people do not miss them                                                              |
| "Replace everywhere" in the text                                                                              | Until then, one line at a time                                                          |
| Live captions, and text while a person types                                                                  | The load is not measured. The next slice after the first version                        |
| A recording, a film, a text or a chat of a small group; a small group that stays after the session            | Section 18. The cohorts can bring the last one (#1835)                                  |
| Guests without an account                                                                                     | A name, a notice, a yes and a deletion of their own. Members only at first              |
| A stream for hundreds of people, a phone line                                                                 | Another load and another server                                                         |
| More than one person who hosts                                                                                | The owner and the admins can run each session. More hosts come with the cohorts (#1835) |
| Blurred background, a stronger filter for noise                                                               | They need a weaker script policy                                                        |
| Encryption from end to end                                                                                    | The server could then neither record nor write the text                                 |

## 18. Small groups

Decided on 2027-01-01 (#2047, [ADR 0106](../../adr/0106-a-small-group-is-a-part-of-a-session.md)). Built: the first part of G1 (#2048), a round that opens and closes by the API, and G2a (#2049), going there and coming back on the screen of each person, not yet tried on a real phone. Until G2b, only the API opens a round. What is left of G1: a name, more time and the 30 seconds (`PATCH`), a group for a person who comes late, the recording that starts again by itself, and the list of 18.9, point 2. Until then a host opens the groups again, and presses "Record" again. In a session of 20 people, 3 speak. In groups of 4, everybody does.

The bar: a host who is alone, with a phone, opens the groups in three presses and always knows who is where. A person who never was in a small group always knows where they are, who hears them and when it ends.

### 18.1 The life of a round

A **round** is the time in which the small groups of a session are open. A session has one open round at most, and as many after each other as the host wants.

1. **The host opens it**: "Small groups" in the bar, and first in "More" on a phone. Two numbers are filled in: 4 people in each group, 10 minutes. The line under them says the result: "4 groups of 3 or 4 people". Then "Open 4 groups".
2. **Our server splits the people** who are in the session at that moment. The sizes differ by one at most, and nobody is alone. The host is in no group unless they choose "Put me in a group too".
3. **Each person is asked** (18.2). Nobody goes by themselves: a person can be away from the screen with the microphone on.
4. **The groups run.** The screen of the host is the board: each group, who is there, who is not there yet, and the time.
5. **Somebody comes late**: our server puts them in the smallest group at once, and they read the same question. With less than 2 minutes left they get no group, and read "The others are in small groups until 17:42."
6. **Somebody leaves**: the board shows it. A person who is alone reads "Nobody else is in this group now." with "Go to another group".
7. **The end**: "One minute left. Then we bring you back to the session." Then each page goes back by itself. "Bring everybody back" gives 30 seconds, and the host can take it back with "Keep them open".

### 18.2 Going, and coming back

This is the moment that other tools get wrong: a black screen, a second question for the microphone, a person who is nowhere.

**Going.** The question is a dialog with a soft sound. It says, in this order: the group and the names of its people, until when, "Then we bring you back.", the microphone and the camera as they will be there (each can be changed here), who hears them, and that nothing is recorded. "Go to Group 2" and "Stay here".

1. **The new connection is open before the old one closes.** The page asks for a place, connects to the group and sends nothing yet. Then it takes the sound of the group, sends the microphone and the camera, and closes the connection to the session. Until that moment the person is in the session, hears it and is seen there.
2. **The tracks of the microphone and the camera belong to the page**, not to a connection (`RoomDevices`). So the browser does not ask a second time. In the prototype, a way there and back asked the browser no more than the first "turn on" did.
3. **It fails for one person**: they are where they were. After 2.5 seconds: "This takes longer than it should. You stay where you are until it works." After the tries of a lost connection: "We could not bring you to Group 2. You are still where you were." with "Try again". One line, one button.
4. **A person who does nothing** stays in the session, as before. After "Stay here", a line keeps the way: "Your group: Group 2. 9 minutes left" with "Go to Group 2". The host reads "Still in the session: Noor." with "Ask them again", 20 seconds after the opening and not earlier: before that, everybody is on the way.
5. **A person who writes** loses nothing. The focus goes to the dialog and not to a button, so an Enter that was on its way presses nothing. The text stays in the field.
6. One question at a time. The opening stops the recording, so the question about a recording goes away with it.

**Coming back.** By itself, at the end of the round.

1. **The page knows the end**, by the clock of our server (`now` in the answer), and needs no message for it. It goes at a moment of its own in the first 2 seconds, so that 30 pages do not come together. Here too, the new connection opens first.
2. **The microphone is off**, and the person reads it: "You are back in the session. Your microphone is off." The camera stays on only when it was on in the session before: a picture that was for 4 people is not for 30.
3. **The end holds without the page.** From the end on, a page sends nothing more into the group. 15 seconds after the end our server closes the rooms of the groups. A page that reads "this room is over" while the session is open goes to the session.
4. **It fails for one person**: "We could not bring you back to the session yet. We try again." after 1, 2, 4 and then each 5 seconds, and "Try again".
5. A person can go back earlier, with "Back to the session". "Leave" in a group asks which of the two they mean: "Back to the session" or "Leave the session".
6. **The sound on an iPhone**: the way back has no press. The page keeps the sound that the door opened (`unlockSound`). When the phone refuses, the line "Hear the others" of 3.2 is there.

### 18.3 The host who is alone

1. **The board** stands where the pictures were, above the pictures of the people who stayed. A group that asks for the host comes first.
2. **Visit**: "Go to Group 2", on the board, and from group to group. The people of the group hear a soft sound and read "Ben, who runs the session, came in." Nobody listens unseen: who is in a group is on the screen of the group.
3. **Help**: a group presses "Ask for help". The host reads "Group 2 asks for you" on the board, or as a line in the group where they are. The request goes when somebody who runs the session comes in, or when the group takes it back.
4. **A line to all groups**, up to 200 characters. It stays on the screen of each person until they close it, and goes with the round.
5. **More time**: "5 minutes more". Each person reads "The groups stay open until 17:47."
6. A host in a group still runs the session. The time without a host (3.3) counts only when nobody who can run it is in any room of the session.
7. Somebody moves a person to another group, or everybody chooses: G3.

### 18.4 The recording

1. **Nothing of a small group is recorded.** The recorder gets a place in the room of the session only, never in a room of a group. No order of events changes this.
2. The recording of the session **stops when the groups open**, with the reason `groups`: the film would show an empty room. The host reads before it: "The recording stops now. It starts again by itself when everybody is back."
3. **It starts again by itself**, when the round is closed, somebody who runs the session is in its room, and everybody is back or 20 seconds are over. It comes with its countdown of 5 seconds, its sound and its mark (7.3). The film holds both parts, one after the other. The host can say "Do not start it again". A host who is alone forgets "Record again", and then the best part is missing.
4. **The answers stay**, as in 7.4, point 2. A person without an answer gets the question again, and nothing of them is stored until a yes.
5. A person who comes to the door during a round reads the notice and chooses, because the recording comes back.
6. In a group, the place of the mark says "Not recorded".

### 18.5 The chat

The chat stays the chat of the session, and its words stay on the page of the event (ADR 0103). People in a group are in the session, so they write in it. Above the field they read **"Everybody in the session reads this chat, not only your group."** and the button to send is called "Send to everybody". A chat of a group, which goes with the group, is a ticket of its own.

### 18.6 Who can do what

Everybody who is in the session, and nobody else. A person is in the session when the media server has them in one of its rooms, or when the open round expects them in a group, and `joinRoom` or `runRoom` still holds. So a page that is loaded again can say "Come back to Group 2", and a person who never came in learns nothing. One exception: who runs the session and presses "Record" during a round reads "Nothing can be recorded at this moment", also when they are not in it. The rows are added to the table of section 4.

| Act                                                          | Runs the session (`runRoom`) | Moderator in the session | Member in the session | Not in the session |
| ------------------------------------------------------------ | ---------------------------- | ------------------------ | --------------------- | ------------------ |
| Know that a round is open, and until when                    | yes                          | yes                      | yes                   | no                 |
| Know the names of their own group                            | yes                          | yes                      | yes                   | no                 |
| Know who is in which group                                   | yes                          | yes                      | no                    | no                 |
| Open, close, make longer, name a group, write to all, move   | yes                          | no                       | no                    | no                 |
| Go to their own group, go to another one when they are alone | yes                          | yes                      | yes                   | no                 |
| Go to any group                                              | yes                          | yes                      | G3, when all choose   | no                 |
| Mute, end a shared screen, remove                            | as in section 4              | as in section 4          | no                    | no                 |

1. **A person who loses the access leaves their group** as fast as the session. `RoomPlaces::check` looks at each room of the session, and a removal is a removal from all of them.
2. **One person has one place.** They count once, also during a change of room. Who is in two rooms for more than 10 seconds is taken out of the older one, and at once when they came with another device.
3. **A member reads the people of the session without their group.** For a person in another room, the answer says nothing of their microphone, their camera and their hand.
4. **The split keeps two people apart of whom one blocked the other**, when it can. It never says so: not in an answer, not in a log, not to the host. When two people are put together by the host, the wish of the host decides. Each person reads the names before they press.

### 18.7 Limits

| What                       | Limit                                                                                          |
| -------------------------- | ---------------------------------------------------------------------------------------------- |
| People to open groups      | 4. The button is there with fewer, and says "Small groups need 4 people."                      |
| People in a group          | 2 to 8 to choose. More when late people come                                                   |
| Groups                     | 10. With more people, the groups get larger                                                    |
| Minutes                    | 1 to 60, and "5 minutes more" as often as wanted. Never after the moment the session closes    |
| Cameras                    | `ROOMS_MAX_CAMERAS` for each room. A group of 4 costs the server less than a session of 30     |
| Shared screen              | One in each group. A screen that is shared in the session ends when its person goes to a group |
| A line to all groups, help | 10 in a minute for a person                                                                    |

### 18.8 The data

Each table has `id`, `cuid`, timestamps and `community_id` (cascade).

| Table               | Columns                                                                                                                                                                                                            |
| ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `room_rounds`       | `room_session_id` (cascade), `closes_at`, `closed_at`. `created_at` is when it opened. Unique session where `closed_at` is null. `records_again` and `asked_again` come with the rest of G1, `line` with G3        |
| `room_groups`       | `room_round_id` (cascade), `position`, `name` (null: "Group 2"), `room_name` (unique, random), `help_asked_at`                                                                                                     |
| `room_group_people` | `room_round_id`, `room_group_id`, `user_id` (all cascade). Unique round and user. **All rows of the three tables are deleted when the session ends**, in the transaction that ends it: no later step can miss them |

1. `room_group_people` says where a person belongs. Where they are, the media server says, as for the session.
2. The rows of earlier rounds let the next split bring new people together. It avoids repeats, and it is no schedule in which everybody meets everybody: each person has somebody whom they do not meet, and from six people on often two: a second one only when it costs no repeat. They go with the session, so no list says who was with whom.
3. No column of them is in an export: while the session runs they are a state of the room, and after it they do not exist.
4. Every write takes the row of the session with a lock, then the round. A close is final. Before it, the last change of `closes_at` counts.

### 18.9 The API and the messages

Under the address of 12.1. All of them are `rooms:run`, but the last three, which are `rooms:join`.

| Route                                                       | What                                                                                                                                                                                                                                                     | Slice |
| ----------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----- |
| `POST /room/groups`                                         | Opens a round: `size` or `groups`, `minutes`, `includes_me`, `together` (two people). 201, and 200 with the open round for a second host. 422 with fewer than 4 people                                                                                   | G1    |
| `PATCH /room/groups`                                        | `add_minutes`, `closes_in` (30), `closes_at` (to take a close back), `records_again`, `ask_again`                                                                                                                                                        | G1, 2 |
| `DELETE /room/groups`                                       | Closes now. 204, also when none is open                                                                                                                                                                                                                  | G1    |
| `PATCH /room/groups/{group}`                                | The name, up to 40 characters                                                                                                                                                                                                                            | G1, 2 |
| `POST /room/groups/line`                                    | The line to all groups                                                                                                                                                                                                                                   | G3    |
| `PUT /room/groups/people/{user}`                            | Puts a person in a group                                                                                                                                                                                                                                 | G3    |
| `GET /room`                                                 | `groups`, only while a round is open and only for a person in the session: `id`, `opened_at`, `closes_at`, `now`, `yours` (the group and its people), `line`, `has_asked`. For the team also `all`: each group, its people, `is_there`, `asked_at`       | G1    |
| `POST /room/place` with `group`                             | A place in that group, or in the session with null. With `again`, our server gives the place where the person is expected, and says which. 409 when the round is closed: the page goes to the session. Without a round, the answer is the same as before | G1    |
| `PUT`, `DELETE /room/groups/help`, `PUT /room/groups/other` | Ask for the host, take it back. Another group for a person who is alone                                                                                                                                                                                  | G3    |

1. **One live message**, `session.groups.changed`, on the own channel of each person who is in the session or whom the round expects (`user.{cuid}`), with identifiers only. Not on the channel of the session: a page that left the session can still hear that one. It names nobody and no group. Each page then reads `GET /room`, at a moment of its own within 1 second.
2. `GET /room` asks the media server for the people of up to 11 rooms while a round is open. So our server keeps this list for 1 second, for the whole session (the rest of G1).
3. A place in a group comes from the same function as every place (`RoomPlaces::give`), with the same signature, the same 2 minutes and the same rights in it: send and receive.
4. **The end**: a job with a delay closes the round, and `rooms:settle` does it when the job did not. Both end the rooms of the groups 15 seconds later. A room of a group without an open round ends, as in 4.1, point 5.
5. The media server drops the room of the session 5 minutes after the last person left it. Our server makes it again, under a new name and one time, with the first place that it gives back (`RoomSessions::withRoom`).
6. **The legal text** (G1): after the sentences of R1b in the privacy policy, "In small groups, we keep who belongs to which group until the session ends." The periods and the notice of a recording do not change.

**The notice is still true word for word** (3.2, ADR 0103). "The voices, cameras and shared screens of the people who say yes": the recorder is in no group. "We keep no list of who came": the rows of the groups go with the session. "What you write in the chat stays on the page of the event, for everybody who can open it": this is said again in a group, above the field.

### 18.10 The words

All of them are in one file (`group-words.ts`). "Group" alone is never the name of the function: the platform has access groups and group conversations.

| Where                  | The words                                                                                                                                                                                                                                                                                  |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Setup                  | "Small groups", "People in each group", "Minutes", "4 groups of 3 or 4 people", "Put me in a group too", "Else you stay in the session, and visit the groups.", "Two people who must stay together", "For example a person and their interpreter.", "Open 4 groups"                        |
| Setup, a recording     | "We record nothing in a small group. The recording stops now. It starts again by itself when everybody is back."                                                                                                                                                                           |
| The question           | "Your group: Group 2", for a late person under "The others are in small groups". "With Cem and Dana.", "Until 17:42, in 10 minutes. Then we bring you back.", "You go with", "Only the people in your group hear and see you. The team of the session can come in, and you see them then." |
| On the way             | "You are going to Group 2.", "You are going back to the session.", and the lines of 18.2                                                                                                                                                                                                   |
| In a group             | "You are in Group 2. Your microphone is off.", "9 minutes left", "Last minute", "Not recorded", "You are the first one here. Cem and Dana were asked to come too.", "Cem came in."                                                                                                         |
| Help                   | "Ask for help", "You asked for help. The host reads it.", "Take it back"                                                                                                                                                                                                                   |
| The end                | "One minute left. Then we bring you back to the session.", "The groups close in 30 seconds. We bring you back to the session."                                                                                                                                                             |
| The board              | "Open until 17:42, 9 minutes left", "3 of 4 there", "Not there yet: Noor", "13 people are on their way.", "Everybody is in a group.", "5 minutes more", "Bring everybody back", "A line to all groups", "Every group reads it now."                                                        |
| The board, a recording | "The recording stopped for the small groups. It starts again when everybody is back.", "Do not start it again"                                                                                                                                                                             |

A screen reader hears the question, the arrival with the state of the microphone, a person who comes in, the last minute and the return, each one time. The time that runs is never read by itself. After a change of room, the focus goes to the name of the room. With text at 200 %, the microphone and the camera in the question come before the small text.

### 18.11 The hard cases

| The case                                                         | What happens                                                                                                                                                         | The test                                                                |
| ---------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------- |
| The page is loaded again in a group                              | The door says "Come back to Group 2", and the place is there (`again`)                                                                                               | The page, with a round of the false server                              |
| A second device                                                  | It takes over the place, as in the session. The first one reads it and goes to no room                                                                               | Two connections of one account in two rooms                             |
| The group closed while the person stood at its door              | They go into the session with the microphone and the camera off, and read it                                                                                         | The page                                                                |
| A press while the page is "Connecting again"                     | It counts, and comes with the connection                                                                                                                             | The page                                                                |
| Another round opens right after a close                          | The page leaves the group of before at once, and asks about the new one                                                                                              | The page, and real browsers                                             |
| The page slept, and its connection is still there                | It asks our server for the end again                                                                                                                                 | A clock of the wall that went on                                        |
| The connection is lost over the end of the round                 | The page comes back into the session and not into the group: our server says where                                                                                   | A place with `again` after the end                                      |
| A person is removed, or loses the access, in a group             | Out of every room of the session in about a second. Earlier places open nothing                                                                                      | Each caller of 4.1, with the person in a group, also on the real server |
| Two hosts open at the same moment                                | One round. Both see it                                                                                                                                               | Two real processes                                                      |
| A close and "5 minutes more" at the same moment                  | One clear state. After a close, 409 "The groups are closed."                                                                                                         | Two real processes, 20 times                                            |
| The application, the queue or the media server stops             | The pages go back by their own clock. A page that reaches nobody stays connected and tries. `rooms:settle` closes what is over. A lost room of a group is made again | Each of the three stopped in a round                                    |
| The session closes in a round (slot, length, "End for everyone") | The round ends with it. `closes_at` is never later than the session. "The groups close at 18:15, because the session closes at 18:20."                               | The booking test of 3.3 with a round                                    |
| The session room is empty, all are in groups                     | The session is not empty. Our server makes the room again for the return                                                                                             | 6 minutes with a clock, and the real server                             |
| The clock of a phone is wrong                                    | The page counts from `now` of our server                                                                                                                             | A clock that is 7 minutes early                                         |
| A group of two, and one goes                                     | "Nobody else is in this group now." with the two ways. The board shows 1 of 1                                                                                        | The page                                                                |
| Everybody presses "Stay here"                                    | The session goes on as before, with the board for the host. The groups close at their time                                                                           | A round with nobody in it                                               |
| An earlier version of the page is open                           | It knows no `groups`, and stays in the session. The host reads it as not there yet                                                                                   | The answer without the new fields                                       |

### 18.12 The rules that hold, and their tests

| #    | The rule                                                    | The test                                                                                                          |
| ---- | ----------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| G-1  | Nobody hears or sees a person of another group              | The real media server: 6 people in 2 groups, the tracks that each one gets                                        |
| G-2  | The recorder is in no room of a group                       | An architecture test: one caller of `signRecorder`, with the room of the session. A record press in a round: 409  |
| G-3  | Who is not in the session learns nothing of a round         | Each route, for each role, for a person in `joinRoom` who is not in the session, and for a token with one ability |
| G-4  | A member does not learn who is in another group             | The answer and the live message, field by field                                                                   |
| G-5  | A block is never told                                       | The same answer with and without a block, field by field. 200 splits keep the two apart when the sizes allow it   |
| G-6  | After the end of a session, no row says who was with whom   | Each way in which a session ends, and a stop between the two steps                                                |
| G-7  | A person is in a room at each moment of a change            | The page, with a connection that fails at each step                                                               |
| G-8  | The browser asks for the microphone and the camera one time | The calls of `getUserMedia`, over two rounds                                                                      |
| G-9  | After the end of a round, nothing goes into a group         | The page without an answer of our server, and the real media server after 15 seconds                              |
| G-10 | Without a round, each answer is the same as before          | The tests of R1b, unchanged                                                                                       |

### 18.13 The measure

Taken on 2027-01-01: 30 real browsers (Chromium, a tab for each person) and the media server that we ship (v1.14.1) in containers on one machine with 24 processors. Three people speak in the session, everybody speaks in a group, five cameras are on. All 30 press at the same moment, into 8 groups, and come back at the same moment: three times, for two ways of changing the room, in two series. In the second series, other work used the machine fully.

**Everybody arrived: 720 changes of room, and each person heard each voice of the new room.** The time until then, as the median of the 30 people and the slowest one, in seconds:

| The way                         | Direction | Series 1: three times           | Series 2, a full machine: three times |
| ------------------------------- | --------- | ------------------------------- | ------------------------------------- |
| The new connection first (18.2) | Out       | 1.1 / 1.3, 3.1 / 3.7, 2.7 / 3.0 | 6.5 / 8.1, 3.7 / 4.7, 11.9 / 13.0     |
| The new connection first (18.2) | Back      | 2.8 / 3.8, 3.2 / 3.7, 2.1 / 2.5 | 5.5 / 6.5, 4.2 / 6.0, 14.9 / 16.2     |
| The old connection closes first | Out       | 1.3 / 1.5, 0.9 / 1.1, 2.4 / 2.8 | 6.0 / 7.2, 9.1 / 10.9, 7.4 / 9.7      |
| The old connection closes first | Back      | 1.2 / 1.7, 1.0 / 1.1, 2.0 / 3.0 | 5.4 / 5.8, 9.3 / 12.2, 5.2 / 5.8      |

1. **The chosen way is not the faster one. It is the one without silence**: until the new connection is there, the person hears the old room. In the other way, all of this time is silent, up to 12 seconds on a full machine.
2. The times are an upper limit for the browser, because 30 of them share one machine. They hold no distance: on the internet, each round trip comes on top. So a message after 2.5 seconds is right, and a limit that gives up must be long (the tries of a lost connection).
3. **The media server**: with 30 people in one room 0.3 to 0.6 of one processor, with 8 groups in which everybody speaks 0.5 to 1.1. The change costs up to 3.9 processors for about a second. 305 MiB of memory at most. 10 groups can stay the limit.
4. **Our API** gets 3 requests from each person: the state, the place, the state again. That is 90, and up to 84 of them in one second when all press together. The moments of 18.2 and 18.9 spread them. The API in this measure was a false one, so G1 measures the real one with 30 places in one second.
5. Not counted: a first try through the port forwarding of the test machine, which lost connections, and a try with 30 voices at the same time in one room, in which the browsers used the whole machine.

### 18.14 The prototype

The real room (`EventRoom`, `Room`, the chat) with a false server and 13 drawn people, for the host and for a member, at 360 and 1280 px, light and dark. The builder went through it five times, each time as another person with another task, three of them on a phone: a member who is there the first time, a host who is alone, a person who writes in the chat, a person with a keyboard, a screen reader and large text, and a person with a weak line. **These are not five real people.** Real people try the first version (G2), before it is called done. What was changed after it:

1. "Then you come back by yourself" can be read as "you have to do it". Now: "Then we bring you back."
2. "4 groups: 1 of 4 and 3 of 3" can be read as "1 out of 4". Now: "4 groups of 3 or 4 people".
3. The board gave a warning with 13 names in the first seconds. Now it says "13 people are on their way.", and the names come after 20 seconds.
4. On a phone, "Back to the session" was the loudest button of a group. Now "Leave" is the only strong color there.
5. A failed change showed two lines with two buttons for the same act. Now one.
6. The first person in a group was offered "Go to another group" before the others could arrive. Now after 30 seconds, or when nobody is expected.
7. With large text, the microphone in the question was under the edge. Now it comes before the small text.
8. "Small groups" stood under the settings in "More". Now it is first there.

## 19. Sources

LiveKit, read on 2026-12-27: [the ports](https://docs.livekit.io/transport/self-hosting/ports-firewall/), [the recorder on an own server](https://docs.livekit.io/transport/self-hosting/egress/), [tokens](https://docs.livekit.io/frontends/authentication/tokens/), [participants](https://docs.livekit.io/intro/basics/rooms-participants-tracks/participants/), [webhooks](https://docs.livekit.io/intro/basics/rooms-participants-tracks/webhooks-events/), [the settings of the server](https://github.com/livekit/livekit/blob/v1.14.1/config-sample.yaml) and [the library for Go](https://github.com/livekit/server-sdk-go). Speech: [Parakeet TDT 0.6B v3](https://huggingface.co/nvidia/parakeet-tdt-0.6b-v3). Private films: [X-Sendfile in FrankenPHP](https://frankenphp.dev/docs/x-sendfile/). Accessibility: [EN 301 549 V4.1.1](https://www.etsi.org/deliver/etsi_en/301500_301599/301549/04.01.01_60/en_301549v040101p.pdf).
