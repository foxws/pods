---
title: Application Manifest
section: Configuration
order: 5
tags:
    - pods.yml
    - manifest
    - catalog
    - secrets
    - timers
    - suspend
---

# Application manifest (pods.yml)

A repository can tell Pods how to install it with a `pods.yml` in its root, or in a directory per application. When you add an application from Git, Pods reads it to offer the repository's Quadlet directories, fill in the application name, and explain and fill in the secrets the units need. It never changes the Quadlet files: they stay installable with plain `podman quadlet install`, and a repository without `pods.yml` installs as before.

```yaml
version: 1 # Pods ignores manifests of a version it doesn't know
name: hello # the default application name
label: hello # shown in the catalog, like the keys below
description: Self-hosted video library
author: Example
icon: i-lucide-film # a Lucide icon
category: Media
website: https://hello.example.com
repository: https://github.com/example/hello # its source code
notes: Shown before installing.
start: false # turn off "Start after installing" by default, for an application to set up first

sources: # Quadlet directories to choose from, relative to this pods.yml
    production:
        path: containers/quadlets/production
        description: The published image

secrets: # how to ask for the secrets the units use
    hello-env:
        description: Your .env file
        format: dotenv # a text area; other secrets can read keys from it
    hello-pgsql-password:
        from: hello-env # filled in from DB_PASSWORD in the .env above
        key: DB_PASSWORD
    hello-app-key:
        generate: true # filled in with a random value

after_install: # commands to run once the units are up, from the application page
    install:
        label: Install hello
        container: hello # the container's Quadlet, without .container
        user: docker # optional, like workdir
        command: php artisan app:install --no-interaction # split on whitespace
    admin:
        label: Create the first admin
        container: hello
        command: php artisan users:create --super-admin --password-stdin --no-interaction
        inputs: # asked for before the step runs
            name:
                option: --name
            email:
                type: email # text (the default), email or password
                option: --email # passed as --email=VALUE
            password:
                type: password # an input without an option goes on stdin

after_update: # commands to run after each update, once the new units are up; names differ from after_install's
    migrate:
        label: Migrate the database
        container: hello
        user: docker
        command: php artisan migrate --force --no-interaction

routes: # upstreams the Pods proxy can give a hostname; Pods asks for the hostnames
    app:
        upstream: systemd-hello:8000 # a container and its port
        description: The web app # the first route is the main one, unless another says main: true
    ws:
        upstream: systemd-hello-reverb:6001
        via: main # optional: go where the main route goes, for an app that routes its own hostnames

suspend: # background containers that may pause when the application is quiet
    containers: [hello-horizon] # container Quadlets of the app, without .container; never its main one
    after: 15min # without a visit; from 1min to 30d, such as 1h 30min (the default is 15min)
    idle_command: # optional: exits 0 when there's no work left
        container: hello-horizon # runs there, as that container's user
        command: php artisan podman:idle

timers: # containers a systemd timer starts on a schedule; the keys are the directives they become
    backup: # lpod writes APP-NAME.timer, here hello-backup.timer
        description: Backs up the database
        container: hello-backup # a container Quadlet of the app that runs once and exits (Type=oneshot)
        on_calendar: daily # OnCalendar=, or a list of calendar events
        persistent: true # Persistent=: catch up on a run missed while the host was off
        randomized_delay_sec: 30min # RandomizedDelaySec=
        timeout_start_sec: infinity # TimeoutStartSec= for the container, in a drop-in

volumes: # bind volumes whose folder on the host Pods asks for when installing
    hello-source: # a volume Quadlet of the app, without .volume, with Type=none, Options=bind and a Device=
        label: Checkout
        description: Your checkout of hello, mounted as /app
        build: hello # optional: a build Quadlet, without .build, whose paths in that folder move with it
    hello-videos:
        label: Videos
        follows: hello-source # optional: moves along with hello-source while its folder is inside that one's
```

Every key is optional. Containers are named by their Quadlet without `.container`; a name written with it, such as `hello-horizon.container`, is taken without it. When you fetch a directory, Pods reads the nearest `pods.yml`: the one in that directory, or else in a directory above it. Secret values stay in the browser until you install, and go to the host on stdin like any other secret. After an update, the application page asks for the new release's `after_update` steps, which take inputs like setup steps, and only counts a step as done once it ran since that update. A step's inputs aren't stored; at most one input goes on stdin, and a password always does, so it never shows in the arguments. A manifest Pods can't read is shown as a warning and ignored, so the files can still be installed.

Pods sets up the `timers` after installing and after each update, so they follow the release: a timer the new `pods.yml` no longer names is removed. The application page has a Timers card with each timer's schedule, next and last run, and **Run now**. A timer starts what its container `Requires=`. `timers` are for jobs that live on the host; a Laravel scheduler keeps its own container running `schedule:work`. `suspend` and `idle` aren't timer names, since lpod writes `APP-suspend.timer` itself, and `APP-idle.timer` on hosts that had on-demand.

## Volumes

`volumes` names the bind volumes whose folder on the host is the user's to choose, such as the checkout a development setup mounts and builds from. The install page asks for each one's folder, with the volume's `Device=` filled in (`%h/` shows as `~/`). A volume that isn't a bind volume with a `Device=` (`Type=none`, `Options=bind`) isn't asked about.

Another folder goes in a local drop-in, `VOLUME.volume.d/folder.local.conf`, with that `Device=`. With `build`, the build's `SetWorkingDirectory=`, `File=` and `IgnoreFile=` that are in the old folder move along in `BUILD.build.d/folder.local.conf`. Pods writes them after installing the files and before the units start, so the volume is created at the right folder. Like other local drop-ins, updates keep them, and they can be edited on the application's Quadlet files tab. The Quadlet files themselves never change, so they still install with plain `podman quadlet install`, at the default folder.

A volume with `follows` names another of the volumes, such as a library kept inside a checkout. When that one moves, at install or later, the follower moves along to the same place inside the new folder, as long as its folder is inside the old one. A follower you pointed somewhere else, such as your real library, stays where it is, and a folder entered for the follower itself wins. The install page fills the follower in as you type. A volume that follows another can't be followed itself.

`volumes` only points existing bind volumes at another folder: it never adds volumes, mounts or containers.

Once installed, the application page has a **Folders** card with each folder, and **Move** to choose another. Podman creates a volume once, so a move stops the application, replaces Pods' drop-ins (or removes them to go back to the Quadlet's folder), removes the volume, and starts the application again if it was running. Removing a bind volume never touches its folder. A drop-in of your own that sets `Device=` after Pods' (one named after `folder.local.conf`) wins, so the card shows it and doesn't offer a move until you remove it.

## Suspend

`suspend` names the containers that are background work, such as a queue worker or Horizon, which pause while nobody visits the application. Its website, database and cache keep running, so a visitor never waits for it to start, and a visit through the Pods proxy starts what was paused again within seconds. Leave the scheduler out: it barely uses anything, and a paused one would skip scheduled tasks.

The application is quiet once nobody has visited it for `after`, counted from its start when that's later, and, with an `idle_command`, once that command exits 0. lpod runs it with `sh -c` in its `container` while that runs, so for a Laravel application it can be laravel-podman's `php artisan podman:idle`, which checks the queue, Horizon's supervisors and the database for work. Anything else keeps the containers running, and the first line it prints is the reason the application page shows.

The block is what Pods suggests when you turn on **Suspend** on the application page (see [Pausing background work](suspend.md)), where you can pick other containers, change the quiet time or turn it off. Pods checks it as lpod does: up to 20 containers, each once, and an idle command of one line. Whether a container is the application's own, and not its main one, lpod checks when it's turned on.

`suspend` replaces the `ondemand` block of Pods 1.x, which Pods 2.0 ignores, along with the rest of on-demand: sleeping the whole application needs a socket that the proxy's container can't reach on a rootless host with SELinux, without opening a port.

The applications in [foxws/quadlets](https://github.com/foxws/quadlets) each have a `pods.yml` to start from. Backup hints are planned; see the [roadmap](roadmap.md).

## Catalog

The Install application page lists the applications of the repositories under **Settings**, **Catalog**, [foxws/quadlets](https://github.com/foxws/quadlets) by default. Every directory at such a repository's root with a `pods.yml` is one application, such as `mariadb/pods.yml` with `production` and `development` sources next to it. The host clones the repository to read them, and Pods keeps the list for a few minutes.

The owner adds, changes and removes repositories there (up to 10), each an `https://`, `ssh://` or `git@` URL with a branch or tag. The list is the same for every host. For a private repository, use an SSH URL, and give each host's user a key that can read it and the Git server's host key: Pods doesn't take credentials in an HTTPS URL, and git can't ask for them. A repository that can't be read is named on the Install application page, next to the applications of the others. Removing a repository doesn't touch what was installed from it.

Only add repositories you trust: their Quadlets and setup steps run as your user on the host.
