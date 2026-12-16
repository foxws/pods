---
title: Sleeping Applications
section: Configuration
order: 8
tags:
    - sleep
    - sablier
    - idle
    - proxy
---

# Sleeping applications

[Suspend](suspend.md) pauses an application's background work and keeps its website running. For an application you rarely use, you can go further and stop all of it, website included, while nobody visits. [Sablier](https://sablierapp.dev) starts it again on the first visit. That visitor waits on a page for a few seconds while it starts, and everyone after that gets it right away, until it has been quiet for half an hour.

Sleep and suspend work together, on different containers: an application's website can sleep with Sablier while suspend stops its queue worker, and a visit wakes both. A container is never in both, since they would fight over it. Sleeping needs the [proxy](proxy.md), since a visit only wakes the application through one of its routes. It works on rootless hosts. Rootful hosts come later.

## Setting it up

1. **Install Sablier** from the catalog (`sablier`) and start it. It runs Sablier's systemd provider on your user's systemd instance, on a network of its own that the proxy joins, and publishes no port. Its notes in the catalog say what it can reach: it starts and stops your user's units, as lpod does. A Sablier you installed yourself counts too, as long as it runs from a Quadlet with a network: Pods finds it by its `sablierapp/sablier` image.
2. **Give the application a route** on its Routes card, if it doesn't have one yet.
3. **Opt it in.** On the page of each container that should sleep, turn on the switch of its **Sleep** card. A container in a pod sleeps with its pod, so the switch opts in the `.pod`. The card warns when no route of its own reaches the container: it would only wake with the application's main route, and [suspend](suspend.md) fits such background work better. You can also add the drop-in yourself on the application's **Quadlet files** tab, with **Add drop-in** and **Start from → Sleep with Sablier**. Either way it writes `sleep.local.conf`:

    ```ini
    [X-Sablier]
    Enable=true

    [Service]
    SuccessExitStatus=143
    ```

    `Enable=true` lets Sablier start and stop the unit: it never touches a unit without it. `SuccessExitStatus=` counts the exit codes as a clean stop, so a unit Sablier stopped ends **inactive**, not **failed**, and can wake again. Podman reports a stop by SIGTERM as 143. Some images exit with their own code when SIGTERM stops them, so add that one, such as `SuccessExitStatus=2 143` for `traefik/whoami` (the catalog's `whoami` has it already). The codes add to the Quadlet's own.

Saving the drop-in gives the proxy the application's routes again, now through Sablier. You can also write `[X-Sablier]` by hand, in the Quadlet itself or any drop-in, and Pods counts it the same way.

## What Pods does

When a container or a pod of an application has `[X-Sablier]` `Enable=true`, Sablier runs, and the proxy has Sablier's Caddy plugin, Pods sends the routes that reach it through Sablier:

- The proxy joins Sablier's network through one drop-in, `pods-proxy.container.d/pods-sablier.conf`, which every application that sleeps shares, since Podman won't start a container that names a network twice. Pods takes that network out of the other routes drop-ins, where versions before 2.9.2 put it, and removes the shared drop-in once no application sleeps.
- A route asks Sablier to start the opted-in units its upstream reaches first, and to keep them running for 30 minutes after the last request. A container is reached by its name (`ContainerName=`, or `systemd-NAME`), and a pod by its name or one of its containers'. So a visit to an application's mail route wakes its mail container, and not its website.
- Opted-in units that no route reaches, such as a queue worker, wake with the main route, so they still start when someone visits the application. [Suspend](suspend.md) fits such background work better: it keeps the website running and pauses only the worker.
- Pods names each unit as lpod does: the service Quadlet generates from it, with `ServiceName=` from its drop-ins, so a sleeping application, which has no container, is named the same way. A pod is its pod unit: `ServiceName=` in its `[Pod]`, or else the Quadlet's name with `-pod`, such as `whoami-pod.service` for `whoami.pod`. A Quadlet Podman can't read has no unit, so it doesn't sleep. Suspend can't pick a container in a pod that sleeps, since Sablier stops it with the pod.
- The main site, and the routes via it, show Sablier's waiting page while the units start. Other routes, such as an API or WebSockets, hold the request for up to a minute instead, since a page would break them.

Pods' own proxy image has the plugin. Pods asks a running proxy (`caddy list-modules`), and trusts a stopped one when it runs Pods' image. Without Sablier or the plugin, the routes go straight to the containers, as for any other application.

Pods works this out whenever it gives the proxy the routes:

- when the routes are saved;
- when a drop-in of the application is saved or removed;
- once Sablier has started or stopped from Pods, or was installed and started;
- every night, with `pods:sync`, which also catches Sablier started or stopped outside Pods.

Routes that stay the same aren't written again, and the proxy isn't reloaded for them. Before Pods removes Sablier, it takes Sablier out of the routes that go through it, since the proxy can't start with a drop-in that names a network that's gone.

## What you see

While the application is stopped and a Sablier runs, its page shows it as **Sleeping**. Its **Sleep** card, next to the Suspend card, lists each unit that sleeps: whether it's awake or asleep now, and the hostnames whose visits wake it. A container's own page shows the same for it, while it runs: a container that sleeps has no page, since Podman removes it. The Applications list and the overview show it as Sleeping too, from the routes Pods last gave the proxy, and count it with the stopped ones. So do the Containers and Pods lists, for each container or pod that sleeps: it has no container or pod while it sleeps, so the lists show its unit, and the Stopped filter takes it in. **Stop** is greyed out for it, since it's stopped already. A visit wakes it, and **Start** starts it as for any application.

Pods refuses suspend settings that pick a container that sleeps, and refuses the Sleep with Sablier drop-in for a container that suspend stops, naming the container. To stop sleeping, use **Stop sleeping** on the application's Sleep card, or the switch on the container's page: it removes `sleep.local.conf` and restarts the application, so the unit runs again. When the Quadlet itself or another file opts in, change that file on the Quadlet files tab instead.

## When it doesn't wake

- **The page shows Failed, not Sleeping.** The unit exited with a code `SuccessExitStatus=` doesn't list. `journalctl --user -u APP.service` shows it, such as `status=2/INVALIDARGUMENT`. Add that code to the drop-in, then restart the application once.
- **The Sleep card says Sablier isn't running.** Install the Sablier application from the catalog and start it. The routes follow once it runs.
- **The routes go straight to the containers.** The proxy may run an image without the plugin: a custom image in its settings, or an old local copy of Pods' image. Check with `podman exec systemd-pods-proxy caddy list-modules | grep sablier` on the host.
- **Saving the drop-in shows a warning about the proxy.** Caddy refused the new routes, so the proxy keeps the ones it had. The warning has Caddy's message.

## Pods itself

Pods can sleep too, but it isn't recommended. A sleeping Pods makes you wait on the first visit after half an hour, and it can't wake while the proxy or Sablier is broken, which is when you'd want it most. Only its routes through the proxy wake it, never `127.0.0.1:9393` or an SSH tunnel, and `pods-update` needs it running. Lighter ways to save its memory come first:

1. **Suspend its queue worker.** Pods' own `pods.yml` suggests suspend for `pods-queue`, with `podman:idle` as the idle command, so it never stops while a volume export waits or runs. Suspend stops the container, so this frees its memory, and Pods' page stays instant. See [Pausing background work](suspend.md).
2. **Stop Pods** while you don't need it, with `lpod pods down`, and start it with `lpod pods up` (see [Keep it running, stop it, or remove it](installation.md#keep-it-running-stop-it-or-remove-it)).

If you want it anyway, add the Sleep with Sablier drop-in to `pods.container` and `pods-reverb.container`, and reach Pods through a route of the proxy. Leave `pods-schedule` awake, since it runs Pods' nightly checks: it isn't part of `pods.container`, so it keeps running while Pods sleeps. Then suspend `pods-queue` as above rather than letting it sleep.

## Limits

- Only `.container` Quadlets for now, not `.pod` or `.kube` units.
- The session is 30 minutes, the same for every application.
- Rootless hosts only, for now: Sablier uses your user's systemd instance and session bus.
