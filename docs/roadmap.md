---
title: Roadmap
section: Development
order: 12
tags:
    - roadmap
    - planned
---

# Roadmap

This is what's planned after 1.0, roughly in order. Nothing here is a promise, and the order can change.

## Volume backups and restores

Pods exports volumes (see [Backups](backups.md)), but doesn't restore them yet. Next:

1. **lpod.** `lpod volume import NAME --stdin [--stop] --json` replaces a volume's contents with an archive, drafted in [lpod#56](https://github.com/foxws/lpod/pull/56) and not yet tried with real Podman. It can't just call `podman volume import`, which merges: files newer than the archive would stay among the restored ones, such as a database's write-ahead log. It checks the whole archive first, for its end marker too (`tar` lists some cut-off archives without an error), sets the old contents aside and puts them back when anything fails. Try it on a rootless host with SELinux before it's released.
2. **Restore.** An import starts from an archive Pods made, or one the owner uploads. It replaces the volume's contents, so the UI asks for confirmation, shows which applications it stops, and offers to export the current contents first. It runs in `pods-queue` like an export, streaming the archive over SSH from the backups disk, and sends the same kind of notification.

Open questions:

- **Plain bind mounts** (such as `Volume=/var/mnt/photos:/photos`) aren't Podman volumes, so `podman volume export` doesn't cover them. They may need a separate `tar` path, or stay out of scope.
- **Databases** are safer to back up with their own dump tool, named in `pods.yml` (see [More of pods.yml](#more-of-podsyml)).
- **Another disk**, such as an S3-compatible one, for the archives.
- **Scheduled backups** are the catalog's Restic application (see [Backups](backups.md#scheduled-backups-with-restic)), which runs on the host on its own timers. Pods could still show its snapshots, or start a restore from one.

## Proxy

Still open for the optional per-host proxy (see [Proxy](proxy.md)):

- **More DNS providers** for the wildcard mode, each a pinned `--with` line in `containers/runtimes/proxy/Containerfile`, a name in `ProxySettingsData::DnsProviders` and its token variable in lpod.
- **An application's own health checks** for suspend's visits: the proxy leaves out a fixed list of health paths and uptime monitors. A `pods.yml` could name more, such as `suspend.health_paths`, for an application whose checks are elsewhere.
- **Sleeping containers and pods** through [Sablier](https://sablierapp.dev) (foxws/pods#248, #280): suspend keeps the website running, while Sablier stops a container or a pod and starts it on a visit, with a waiting page. The proxy image has its Caddy plugin, and a container's page has a **Sleep** switch. A route only wakes the units it reaches, and the ones no route reaches wake with the main route. The application page lists each unit that sleeps, and shows the application as **Sleeping** while it's stopped, as do the Applications list and the overview. Sleep and suspend work together on different containers (see [Sleeping applications](sleep.md)). Pods sleep as their pod unit too. The Containers and Pods lists show each container or pod that sleeps as Sleeping. Next: rootful hosts. Rootless hosts first.

## Pods 2.0

Suspend replaces on-demand (foxws/pods#135). Still open:

- **lpod 5.0.0 and contract 2.** Pods 2.0.0 ships with lpod 4.4.0 (contract 1), whose `APP routes --json`, `proxy settings --json` and `APP ondemand status --json` let each host import its routes, proxy settings and on-demand applications once. lpod 5.0.0 removes them, with the bash script and on-demand, as contract 2. A later Pods 2.x moves to it, with contract 2's fixtures, once hosts have run 2.0. Pods reads the proxy's state from its application's status and its own settings already, so only those imports are left (foxws/pods#184).

## More of pods.yml

1. **Backups.** `backups` lists the volumes to leave out of "export every volume", and a dump and restore command for a database, run instead of exporting its volume. See [Volume backups and restores](#volume-backups-and-restores).
2. **Linking to Git.** Pick the source from the repository's `pods.yml` in the "Link to Git" dialog, as the install page does, instead of typing its path.
3. **Timers.** Edit a timer's schedule on the application page, as a local drop-in (`APP-NAME.timer.d/schedule.local.conf`), so it's kept over updates. `lpod APP files` only lists Quadlets, and a timer is a plain systemd unit, so lpod has to list and write timer drop-ins too.
4. **Optional drop-ins.** A repository can ship drop-ins, which are always installed, and the drop-in dialog has templates for hardening and the host network. If a repository needs drop-ins that are off unless chosen at install, `options` can name them, with a switch each on the install page.

## Drop-ins

The application page adds, edits and removes drop-ins (see [Getting started](getting-started.md#changing-an-application-with-drop-ins)). Next:

1. **Check before saving.** The Quadlet editor shows the generator's check as you type, but the drop-in dialog can't: `lpod quadlet check` only takes plain file names. It should also take `QUADLET.d/FILE.conf` and check it against the installed Quadlet, so a wrong section or a typo shows up before the restart. The same goes for a repository's drop-ins, which the install page and updates check the Quadlets without, and whose host access isn't listed yet.
2. **Suspend suggestions.** `SuggestSuspendSettings` leaves every drop-in out, so a queue worker started from a local drop-in isn't suggested. It should read `*.local.conf` and only leave out lpod's own.

## SELinux

The container builder labels host folders, and the Quadlet editor and the install page point out a `Volume=` host folder without a label. Still open: a host folder behind a `.volume` with `Type=none` (`jellyfin-media.volume:/media`), whose label goes on the container's `Volume=` line while lpod reports the volume's `Device=`. Pointing that one out needs both files, and lpod to report which containers mount the volume.

## NixOS

The installation docs describe a best-effort NixOS 26.11 setup, and Pods' units no longer name `/usr/bin/...`, but nobody has tried it on NixOS yet. Try it on a NixOS machine, fix what turns up, and only then decide whether a module or flake is worth shipping.

## Installing applications from a checkout

Pods installs Quadlets from Git. Development setups, such as a Laravel application's `containers/quadlets/development`, build their image from a checkout on the host and mount it into the containers. `lpod quadlet fetch` should read a directory on the host as well as a Git repository, so Pods can install those, and show the build's progress while the first start builds the image.

## Later

- **Invited users.** The owner invites users and gives each a role per environment (viewer, operator or admin), using spatie/laravel-permission. Host routes are already scoped per environment and go through policies, so this doesn't need a rewrite.
- **Streaming logs** for applications, containers and the journal, instead of polling.
- **Live host state for changes made outside Pods**, such as a unit that crashed or finished starting. The overview lists the last day of `podman events`, but pages still poll for these. A watcher of `podman events` per host could broadcast them instead, though it would keep an on-demand Pods awake.
- **Notifications when an application goes down**, and when it's back up: on the Notifications page, as a toast (broadcast) and by email, with each channel to turn on or off. One notification per outage, after a short delay, so a restart or an update doesn't send one, and none for an application that was stopped on purpose or sleeps on demand. A crash loop counts as down, even while systemd reports it as starting. Email needs mail settings first, since `install.sh` sets `MAIL_MAILER=log`. Open questions: what notices it while an on-demand Pods sleeps (the watcher above, or a systemd `OnFailure=` on the host), whether a host Pods can't reach counts as down, and which other channels to add, such as web push or a webhook.
- **More of the application catalog:** brand logos, and more of lerd.sh's services in [foxws/quadlets](https://github.com/foxws/quadlets).
- **Application metadata on the Applications list**: the label, description and icon of the stored `pods.yml`, as the application page shows them.
- **Pagination for long lists.** Once a host's lists get long, `DataTable` and the catalog grid can show a page at a time with `UPagination`. This saves rendering, not host calls: lpod still returns the whole list.
- **Show the commands.** Each action can show the `lpod …` commands it runs, with a copy button, so they can be run on the host by hand. Multi-step flows (install, update) show the commands in order, and a secret or a password shows as a placeholder on stdin, never its value.
- **Labels on resources.** Tags, a color and a description for applications, containers, pods, images, volumes, networks and secrets, to filter the lists by. These live on the host, so Pods keeps them in a table of its own keyed by environment, kind and name (not a container's ID, which changes when systemd recreates it), tagged with spatie/laravel-tags, and forgets the rows of resources that are gone, like `pods:sync`. A description of its own shows instead of the one in `pods.yml`.
- **A terminal.** A shell in a container (`podman exec -it`) or on the host, in the browser with xterm.js. lpod's JSON contract doesn't fit a two-way stream, and Octane workers shouldn't hold one open, so this would be a package of its own: a small bridge between a WebSocket and a PTY over SSH, run as its own Quadlet, that Pods hands a short-lived signed token per session. It needs the invited users' roles first (only an admin of an environment gets a shell, or only the owner until then), an idle timeout, and a log of who opened which shell.
- **Compose to Quadlet.** A converter, possibly AI-assisted. Pods itself stays Quadlet-only: no Docker and no Podman Compose.
