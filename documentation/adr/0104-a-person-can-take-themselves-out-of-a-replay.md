# 0104. A person can take themselves out of a replay

- Status: Accepted (2026-12-31). Built: who and what is in a film (points 5, 6 and 9), "Take me out" with its screens (points 1 to 4, 7, 8, 12 and 17), the question before an account goes (point 10), "I did not agree" (point 11) and the list of removals (point 14). A second film of an event, for a later session, comes with the last slice of #1941
- Date: 2026-12-31
- Issue: #1941
- Replaces: point 8 of [ADR 0095](0095-only-a-person-who-says-yes-is-in-a-recording.md) where they differ, and says how its points 9 and 10 are done. Its other points stay. Also how long the files stay, in point 5 of [ADR 0094](0094-a-recording-stores-the-tracks-and-the-film-comes-after.md)
- Design: [Live rooms, recordings and replays](../design/rooms/design.md), sections 7.5, 7.6 and 12

## Context

A person who said yes to a recording can change their mind after the session. The notice before the recording promises them a way out. The film is one file with everybody in it, so nobody can be taken out of the film itself. It has to be made again from the files of the recording, and these stay for a limited time.

[ADR 0095](0095-only-a-person-who-says-yes-is-in-a-recording.md) let a replay stay online for 7 days after a person took themselves out, when it could not be made again. The host needs this time to act. The person does not have to be watched for a week more.

## Decision

**Out of the film**

1. **"Take me out" means that the yes of this person does not count any more.** A film is made only from files that have the proof of a yes (`App\Support\Films\FilmOrder`). So one mark on the proof takes the person out of the files of the recording, out of a film that waits or is made, and out of each later film. The row of the proof stays: it says that there was a yes, and until when.
2. It is for a whole event, with all its recordings. A yes that the person gives later, in another session, is a new one and counts.
3. **The replay goes offline at once, and its film is deleted.** While the files of the recording are there, the film is made again without the person. Then the replay is published again by itself, and nobody is told a second time. A film with a session that nobody has watched (point 6) waits for a person: the members read that the replay is made again and that they can watch it when it is published, and the host gets a message that the film waits for them. A replay that was not published stays so. While the disk with the files is away, the film waits for it and counts no try.
4. **When the film cannot be made again, the replay is offline at once too, and it is deleted after 7 days.** In this time the people who run the event can watch and download the film, take the person out with another tool, and add the result. This is the difference from ADR 0095: the 7 days are for the host, and the members do not see the person in them. The date is stored with the film when the first person goes out, and a second person does not move it. A link that the team adds takes the place of the film, before the date and after it. An act of the team and the end wait for each other, and the page says which one was first.
5. **A film keeps the list of the people whose voice, camera or screen it was made from** (`replay_people`), from the order that made it and not from who said yes. The list is never too short. It can name a person whom nobody sees or hears: the camera was on and somebody else spoke, or a file could not be read. The same list says to a person whether they are in the film.
6. **A film keeps the list of its recordings** (`replays.recordings`). The first film has all recordings of the event. A film that is made again has the same ones, so a session that no host has watched never comes into a published replay. A film with a session that nobody has watched is not published until somebody publishes it. This is also true for a session whose files could not be read for the film before.

**Who**

7. A person takes themselves out under the replay, or in their profile under "Recordings". The profile has every event where they said yes, also when they left the community or cannot see the event any more, and also before there is a film. The routes are `/user/recordings` and `/user/recordings/{event}`.
8. The people who run the event can take out a person who asks them by mail. The person reads in their list that the team did it. The operator of the instance can do the same with the command `replays:take-out`, for a person who cannot sign in any more.
9. **The people who run the event read who is in the replay, by name, before they publish it.** Nobody else gets a name or a number: not a member, not a visitor, and not a token without the ability to read events.
10. **A person who deletes their account is asked first**, when they are in a film: "Take me out" or "Leave me in them". No answer is chosen for them. With "Take me out", a replay that cannot be made again is deleted at once: afterwards nobody can say who has to go. After "Leave me in them" nobody can take them out later, and the question says it. What is recorded and is in no film yet goes in both cases. **Without an answer the account is not deleted**: both answers are for good, so silence can be none of them. This holds for each way to delete an account: the page, the API, and a person who confirms at a provider. The account and all its replays go in one transaction, so a deletion that stops in the middle changes nothing. Who stays, stays for good: the raw files of the account are gone, so a film with a deleted person in it is never made again. When somebody else goes out of it, point 4 holds.
11. "I am in this replay and did not agree" is for each member who can watch the film of a replay, or could until it was made again (a link has none here), and is not in the list of point 5, and for a person who was taken out and can still be heard or seen. The replay stays online while the people who run the event have 7 days to answer, because this is a claim and no proof: one of them takes somebody out who carried the voice or the picture, deletes the replay, or says that the person is not in it, with a reason. Without an answer it goes offline on that day and is not deleted, and nobody publishes it again before the answer. **The request is about the replay and not about one film**: it keeps its own day while the film is made again for somebody else, or has a last day of its own (point 4). It ends without an answer only when its film is deleted or a link takes the place of it. **Another link in the place of a link ends nothing**: the same person waits for the same answer, until the same day. Nobody can know from an address whether the person is still in it, so the people who run the event say it. After a link took the place of a film, a person who asked before can ask about the link at once, and the people who run the event read that they asked before.
    A person who uses it to hurt has limits: one open request for each event, no second one about a film where the answer was "not in it", 5 open ones in a community whose days are not over, and 10 in a day. A request over its day does not count, so a host who never answers does not keep a person in the sixth replay. The people who run the event hear it at once, and all of them two days before the day, because the host can be away. Several people whose days are close together share this second message, and a person who muted the space gets the emails too. The request goes with the account and the event, and its time in the film and its sentence already with the answer. Only its person and the people who run the event ever read it: the export of the community leaves it out.

**What stays true**

12. **The files of a recording stay for `RETENTION_RECORDING_PARTS_DAYS` (30 days), also after the publication.** They are the only clean way out, and most people watch a replay later than in its first week. ADR 0094 and the design wanted to delete them 7 days after the publication: this is not built.
13. The promise is about what came from the microphone, the camera and the screen of the person. What others said of them or showed of them can stay, and the page says so before the press.
14. **What was taken out stays out after a restore.** Each removal is a small file of its own, outside the database, with identifiers, a time and the choices of the person only. A job writes it, queued in the transaction of the removal, so a stop in between loses none. The application does each of them again at every start, before it answers (`removals:apply`). A line changes only what was there at its time, so a yes that came after it still counts. The files go when no backup can hold what they are about any more.
    **A deleted account is in the list too**, because the list would else bring back the person whom it takes out. It goes again as on that day: with its texts or without them, with the answer about the replays, and with the communities that it owned. A new account with the same address has another identifier and stays. When nobody was asked about replays, because the person was in none, a replay that shows them after the restore was gone by then, so they go out of it. A community that the account owns again and did not own on its last day had another owner by then, or was deleted. The list cannot say which. The account does not wait for it: an owner without a name and a sign-in keeps the community until the operator says whose it is.
    **An answer to "I did not agree" is in the list**, else its day would take the replay offline a second time. The reason of the host is not: it is a text about a person.
    **What fails does not stop the start.** When the line takes a person or a replay out, the replay goes offline, and nobody can publish it before the line is done. `app:health` names the file. Only when that is not possible either, or when a file of the list belongs to another user, the start stops.
15. There is no way back in: the files are deleted. The question before the press says it.
16. No instance records before all of this is built.
17. A person whom the host removes from a session is not recorded from this moment on, whatever they said before. What was recorded before has their yes, and it stays until they take themselves out.
18. **A new number of the notice asks again.** The notice names the way out, who downloads the film, and that the whole replay goes when it cannot be made again, so its number is 2. A yes to number 1 puts nobody into a recording any more, also in a session that runs (ADR 0095, point 3). The proof of a session that is over keeps its number: this yes counts for its film, and the way out is the same.

## Consequences

1. The program needs no second place for a film that is made again: the old one is gone before the new one begins. A second film of an event, for a later session, is another matter and comes last.
2. A replay is away for about half an hour for each hour of the session, and longer while live rooms are open. The members read that it is made again. They do not read why.
3. A host can lose a film after 7 days of silence, so this message goes by mail too, at once and again two days before the end. It never says who went out. The person who went out gets one when the film is gone.
4. A copy that a host downloaded is out of reach. The page asks them to delete it. A request for the film that began before the press runs to its end, and each later one finds no film.
5. The disk holds the files of a recording for the whole 30 days: about 3.6 GB for an hour with ten cameras and a screen. An operator with a small disk sets fewer days before the first recording.
6. What the team reads about a replay names people. So it is never the same answer for every reader, and nothing between the server and the browser may keep it.

## Alternatives considered

1. The replay stays online for 7 days when it cannot be made again (ADR 0095): the person said "out" and is watched for one more week.
2. Delete the film at once in every case: one press would take a talk of a year ago from the whole community, and nobody could save it.
3. Keep the files of the recording as long as the film: the notice promises 30 days at most, and they would fill the disk.
4. Always take out a person who deletes their account: a community would lose its replays one by one when members leave, and many of them do not mind. Never to do it: the person cannot act afterwards.
5. A list of the removals in the database: it would be as old as the backup.
