---
title: Documentation
order: 0
tags:
    - guides
    - documentation
    - index
metadata:
    kind: personal
    status: active
    desc: A self-hosted web UI that installs and looks after Podman Quadlet applications, from a catalog or Git.
    image: https://raw.githubusercontent.com/francoism90/.github/main/assets/pods/overview-hero.webp
    technologies: [Laravel, Inertia.js, Vue, Nuxt UI, Podman Quadlet]
---

# Documentation

**Pods** is a self-hosted web UI for [Podman Quadlet](https://docs.podman.io/en/latest/markdown/podman-systemd.unit.5.html): install applications from a catalog or a Git repository, set them up, and look after them on one or more Podman hosts, over SSH. It manages their containers, pods, images, volumes, networks, secrets and journal too. Keep it running on your homelab, stop or remove it on a live server once your applications are set up (they're plain systemd units that don't need it), or run it on your own computer and manage your servers from there.

:::note
Upgrades within Pods 1.x keep your data: `pods-update` migrates the database and keeps your setup, and Pods 1.x stays on version 1 of lpod's JSON contract. An install has one owner. Pods exports volumes but doesn't restore them yet. See [Backups](backups.md) to restore an archive on the host.
:::

## Why Pods

- **Your applications are plain Quadlet files.** A `.container`, `.volume` or `.network` file is a systemd unit that Podman ships with. Pods installs them, starts them and shows what they're doing, but it never adds a format of its own on top. Delete Pods and every application keeps running, managed by systemd as before. You can always edit, install or debug them with `podman quadlet`, `systemctl` and `journalctl`.
- **systemd does the work.** Starting at boot, restarting on failure, logs, timers, dependencies and `podman auto-update` all come from systemd and Podman. Pods adds no daemon or agent of its own on the host. [lpod](https://github.com/foxws/lpod) is a command-line tool that Pods runs over SSH.
- **Pods doesn't have to keep running.** Use it to install and set up your applications, then keep it running, stop it, or remove it (see [Keep it running, stop it, or remove it](installation.md#keep-it-running-stop-it-or-remove-it)). Your applications' own background work, such as a queue worker, can pause too while nobody visits them, and start again on the next visit (see [Pausing background work](suspend.md)).
- **One UI for several hosts.** Every host is an SSH target, the one Pods runs on too, so Pods can also run on your own computer and manage your servers over SSH (see [Run it on your own computer](installation.md#run-it-on-your-own-computer)).

### Compared with

|                                               | What it is                                                                                 | How Pods differs                                                                                                                                                                                                                                 |
| --------------------------------------------- | ------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| [Cockpit](https://cockpit-project.org)        | A web console for a whole Linux server, with a Podman page for containers, pods and images | Pods is only about the applications on a host, and treats them as groups of Quadlet units: install from Git, routes, secrets, setup steps and updates. It runs fine next to Cockpit.                                                             |
| [lerd](https://lerd.sh)                       | A local PHP development environment on rootless Podman                                     | lerd is for developing on your own machine. Pods runs applications on your servers and homelab. An application you develop with lerd can ship Quadlet files and a `pods.yml` to be installed with Pods. See [Compared with lerd](comparison.md). |
| [Laravel Sail](https://laravel.com/docs/sail) | A Docker Compose development environment for one Laravel project                           | Sail is for development, with Docker and Compose. Pods is for running applications, with Podman and systemd, and isn't tied to Laravel.                                                                                                          |
| [Laravel Cloud](https://cloud.laravel.com)    | Managed hosting for Laravel applications                                                   | Laravel Cloud runs and scales your application for you. Pods runs any containerized application on hardware you own, and you're responsible for the host.                                                                                        |
| [Portainer](https://www.portainer.io)         | A container UI for Docker, Swarm and Kubernetes, built around Compose stacks               | Pods doesn't support Docker or Compose. Its applications are systemd units, so they behave like the rest of the host.                                                                                                                            |

## Getting started

- **[Screenshots](screenshots.md)**: see what Pods looks like before you install it.
- **[Installation](installation.md)**: the requirements, and installing Pods on a host with one command.
- **[Getting Started](getting-started.md)**: create the owner, install an application from the catalog, and make your own repository installable.
- **[Compared with lerd](comparison.md)**: what each is for, and one PostgreSQL shared by several applications in Pods.

## Guides

| Guide                                 | What it covers                                               |
| ------------------------------------- | ------------------------------------------------------------ |
| [Application Manifest](manifest.md)   | `pods.yml`: secrets, setup steps, routes, suspend and timers |
| [Proxy](proxy.md)                     | Hostnames and certificates for applications, with Caddy      |
| [Pausing Background Work](suspend.md) | Pausing a quiet application's queue worker or Horizon        |
| [Backups](backups.md)                 | Volume sizes, exporting volumes and restoring them by hand   |
| [Health Checks](health-checks.md)     | Checking that Pods itself is up                              |
| [Development](development.md)         | Working on Pods: setup, commands and tests                   |
| [Architecture](architecture.md)       | How Pods talks to hosts through lpod and SSH                 |
| [Roadmap](roadmap.md)                 | What's planned next                                          |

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

See [Architecture](architecture.md) for the details.
