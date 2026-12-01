---
title: Installation
section: Getting Started
order: 2
tags:
    - install
    - requirements
    - podman
    - ssh
---

# Installation

## Requirements

On each host:

- Podman 6 or newer, running under systemd. Quadlet is part of Podman, so there's nothing else to install for it. Most major distributions package Podman 6 in their current releases; check with `podman --version`
- [lpod](https://github.com/foxws/lpod) 4 in the user's `PATH` (Pods also looks in `~/.local/bin`), and `git` for installing and updating applications from Git repositories and the catalog
- An SSH server, and lingering for rootless users (`loginctl enable-linger`) so their systemd user manager runs without a login

For Pods itself: PHP 8.5+, Node with pnpm, and `ssh` and `ssh-keygen` on the machine or in the container that runs it. Its units use `RunInit=true`, which needs Podman's `catatonit` (`install.sh` checks for it).

## Install

Pods runs on a host as rootless Podman Quadlets, for the user whose applications it manages. One command installs it:

```bash
curl -fsSL https://raw.githubusercontent.com/foxws/pods/v2.0.2/install.sh | bash
```

It installs lpod, checks the host with `lpod doctor` (Podman and Quadlet, cgroups, the systemd user manager, lingering, subordinate IDs, the ports and the rest lpod knows), stopping on a problem and showing how to fix it, then checks what only Pods needs (catatonit and an SSH server), installs Pods' units from `containers/quadlets/production` of its release, fetched with `lpod quadlet fetch`, and its image from `ghcr.io/foxws/pods`, through lpod (`quadlet install`, `image pull`, `secret create`, `pods restart`), runs its setup commands with `podman exec`, adds Pods' SSH key to your `~/.ssh/authorized_keys` so the host shows up as the local environment, and prints a one-time setup code. Open Pods, which sends you to its setup page, and enter the code to create the owner (or pass `--name`, `--email` and `PODS_OWNER_PASSWORD` to create the owner from the terminal instead). Pods listens on `127.0.0.1:9393` (`--port` picks another; Cockpit has 9090): open it on the host, or through an SSH tunnel (`ssh -L 9393:127.0.0.1:9393 HOST`). To update it later, see [Update](#update).

### Pods runs all the time, or sleeps

Pods is a container like any of your applications, not a service your host depends on. Your applications are systemd units, so they keep running, restarting and updating whether Pods is up or not. Stop and start it as any application:

```bash
lpod pods down   # stop Pods
lpod pods up     # start it again
```

By default, Pods runs all the time. On a host where you rarely open it, `--sleep` lets it sleep while nobody has it open, like `cockpit.socket`, so its web server and Reverb don't stay in memory:

```bash
pods-update --sleep          # sleep after 15 minutes without a connection
pods-update --sleep=1h       # or after another time, in minutes or hours
pods-update --no-sleep       # run all the time again
```

A socket, `pods-socket.socket`, then listens on Pods' port, and Pods itself moves 10000 ports up (9393 becomes 19393). The first connection starts Pods and waits until it answers, so the first page after a sleep takes a few seconds. An open tab keeps Pods awake, since Reverb's WebSocket stays connected; a tab hidden for a minute lets go. After the idle time without a connection, Pods and `pods-reverb` stop. The scheduler (`pods-schedule`) and the queue worker (`pods-queue`) keep running, so syncing hosts, daily checks and volume exports go on while Pods sleeps.

- `install.sh` writes `pods-socket.socket` and `pods-socket.service` in `~/.config/systemd/user`, and `pods.container.d/install-sleep.conf`, which moves Pods' port and stops Pods with the socket's proxy. `pods-update` keeps what it finds, as it does for the port; `--sleep` alone keeps the time an install has.
- It needs `systemd-socket-proxyd`, which systemd ships, and a `--port` of 55535 or lower.
- Pods only sleeps behind its own port, on the host or through an SSH tunnel. The proxy can't wake it yet, and would answer 502, so `--sleep` is refused while the `pods` application has a route through the proxy (and with `--proxy`). Adding a route later turns sleep off at the next `pods-update`, with a warning.
- The local environment's settings in Pods show whether it sleeps, after how long, and since when.
- `lpod pods down` stops Pods, but the socket still wakes it. To keep it stopped, stop the socket too: `systemctl --user stop pods-socket.socket`. `--uninstall` removes the socket's units.

Pods 1.x could sleep on demand, through lpod's on-demand socket, which suspend replaces (and lpod 5.0.0 removes). Updating an on-demand Pods turns that off, and `--idle` and `--no-idle` are ignored with a warning. Your applications' background work can still pause while nobody visits them, with [suspend](suspend.md).

**Behind the proxy**, with `--proxy --host`, Pods sets the proxy up itself (`php artisan pods:proxy`, run in its container): it installs `pods-proxy`, gives it the mode and ports the first time, and routes the hostname to Pods while it has no routes yet. Running it again keeps what you changed in Pods since. The proxy reaches Pods' container on `pods.network`, so Pods stays on `127.0.0.1`.

### Workers and memory

Pods' web server is Laravel Octane on FrankenPHP. Each worker keeps a booted copy of Pods in memory and serves one request at a time. FrankenPHP's own default starts two per CPU core, so Pods starts 4: enough for a page to load its parts in parallel, at a fraction of the memory on a host with many cores.

| Setting               | Default | What it does                                                                 |
| --------------------- | ------- | ---------------------------------------------------------------------------- |
| `OCTANE_WORKERS`      | `4`     | The number of workers, or `auto` for two per CPU core                        |
| `OCTANE_MAX_REQUESTS` | `500`   | Requests a worker serves before it restarts, which frees memory it has grown |
| `PHP_MEMORY_LIMIT`    | `512M`  | PHP's memory limit, per process, or `-1` for none                            |

Set them in a drop-in for `pods.container`, which updates keep, then restart Pods:

```bash
printf '[Container]\nEnvironment=OCTANE_WORKERS=2\n' | lpod pods files write pods.container.d/workers.conf --stdin --json
lpod pods restart --json
```

Pods also reads them from its `pods-env` secret, when the unit doesn't set them. A wrong value stops the container with an error in its log (`journalctl --user -u pods`).

`PHP_MEMORY_LIMIT` in a drop-in for `pods.container` applies to the web server only. In `pods-env`, it applies to the queue worker, Reverb and the scheduler too, since they read the same secret. Commands run with `podman exec` get 512M either way.

### Update

`install.sh` also installs `pods-update` in `~/.local/bin`. Run it as the same user to update Pods to the newest release:

```bash
pods-update
```

It fetches that release's `install.sh` and runs it, which keeps the setup it finds on the host: the port, whether Pods sleeps, and the proxy with its settings and Pods' route as you set them in Pods. Pods' data and its `pods-env` secret stay, and lpod is updated when it's older than the release needs. Options go to `install.sh` and change the setup, such as `pods-update --port 9494`. `PODS_REF=v1.0.0 pods-update` installs that release instead, or `PODS_REF=main` the development branch.

Running a release's `install.sh` again with `curl` does the same, and installs `pods-update` on an install from before it existed.

The image of the latest stable release (the newest pre-release before 1.0) is rebuilt every week with the latest Debian and PHP security updates, under the same tags. The units set `AutoUpdate=registry`, so `podman auto-update` (enable `podman-auto-update.timer` to run it daily) picks those up without a new release.

### A hostname for Pods

To reach it by a hostname, add the [proxy](proxy.md):

```bash
curl -fsSL https://raw.githubusercontent.com/foxws/pods/v2.0.2/install.sh | bash -s -- --proxy --host pods.example.com
```

On a host shared with other users, give the proxy other ports with `--proxy-ports 28080,28443`, and add `--behind-proxy` when another proxy in front handles HTTPS. `--uninstall` removes Pods and keeps its data; add `--purge` to remove that too. `--help` lists every option.

To prepare a host (or another user on the same machine) for a Pods that runs elsewhere, use `--no-pods`. It installs lpod and checks the host with `lpod doctor`, and `--authorized-key` adds Pods' public key (**Environments**, **Copy public key**) to that user's `~/.ssh/authorized_keys`. It installs no Pods and no proxy: install the proxy from Pods, in the new environment's settings.

```bash
curl -fsSL https://raw.githubusercontent.com/foxws/pods/v2.0.2/install.sh | bash -s -- --no-pods --authorized-key 'ssh-ed25519 AAAA… pods'
```
