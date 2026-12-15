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
curl -fsSL https://github.com/foxws/pods/releases/latest/download/install.sh | bash
```

It installs lpod, checks the host with `lpod doctor` (Podman and Quadlet, cgroups, the systemd user manager, lingering, subordinate IDs, the ports and the rest lpod knows), stopping on a problem and showing how to fix it, then checks what only Pods needs (catatonit and an SSH server), installs Pods' units from `containers/quadlets/production` of its release, fetched with `lpod quadlet fetch`, and its image from `ghcr.io/foxws/pods`, through lpod (`quadlet install`, `image pull`, `secret create`, `pods restart`), runs its setup commands with `podman exec`, adds Pods' SSH key to your `~/.ssh/authorized_keys` so the host shows up as the local environment, and prints a one-time setup code. Open Pods, which sends you to its setup page, and enter the code to create the owner (or pass `--name`, `--email` and `PODS_OWNER_PASSWORD` to create the owner from the terminal instead). Pods listens on `127.0.0.1:9393` (`--port` picks another; Cockpit has 9090): open it on the host, or through an SSH tunnel (`ssh -L 9393:127.0.0.1:9393 HOST`). To update it later, see [Update](#update).

### Keep it running, stop it, or remove it

Pods is a tool for setting up and looking after Podman Quadlets: install applications from the catalog or a Git repository, give them secrets, routes and volumes, update them, and see what they're doing. It isn't a service your host depends on. What it installs are plain systemd units, so your applications keep running, restarting at boot and updating with `podman auto-update` whether Pods is up or not. That leaves three ways to run it, and you can switch between them at any time.

**Keep it running**, as on a homelab, where you open it often to try applications, check on them and update them. This is what `install.sh` sets up, and it starts at boot.

**Stop it**, as on a live server, once the applications are set up. Pods then uses no memory, and a web UI that can change your applications isn't running. Start it when you need it again, such as to install or update an application:

```bash
lpod pods down   # stop Pods
lpod pods up     # start it again
```

**Remove it**, when you don't need it on that host any more:

```bash
pods-update --uninstall
```

This removes Pods' units and `pods-update`, and keeps its data: the `pods-data` volume (its database and SSH key) and the `pods-env` secret. Installing again picks them up, with your hosts, users and applications' sources as they were. Add `--purge` to remove those too. Either way, Pods' SSH key stays in `~/.ssh/authorized_keys` of each host it managed; remove the line ending in `pods@…` there to take its access away. On a host with the [proxy](proxy.md), `--uninstall` takes Pods' own route off it and leaves the proxy and your applications' routes running (`--proxy` removes the proxy too).

What keeps working without Pods, and what doesn't:

| Without Pods, still works                                          | Needs Pods                                                                      |
| ------------------------------------------------------------------ | ------------------------------------------------------------------------------- |
| Your applications, with systemd starting and restarting them       | The web UI, and installing, updating or changing applications from it           |
| `podman auto-update` (enable `podman-auto-update.timer`)           | Updates from Git, which Pods checks against the source it keeps of each install |
| [Suspend](suspend.md): paused workers start again on a visit       | Pods' daily jobs: verifying and syncing hosts, and pruning volume exports       |
| Timers from a `pods.yml`, and the proxy with its routes            | Volume exports, and the notifications Pods sends                                |
| `lpod`, `podman quadlet`, `systemctl` and `journalctl` on the host | Changing routes or proxy settings, which Pods keeps in its database             |

Pods 1.x could sleep on demand, behind a systemd socket. Pods 2.0 runs until you stop it, since suspend replaces on-demand (and lpod 5.0.0 removes it): updating an on-demand Pods turns that off, and `--idle` and `--no-idle` are ignored with a warning. Your applications' background work can still pause while nobody visits them, with [suspend](suspend.md).

**Behind the proxy**, with `--proxy --host`, Pods sets the proxy up itself (`php artisan pods:proxy`, run in its container): it installs `pods-proxy`, gives it the mode and ports the first time, and routes the hostname to Pods while it has no routes yet. Running it again keeps what you changed in Pods since. The proxy reaches Pods' container on `pods.network`, so Pods stays on `127.0.0.1`.

### Run it on your own computer

Pods doesn't have to run on the hosts it manages. Every host is an SSH target, the one Pods runs on too, so you can install Pods on your own computer, such as a desktop or laptop with Podman, and add your servers as environments. The servers then only need lpod and Pods' key, and never run Pods or its web UI:

1. Install Pods on your computer with `install.sh`, as above. Your computer becomes the local environment, where you can try applications before they go to a server.
2. On each server, as the user that owns its Quadlets, install lpod and add Pods' public key (**Environments**, **Copy public key**):

    ```bash
    curl -fsSL https://github.com/foxws/pods/releases/latest/download/install.sh | bash -s -- --no-pods --authorized-key 'ssh-ed25519 AAAA… pods'
    ```

3. In Pods, use **Add environment** with each server's hostname and that user, and install the proxy from the environment's settings if it needs one.

Your computer has to reach each server over SSH, directly or through a VPN such as WireGuard or Tailscale. Nothing on the servers needs your computer: their applications, the proxy, suspend and `podman auto-update` keep working while it's off. Pods' daily jobs, which check each host's lpod and move older installs along (`pods:verify` and `pods:sync`, at 01:00 UTC), only run while it's on, and a missed run isn't made up. Run them yourself after a while away:

```bash
podman exec --user docker systemd-pods php artisan pods:verify
podman exec --user docker systemd-pods php artisan pods:sync
```

### NixOS (best effort)

Pods and lpod should run on NixOS 26.11 or newer, whose Podman is version 6, but nobody has tried it yet. Please report what you find. Set up the host in `configuration.nix`, not with Home Manager, since Podman's setuid helpers, subordinate IDs, lingering and sshd are system settings:

```nix
{ pkgs, ... }: {
    # Podman, its rootless helpers, catatonit and Quadlet's generator.
    virtualisation.podman.enable = true;

    users.users.youruser = {
        isNormalUser = true;
        linger = true; # runs the user's services without a login
        autoSubUidGidRange = true; # subordinate IDs for rootless containers
    };

    services.openssh.enable = true;
    environment.systemPackages = [ pkgs.curl pkgs.git ];
}
```

After `nixos-rebuild switch`, run `install.sh` as that user, as above. It puts lpod in `~/.local/bin`, and lpod and Pods write the Quadlets to `~/.config/containers/systemd`, which NixOS leaves alone. Where `lpod doctor` suggests `usermod` or `loginctl`, change `configuration.nix` instead.

Pods installs, updates and removes Quadlets at run time. Don't let Nix write into `~/.config/containers/systemd` as well: [quadlet-nix](https://github.com/SEIAROTg/quadlet-nix) and Home Manager put read-only links there, which Pods can't update or remove, and `nixos-rebuild` would undo what Pods changed. Rootful quadlet-nix units (in `/etc/containers/systemd`) can run next to Pods' rootless ones. Keep rootless ones for another user than the one Pods manages, which also keeps Pods away from your own files ([lpod's isolation advice](https://github.com/foxws/lpod/blob/main/docs/configuration.md#isolating-lpod)).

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

### Logs

Pods writes its log to the journal: `journalctl --user -u pods` for the web server, and `pods-queue`, `pods-reverb` and `pods-schedule` for the others. **Settings, General, Logging** picks what goes there, and applies at once, to every one of them:

| Choice                   | What Pods logs                                                                                                                                                                                                          |
| ------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Errors in Pods           | Errors in Pods itself, such as a failed job or a bug, with their stack traces. A host that fails (lpod or SSH) is left out: the page or a toast shows it                                                                |
| Errors and host problems | Also warnings, and a host that fails as one line, at most once every 10 minutes per message. The default                                                                                                                |
| Everything               | Every entry, and every host error with its stack trace. Mails Pods sends while no mailer is set up (`MAIL_MAILER=log`), password reset links among them, are entries too, so pick it only while you look into a problem |

The setting doesn't cover what Pods prints itself: the setup code, the lines each container writes while it starts, the queue worker's line per job, and FrankenPHP's warnings.

### Update

`install.sh` also installs `pods-update` in `~/.local/bin`. Run it as the same user to update Pods to the newest release:

```bash
pods-update
```

It fetches that release's `install.sh` and runs it, which keeps the setup it finds on the host: the port, and the proxy with its settings and Pods' route as you set them in Pods. Pods' data and its `pods-env` secret stay, and lpod is updated when it's older than the release needs. Pods' own application page shows the release it runs on its Source card, with that release's `pods.yml`, so turning on Suspend fills in the queue worker's settings. Options go to `install.sh` and change the setup, such as `pods-update --port 9494`. `PODS_REF=v1.0.0 pods-update` installs that release instead, or `PODS_REF=main` the development branch.

Running a release's `install.sh` again with `curl` does the same, and installs `pods-update` on an install from before it existed.

The image of the latest stable release (the newest pre-release before 1.0) is rebuilt every week with the latest Debian and PHP security updates, under the same tags. The units set `AutoUpdate=registry`, so `podman auto-update` (enable `podman-auto-update.timer` to run it daily) picks those up without a new release.

### A hostname for Pods

To reach it by a hostname, add the [proxy](proxy.md):

```bash
curl -fsSL https://github.com/foxws/pods/releases/latest/download/install.sh | bash -s -- --proxy --host pods.example.com
```

On a host shared with other users, give the proxy other ports with `--proxy-ports 28080,28443`, and add `--behind-proxy` when another proxy in front handles HTTPS. `--uninstall` removes Pods and keeps its data; add `--purge` to remove that too. `--help` lists every option.

To prepare a host (or another user on the same machine) for a Pods that runs elsewhere, use `--no-pods`. It installs lpod and checks the host with `lpod doctor`, and `--authorized-key` adds Pods' public key (**Environments**, **Copy public key**) to that user's `~/.ssh/authorized_keys`. It installs no Pods and no proxy: install the proxy from Pods, in the new environment's settings.

```bash
curl -fsSL https://github.com/foxws/pods/releases/latest/download/install.sh | bash -s -- --no-pods --authorized-key 'ssh-ed25519 AAAA… pods'
```
