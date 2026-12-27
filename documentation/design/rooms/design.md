# Live rooms, recordings and replays design for the Knowii Platform (2026-12-27)

Status: Proposed (2026-12-27). Nothing is built. Tracking issue: #1412, with #1334 (stored video), #1388 (events) and #1835 (cohorts). Decision records: [ADR 0092](../../adr/0092-a-live-room-is-the-place-of-an-event.md) (the room and its session), [ADR 0093](../../adr/0093-a-place-in-a-room-ends-with-the-access.md) (the end of an access), [ADR 0094](../../adr/0094-a-recording-stores-the-tracks-and-the-film-comes-after.md) (the recording), [ADR 0095](../../adr/0095-only-a-person-who-says-yes-is-in-a-recording.md) (the yes of a person) and [ADR 0096](../../adr/0096-a-replay-is-one-film-with-its-transcript-from-any-source.md) (the replay).

A host opens a room on the page of an event. The people see, hear and write to each other there. Afterwards the same page shows the replay and its text. This design serves a session of 2 to 30 people. Most sessions have fewer than 10.

Decided by the owner, and respected here:

1. The rooms are inside the platform, with recordings, and they are ready before the first real community uses it.
2. The rooms and the recordings are in the paid plans only.
3. There is no measure on rented servers. The recording has to run on the server that exists. A second server is a later choice of the owner.
4. A person can always join without being recorded. The host publishes each replay. No list of who came is stored.
5. The bar is a world class experience. The scope gets smaller before the quality gets lower.

Every other choice is made here, with its reason where a second way exists. Every text between quotes is a word of the screen.

## 1. How it fits together

**The platform decides who can be in a room. The media server carries the voices and the pictures. It knows no name and it decides nothing.**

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
        R["Media service: recorder and film maker"]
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
| Place      | The right of one person to be in one session on one device. A word of the code and of the API                                    |
| Track      | One stream of one person: the microphone, the camera or the shared screen                                                        |
| Recording  | What was stored between "Record" and "Stop". Its files are the **parts**. Only the media service reads them                      |
| Replay     | What people watch afterwards: one film or one link, with its text. It comes from recordings, from a file or from another service |
| Transcript | The text of a replay, line by line, with the time and the speaker. Captions are the same lines, shown on the film                |
| Notice     | The sentences that say what is recorded, who can watch it and how long it stays. A person reads them before the answer           |

Five questions, and one place that answers each:

| Question                                  | The one place                                                          |
| ----------------------------------------- | ---------------------------------------------------------------------- |
| Does this instance have rooms?            | `Features::exists`: built, not switched off, and `ROOMS_URL` is set    |
| Can this community open one?              | `Features::allows(community, rooms)`, and `recordings` for a recording |
| Can this person be in it now?             | `EventPolicy::joinRoom`, for the door and for every later check        |
| Can this person run it?                   | `EventPolicy::runRoom`                                                 |
| Who is in it, and what is recorded there? | The media server and the media service. Our rows follow their answers  |

## 2. Facts

About `main` at `5516430a`:

1. An event lasts 24 hours at most and has one host. "Past" comes from `ends_at` ([ADR 0053](../../adr/0053-events-a-space-type-with-its-own-table.md)). `EventPolicy::viewLocation` says who gets the meeting address (every member who sees the event, or the ones who said Yes). `viewReplay` says who gets the replay link.
2. Every change that ends or shrinks an access calls `App\Support\LiveConnections` ([ADR 0075](../../adr/0075-live-connections-end-with-the-access.md)): 20 classes today, with the end of a dated access (`access:settle`, each minute). It also runs for changes that take no right to a room away: a block, the online status.
3. The storage of a community is a sum over its rows, `StorageUse::of`. A new file asks `StorageUse::reserve` ([ADR 0089](../../adr/0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)).
4. The files of a course are private and read through the API ([ADR 0037](../../adr/0037-course-materials.md)). That decision accepts no video. A request holds 55 MB at most.
5. The production stack has no Redis. The policy headers allow the camera and the microphone for the site, and close the shared screen and the wake lock.
6. `KnowiiFeature` has the names `rooms` and `recordings`. `recordings` is off with `rooms` today.

Measured on 2026-12-27 on a development machine (LiveKit 1.14.1, simulated people, one Docker network). One processor of a shared cloud server is about 2 to 3.5 times slower (an estimate from public scores).

| What                                                                                                 | Result                                                                             |
| ---------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------- |
| A person is removed                                                                                  | Out after 0.03 seconds at most, ten times of ten                                   |
| Media server, 10 cameras and 10 viewers                                                              | 0.2 to 0.7 processor                                                               |
| Media server, 30 cameras and 30 viewers, one large picture and a few small ones                      | 1.6 processors                                                                     |
| The same, 25 pictures for each viewer                                                                | 2.5 processors                                                                     |
| Film of the whole room, made live by the recorder of LiveKit                                         | 1.5 to 2 processors, up to 2.2 GB of memory. Not beside the application            |
| **Our recorder: 10 cameras, 10 microphones and a 1080p screen, stored as they are**                  | **0.09 processor and 32 MB of memory, for ten minutes, with no hole in the sound** |
| The same recorder, stopped by force                                                                  | The files play up to the last second                                               |
| **Film from the parts, 720p, on one processor**: a screen with the speaker                           | 7 seconds for each minute, 0.26 GB for an hour                                     |
| The same, nine pictures                                                                              | 20 seconds for each minute, 0.73 GB for an hour                                    |
| A 1080p film of another tool made smaller, on one processor                                          | 21 seconds for each minute                                                         |
| Transcript                                                                                           | 12 to 15 minutes for an hour of speech, on 2 to 4 processors                       |
| A piece of a private film through the web server of our image (`X-Accel-Redirect`, a `Range` header) | 206 with the right bytes, 404 for the direct address                               |

Not measured: a cloud server, a session of a full hour, phones, strict networks, real people. In the test of the film, 4 of about 11,000 pictures did not decode. The cause is not known yet, and slice K1 looks for it.

## 3. The life of a session, at one address

Everything happens on the page of the event, `/community/{communitySlug}/space/{spaceSlug}/event/{eventSlug}`. The address never changes, so the link in a calendar, a reminder or a program step is always right.

### 3.1 Before

1. The host chooses "Where" in the form of the event: "Here, in a live room", "At another address" or "In a place". With a room, the box "A replay will exist" becomes "This session will be recorded", on the same field (`replay_expected`). When the plan of the community has no rooms, the first choice stays visible and says so to the people who can change the plan. "Duplicate" keeps the choice.
2. The page says when the room opens and, when it will be recorded: "This session will be recorded. You can join without being recorded."
3. The host opens the room from 60 minutes before the start until 2 hours after the planned end. The button says "Open the room".
4. Until then a member reads "The room is not open yet. This page tells you when it opens." At the start time it becomes "Ben is not here yet." The page changes by itself (a live event), and "Join" gets a polite announcement, not the focus.
5. The comments of the event are the place for questions before the session, as today.

### 3.2 The door

"Join" opens the door, in the same page. Nothing is sent yet.

1. My own picture, the level of my microphone, "Test the sound", and the choice of the devices. The browser asks for the camera and the microphone only after "Use my camera" or "Use my microphone", so a person can also join to listen.
2. Who is there now, by name and picture, and who hosts.
3. The recording, in one block that is never folded:
   - It runs or it is planned: "This session is recorded: voices, cameras and shared screens of the people who say yes. The members who can open this event can watch the replay. It stays until the host deletes it." Two buttons of the same size: "Join and be recorded" and "Join without being recorded".
   - It is not planned: one button "Join", and "If the host wants to record, you are asked first."
4. The chat of the session stays on the page of the event for the same readers. The door says so in one line.
5. The door remembers on this device: the devices, microphone off, camera off. It never remembers the answer about the recording.
6. A refused permission shows the steps for this browser. A device that another program uses is named, and the rest works. A person can always join without both.
7. The session is full: "30 of 30 people are in the room." with "Try again", which the page also does each 30 seconds.

From the 9th person on, a person joins with the microphone off. The door says so before.

### 3.3 During, and the end

1. The host has "Leave" and "End for everyone". "Leave" asks when nobody else can run the session: "Nobody else can run this session. It closes 10 minutes after you leave."
2. **A session without a person who can run it**: after 60 seconds the recording stops. After 10 minutes the session ends. Everybody reads the time: "The host left. The room closes at 18:12 unless a host comes back."
3. The planned end changes nothing. The host reads "The planned end was at 18:00." A session ends after `ROOMS_MAX_MINUTES` (240) at the latest, with a warning 10 minutes before.
4. An empty session ends after 5 minutes.
5. Everybody comes back to the page of the event, which says "This session is over." and what comes: "The replay is being made."

### 3.4 After

The place of the room becomes the place of the replay (section 9): "The replay is being made", "The replay is ready to check" for the people who can publish, then the player, the text and the chat of the session.

**The honest end.** 7 days after the end of an event that promised a replay, a page without one says "The replay is not available for this session." The host can say it earlier with "There will be no replay". Nothing says "coming soon" for ever.

## 4. Who can do what

`EventPolicy::runRoom` is `EventPolicy::update` for a published event: the owner, the admins and the host. `EventPolicy::joinRoom` is `EventPolicy::viewLocation` for a published event, plus "the team did not remove this person from the session". So a room of a "Yes" event is for the ones who said Yes, and the others read "The room is for the members who answer Yes." This table is an allow list: what is not in it is refused.

| Act                                                  | Owner, admin | Host         | Moderator with "delete content" | Member       | Visitor, outsider           |
| ---------------------------------------------------- | ------------ | ------------ | ------------------------------- | ------------ | --------------------------- |
| Know that the event has a room                       | yes          | yes          | yes                             | yes          | no                          |
| Know if it is open, who is there, what is recorded   | yes          | yes          | `joinRoom`                      | `joinRoom`   | no                          |
| Join, listen, speak, share, write, react             | yes          | yes          | `joinRoom`                      | `joinRoom`   | no                          |
| Turn their own microphone or camera on               | yes          | yes          | `joinRoom`                      | `joinRoom`   | no                          |
| Turn the microphone of another person off            | yes          | yes          | `joinRoom`                      | no           | no                          |
| Turn the microphone of another person on             | nobody       | nobody       | nobody                          | nobody       | nobody                      |
| End the shared screen of another person              | yes          | yes          | `joinRoom`                      | no           | no                          |
| Remove a person from the session                     | rank below   | members      | rank below                      | no           | no                          |
| Open the room, end it for everyone                   | yes          | yes          | no                              | no           | no                          |
| Record, stop recording                               | yes          | yes          | no                              | no           | no                          |
| Say yes or no to being recorded                      | themselves   | themselves   | themselves                      | themselves   | no                          |
| Watch a replay that is not published                 | yes          | yes          | no                              | no           | no                          |
| Upload, publish, take back, correct, delete a replay | yes          | yes          | no                              | no           | no                          |
| Watch a published replay                             | `viewReplay` | `viewReplay` | `viewReplay`                    | `viewReplay` | no                          |
| Take themselves out of a replay                      | themselves   | themselves   | themselves                      | themselves   | themselves, with an account |

1. **No right to act is in the browser.** The token of a place can send and receive only. To mute or to remove, the page calls our API. The action checks the policy, and then our server calls the media server.
2. A removal by hand asks first and lasts until the end of the session: "Ana cannot come back to this session." The person reads "The team removed you from this session." It changes nothing in the community.
3. "Rank below" is `CommunityRoles::ranksAbove`, as for the delete of a message. A host who is a member removes the people whose role is member, in their own session only.
4. The moderators with "delete content" keep order, as they do in the comments of an event today. They neither open nor record: that is the choice of the host.
5. A block between two members does not close a room, as it does not hide an event. Their messages in the chat follow the rule of the chat of a space.

### 4.1 A person who loses the access leaves at once

One function does it: `App\Support\RoomPlaces::check(session)`. It asks the media server who is in the session, asks `EventPolicy::joinRoom` for each of them, and removes the ones for whom it is false. Three things call it:

| When                                          | How                                                                                                                                                                                                               |
| --------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| An access changed                             | `LiveConnections` sends a second job, `CheckRoomPlaces`, to the queue `broadcasts` after the commit, for the sessions that are open. So the 20 classes of today and every later one reach the rooms by themselves |
| Somebody entered, or the media server says so | The webhook asks for a new check of that session                                                                                                                                                                  |
| Each minute                                   | `rooms:settle` checks every open session                                                                                                                                                                          |

1. `CheckRoomPlaces` has the accounts that changed. For each one that may not be there, it calls the removal also when the person is not in the session. The call makes the earlier tokens of that person for this session worthless, so a place that was given and not used yet does not open.
2. The check asks for the right again and never removes "because something changed". A block or a new online status ends no conversation.
3. **A sign-out, a new password, "Log out other browsers" and a deleted account** end the sign-in of a device, not a right. For these, `LiveConnections` says so, and the job ends every place of the account. The person joins again with "Join" on the device where they are signed in.
4. **When the media server does not answer**, the job tries again after 1, 5 and 15 seconds, then `rooms:settle` each minute until it answers. The same process answers our calls and carries the voices, so a server that is down has no room. With two servers, the health check names a connection that is broken.
5. An event that is cancelled, deleted or back to a draft, a space that is deleted and a community that is deleted end the session itself. A row that goes by a cascade leaves a session without an owner on the media server: `rooms:settle` ends each session there that has no open row here.

## 5. A room belongs to an event only

The first version has no room of a space.

1. An event has everything that a session needs: a host, a date, its readers, reminders, a page for the replay, an end. A room of a space has none of them, so it would need new answers: who runs it, who may record, where the replay goes, when it closes.
2. A quick talk is possible: a new event that starts now, in two fields.
3. A cohort needs events with rooms, not rooms of spaces.

The programs design (11.4) proposed a table `rooms` for both. This design has no such table: a room is a mark on the event, and a session is a row. A room of a space comes later as a second owner of the session, one nullable key and a check ([ADR 0014](../../adr/0014-explicit-foreign-keys-instead-of-polymorphic-relations.md)).

## 6. The room on the screen

1. **One view chooses for the person.** A shared screen is large, with the speaker beside it. Without one, the speaker is large. With 2 to 4 people, equal pictures. "Show everybody" gives a grid of 9 at most on a page, and 4 on a phone. A person can pin one or two people, and a pin stays: for an interpreter of sign language, for example.
2. The large picture changes after two seconds of speech, so a cough moves nothing. A picture without a camera is the avatar and the name.
3. **Seven buttons at the bottom**: microphone, camera, share, raise a hand, chat, more, leave. Each has its word under the icon from 600 px. The state of the microphone is in the word too: "Microphone off".
4. "You are muted" shows when a muted person speaks. Holding the space bar speaks while it is held, when the focus is not in a text field.
5. **The shared screen.** One at a time. A second person who shares reads "Ben is sharing. Share your screen in place of his?" It goes out in one full size, at 15 pictures a second at most, so that small text stays sharp. A person can enlarge and move it, on a phone too. The button is there only when the browser can share.
6. **The chat is the chat of the session**, in the parts that the chat of a space has: Markdown, replies in place, reactions, images, links, mentions, reports, deletion by the team. It is open for writing while a session is open. Afterwards it stays on the page of the event, folded, to read. Before and after, the comments are the place to write. Reason for a chat of its own: a comment tells the host and stays as an answer to the event, and "can you hear me?" is neither. A picture in the chat counts in the storage, as everywhere.
7. **A raised hand** has an order. The people who run the session see the list, "1. Ana, 2. Cem", and lower a hand. The hand is on the media server only and goes with the session. Six reactions pass over the picture for some seconds and are stored nowhere.
8. **Another page.** The room goes on when the person opens another page of the platform: it becomes a small window in a corner, with the speaker, microphone, camera and "Back to the room". On a phone it is a bar above the bottom edge. A full reload ends the connection, and the page offers "Come back to the session". In another tab of the browser, the window "picture in picture" shows where the browser has it.
9. **A phone** has the picture, the four first buttons and "More". The screen stays on while the room is on the screen. A call or a change of app stops the camera and often the microphone: the page takes them again when it is visible, and says "Nobody hears you" until it works.
10. **A bad network.** The sound comes first. The pictures of the others get smaller, then stop, then the own picture stops: "Your connection is weak. We stopped the pictures to keep the sound." "Save data" does it on purpose, with the shared screen as the one picture. A weak connection of another person is a word on their picture.
11. **A lost connection.** The room stays on the screen with "Connecting again". A change from Wi-Fi to the mobile network keeps the session. After a full new connection, everything is as before: a muted person stays muted, the hand stays up, the answer about the recording holds. After 60 seconds: "You are not connected" with "Join again".
12. **A second device.** A person has one place. The second device asks "You are in this session on another device. Move it here?" The first one then says "You went on with another device." and never joins again by itself. So there is no echo, and two tabs never take the place from each other in turn.
13. Leaving stops the camera, so its light goes off, before the page changes.

A clickable prototype of the door, the room and the small window comes before the build of slice R2, with real people on two phones.

## 7. The recording

### 7.1 Four ways, and the choice

| Way                                                                       | On the server that exists                                                                                                          | Quality of the replay                                                                                                                                | Work                                                                |
| ------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------- |
| (a) A film of the whole room, made live by the recorder of LiveKit        | No. 1.5 to 2 processors measured, 4 advised by its makers, up to 2.2 GB of memory, a browser and Redis                             | As the room looked. Ready some seconds after the end. When processors are missing, the film ends early                                               | Two containers more, a page to film, the checks of the film         |
| (b1) The tracks as they are, by the recorder of LiveKit                   | No. One job for each track. One microphone took 0.14 processor, so ten people with their cameras need about 3. It needs Redis      | As (b2)                                                                                                                                              | As (b2), without our recorder                                       |
| **(b2) The tracks as they are, by a small recorder of ours. Then a film** | **Yes. 0.09 processor measured for a session of 10. The film takes one processor at the lowest priority, when no session is open** | A quiet picture: the shared screen, the speakers, the names. The replay is ready later: about half an hour to an hour and a quarter for each hour    | A recorder of some hundred lines, and the film maker                |
| (c) Sound and shared screen only                                          | Yes, with a quarter of the storage                                                                                                 | No faces. A session without a screen is a sound file. Below the bar                                                                                  | A little less than (b2): the same recorder, a simpler film          |
| (d) A film made in the browser of the host                                | Yes, no load                                                                                                                       | It depends on the computer and the network of one person, and stops when they close the page. The browser of one person would hold the choice of all | A second upload during the session, the difference between browsers |

**The choice is (b2).** During the session the server only copies. The heavy work comes when the server is quiet, and it can be done again.

What it costs in quality, said plainly: the replay does not come at once, it does not show reactions, hands or the grid, and a camera is at most 640 by 360 in it. What it gives that (a) cannot: a person can be left out without cutting the others, the film can be made again when somebody asks to leave it, the layout knows who speaks next and is calm, and each voice has its own file for the transcript.

Why our own recorder. It enters the room as a hidden participant with the official library of LiveKit for Go, chooses the tracks of the people who said yes, and writes what arrives. It does not decode, so it is small. There is no such library for PHP, and the ones for JavaScript and Python decode everything. Go stays inside one folder and one image, behind an interface of our own. When LiveKit offers the same for a low cost and without Redis, the folder goes.

The film runs only when a room is quiet: it waits while a session is open on the instance, at most 2 hours, then runs at the lowest priority. The estimate for the server that exists: 15 to 25 minutes for an hour with a shared screen, 40 to 70 minutes for an hour of many pictures.

### 7.2 Yes, no, and the notice

**A track is stored only while its person has said yes for this event. No answer is a no.**

1. The answer comes from the door, or from a question in the room: when the host presses "Record" and the recording was not announced, or when a person joined before it, each person gets "Ben wants to record this session", the notice, "Be in the recording" and "Stay without being recorded". Nobody is muted, and the session goes on. Until the answer, the person is not recorded.
2. The host reads how many said yes, without names of the ones who said no: "5 of 7 people are in the recording."
3. **A person who said no takes part like everybody else.** They speak, and the replay is silent then. Reason: a choice that takes the voice away is not free. The door says the limit of it: "When somebody uses loudspeakers, their microphone can pick up your voice." The replay says "Some people chose not to be recorded." when that was so.
4. A person changes the answer at any moment, in "More": "Stop recording me" works at once, and what was stored before stays until they take themselves out (7.6).
5. The screen that a person shares follows the same answer. A person who said no reads before they share: "Your screen will not be in the recording."
6. Our server writes the answer as an attribute of the participant. A page cannot change it. The recorder reads it, and follows a change.
7. The proof of a yes is the row of the person in the recording: the time, and the version of the notice. A no is stored nowhere after the session.

### 7.3 Start, stop, and the mark

1. "Record" says what will happen, then a countdown of 5 seconds for everybody. The mark "Recorded" is on the screen of everybody before the first track is stored. It is a word with a dot, in the room, in the small window and at the door. A person who joins later sees it first.
2. A sound of its own and an announcement tell the start and the stop.
3. The mark goes when the recorder says that it stopped. So a mistake is always on one side: a mark without a recording is possible for a moment, a recording without a mark is not.
4. "Stop recording" and "Record" again make a second recording. The film holds all of them, one after the other.
5. The recording stops by itself: at the end of the session, 60 seconds after the last person who can run it left, and when the disk of the server has less than `MEDIA_MIN_FREE_GB` (5) left.

### 7.4 What can go wrong while it runs

1. **Our server asks, the recorder answers.** The recorder never calls us, so nothing arrives late or twice. `rooms:settle` asks each minute, and the webhook "the recorder left" asks at once.
2. A recorder that stopped by force leaves files that play to the last second. The recording gets the state `lost`, and a new one starts by itself with the same answers. The host reads "The recording has a gap of 40 seconds."
3. The recorder writes in a list what it stores, with its times. After the session, the length of the recordings is compared with the time between "Record" and "Stop". A difference above 10 seconds is told: "The recording holds 58 of 60 minutes. A part from 17:32 is missing." The replay says it too.
4. The recorder does not start in 15 seconds: "The recording did not start. The session goes on." with "Try again". The mark never showed.

### 7.5 The film

1. A film is H.264 and AAC in an MP4 of 1280 by 720 at 15 pictures a second, which every browser of today plays, with the start of the file ready for a jump.
2. The layout is computed from the list: the shared screen with the speaker in a corner. Without a screen, the people who spoke in the last minute, four at most. A speaker without a stored camera is a card with the name. A picture stays 3 seconds at least.
3. The film is made in pieces of one layout each, then joined. A second try goes on with the pieces that are missing.
4. States of a replay that the host sees, each with its time, its reason in plain words and "Try again":

| State       | The words                                                                                             |
| ----------- | ----------------------------------------------------------------------------------------------------- |
| `uploading` | "Uploading: 214 of 512 MB." With "Go on" after a lost connection, and "Cancel"                        |
| `waiting`   | "The replay is made when no session is open. About 45 minutes after that."                            |
| `making`    | "The replay is being made: 40 %."                                                                     |
| `ready`     | "The replay is ready to check. Only the people who run this event see it." With "Publish"             |
| `failed`    | "The replay could not be made: the disk is full. The recording is safe until 24 January." "Try again" |
| `none`      | "There is no replay for this session."                                                                |

A published replay is `ready` with a date of publication. The transcript has its own state (section 8) and never holds the film back.

A film never changes its parts. The new file is checked (it opens, it has sound, its length is right by 2 seconds) before the row points to it, and only then the old film goes.

### 7.6 How long it stays, and who takes something out

| What                                 | How long                                                                   |
| ------------------------------------ | -------------------------------------------------------------------------- |
| The parts                            | 7 days after the publication, at most 30 days after the end of the session |
| The film, its text and the chat      | With the event, or until the host deletes them                             |
| The row of a person in the recording | With the replay                                                            |
| An upload that nobody finished       | 24 hours                                                                   |
| Hands, reactions, who is in the room | They are never stored                                                      |

1. **"Take me out"** is on the replay for a person who is in it. While the parts exist: their tracks and their lines go at once, the replay is offline, the film is made again without them, and it is published again by itself. The host reads what happened.
2. After that: their lines go at once, and the host gets the request, with "Cut a passage" (from one time to another, picture, sound and text) and "Delete the replay". A cut needs no parts, so it works for a film of another tool too.
3. The host sees before the publication who is in the replay, by name.
4. Deleting a replay deletes the film, the parts and the text at once. The delete of the event, its space or its community does the same, and the question before it names the replay. The backups keep them until they expire, as every other file.
5. A person who leaves the community stays in a film, as their posts stay. A deleted account becomes "Deleted member" in the text, and its parts go. The page of the deletion names the number of replays, with "Take me out" before. A person finds every replay that they are in on their profile, also in a community that they left.
6. A report about the event covers its replay. A message of the session is reported like every message.

### 7.7 The storage of the community

1. The parts and the films count in the sum: `recordings.size_bytes` and `replays.size_bytes`, a new kind `replays` in `StorageUse`, in the list of the largest files, in `storage:compare` and in `ContentFiles`.
2. Measured with simulated people, an hour takes 3.6 GB of parts with ten cameras and a screen, about 0.3 GB for each camera and 0.7 GB for the screen. The film takes 0.3 to 0.8 GB, and the parts go some days later.
3. "Record" is refused only when the community is full already. When the room that is left looks shorter than the session, the host reads "There is room for about 20 minutes." and can go on.
4. **A recording that runs is never stopped by the limit of the community.** `rooms:settle` writes its size each minute, so the sum is right during the session. The community can go over its limit by one recording, and the film of it is always made. The next new file is refused, as always, and the managers get the messages of today.
5. The disk of the server is another thing: the guard of 7.3, point 5, protects all communities. The health check warns the operator at two times that number.

## 8. The transcript and the captions

1. **One line** has a start, an end, a speaker and a text. The lines are the transcript, the captions (WebVTT) and, later, the search. There is no second copy.
2. A transcript comes from a machine (the speech service) or from a file (`.vtt` or `.srt`) that the host uploads. A file gives the names as they are in it.
3. The speech service runs on the server of the instance, without a connection to another company. The first model is Parakeet TDT 0.6B v3 (25 European languages, times for each word, CC BY 4.0). It is behind an interface, so another model or a service of the operator can take its place.
4. A session has one sound file for each person, so the name of the speaker is known. **No voice is compared with another one.** A film from a file has one sound: its lines have no name, and the host can add names.
5. It runs after the film, one at a time, with 2 processors at the lowest priority, and never while a session is open. For an hour of speech, that is about 15 to 45 minutes on a shared server (an estimate).
6. The state is beside the film: "The text is being written", "The text is ready", "The text could not be written: this language is not known", with "Try again" and the choice of the language.
7. **Correction.** The people who can publish press "Edit the text": one field for each line, the film plays from the line, Enter goes to the next line, and a save sends the lines that changed. "Replace everywhere" corrects a name in the whole text. A corrected line is never overwritten: "Write the text again" asks first.
8. A person corrects nothing alone. They can take themselves out (7.6), or tell the host.
9. The text says how it was made: "A machine wrote this text. It can hold mistakes." After a check: "Checked by Ben."
10. A film without speech for 10 minutes has no lines there. A session without any speech says "No speech found".

Live captions come later: they need the server during the session, and their load is not measured.

## 9. The replay page needs no room

A replay is the same thing for the reader, wherever it comes from. It exists without rooms, and it is built first.

| Source                                                | What the host does                      | What the members get                           |
| ----------------------------------------------------- | --------------------------------------- | ---------------------------------------------- |
| A recording of a room                                 | "Publish"                               | Film, captions, text, names, chat              |
| A file of another tool (MP4 with H.264 and AAC first) | Chooses the file, watches it, "Publish" | Film, captions, text                           |
| A link (YouTube, Vimeo or another address), as today  | Pastes the link. It shows at once       | The player or the link, and the text of a file |

1. An event has one replay. A new source replaces the old one after a question.
2. **An upload** goes in pieces of 8 MB through the API, so it stays inside the limits of a request, shows its progress and goes on after a lost connection or a reload. The size counts in the storage from its first piece, so two uploads never pass the limit together. `REPLAY_MAX_GB` (10) limits one file.
3. With the media service, the file is checked and made smaller when it is not H.264 with AAC, larger than 1080p or above 3 Mbit/s. The film that people watch then replaces the file that was sent. Without the media service, only an MP4 passes, and it stays as it is.
4. **The files are private.** `GET .../replay/film` asks `viewReplay` for each request. On the local disk, the web server then sends the file with `X-Accel-Redirect`, which holds no PHP process and answers a part of a file. The guide for nginx with PHP-FPM gets the same as an `internal` location. On a storage service, a signed address of 5 minutes follows, and the player asks for a new one when it needs it. The address holds no title and no name.
5. The player has play, a bar with the time, captions, speed, volume, full screen, and "Go on at 24:10" on this device. The text is beside the film from 960 px and below it on a phone. It follows the film until the person scrolls, and a press on a line goes there. The browser's find works in it.
6. The download of a film is for the people who can publish. Members get none in the first version: a film with the voices of others stays on its page.
7. The replay of an event is readable by its members only, also in a public space, as today.
8. The plan: a stored film, its text by a machine and a recording need `recordings`. A link and its text from a file need no plan, as today. So `recordings` does not need `rooms` any more, and an instance can have the one without the other. Slice V1 changes `KnowiiFeature::needs()`, the list of features in `SELF_HOSTING.md` and section 3.1 of [Access, plans and sales](../access-plans-sales/design.md).

## 10. The containers

`compose.production.yaml` does not change, and an operator who wants none of this has no new container, port, header, script or button. `compose.media.yaml` holds three optional services, each behind its profile:

| Service   | Profile  | Setting that turns it on | What it is                                                                     | Limits                                                        |
| --------- | -------- | ------------------------ | ------------------------------------------------------------------------------ | ------------------------------------------------------------- |
| `livekit` | `rooms`  | `ROOMS_URL`              | The media server, version pinned                                               | 2 processors, 1 GB                                            |
| `media`   | `films`  | `MEDIA_URL`              | Our image `knowii-media`: the recorder and FFmpeg, with a small HTTP interface | 1.5 processors, 1 GB. FFmpeg uses one, at the lowest priority |
| `speech`  | `speech` | `SPEECH_URL`             | The speech model behind a small HTTP interface                                 | 2 processors, 3 GB                                            |

A room needs `livekit`. Recording a room needs `livekit` and `media`. No service needs Redis. `media` and `speech` have no published port, share the volume of the private files, and accept the application only (`MEDIA_SECRET`). The application gives the recorder a place that is ready to use, so the secret of the media server stays with the application.

**What our server asks of the media server** is one contract, `App\Contracts\Rooms\MediaServer`, with a client of our own over HTTP and JSON: make a room, end it, list the rooms, list the people, remove, mute, write an attribute, sign a place. A place is a signed token of 2 minutes for one session and one person, with the cuid as the only name. Our pages get the names from our API. So nobody can open a room there but our server (`room.auto_create: false`).

**Ports**

| Port                 | For                                                                                              |
| -------------------- | ------------------------------------------------------------------------------------------------ |
| 443 TCP              | The connection of the page, through the proxy, on a name of its own (`rooms.example.org`)        |
| 7882 UDP             | All voices and pictures                                                                          |
| 7881 TCP             | The same, for a network that blocks UDP                                                          |
| 443 UDP and 5349 TCP | The relay of the media server, for strict networks. 443 UDP is free when the proxy has no HTTP/3 |

A few company networks let only TCP on port 443 through. On one server the proxy has that port, so these people read "Your network blocks the session" with what to ask for. A second server, or a second address, closes this gap. The relay is on, so that no browser asks a service of another company for its address. The name of the rooms points to the server itself, because a content network does not carry this traffic.

**Headers.** With `ROOMS_URL`: `connect-src` gets the `wss://` and the `https://` form of it, and the permissions `display-capture`, `screen-wake-lock` and `speaker-selection` open for the site. They hold for every page, because a change of page loads no new document. Without it, the headers stay as they are. The client of LiveKit is in our build and loads with the room only.

**The settings**

| Setting                                          | Default     | Meaning                                                                                                                       |
| ------------------------------------------------ | ----------- | ----------------------------------------------------------------------------------------------------------------------------- |
| `ROOMS_URL`, `ROOMS_API_URL`                     | Empty       | The public address, and the internal one                                                                                      |
| `ROOMS_API_KEY`, `ROOMS_API_SECRET`              | Empty       | 32 characters at least for the secret. An address without them stops the start                                                |
| `ROOMS_MAX_PEOPLE`                               | 30          | In one session                                                                                                                |
| `ROOMS_MAX_CAMERAS`                              | 12          | In one session. Our server gives the right to send a camera. The next person reads "12 cameras are on. Join with your voice." |
| `ROOMS_MAX_SESSIONS`                             | 1           | Planned at the same time on the instance                                                                                      |
| `ROOMS_MAX_MINUTES`                              | 240         | One session                                                                                                                   |
| `MEDIA_URL`, `MEDIA_SECRET`, `MEDIA_MIN_FREE_GB` | Empty, 5    | The media service, and the guard of the disk                                                                                  |
| `SPEECH_URL`                                     | Empty       | The speech service                                                                                                            |
| `REPLAYS_DISK`, `REPLAY_MAX_GB`                  | `local`, 10 | Where the films are, and the size of one file                                                                                 |

1. **The rooms of an instance are booked, not lucky.** An event with a room keeps a slot from its start to its end. A new one beyond `ROOMS_MAX_SESSIONS` is refused when it is published or moved: "Another session uses the rooms of this instance on Tuesday from 17:00 to 18:30. Choose another time, or use another address." An event that has its slot always opens, also when the one before it runs late. So an operator chooses a number below what the server can carry.
2. What an operator reads in `SELF_HOSTING.md`: for a server with 4 shared processors, one session at a time with 12 people. For 30 people, 4 processors more. Both are estimates until the first real sessions, and the page says how to read the load.
3. **The health check** gets `rooms` (the media server answers, its clock agrees), `media` (it answers, the space that is free) and `speech`. They are never a part of `/up`: a room that is down does not take the site down. The page of the event says "The rooms do not answer at the moment. We try again."
4. An update restarts the media server and ends the sessions for some seconds. The people come back by themselves, because `rooms:settle` and each new place make the room again. The update script waits while a session is open.
5. **Two servers.** `livekit` moves alone: `ROOMS_URL` and `ROOMS_API_URL` change, nothing else. The recorder is a participant and reaches it over the network, so the files stay beside the application. A second session at the same time or 30 people are the reasons to do it.

## 11. The data

New tables. Each has `id`, `cuid`, timestamps and `community_id` (cascade).

**`room_sessions`**

| Column                  | Rule                                                                              |
| ----------------------- | --------------------------------------------------------------------------------- |
| `event_id`              | Not null, cascade. Unique where `ended_at` is null: one open session for an event |
| `room_name`             | Unique, random. The media server knows only this                                  |
| `opened_by_id`          | Null on delete                                                                    |
| `opened_at`, `ended_at` | `ended_at` null: open                                                             |
| `end_reason`            | `host`, `no_host`, `empty`, `too_long`, `event` or `team` (check)                 |
| `without_host_since`    | Null, or since when nobody there can run it                                       |

`room_session_removals` holds the session and the person whom the team removed. The rows go when the session ends.

**`recordings`**

| Column                                                   | Rule                                                                                                |
| -------------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| `room_session_id`, `event_id`                            | Not null, cascade                                                                                   |
| `state`                                                  | `starting`, `running`, `stopped`, `lost` or `failed` (check). One that is not over for each session |
| `started_by_id`, `started_at`, `ended_at`, `stop_reason` | As above                                                                                            |
| `folder`, `size_bytes`                                   | The place of the parts, and what they take. Index `(community_id)` with the size                    |
| `stored_seconds`                                         | What the list of the recorder says, for the check of the length                                     |
| `had_people_left_out`                                    | Somebody who said no had the microphone on                                                          |
| `parts_deleted_at`                                       | Null while the parts exist. `size_bytes` is 0 after                                                 |

`recording_tracks`: the recording, the person (null on delete), the kind (`microphone`, `camera`, `screen`), the start and the end in milliseconds, the file.

**`replays`**, one for each event (unique `event_id`)

| Column                                                               | Rule                                                                                      |
| -------------------------------------------------------------------- | ----------------------------------------------------------------------------------------- |
| `source`                                                             | `recording`, `file` or `link` (check). The address of a link stays in `events.replay_url` |
| `state`, `failed_reason`, `progress`                                 | 7.5. `none` when the host said that there is no replay                                    |
| `disk`, `path`, `size_bytes`, `duration_ms`                          | Null for a link                                                                           |
| `published_at`, `published_by_id`                                    | Null: only the people who run the event see it                                            |
| `transcript_state`, `transcript_source`, `language`, `checked_by_id` | Section 8                                                                                 |

`replay_people`: the replay, the person (cascade), `agreed_at`, `notice_version`. `transcript_lines`: the replay, `position`, `start_ms`, `end_ms`, the person (null on delete) or a name from a file, the text (1,000 characters), `corrected_at`. Unique `(replay_id, position)`.

`events.has_room` (boolean) is new, with a check: a room has no meeting address. `chat_messages.event_id` is the third owner of a message, with exactly one of the three set.

**The webhook changes nothing by itself.** A message of the media server is checked (its signature and the hash of the raw body, before any reading), then it says one thing: look at this session again. Our server asks the media server and settles its rows by the answer. So a message that comes late, twice or in another order gives the same result, and one that never comes is replaced by `rooms:settle` a minute later. No message is stored, and its body is never written to a log.

`rooms:settle`, each minute, for each session that is open here or there: check the places, count the people and the ones who can run it, end what has to end (3.3), make a room again that the media server lost, ask for the state of the recording and its size, and end a room there that has no open row here. A second run gives the same result.

## 12. The API, the messages, the personal data

### 12.1 The API

Under `/api/v1/communities/{community}/spaces/{space}/events/{event}`. Each act of the screens is here.

| Route                                                                  | Ability                       | What                                                                                                              | Slice  |
| ---------------------------------------------------------------------- | ----------------------------- | ----------------------------------------------------------------------------------------------------------------- | ------ |
| `GET /room`                                                            | `events:read`                 | Open or not, since when, the notice, the recording, the people who are there. 404 without `joinRoom` or `runRoom` | R1     |
| `POST /room/sessions`, `POST /room/end`                                | `rooms:run`                   | Open the room; end it for everyone                                                                                | R1     |
| `POST /room/place`                                                     | `rooms:join`                  | `{recorded, notice_version}`. Gives the address and the token of a place. 409 when the notice changed             | R1     |
| `PATCH`, `DELETE /room/place`                                          | `rooms:join`                  | `{hand, recorded, camera}`; leave                                                                                 | R1, R4 |
| `PATCH`, `DELETE /room/people/{user}`                                  | `rooms:run`                   | Microphone or shared screen off, lower the hand; remove                                                           | R1, R4 |
| `GET`, `POST /room/messages`, and one message                          | `chat:read`, `chat:write`     | The chat of the session, as the chat of a space                                                                   | R4     |
| `POST`, `DELETE /room/recording`                                       | `rooms:run`                   | Start; stop                                                                                                       | K1     |
| `GET`, `PATCH`, `DELETE /replay`                                       | `events:read`, `events:write` | State, publish, take back, "there is no replay", try again; delete                                                | V1, K2 |
| `POST /replay/uploads`, `PUT .../parts/{number}`, `POST .../complete`  | `events:write`                | An upload in pieces                                                                                               | V1     |
| `GET /replay/film`, `GET /replay/captions`                             | `events:read`                 | The film, with parts of it; the captions as WebVTT                                                                | V1, V2 |
| `GET`, `PUT`, `PATCH /replay/transcript`                               | `events:read`, `events:write` | The lines; a file; the lines that changed                                                                         | V2     |
| `POST /replay/cut`                                                     | `events:write`                | Cut a passage                                                                                                     | K3     |
| `GET /user/replays`, `DELETE /user/replays/{replay}` (under `/api/v1`) | `user:read`, `user:write`     | The replays that I am in; take me out                                                                             | K3     |

`rooms:join` and `rooms:run` are abilities of their own, because the first one gives the voices of other people. A token of a member with `rooms:join` is in the room as this member, by name, for everybody to see. The two are in `FeatureParts` with the feature `rooms`.

### 12.2 The messages

1. The reminder of 1 hour and the calendar file lead to the page of the event, as today. The room opens: the people who said Yes get one line, "Office hour is open", with no email. A host who opens the room twice in one event sends one line.
2. The publication uses the kinds that exist, `event_replay` and `event_replay_yes`, once.
3. New kind `event_recording`, level 1, for the host and the person who recorded: the replay is ready to check, it failed, or somebody took themselves out. No email.
4. The live event carries the cuids of the space and the event only, and the page loads the state again.

### 12.3 Exports

The export of a person: the replays that they are in, with the time of their yes, their lines of the transcripts, and their messages in the chats of sessions. The export of a community: the published films, the texts and the chats. The parts are in none of them: they are working files of some days.

### 12.4 Personal data and legal texts

New: the voice, the picture and the shared screen of a person in a recording, the time of the yes, the text of what they said. Each slice changes the hosted texts and the templates together (data rules 8 to 10).

| Text                     | Change                                                                                                                                                                                                   | Slice      |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| Privacy policy, 2        | "We do not record who attends a meeting" becomes: while a session runs, the server knows who is in the room, to let people in and out. When it ends, this is gone. We keep no list of who came           | R1         |
| Privacy policy, 2        | Voices and pictures pass through our media server and are not kept, unless the session is recorded and you said yes. What is then kept, who watches it, how you take yourself out. The chat of a session | R2, R4, K1 |
| Privacy policy, videos   | A replay can come from our own storage. Films that a host uploads: the host confirms that the people in them agreed                                                                                      | V1         |
| Privacy policy, periods  | `RETENTION_RECORDING_PARTS_DAYS`, `RETENTION_PUBLISHED_PARTS_DAYS`, `RETENTION_REPLAY_UPLOADS_HOURS`, through their placeholders, each with a step of `retention:prune`                                  | V1, K1     |
| Privacy policy, machines | A machine writes the text on our server. No voice is used to recognize a person                                                                                                                          | V4         |
| Data processing          | Section 2 names live rooms, recordings, replays and transcripts                                                                                                                                          | V1, R1     |
| Sub-processors           | None is new: all services run on the server of the instance. When the films go to a storage service, its entry gets the new purpose                                                                      | V1         |
| Terms                    | Who records is the community. A member records nobody with another tool without asking                                                                                                                   | K1         |

Blocks with `{{#feature rooms}}` and `{{#feature recordings}}` hold the words. A person with legal training reads four points before slice K1: the basis for a recording and the words of the notice, a community that accepts minors, the label of a text that a machine wrote, and a written assessment of recordings on a regular basis.

## 13. Accessibility and the keyboard

1. Everything works with the keyboard, without dragging, at 320 px and at 400 % zoom, in both themes and in forced colors. Targets are 44 px on a phone.
2. Keys: `Ctrl+D` microphone, `Ctrl+E` camera, the space bar to speak while it is held. No single letter. No `Ctrl+Alt`, which many European keyboards use for characters. A list of the keys, and a switch that turns them off.
3. A screen reader hears, once and calmly: the recording starts and stops, somebody shares, a hand for the people who run the session, "You are muted", the connection is lost and back. Joins and leaves are not read above 8 people. Reactions are never read. The chat is a log that a person turns on.
4. Every picture has the name, "speaking", "microphone off" and "weak connection" as words. The speaker has a border and a sign, not a color only.
5. A person who signs keeps 20 pictures a second at 640 by 360, can press "I am speaking" to be the large picture, and can be pinned.
6. Reactions and moving parts stop with `prefers-reduced-motion`.
7. The replay has captions as soon as there are lines, and the page tells the host when they are missing: "This replay has no captions. People who do not hear it cannot follow."
8. What is missing in the first version, said on the accessibility page: live captions, and text that appears letter by letter while a person types. The European standard EN 301 549 asks for the second one where there is voice. Until both are there, the rooms are not called fully accessible.

## 14. The hard cases

| The case                                                               | What happens                                                                                                                      | Section  |
| ---------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------- | -------- |
| A member is removed from the community while they speak                | They are out in about a second, and an earlier place does not open. Their tracks up to then stay in the recording                 | 4.1      |
| A dated access ends at 18:00, the session at 18:30                     | They are out at 18:01 at the latest. The door has said it before: "Your access ends at 18:00."                                    | 4.1      |
| A person changes "Yes" to "No" in an event for the ones who said Yes   | They leave with the next check. The page asks first while they are in the room                                                    | 4        |
| A person changes their password on another device                      | Every place of theirs ends, and they join again where they are signed in                                                          | 4.1      |
| The media server does not answer a removal                             | Three more tries, then each minute. The health check says it                                                                      | 4.1      |
| The media server restarts                                              | The room is made again, people come back by themselves. A recording gets a gap that is told                                       | 10, 7.4  |
| The host is late                                                       | "Ben is not here yet." An admin can open. Nobody waits in a room without a host                                                   | 3.1      |
| The host loses the connection                                          | 60 seconds later the recording stops, 10 minutes later the session ends, unless a host comes back                                 | 3.3      |
| The host changes during the session                                    | The rights follow the event at once                                                                                               | 4        |
| The event is moved to another day while a session is open              | The session goes on. The new date gets a new slot, or the move is refused                                                         | 10       |
| Two hosts press "Open the room" together                               | One session: the second one joins it                                                                                              | 11       |
| Two people press "Record" together                                     | One recording                                                                                                                     | 11       |
| Somebody joins while the countdown runs                                | The door shows the notice first. Without an answer they are not recorded                                                          | 7.2      |
| Everybody says no                                                      | "Nobody is in the recording." The host stops it, or goes on alone with their own voice                                            | 7.2      |
| A person who said yes shares a window with the face of one who said no | The door and the share window warn: a shared screen shows what is on it. The host can cut the passage                             | 7.2, 7.6 |
| The community is full in the middle                                    | The recording goes on and the film is made. The next file is refused                                                              | 7.7      |
| The disk of the server is nearly full                                  | The recording stops, the session goes on, the host and the operator read why                                                      | 7.3      |
| The recorder stops by force                                            | A gap of some seconds to a minute, a new recording by itself                                                                      | 7.4      |
| The film fails three times                                             | "Try again" stays for the life of the parts, with the last day in words                                                           | 7.5      |
| A session follows another one all day                                  | The film waits 2 hours at most, then runs at the lowest priority                                                                  | 7.1      |
| A second session after the publication                                 | The replay stays. The host reads "There is a new part. Make the replay again?"                                                    | 7.5      |
| A person takes themselves out while the film is made                   | The film starts again without them                                                                                                | 7.6      |
| The host takes themselves out and nothing is left                      | The replay goes, and the page says "not available"                                                                                | 7.6      |
| The plan of the community ends                                         | Until day 14 nothing changes. Then no new room and no new recording. A session that runs goes on, and every replay stays readable | 9        |
| The operator switches `rooms` off                                      | After the start, open sessions end. The replays and the texts stay                                                                | 10       |
| An event with a room, and the instance has no rooms any more           | The page says "This instance has no live rooms." The host chooses another address                                                 | 10       |
| Two uploads for one event                                              | The second one asks to replace the first                                                                                          | 9        |
| A reload in the middle of an upload                                    | The page asks for the same file and goes on with the missing pieces                                                               | 9        |

## 15. The rules that hold, and their tests

| #   | The rule                                                                                                    | The test                                                                                                                                 |
| --- | ----------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Only `EventPolicy::joinRoom` opens a place                                                                  | Each role, a group space, a "Yes" event, a draft, a cancelled event, a removed person. An architecture test: one caller of the signature |
| 2   | Every end of an access reaches the rooms                                                                    | A test walks each caller of `LiveConnections` with a person in a room: out, or still there when the right holds                          |
| 3   | A removal is tried until it is answered                                                                     | The false server fails 3 times, then `rooms:settle` removes                                                                              |
| 4   | A place gives no right to act on others                                                                     | The content of the token, field by field                                                                                                 |
| 5   | A person without `joinRoom` or `runRoom` does not learn if a room is open, who is there or what is recorded | The page and the API of a visitor, an outsider, a member without the group and a member without a Yes hold no field of it                |
| 6   | No track of a person without a yes is stored                                                                | The recorder with people who say yes, no, nothing, and change it, camera, voice and screen                                               |
| 7   | The mark is there before the first track is stored                                                          | The order of the calls, also when the media server refuses the mark: no recording                                                        |
| 8   | A webhook changes nothing by itself                                                                         | The same message twice, late, for an ended session, and none at all: the same rows. A wrong signature: 401, and nothing is asked         |
| 9   | Nobody unmutes another person                                                                               | No route, and the setting of the media server in the file of Compose                                                                     |
| 10  | A replay that is not published is for the people who run the event                                          | The page, the API, the film, the captions, a program step, the exports                                                                   |
| 11  | A film has no public address                                                                                | The direct path is 404. The film asks the policy for each part                                                                           |
| 12  | Every stored byte of a recording is in the sum, once                                                        | `StorageUse`, `storage:compare`, a cascade, an upload that is not finished                                                               |
| 13  | A recording that runs is not stopped by the limit of the community                                          | The limit is passed in the middle: the state stays `running`, the film is made, the next image is refused                                |
| 14  | A film is shorter than its recordings only with a sentence that says so                                     | A list with a hole, a film that is cut                                                                                                   |
| 15  | "Take me out" leaves nothing of the person in the parts, the lines and the film                             | The files, the rows and the list of the new film                                                                                         |
| 16  | Who was in a room is stored nowhere                                                                         | After a session without a recording: no row and no line of the log with a cuid of a person who joined                                    |
| 17  | Without the settings, nothing of it exists                                                                  | `FeatureSwitchTest`, the headers, the build without a request to a media server                                                          |
| 18  | An event with a slot opens                                                                                  | Two events at the same time with one slot: the second publication is refused. An event that runs late                                    |
| 19  | A corrected line is not overwritten                                                                         | A second run of the machine                                                                                                              |
| 20  | Each task gives the same result when it runs twice                                                          | `rooms:settle`, the film, the transcript, the prune                                                                                      |

**How CI tests a room without a media server.** `FakeMediaServer` implements the contract in memory: rooms, people, attributes, tokens with a clock, and failures on demand. All back-end tests use it. The page talks to an interface of its own, `RoomConnection`, with a false one that plays the events of a list: a lost connection, a second device, a refused camera. The recorder has tests in Go with stored packets, and a stop by force. One more job, "Rooms", starts the real media server and the real recorder in containers. It runs when `compose.media.yaml`, the media image or the contract changes, and each week. It proves what no false server can: a removed person is out, both of their tokens are refused, a person without a yes has no file, and a film comes out of a session of one minute. For a person: two phones, a strict network, a screen reader.

## 16. The slices

One pull request each. **S** is about one part of a day for one builder, **M** a full day. Each has its API, OpenAPI, Bruno requests, roles, exports and legal words, and leaves an application that works.

| Slice | Size | What                                                                                                                                                                                   | Needs  | Before the first real community |
| ----- | ---- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------ | ------------------------------- |
| V1    | M    | **A stored film**: `replays`, the upload in pieces, the private film with parts of it, the player, publish, delete, "not available", storage, the feature `recordings` without `rooms` | -      | Yes                             |
| V2    | M    | **The text beside the film**: `transcript_lines`, a file as source, captions, a press on a line, the correction                                                                        | V1     | Can follow                      |
| V3    | M    | **The media service**: the image, `compose.media.yaml`, the check of a film, making it smaller, states and "Try again"                                                                 | V1     | Yes                             |
| V4    | M    | **The text by a machine**: the speech service, its queue, the languages, the label                                                                                                     | V2, V3 | Can follow                      |
| R1    | M    | **A session by the API**: the contract and its false server, `room_sessions`, places, the check of the places, the webhook, `rooms:settle`, health                                     | -      | Yes                             |
| R2    | M    | **The room**: "Where" in the form, the door, camera, microphone, speaker and grid, leave, end, a lost connection, a second device, the headers. A clickable prototype first            | R1     | Yes                             |
| R3    | M    | **Every place**: the shared screen, the small window, phones, a weak network, picture in picture                                                                                       | R2     | Yes                             |
| R4    | M    | **Taking part**: the chat, hands, reactions, mute, remove                                                                                                                              | R2     | Yes                             |
| R5    | S    | **The slots and the limits**, the page for operators, the update that waits                                                                                                            | R1     | Yes                             |
| K1    | M    | **The recording**: the recorder, the yes, the notice, the mark, start, stop, gap, storage                                                                                              | R4, V3 | Yes                             |
| K2    | M    | **The film from the parts**: the layout, the pieces, the check of the length, the states, the message to the host                                                                      | K1     | Yes                             |
| K3    | S    | **Taking out**: "Take me out", "Cut a passage", the end of the parts                                                                                                                   | K2     | Yes, with K2                    |
| K4    | S    | **Names in the text**: one voice file for each person                                                                                                                                  | K1, V4 | Can follow                      |

1. The order is V1, V2, V3, V4, then R1 to R5, then K1 to K4. V1 to V4 are useful with every other meeting tool, so a community gains before the first room. When the time is short, V2, V4 and K4 come after the move: a film without its text is complete, and the text can be written later.
2. After R5, a community can hold sessions without a recording, on the server of the application.
3. K1 and K2 go on the hosted instance together, so that no recording waits for a film maker that is not there. K3 goes with them, because the notice promises it.
4. The first five real sessions are the measure that nobody has: the operator reads the load and the losses after each, and changes the limits. Before that, R5 has 12 people and one session.
5. The plans (#1910) are not built. V1 adds `Features::allows` with the answer of `Features::exists`, and the plans give it their answer later. No slice waits for them.
6. The first slice changes the state line of this design and its row in the list of designs.

## 17. What is not in the first version

| What                                                         | Why, and where it attaches                                                                                            |
| ------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------- |
| A room of a space                                            | Section 5. A second owner of `room_sessions`                                                                          |
| Live captions, and text while a person types                 | The load is not measured. They attach to the text channel of the media server. The next slice after the first version |
| Small groups with a timer                                    | A second session beside the first one, with new places. Not needed for 10 people                                      |
| Guests without an account                                    | A name, a notice, a yes and a deletion of their own. Members only at first                                            |
| A stream for hundreds of people, a phone line                | Another load and another server                                                                                       |
| Chapters and a summary                                       | A list of times and titles on the replay, typed by the host first                                                     |
| Two questions after the session, questions before with votes | The comments serve today                                                                                              |
| More than one person who hosts                               | The owner and the admins can run each session. The hosts of a cohort come with the cohorts (#1835)                    |
| Blurred background, a stronger filter for noise              | They need a weaker script policy. The filters of the browser are on                                                   |
| Encryption from end to end                                   | The server could then neither record nor write the text                                                               |
| Several qualities of a film                                  | One film of 720p is small. A video service can take over behind the same interface (#1365)                            |
| Search in the texts                                          | With the search of the platform (#123)                                                                                |

## 18. Sources

LiveKit, read on 2026-12-27: [the ports](https://docs.livekit.io/transport/self-hosting/ports-firewall/), [the recorder on an own server](https://docs.livekit.io/transport/self-hosting/egress/) and [its README](https://github.com/livekit/egress), [tokens](https://docs.livekit.io/frontends/authentication/tokens/), [participants](https://docs.livekit.io/intro/basics/rooms-participants-tracks/participants/), [webhooks](https://docs.livekit.io/intro/basics/rooms-participants-tracks/webhooks-events/), [the settings of the server](https://github.com/livekit/livekit/blob/v1.14.1/config-sample.yaml) and [the library for Go](https://github.com/livekit/server-sdk-go). Speech: [Parakeet TDT 0.6B v3](https://huggingface.co/nvidia/parakeet-tdt-0.6b-v3). Private films: [X-Sendfile in FrankenPHP](https://frankenphp.dev/docs/x-sendfile/). Accessibility: [EN 301 549 V4.1.1](https://www.etsi.org/deliver/etsi_en/301500_301599/301549/04.01.01_60/en_301549v040101p.pdf).
