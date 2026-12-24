---
title: Getting Started
section: Getting Started
order: 3
tags:
    - setup
    - catalog
    - quadlet
    - first-application
---

# Getting started

## First steps

Once `install.sh` is done:

1. **Create the owner.** Open `http://127.0.0.1:9393` on the host (or `ssh -L 9393:127.0.0.1:9393 HOST` and open it on your own machine). Pods sends you to **Set up Pods**. Enter the setup code `install.sh` printed, then your name, email address and password. If you lost the code, `journalctl --user -u pods` shows it again.
2. **Check the local environment.** **Environments** lists the machine Pods runs on as the local environment, already connected. Its overview shows CPU, memory, disk and any failed units.
3. **Install an application from the catalog.** Open **Applications**, then **Install application**, and search the **Catalog** for Memos. Pick it, check the Quadlet file Pods shows you, keep **Start after installing** on, and press **Install memos**. Memos listens on `127.0.0.1:5230` on the host. Its page has its containers, its journal, and Start, Stop, Restart, and Pull and redeploy.
4. **Add another environment (optional).** As the user that owns the Quadlets there, run `install.sh --no-pods --authorized-key '…'` with Pods' public key (**Environments**, **Copy public key**), or install lpod (see [Requirements](installation.md#requirements)) and add the key to `~/.ssh/authorized_keys` yourself. Then use **Add environment** with its hostname and that user. Another user on the machine Pods runs on is `host.containers.internal`, with its own lingering (`sudo loginctl enable-linger USER`), and its proxy on ports such as 28080 behind the main one. Pods pins the host's key on first contact. To manage only servers from Pods on your own computer, see [Run it on your own computer](installation.md#run-it-on-your-own-computer).

Each Pods release needs a matching lpod. When a host has another one, its **Settings** page offers **Update to vX**, which runs `lpod self-update` over SSH as that host's user, since each user has their own lpod. Pods then checks the version the host reports.

Next, give an application a hostname with the [proxy](proxy.md), or make your own repository installable, as below.

## Your first application

An application is a group of plain Quadlet files. Pods shows every application Podman knows about (`podman quadlet list`), however it got there:

- **From a Git repository** with Quadlet files, through **Install application**, **Git repository**. This is the only way that stores where the files came from, so Pods can offer updates and setup steps. A `pods.yml` is optional.
- **From Quadlet files you paste** on the same page.
- **From a terminal**, with `podman quadlet install` or `lpod quadlet install`. Pods shows these too, with their containers, logs and Start and Stop, but without a source to update from.

### What files reach on the host

Before you install files, or save them in the Quadlet editor, Pods lists what they reach on the host beyond their containers: folders they bind-mount, commands systemd runs on the host, and arguments passed to Podman unchecked. A repository's drop-ins are checked and listed too, once the host has lpod 4.12.0 or newer. Read those lines, especially for a repository you don't know.

To keep Pods (or anyone running lpod) from removing volumes, secrets or other things by mistake, list them under `protect` in lpod's [`lpod.conf`](https://github.com/foxws/lpod/blob/main/docs/configuration.md) on the host. The host's **Settings** page shows what's protected, and Pods shows lpod's refusal when you try. It's a guardrail, not a security boundary: to keep Pods away from your files, give the applications their own user.

### An example repository

A `pods.yml` next to the files tells Pods what to call the application and which routes it has. This example runs [traefik/whoami](https://github.com/traefik/whoami), a tiny web server that answers with the request it got:

```text
hello/
├── pods.yml
└── quadlets/
    ├── hello.container
    └── hello.network
```

`quadlets/hello.network` gives the application a network of its own, which the proxy joins to reach it by name:

```ini
[Network]
```

`quadlets/hello.container`:

```ini
[Unit]
Description=Hello

[Container]
Image=docker.io/traefik/whoami:latest
AutoUpdate=registry
Network=hello.network
# For the proxy. Without it, publish a port instead: PublishPort=127.0.0.1:8080:80
ExposeHostPort=80

[Service]
Restart=on-failure

[Install]
WantedBy=default.target
```

`pods.yml`:

```yaml
version: 1
name: hello
label: Hello
description: Answers with the request it got
icon: i-lucide-hand

sources:
    production:
        path: quadlets

routes:
    app:
        upstream: systemd-hello:80 # Quadlet names the container systemd-hello
        description: The web page
```

### Installing it

Push it, then in Pods:

1. Open **Install application**, **Git repository**, enter the repository URL and **Fetch repository**. Pods reads `pods.yml`, fills in the name, and shows the two files.
2. Under **Hostnames**, press **Suggest** for a name such as `hello.home.arpa`, or type your own. This needs the [proxy](proxy.md) on that host. Without it, leave the hostname empty and use the `PublishPort=` line instead.
3. Press **Install hello**. Open the hostname, and whoami answers. You can change the hostname later on the application's **Routes** card.

The files stay plain Quadlets, so `podman quadlet install --application=hello quadlets` installs the same thing without Pods. Installed from a branch, the application's page offers the branch as an update once a commit changes the application's directory or its `pods.yml`, so a commit to another application in the same repository doesn't count. Installed from a tag, it offers newer tags. The Applications list marks every application with an update. An update pulls the images the new files name before it stops the application, so a tag that moves, such as `latest`, starts on its newest image, and an image the host can't pull leaves the application running as it was. An application that wasn't running before the update, stopped or failed, gets the new files but stays stopped until you start it. For secrets, setup steps and on-demand, see [pods.yml](manifest.md). [foxws/quadlets](https://github.com/foxws/quadlets) has more examples.

## Changing an application with drop-ins

A drop-in changes some keys of a Quadlet without editing the file itself, such as a memory limit for a container from the catalog. On the application's **Quadlet files** tab, **Add drop-in** picks the Quadlet and a name, and Pods saves it next to it as `hello.container.d/NAME.local.conf`. **Edit** and **Remove** work on every drop-in except lpod's own (`lpod-*.conf`), which come from the application's settings, such as on-demand. systemd only applies a drop-in when the unit restarts, so Pods offers to restart the application afterwards.

### Templates

A container's page has **Add drop-in** on its **Quadlet** tab too, and lists the Quadlet's drop-ins there in the order they apply, with a link to edit them on the application's **Quadlet files** tab. **Start from** fills a new drop-in with a template for the Quadlet's type, which you edit before saving: **Logging** (`LogLevelMax=` and a rate limit, so a noisy container can't flood the journal, and a commented-out `LogDriver=none`, which discards its output altogether), **Resources** (`MemoryMax=`, `CPUQuota=`, `TasksMax=`), **Lifecycle** (the restart policy, start and stop timeouts, and start limits), and, for a container, **Volumes**, **Hardening** (`NoNewPrivileges=true`, with dropped capabilities and a read-only root commented out, since they break some images) and **Host network** (`Network=host`, which skips the user-mode network, but opens the container's ports on the host itself and keeps the Pods proxy from reaching it by name). **Volumes** starts with an empty `Volume=`, which drops the volumes the Quadlet mounts, followed by the Quadlet's own `Volume=` lines, so you change the ones you want, such as swapping a named volume for a host folder. A volume you delete from the list is no longer mounted. The values are examples, not recommendations: a memory limit too low for the application stops it. Container output reaches the journal at the info level, so `LogLevelMax=` below `info` hides it. The drop-in and Quadlet editors link to Podman's page on the keys of the Quadlet's type, for the Podman release the host runs.

With lpod 4.9.0 or newer on the host, Pods shows what these change. The containers list shows a container's memory limit under its memory, in a warning color from 90% of it. The Applications list has a CPU column, and a badge with how often systemd restarted an application by itself since it was last started by hand. The overview lists those applications under what needs attention, and shows whether SELinux is enforcing. The install page lists a container's `AddDevice=`, such as a GPU, with what else it reaches on the host.

### Host folders and SELinux

On a host with SELinux enforcing, a container can only read a host folder it mounts with an SELinux label: `Z` for a folder of this container (and its pod) only, or `z` for one other applications share, as in `Volume=%h/Media:/media:z`. Hosts without SELinux ignore the label. The container builder adds `Z` to a host folder unless you choose otherwise, and the install page and the Quadlet editor point out a `Volume=` host folder without one. Never label a system folder, such as `/etc` or your home folder itself: other services on the host use them. Podman labels named volumes itself.

Instead of `z` or `Z`, you can label a folder on the host yourself, which Podman then doesn't relabel on every start. The builder shows these commands for a host folder with **No label**:

```bash
# Label it once, so it survives a relabel of the host
sudo semanage fcontext -a -t container_file_t "$HOME/Media(/.*)?"
sudo restorecon -Rv "$HOME/Media"
# Or for now only, until the next relabel
chcon -Rt container_file_t "$HOME/Media"
# Check the label: container_file_t
ls -Zd "$HOME/Media"
```

Like `z`, this lets every container use the folder.

`U` (**Container user** in the builder) makes the container's user the owner of the folder and everything in it, on every start and on every host, with or without SELinux. On a rootless host that's one of your subordinate UIDs, so you can't edit those files on the host any more without `podman unshare`. Use it only for a container that runs as another user: with `UserNS=keep-id`, it's a slow no-op. The builder never adds it to a system folder. To give a folder back to you, run `podman unshare chown -R 0:0 "$HOME/Media"`.

### Starting at boot, and sleeping

**Start at boot** and **Manual start** turn starting at boot on or off for a container, pod or kube unit, both as `start.local.conf`, so one replaces the other. Manual start writes an empty `WantedBy=` under `[Install]`, which drops the Quadlet's own `WantedBy=default.target`. A drop-in that sorts after it and sets `WantedBy=` again still wins. Neither starts nor stops the unit now: they apply at the next boot.

**Sleep with Sablier**, for a container, writes `sleep.local.conf` with `[X-Sablier]` `Enable=true`, which lets [Sablier](https://sablierapp.dev) from the catalog start and stop the unit, and `SuccessExitStatus=143` under `[Service]`, so a unit Sablier stopped ends inactive rather than failed and can wake again. The codes add to the Quadlet's own. Add the code your image exits with when SIGTERM stops it some other way, such as `2` for `traefik/whoami`. See [Sleeping applications](sleep.md) for how to set it up and what Pods does with it.

### Your drop-ins and the repository's

A local drop-in (`*.local.conf`) belongs to you rather than the application's source. It never counts as a change outside Pods, and updates leave it on the host as it is. That makes it the place for overrides you want to keep over updates, instead of editing a file Pods installed.

A repository can ship drop-ins too, in a folder next to the Quadlet (`hello.container.d/memory.conf`). The install page lists them with the Quadlets and ticks them along, and Pods writes them next to their Quadlets before the units first start. They're part of the source: an update replaces them, and removes one the new release no longer has. A repository's own `*.local.conf`, and lpod's `lpod-*.conf`, aren't installed, since those belong to the host. Installing drop-ins needs lpod 4.8.0 or newer on the host.
