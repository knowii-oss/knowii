# 0100. A community has a place for each kind of file, and a move goes file by file

- Status: Proposed
- Date: 2026-12-30
- Issue: #1943, with #1944 and #1946
- Design: [Storage of files](../design/storage/design.md)
- Amends: [0037](0037-course-materials.md) (point 3: the setting of the disk), [0096](0096-a-replay-is-one-film-with-its-transcript-from-any-source.md) (point 2: the setting, and when the right is asked for a film on a service), [0098](0098-a-file-has-one-address-and-its-row-says-where-it-is.md) (consequence 6: `/storage/` stays as a redirect)

## Context

The files of the members are on the disk of one server. The films of several communities do not fit there. An operator needs other places, also a storage service with the interface of S3, and has to move a community there while its members work. The row of each file names its place, a file never changes, and its address does not say where it is (ADR 0098).

## Decision

1. A place is a folder of this server or a bucket. The settings name the places. A wrong setting closes its place and never the site. A place takes files after its check only.
2. A community has one place for its course files and one for its films, in its row. A new community gets the places of the settings. Only `storage:move` changes them later. Images stay on the server in the first version, and an added place holds private files only.
3. `FilePlaces::forNew($community, $kind)` is the one function that a writer asks. Every reader and every delete asks the row of the file. A test holds the list of the code that can touch a disk.
4. No bucket is open to strangers. A file at a service opens with a signed address of 5 minutes, after a check of the right. The browser loads the file from the service.
5. A file is at a place only when a row names it there: its own row, or a line of `loose_files`. The line is committed before the first byte and goes after the file. The transaction in which a row goes, or stops naming a file, writes the line of the delete. The delete is tried until the file is gone, and it never takes a file that a row names.
6. Everybody locks the row of a file first, then its lines.
7. A move changes the place of the community first, then brings each file alone: copy, read back, compare, switch its row. Nobody waits, and there is no pause.
8. The old copy stays for 7 days after its own switch. It goes only when the row names another place, the file is there with its size, and the two places are really two.
9. Each added place holds a mark with the address of the instance and a number that goes up. Without the right mark, nobody writes or deletes there. A number that is higher than the one of the database says that the database is an older one, and then no file is copied, switched or deleted until `storage:find` ran.
10. The film maker has no way to a service. It writes to the shared volume, and the application brings the film to its place.

## Consequences

1. An instance without the settings works as before.
2. During a move, a community has files at two places. Everything that reads or deletes a file follows its row.
3. A slow service makes its own files slow, and no page.
4. The service sees the IP address of a reader. It is a sub-processor when it belongs to another company.
5. For a film on a service, the right is asked for each signed address. On this server it is asked for each part, as before.
6. The files of a service need a backup of their own, and the restore has one step more.
7. Each new file costs two small writes in the database more.
8. A new kind of file adds its case to `KnowiiFileKind`, its place, its delete and its line in the tests.
9. A new writer that changes a file under its old name breaks point 7: a changed file gets a new name.

## Alternatives considered

1. One setting for the whole instance: every community would move together, and a trial with one would not be possible.
2. A pause at the end of a move, then a switch of all rows: people wait, one bad file holds everything back, and the operator has to choose an hour. It protects nothing, because a file never changes.
3. Images on a service from the start: they need an address that stays the same all day, and the images of an article change together. They are a slice of their own.
4. The application fetches a file from the service and sends it: no reader talks to the service, but each film passes the server twice, and each reader of a slow service holds a process.
5. The place in the row of the community as "the one of the instance": a change of the setting would then change the place of every community at once.
6. The checksum that the service gives, in place of a full comparison: it is another one for each service, and for a file in parts it is none of the file.
7. An empty answer of a place as proof that a file is gone: a disk that is not mounted gives the same answer.
