# 0100. A community has a place for each kind of file, and a move goes file by file

- Status: Accepted
- Date: 2026-12-30
- Issue: #1943, with #1944 and #1946
- Design: [Storage of files](../design/storage/design.md)
- Amends: [0037](0037-course-materials.md) (point 3: the setting of the disk), [0096](0096-a-replay-is-one-film-with-its-transcript-from-any-source.md) (point 2: the setting, and when the right is asked for a film on a service), [0098](0098-a-file-has-one-address-and-its-row-says-where-it-is.md) (consequence 6: `/storage/` stays as a redirect)

## Context

The files of the members are on the disk of one server. The films of several communities do not fit there. An operator needs other places, also a storage service with the interface of S3, and has to move a community there while its members work. The row of each file names its place, a file never changes, and its address does not say where it is (ADR 0098).

## Decision

1. A place is a folder of this server or a bucket. The settings name the places. A wrong setting closes its place and never the site. A place takes files after its check only.
2. A community has one place for its images, one for its course files and one for its films, in its row. A new community gets the places of the settings. Only `storage:move` changes them later. A place holds images, or private files (courses, films), never both, and its group never changes.
3. `FilePlaces::forNew($community, $kind, $path)` is the one function that a writer asks. Every reader and every delete asks the row of the file. A test holds the list of the code that can touch a disk.
4. No bucket is open to strangers. A file at a service opens with a signed address: 5 minutes for a private file, after a check of the right; 2 days for an image, the same address all day. The browser loads the file from the service. An address that was given stays valid until its end.
5. A file is at a place only when a row names it there: its own row, or a line of `loose_files`. One file has one line. The line is committed before the first byte and goes after the file. The transaction in which a row goes, or stops naming a file, writes the line of the delete. The delete is tried until the file is gone. It never takes a file that a row names there, and when a row names it at another place, the file must be there first.
6. Everybody locks the row of a file first, then its lines.
7. A move changes the place of the community first, then brings what each row holds, alone: copy, read back, compare, switch the row. Nobody waits, and there is no pause.
8. The old copy stays for 7 days after its own switch, and then goes by the rule of point 5.
9. Each added place holds a mark with the address of the instance. Without the right mark, nobody writes or deletes there, and "the file is not there" is not believed.
10. The film maker has no way to a service. It writes to the shared volume, and the application brings the film to its place.

**Made exact on 2026-12-30, before the first slice.** Built with P1a:

1. To point 1: the update stops when a setting of before (`UPLOADS_DISK`, `COURSE_MATERIALS_DISK`, `UPLOADS_PUBLIC_URL`) has a value of its own, or when a row names a disk that cannot give its file. It says what to do.
2. To point 2: the row of a community has its places as defaults of the database, so the version of before can still write a community.
3. To point 3: a place takes a file whose path has the form of its kind, in the folder of its community. Nobody outside `FilePlaces` gets a disk. The list of the code also holds the functions of PHP that write a file.

Built with P1b:

1. To point 1: each added place is a mount of its own, and the first check refuses another one.
2. To point 2: a new community gets a place that passed its check also while the disk of this place is away.
3. To point 9: the address of the instance in the mark is asked before the mark itself, because a copy of the instance has the same mark in its database. After a change of `APP_URL`, an added place can only be read until its check takes it again.
4. The export of a community stops at a closed place, names it, and says what to do.

Built with P2a:

1. The line of a delete stays for an hour after its file: the place is asked a second time, for a write that ended late.
2. "It is gone" counts only when it is sure. At an added place, the folder above gave its list. On the disk of the server, the system says that there is no such file.
3. A place that is closed, or that only reads, is no try. Its lines wait, and nothing of them is an error of the delete.
4. One request works 5 seconds on the files of its deletes, all together. The scheduled task goes on.
5. A community that goes has one line for each folder at each place that its rows and its columns name. A page that no community shares goes with its cover and its icon.

Built with P2b:

1. The line of a new file has a lock that ends with the connection of its writer. A writer that is alive keeps its file for as long as it takes. An hour is only the moment when somebody looks.
2. A writer that lost its connection is alive as long as the disk took a byte of its file in the last hour.
3. A row that comes too late, because its owner went, is refused. Nothing is written at the path of a line that another process has.
4. Each file waits for its disk (`fsync`) before its row is there, at each place of this server.

## Consequences

1. An instance without the settings works as before.
2. During a move, a community has files at two places. Everything that reads or deletes a file follows its row.
3. A slow service makes its own files slow, and no page.
4. The service sees the IP address of a reader. It is a sub-processor when it belongs to another company.
5. For a film on a service, the right is asked for each signed address. On this server it is asked for each part, as before.
6. The files of a service need a backup of their own, and the restore has one step more: `storage:find` looks for each file whose row names an older place.
7. Each new file costs two small writes in the database more.
8. A new kind of file adds its case to `KnowiiFileKind`, its place, its delete and its line in the tests.
9. A new writer that changes a file under its old name breaks point 7: a changed file gets a new name.

## Alternatives considered

1. One setting for the whole instance: every community would move together, and a trial with one would not be possible.
2. A pause at the end of a move, then a switch of all rows: people wait, one bad file holds everything back, and the operator has to choose an hour. It protects nothing, because a file never changes.
3. An open bucket for the images: each later rule for an image (#1289) would need a move first.
4. The application fetches a file from the service and sends it: no reader talks to the service, but each film passes the server twice, and each reader of a slow service holds a process.
5. The place in the row of the community as "the one of the instance": a change of the setting would then change the place of every community at once.
6. The checksum that the service gives, in place of a full comparison: it is another one for each service, and for a file in parts it is none of the file.
7. An empty answer of a place without its mark as proof that a file is gone: a disk that is not mounted gives the same answer.
