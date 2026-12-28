# Files for a server that runs the Compose stack

This folder holds files for any server that runs Knowii with `compose.production.yaml` ([ADR 0046](../../documentation/adr/0046-production-image-and-compose.md)). They name no server and no instance: each value of a server is a setting. The folder `deploy/<instance>/` holds the values of one instance.

| File                              | What it is                                                                                                                                                                                 |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `knowii-update.sh`                | The server fetches a new image by itself: it starts the image with the legal texts of the same commit, checks it, and goes back to the image before when a check fails                     |
| `knowii-update@.service`          | The systemd service that runs the script for one Compose project (`knowii-update@<name>.service`)                                                                                          |
| `knowii-update@.timer`            | The systemd timer that starts the service every 5 minutes                                                                                                                                  |
| `knowii-update.env.example`       | The settings of the script, with their defaults                                                                                                                                            |
| `knowii-update-media.env.example` | The settings of the script for the media services: it starts them again only while no live room is open ([ADR 0092](../../documentation/adr/0092-a-live-room-is-the-place-of-an-event.md)) |
| `nginx-site.conf.template`        | The nginx site of one instance: the host name, the certificate, the two ports, the live connections and the limits of the body                                                             |
| `nginx-rooms-site.conf.template`  | The nginx site of the media server: only the connection of a browser to a live room goes through                                                                                           |

How to install, read the log, stop and roll back: [the runbook "Deploy and roll back acceptance"](../../documentation/runbooks/deploy-and-roll-back-acceptance.md). The same steps work for any instance.

`tests/Unit/ServerUpdateScriptTest.php` runs the script with a fake `docker`, and `tests/Unit/NginxSiteTemplateTest.php` and `tests/Unit/NginxRoomsSiteTemplateTest.php` read the templates.
