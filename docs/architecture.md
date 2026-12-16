---
title: Architecture
section: Development
order: 11
tags:
    - architecture
    - lpod
    - ssh
    - contract
---

# Architecture

Pods is a Laravel application that manages Podman hosts. It doesn't talk to Podman directly. It runs [lpod](https://github.com/foxws/lpod) on each host over SSH and reads the JSON lpod prints.

```text
Vue page ─▶ Inertia controller ─▶ LpodClient ─▶ SshHostRunner ─▶ ssh ─▶ lpod … --json ─▶ podman / systemctl / journalctl
                                     │
                                     └─ Cache (a few seconds per host and key)
```

## Environments

An environment is one host and one user on it (`src/Domain/Environments/Models/Environment.php`). It stores:

- `name`, `host`, `port` and `user`: where to connect
- `host_key`: the host's public key, pinned when the environment is created
- `is_local`: whether it is the machine Pods runs on
- `facts`: the last `lpod version --json` answer (lpod, Podman and systemd versions, scope, user, hostname)
- `last_seen_at`: when the host last answered

The local host is an SSH target like any other. Pods runs in a container and reaches its own host through `host.containers.internal` (`PODS_LOCAL_SSH_HOST`). `pods:install` registers it from `PODS_LOCAL_SSH_USER`.

Rootless Quadlets belong to a user's systemd manager, so that user needs lingering (`loginctl enable-linger`) to keep the units running without a login session.

## SSH

`src/Integrations/Ssh` holds everything that touches SSH.

- **Identity.** `SshIdentity` manages one ed25519 key pair per Pods instance in `PODS_SSH_DIRECTORY` (default `storage/app/private/ssh`). `pods:install` generates it and prints the `authorized_keys` line.
- **Host keys.** `CreateEnvironment` runs `ssh-keyscan` through `HostKeyScanner` and stores the key. Every connection then uses `StrictHostKeyChecking=yes` with a per-environment `known_hosts` file, so a changed host key fails the connection instead of being accepted.
- **Commands.** `SshHostRunner` builds the `ssh` argument list itself and runs it with Laravel's `Process`, with `BatchMode=yes` and a 10 second connect timeout. Each lpod argument goes through `escapeshellarg`.
- **Connection reuse.** The first command to a host starts an SSH control master (`ControlMaster=auto`, a socket per host, port and user in `PODS_SSH_CONTROL_DIRECTORY`, by default `/tmp/pods-ssh`), which stays open for `PODS_SSH_CONTROL_PERSIST` seconds (300) after the last one, so the next commands skip the TCP connection, the key exchange and the login. The user's shell still starts for each command. `ServerAliveInterval` ends a master whose host went away. `PODS_SSH_CONTROL_PERSIST=0` opens a connection per command. The masters outlive the ssh that started them, so Pods' units set `RunInit=true` for an init that reaps them. A revoked key keeps working over an open master until it closes.
- **Login shells.** sshd hands the remote command to the user's login shell, which may be fish or zsh. Pods only sends a small `sh -c` wrapper that every common shell parses the same way. The real command travels as base64, and `sh` decodes and runs it.
- **Secrets.** Values go to lpod on stdin (`$input`), never in the arguments, so they don't show up in `ps`, the shell history or the logs.

`RunsHostCommands` is the contract, bound as a scoped service in `AppServiceProvider` because Octane keeps the application alive between requests.

## The lpod contract

`src/Integrations/Lpod/LpodClient.php` has a typed method per lpod command (`applications`, `containers`, `volumes`, `removeVolume`, `updateHostSettings`, …). Each method:

1. Runs `lpod <command> --json` through the runner.
2. Checks the exit code and the `contract` field. An unknown contract throws `UnsupportedContractException`. Everything else throws an `LpodException` that says what went wrong: the host is unreachable (exit 255), `ssh` or lpod is missing (127), the installed lpod doesn't know the command, the command failed (with lpod's message), or the output isn't JSON.
3. Decodes the payload into spatie/laravel-data objects (`…Data::fromLpod()`) in the matching domain, which are also exported as TypeScript types.

Reads go through `Cache::flexible()` per environment and key, for `PODS_CACHE_TTL` seconds (default 5), and are served stale for a little longer while they refresh. Writes clear the keys they affect, so the next page load or poll shows the new state. Lifecycle commands use `--no-block`, so a request returns right away and the page polls until systemd is done.

Clearing those keys also broadcasts `EnvironmentChanged` (no payload) once per request and host, after the response, and never to the tab that made the change, on one private channel per cleared key: `environments.{ulid}.apps` for a list, and `environments.{ulid}.apps-HASH` for a key that holds a name such as `apps.hello` (names may contain dots, and Reverb refuses channel names over 164 characters). The props that show a host's state are Inertia live props on the keys of the reads they show (`deferFromHost(..., live: $this->changesTo($environment, 'apps'))`), so other open pages reload only those props at once: starting an application reloads its status and the lists, not the other applications' pages or the images. The tab that made the change keeps its state and reloads its own live props in the redirect (a partial reload, `useLiveVisit()`), so its deferred props don't fall back to skeletons and its logs and updates aren't read again. Pods only knows about the changes it makes itself, so pages keep polling for the rest (`useHostPolling`): every 5 seconds (or the shorter setting) while a unit changes state, and otherwise as often as Settings, General says (`host_refresh` in `GeneralSettings`, shared as `refresher`: off, 3, 5, 10 seconds by default, 15 or 30 seconds, 1, 3 or 5 minutes), for changes made outside Pods such as a crash or the host's CPU and memory. An application's logs are only polled while it changes state, its suspend status only while suspend is on, and a container's logs only on its Logs tab. The overview reads the host's recent events once a minute (or the longer setting), and every 5 seconds while a unit changes state. Following container logs, container stats and the journal keep their own 5-second polls while shown. In production, `pods-reverb` (`reverb:start`, part of `pods.container`) runs Reverb, and Pods' FrankenPHP forwards `/app/*` to it (`OCTANE_REVERB_UPSTREAM`), so browsers reach it on Pods' own address and a connection wakes an on-demand Pods. A tab hidden for a minute disconnects, so Pods can still sleep, and refreshes its live props when it reconnects.

The golden JSON for every command lives in `tests/Fixtures/lpod/contract-1/`. The same files are in lpod's `tests/fixtures/contract-1/`, and they must stay identical: they are the spec for both sides.

## Applications and Quadlets

An application is what `podman quadlet list` groups together: one or more `.container`, `.pod`, `.kube`, `.volume` and `.network` units. Its main unit is the pod, otherwise the kube, otherwise the container with the shortest name. Its status comes from systemd (`ActiveState`, `SubState`, `Result`).

Installing an application writes Quadlet files on the host through lpod: from files you paste, or fetched from a Git repository at a reference and path. Pods first asks lpod to check them (`QuadletCheckController`), creates the secrets they need, then installs and optionally starts them.

A new application from the Applications or Containers create page installs in the background, and removing an application always does. The request checks what it can and keeps an `ApplicationTask` (an install or a removal) with the steps it takes, then queues `InstallApplication` or `RemoveApplication`. An install creates its secrets in the request first, since their values never go in the queue, and its job is encrypted, because the files can hold an `.env` file a unit reads. Each step is saved as it starts. A timer or route step that fails is a warning, and so is a removal that can't take the routes off the proxy: the task still counts. The page shows the steps in `ApplicationTaskModal.vue`, reading `GET …/application-tasks/{task}` from the database each time a step changes, and explains after 15 seconds still waiting that suspend may have paused the worker (a request through the Pods proxy wakes it, one on 127.0.0.1:9393 doesn't). `ApplicationTaskFinished` (stored, then broadcast) tells the user how it went, as a toast unless that overlay still shows the task. A host runs one task per application at a time; one a worker lost stops blocking after `ApplicationTask::StaleAfter`, and `model:prune` removes the records after a week. Editing files, and creating a network or volume, still install during the request. The navbar shows what Pods works on, on every page: the shared `activity` prop lists unfinished tasks and volume exports from the database. Saving a task or an export broadcasts `ActivityChanged`, which names it and nothing more, and reloads that prop, the steps overlay and the host's list of exports. A slow poll stays only as a fallback for a broadcast that was missed, and a quick one while Reverb is unreachable.

Pods doesn't keep a copy of the units, containers or volumes. The host is the source of truth, and anything you change with `lpod` or `podman` in a terminal shows up in Pods. Routes are the exception: they're what a user decides, so Pods keeps them (`Domain\Applications\Models\ApplicationRoute`), imports a host's existing ones once (`ImportRoutes`, `environments.routes_imported_at`), and delivers each change to the proxy itself (`SetApplicationRoutes`, `DeliverRoutes`, `RenderProxySite`) with lpod's generic commands: `APP files write` for the networks drop-in, `APP mount write` for the site file, on the host behind the proxy's read-only `/etc/caddy`, and `caddy reload` in the proxy's container (`container exec`). The proxy's settings are the same: Pods keeps them (`Domain\Environments\Models\ProxyConfiguration`), imports a host's once (`ImportProxySettings`, `environments.proxy_imported_at`), and writes the root Caddyfile and the proxy's drop-in itself (`ConfigureProxy`, `RenderProxyCaddyfile`, `RenderProxyDropIn`). The DNS token is only ever a Podman secret on the host.

For each application it installs, Pods does keep an installation (`src/Domain/Applications/Models/Installation.php`): the repository, reference, path and commit the files came from, the `pods.yml` as fetched (parsed again when read, so new manifest keys need no migration), and a sha256 checksum of each file. Syncing (`SyncInstallation`) compares those checksums with `lpod APP files --json` and keeps the files modified, added or removed outside Pods, without changing anything on the host. Drop-ins lpod writes itself (`*.d/lpod-*.conf`, such as on-demand's) don't count, and neither do local drop-ins (`*.d/*.local.conf`), the owner's own overrides, which Pods writes through `lpod APP files write` when asked but never keeps a checksum of, so updates leave them alone (`SyncInstallation::isTracked()`). The application page syncs each time it loads, and `pods:sync` syncs every environment at 01:00 UTC, when an on-demand Pods wakes its scheduler; it also forgets applications that are gone from the host. "Keep these files" on the application page accepts the files as they are, and starts tracking an application installed outside Pods. "Link to Git" (`LinkApplicationSource`) gives an application without a source one: it fetches the repository at a reference and path, and keeps the source with the checksums of the source's files, so the files on the host that differ from it show up as changed outside Pods. Nothing on the host changes. While files differ from the source, the application can be updated to its own reference, which replaces them and keeps its `updated_from`. Editing a file in Pods only updates that file's checksum. The installation also keeps the exit code and time of each `after_install` and `after_update` step that ran (`RunSetupStep`, through `lpod container NAME.container exec --quadlet`), never its inputs. Updating (`UpdateApplication`) installs another tag of the stored repository at the stored path over the application's files, and keeps that tag as the new reference, with the reference (or a branch's commit) it came from as `updated_from`, so the application page asks for the new release's `after_update` steps. Those only count when they ran since the update's install.

## Web layer

Each page is a module in `src/Modules/Web` with an Inertia controller and a Vue page in `resources/js/pages`. Host routes are nested under `/environments/{environment}` in `routes/web.php` (pages) and `routes/actions.php` (actions), so several tabs can stay on different environments. Slow host data is loaded with deferred props and skeletons, status pages poll, and host state props are live (see above).

## Users

Pods has a single owner (the `super-admin` role) for now. Registration is off. Invited users with roles per environment are planned; see [roadmap.md](roadmap.md).

## Adding a host feature

1. Add the command to lpod first, with `--json` output that carries `contract`, and add its fixture to lpod's `tests/fixtures/contract-1/`.
2. Copy the fixture to `tests/Fixtures/lpod/contract-1/` here.
3. Add a method to `LpodClient`, a data object with `fromLpod()`, and cache keys to read or clear.
4. Add the controller under `src/Modules/Web`, the route under `/environments/{environment}`, and the page.
5. Test it with `fakeLpod()` and assert the exact lpod arguments with `assertRan()`.
