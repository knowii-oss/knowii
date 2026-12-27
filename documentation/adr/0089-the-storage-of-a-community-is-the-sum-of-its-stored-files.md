# 0089. The storage of a community is the sum of its stored files

- Status: Accepted
- Date: 2026-12-27
- Issue: #1909
- Design: [Access, plans and sales](../design/access-plans-sales/design.md), sections 5.1 and 5.2

## Context

A community stores images, files of courses and images of captured articles, and later recordings. An instance needs to know how much, and to set a limit. The rows of these files are deleted in several ways, and some of them are cascades of the database, which no code sees. An image is stored with smaller versions, and only the size of the original is kept.

## Decision

1. The storage of a community is computed: the sum of the sizes in the rows of its files (`StorageUse::of`). No counter is stored.
2. The size is the one of everything that is stored for a file: `uploads.stored_bytes` holds the original and its versions, `community_resources.captured_images_bytes` the images of a captured article. `course_materials.size_bytes` stays. A command measures the files that exist.
3. Text, the pictures of accounts, the pictures of web pages that communities share, and export files do not count.
4. A new file has a quick check before the work, and the real one in the transaction that writes its row, under a lock on the community (`FOR NO KEY UPDATE`). A refused file is deleted at once.
5. The other limits of a community (members, team, spaces) use the same way: counted in the transaction that writes, under the same lock.
6. A limit refuses what is new. It never deletes, hides or closes something.
7. A personal community counts for its owner: the sum of all of them, under a lock on the account.
8. A nightly task compares the rows with the files and logs a difference. It repairs nothing.
9. An instance sets the limit in its configuration (`COMMUNITY_STORAGE_GB`, `PERSONAL_STORAGE_GB`). No value is no limit.
10. A refusal answers 409 with the reason `storage_full`: the same file goes through when somebody made room.
11. "Full" is less room than the largest image that a person can send, and never more than a tenth of the limit. Files that do not fit are refused, so the use almost never is the whole limit.
12. The managers are told at 80 % and when the storage is full, once each. A row of `storage_alerts` for each message, written under the lock of point 4, says that they know. It commits also when the file is refused, and it goes when the use was under 70 %. In the notifications, "full" takes the place of a "nearly full" that the person did not read.

## Consequences

1. The number is right after every delete, import and restore, without code for it.
2. A new kind of file adds its size to the sum. A test uploads one of each kind and compares the sum with the disk.
3. Uploads of one community wait for each other for the time of one sum. The work on the file is done before the lock.
4. A capture never fails for storage: it keeps the text, and leaves the images out.

## Alternatives considered

1. A counter on the community: each cascade, import and repair has to correct it, and a missed one stays wrong. It can come later behind the same method, when a measure asks for it.
2. The size from the storage service: slow, one call for each folder, and not known at the moment of the check.
3. A check before the upload only: two files at the same moment would both pass.
