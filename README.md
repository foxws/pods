# Pods

[![Tests](https://github.com/foxws/pods/actions/workflows/tests.yml/badge.svg)](https://github.com/foxws/pods/actions/workflows/tests.yml)
[![Code Quality](https://github.com/foxws/pods/actions/workflows/code-quality.yml/badge.svg)](https://github.com/foxws/pods/actions/workflows/code-quality.yml)
[![License](https://img.shields.io/github/license/foxws/pods)](LICENSE)

<p align="center">
    <img src="https://raw.githubusercontent.com/francoism90/.github/main/assets/pods/overview-hero.webp" alt="The overview of a host in Pods, with its CPU, memory, disk, recent activity and applications" />
</p>

[Screenshots](docs/screenshots.md) • [Documentation](docs/index.md) • [Install](#install)

A self-hosted web UI for [Podman Quadlet](https://docs.podman.io/en/latest/markdown/podman-systemd.unit.5.html): install applications from a catalog or a Git repository, set them up, and look after them on one or more Podman hosts, over SSH. Pods manages their containers, pods, images, volumes, networks, secrets and journal too. Keep it running on your homelab, stop or remove it on a live server once your applications are set up (they're plain systemd units that don't need it), or run it on your own computer and manage your servers from there.

> [!NOTE]
> Upgrades within Pods 1.x keep your data: `pods-update` migrates the database and keeps your setup, and Pods 1.x stays on version 1 of lpod's JSON contract. An install has one owner. Pods exports volumes but doesn't restore them yet. See [Backups](docs/backups.md) to restore an archive on the host.

## Why Pods

- **Your applications are plain Quadlet files.** A `.container`, `.volume` or `.network` file is a systemd unit that Podman ships with. Pods installs them, starts them and shows what they're doing, but it never adds a format of its own on top. Delete Pods and every application keeps running, managed by systemd as before. You can always edit, install or debug them with `podman quadlet`, `systemctl` and `journalctl`.
- **systemd does the work.** Starting at boot, restarting on failure, logs, timers, dependencies and `podman auto-update` all come from systemd and Podman. Pods adds no daemon or agent of its own on the host. [lpod](https://github.com/foxws/lpod) is a command-line tool that Pods runs over SSH.
- **Pods doesn't have to keep running.** Use it to install and set up your applications, then keep it running, stop it, or remove it (see [Keep it running, stop it, or remove it](docs/installation.md#keep-it-running-stop-it-or-remove-it)). Your applications' own background work, such as a queue worker, can pause too while nobody visits them, and start again on the next visit (see [Pausing background work](docs/suspend.md)).
- **One UI for several hosts.** Every host is an SSH target, the one Pods runs on too, so Pods can also run on your own computer and manage your servers over SSH (see [Run it on your own computer](docs/installation.md#run-it-on-your-own-computer)).

### Compared with

|                                                                                           | What it is                                                                                 | How Pods differs                                                                                                                                                                                                                                   |
| ----------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| [Cockpit](https://cockpit-project.org)                                                    | A web console for a whole Linux server, with a Podman page for containers, pods and images | Pods is only about the applications on a host, and treats them as groups of Quadlet units: install from Git, routes, secrets, setup steps and updates. It runs fine next to Cockpit.                                                               |
| [lerd](https://lerd.sh)                                                                   | A local PHP development environment on rootless Podman                                     | lerd is for developing on your own machine. Pods runs applications on your servers and homelab. An application you develop with lerd can ship Quadlet files and a `pods.yml` to be installed with Pods. See [Comparison](docs/comparison.md#lerd). |
| [Podman Desktop](https://podman-desktop.io)                                               | A desktop app for containers, pods and Kubernetes on your own computer                     | Podman Desktop is for the containers on the machine in front of you. Pods runs in a browser and manages the applications on your servers and homelab, as Quadlet units under systemd.                                                              |
| [Portainer](https://www.portainer.io)                                                     | A container UI for Docker, Swarm and Kubernetes, built around Compose stacks               | Pods doesn't support Docker or Compose. Its applications are systemd units, so they behave like the rest of the host.                                                                                                                              |
| [Kamal](https://kamal-deploy.org)                                                         | A CLI that deploys containerized web applications to your servers over SSH, with Docker    | Kamal pushes each deploy from your machine and runs it on Docker. Pods is a UI on the host's Podman and systemd: it installs from Git on the host, and lets you start, stop, update and read the logs of each application afterwards.              |
| [Coolify](https://coolify.io), [Dokploy](https://dokploy.com), [Dokku](https://dokku.com) | Self-hosted platforms that build and deploy applications from Git, with Docker             | These build your application and run it with Docker or Compose. Pods doesn't build images: it installs the Quadlet units an application ships, or that you write, and leaves them as plain systemd units on the host.                              |

## How it works

```text
Browser ──HTTP──▶ Pods (Laravel) ──SSH──▶ host ──▶ lpod … --json ──▶ podman, systemctl, journalctl
```

- **Every host is an SSH target, the local one too.** Pods runs in a container and reaches the machine it runs on through `host.containers.internal`, so local and remote hosts use the same code path.
- **[lpod](https://github.com/foxws/lpod) is the host agent.** Pods never runs `podman` or `systemctl` itself. It only runs `lpod … --json` and reads the JSON it returns. The CLI and the UI do the same thing, and you can always fall back to `lpod` in a terminal.
- **The JSON contract is versioned.** Every payload carries `"contract": 1`. Pods refuses a host that speaks a contract it doesn't know. The fixtures in `tests/Fixtures/lpod/contract-1/` are the spec lpod implements.
- **Quadlets are the source of truth.** An application is a group of Quadlet units (`.container`, `.pod`, `.kube`, `.volume`, `.network`) as reported by `podman quadlet list`. Pods stores no copy of your containers. It only stores the environments (hosts) and its own users.
- **One SSH key per Pods instance.** `pods:install` generates an ed25519 key pair. You add the public key to `~/.ssh/authorized_keys` of the user that owns the Quadlets. When you add a host, Pods pins its host key and refuses to connect when it changes.
- **Secrets only travel on stdin.** Secret values are piped to lpod and never end up in command arguments, logs or the database.
- **Reads are cached for a few seconds** per host (`PODS_CACHE_TTL`). Actions such as start, stop or prune clear the cache, and the pages poll for the new state. Other open pages of the host reload what changed right away, over Reverb (`pods-reverb`, on Pods' own address), so pages only poll for changes made outside Pods, such as CPU and memory: every 10 seconds by default (Settings, General, **Refresh host pages**: off, 3, 5, 10, 15 or 30 seconds, 1, 3 or 5 minutes), and every 5 seconds (or the shorter setting) while a unit starts or stops.

See [docs/architecture.md](docs/architecture.md) for the details.

## Features

- **Environments**: add local and remote hosts, with host key pinning and a contract check
- **Overview**: host stats (CPU, memory, disk, containers), failed units, recent activity, and the applications you pinned, with Start, Stop and Restart
- **Applications**: list, start, stop, restart, redeploy and remove; containers, Quadlet files, logs and secrets per application; add, edit and remove drop-ins, with local ones (`*.local.conf`) kept over updates; install from Quadlet files or a Git repository, with a check before installing, reading the repository's [`pods.yml`](docs/manifest.md) when it has one
- **Containers** and **pods**: list (stopped Quadlet ones too), inspect, logs, stats, start/stop/restart and pruning stopped containers
- **Images**: pull, remove, prune and check for updates
- **Volumes** and **networks**: list, remove and prune, and export volumes as tar archives to download, from the Volumes page or an application's Volumes tab. Scheduled backups are the catalog's Restic application
- **Secrets**: create, update and delete, and add them to the applications that need them
- **Journal**: the host's journal, filtered by priority and time
- **Suspend**: stop an application's queue worker or Horizon while nobody visits it, and start them again on the next visit (see [Pausing background work](docs/suspend.md))
- **Sleep**: stop all of a rarely used application while nobody visits it, and start it on the next visit with a waiting page, through Sablier (see [Sleeping applications](docs/sleep.md))
- **Timers**: start an application's jobs on a schedule with systemd timers, from its `pods.yml`, and run them by hand
- **Proxy**: an optional Caddy per host that gives applications hostnames and certificates (see [Proxy](docs/proxy.md))
- **Settings per host**: `podman auto-update` (schedule and rollback), lingering, and updating lpod to the release Pods needs
- **Installable**: add Pods to your phone or desktop as an app (PWA)

Pods targets **Podman 6+ on systemd**. Docker and Podman Compose aren't supported.

## Requirements

On each host:

- Podman 6 or newer, running under systemd. Quadlet is part of Podman, so there's nothing else to install for it. Most major distributions package Podman 6 in their current releases; check with `podman --version`
- [lpod](https://github.com/foxws/lpod) 4 in the user's `PATH` (Pods also looks in `~/.local/bin`), and `git` for installing and updating applications from Git repositories and the catalog
- An SSH server, and lingering for rootless users (`loginctl enable-linger`) so their systemd user manager runs without a login

For Pods itself: PHP 8.5+, Node with pnpm, and `ssh` and `ssh-keygen` on the machine or in the container that runs it. Its units use `RunInit=true`, which needs Podman's `catatonit` (`install.sh` checks for it).

## Install

Pods runs on a host as rootless Podman Quadlets, for the user whose applications it manages. One command installs it:

```bash
curl -fsSL https://github.com/foxws/pods/releases/latest/download/install.sh | bash
```

It checks Podman, systemd, lingering and SSH, installs lpod, installs Pods' units from `containers/quadlets/production` and its image from `ghcr.io/foxws/pods`, adds Pods' SSH key to your `~/.ssh/authorized_keys` so the host shows up as the local environment, and prints a one-time setup code. Open Pods, which sends you to its setup page, and enter the code to create the owner (or pass `--name`, `--email` and `PODS_OWNER_PASSWORD` to create the owner from the terminal instead). Pods listens on `127.0.0.1:9393` (`--port` picks another; Cockpit has 9090): open it on the host, or through an SSH tunnel (`ssh -L 9393:127.0.0.1:9393 HOST`). To update it later, run `pods-update`, which keeps your setup.

See [Installation](docs/installation.md) for keeping Pods running, stopping it or removing it, giving it a hostname, and preparing other hosts, then [Getting Started](docs/getting-started.md) for your first application.

## Documentation

| Guide                                      | What it covers                                                                        |
| ------------------------------------------ | ------------------------------------------------------------------------------------- |
| [Screenshots](docs/screenshots.md)         | What Pods looks like                                                                  |
| [Installation](docs/installation.md)       | Requirements, `install.sh` and its options, a hostname for Pods                       |
| [Getting Started](docs/getting-started.md) | The owner, the catalog, and making your own repository installable                    |
| [Comparison](docs/comparison.md)           | How Pods compares with other tools, and one PostgreSQL shared by several applications |
| [Application Manifest](docs/manifest.md)   | `pods.yml`: secrets, setup steps, routes, suspend, timers and the catalog             |
| [Proxy](docs/proxy.md)                     | Hostnames and certificates for applications, with Caddy                               |
| [Pausing Background Work](docs/suspend.md) | Pausing a quiet application's queue worker or Horizon                                 |
| [Sleeping Applications](docs/sleep.md)     | Stopping a rarely used application until its next visit                               |
| [Backups](docs/backups.md)                 | Volume sizes, exporting volumes, restoring them by hand, and restic backups           |
| [Health Checks](docs/health-checks.md)     | Checking that Pods itself is up                                                       |
| [Development](docs/development.md)         | Working on Pods: setup, running it under Podman, commands and tests                   |
| [Architecture](docs/architecture.md)       | How Pods talks to hosts through lpod and SSH                                          |

## Development

```bash
composer setup     # install, .env, key, migrate and seed the roles, pnpm install and build
php artisan users:create --super-admin
composer dev
```

See [Development](docs/development.md) for connecting the local host, running Pods under Podman, the commands and the tests.

## Roadmap

Volume restores, invited users with roles per environment, streaming logs, and more of the application catalog. See [docs/roadmap.md](docs/roadmap.md).

## License

The MIT License (MIT). See [LICENSE](LICENSE) for more information.
