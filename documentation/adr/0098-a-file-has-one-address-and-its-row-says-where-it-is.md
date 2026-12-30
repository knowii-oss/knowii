# 0098. A file has one address of the instance, and its row says where it is

- Status: Accepted
- Date: 2026-12-29
- Issue: #1945
- Amends: [0016](0016-resource-images-stored-by-knowii.md) (point 3: the names, the disk and the address of a cover and an icon), [0021](0021-avatars-stored-by-knowii-on-the-user.md) (point 4: the disk of an avatar is on the user too), [0040](0040-stored-sizes-of-uploaded-images.md) (point 4 and consequence 2: the address of an upload does not depend on its storage)

## Context

The images of the members are files on a disk, and the texts of the members hold the addresses of their images. A community must be able to move its files to another place (#1943, #1946), and its texts stay as they are. An image that only members may open (#1289) must not need a new address either.

Most images are in one public folder of the server. The web server sends 50 small images of a page from it in 22 ms. The application needs 240 to 330 ms for the same images, whoever sends the bytes at the end.

## Decision

1. The address of a stored image is `/files/` and its path, for example `/files/uploads/<community>/2026/12/<image>-640.webp`. The path holds the identifier of the file and its size. It does not change when the file moves.
2. The row of a file holds its disk, for each kind of file. A move changes the row.
3. The web server sends a file of the public disk. For every other address under `/files/`, the application finds the row and sends the file from its disk. It opens the file with the path of the row. `App\Support\Files\FileAddress` makes each address, and no other code asks a disk for one.
4. One address has one content: a new image gets a new name. A browser keeps an image for 30 days, a proxy for 1 day.
5. A file that does not exist answers 404 with one line of text, and without a session. The log names a file that a row still has.
6. The texts and their stored HTML hold this address. The models and the renderer write it so, also when a text comes with an address of before (`/storage/...`). A test reads every text column of the database.
7. The fields of the API give the address without a host. In a text that leaves the pages of the instance, the address has its host: today the export of a community and the export of an account. An email and a calendar file hold the words of a text and no image.
8. The address gives an image to the same readers as before: whoever has it. Which images only members can open is decided in #1289, and it changes no address.

## Consequences

1. A page with images is as fast as before, and a browser asks less often.
2. An image on another disk costs one request to the application. The application sends the files of a disk of this server; a storage service is one more branch of the same route (#1943).
3. A client of the API adds the host of the instance to an address that starts with `/`.
4. The operator runs `php artisan storage:link` at the update. Without it, the application sends every image.
5. The migration changes the stored texts with the command `files:addresses`. A return to the release of before needs `files:addresses --back` first, and all images on the public disk.
6. `/storage/...` leads to the address of now, for good. Amended on 2026-12-30 (#1943, [ADR 0100](0100-a-community-has-a-place-for-each-kind-of-file-and-a-move-goes-file-by-file.md)): the link is gone, and a route answers for the forms of a stored image.
7. A new column with a text of members needs the cast `App\Casts\TextWithAddresses` and a place in `ChangeFileAddresses`.

## Alternatives considered

1. An address with the identifier only (`/files/<image>`): it is shorter, but the web server cannot find the file alone. A page with 50 images then takes ten times longer on the server.
2. The address of the disk in the text, changed at each rendering: every reader of a text needs the change, also the exports and the programs that read the API.
3. The address of the disk, and all texts changed at each move: the move of a large community would write all its texts.
4. The old name `/storage/`: no text would change, but nobody could tell an address of the instance from an address of the disk, and a test could not refuse one.
