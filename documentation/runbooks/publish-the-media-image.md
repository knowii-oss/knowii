# Publish the image of the recorder

`.github/workflows/media-image.yml` publishes the image of the media programs (`media/`, [the recorder](../architecture/recorder.md) and [the film maker](../architecture/film-maker.md)) as `ghcr.io/knowii-oss/knowii-media:<version>`, after each merge into `main` that brings a new version in `media/VERSION`. A version is published once. The first publication needs two steps by hand. You need the rights of an administrator of the repository and of the organization.

## The first time

1. **Allow the publication.** On the page of the repository: Settings, "Secrets and variables", "Actions", the tab "Variables". The variable `PUBLISH_IMAGE` must be `true`. The image of the application uses the same variable. If it is set already, change nothing.
2. **Publish the version.** The merge into `main` starts the workflow "Media image". If the variable came after the merge, start it by hand:

   ```bash
   gh workflow run media-image.yml --ref main
   gh run list --workflow media-image.yml --limit 1
   ```

   The job "Publish" must run, and not be skipped. The registry answers `denied` while the package is not there, and also when it refuses. The workflow takes this word as "not there" only when the API of the packages does not know the package either. So the first publication can have any version.

3. **Make the package public, once.** A new package is private, and a server pulls the image without an account. On the page of the organization: "Packages", `knowii-media`, "Package settings", "Change visibility", "Public". GitHub does not let you make it private again.
4. **Check it without an account**, on any machine with Docker:

   ```bash
   DOCKER_CONFIG="$(mktemp -d)" docker manifest inspect ghcr.io/knowii-oss/knowii-media:0.3.0
   ```

   It prints the manifest. `denied` or `unauthorized` means that step 3 is not done.

Do these steps before you give a server the `compose.media.yaml` that names this version. Its start fails without the image, also for the media server alone when the profile `recordings` is on.

## A later version

1. A change of what the image holds needs a new version in `media/VERSION` and in `compose.media.yaml`. The CI job "The recorder" says so.
2. The merge into `main` publishes it. Nothing is left to do by hand.
3. **The job says `The registry gave no clear answer: ... denied`.** The workflow has no right to the package. On the page "Package settings" of `knowii-media`, "Manage Actions access" must list the repository with the role "Write". Correct it, then run the job again.
4. **The job says `<version> is published already`, and your change is not in the image.** Another change took the same version. Raise the version in a new pull request.
