#!/usr/bin/env bash
# Installs or updates Pods on this host, as rootless Podman Quadlets for the
# current user:
#
#   curl -fsSL https://raw.githubusercontent.com/foxws/pods/v2.0.2/install.sh | bash
#
# With a Caddy proxy in front, routing a hostname to Pods:
#
#   curl -fsSL https://raw.githubusercontent.com/foxws/pods/v2.0.2/install.sh | bash -s -- --proxy --host pods.example.com
#
# Or only prepare this host for a Pods that runs elsewhere, or as another
# user (lpod and Pods' SSH key, no Pods):
#
#   curl -fsSL https://raw.githubusercontent.com/foxws/pods/v2.0.2/install.sh | bash -s -- --no-pods --authorized-key 'ssh-ed25519 AAAA... pods'
#
# To update, run pods-update, which this installs in ~/.local/bin: it runs
# the newest release's install.sh, which keeps this install's setup.
# "--help" lists every option.
set -euo pipefail

# The release this install.sh belongs to, and the lpod release it needs.
# Set PODS_REF=main to follow Pods' development, and LPOD_REF to an lpod
# pre-release (vX.Y.Z-rc.N) to follow lpod's: lpod installs releases only.
PODS_REF="${PODS_REF:-v2.0.2}"
LPOD_REF="${LPOD_REF:-v4.5.1}"

REPOSITORY="https://github.com/foxws/pods"
LPOD_REPOSITORY="https://github.com/foxws/lpod"
BIN_DIR="${HOME}/.local/bin"
DEFAULT_PORT=9393
LOCAL_PORT=""
LPOD="${BIN_DIR}/lpod"

PODS=true
AUTHORIZED_KEY=""
PROXY=false
HOST=""
HTTP_PORT=80
HTTPS_PORT=443
BEHIND_PROXY=false
# Empty keeps what the install has, like the port: install.sh reads it back
# from Pods' sleep drop-in.
SLEEP=""
SLEEP_AFTER=""
DEFAULT_SLEEP_AFTER=15min
SLEEP_DROPIN=pods.container.d/install-sleep.conf
SLEEP_UNITS=(pods-socket.socket pods-socket.service)
# What the install had, read before its units are replaced.
SLEPT=""
SLEEP_SINCE=""
UNINSTALL=false
PURGE=false
OWNER_NAME="${PODS_OWNER_NAME:-}"
OWNER_EMAIL="${PODS_OWNER_EMAIL:-}"
SETUP_CODE=""

UNITS=""

usage() {
    cat <<'EOF'
Installs or updates Pods as rootless Podman Quadlets for the current user.

Usage: install.sh [options]

  --no-pods             Only prepare this host for a Pods that runs elsewhere, or as another
                        user: check the requirements and install lpod. Install the proxy
                        from that Pods, in the host's settings
  --authorized-key KEY  Add this SSH public key to ~/.ssh/authorized_keys, such as Pods'
                        (Hosts, Copy public key), so that Pods can reach this user
  --proxy               Also install the Pods proxy (Caddy), and route --host to Pods
  --host NAME           The hostname Pods is reached at through the proxy, e.g. pods.example.com
  --proxy-ports H,S     The proxy's host ports for HTTP and HTTPS (default 80,443),
                        e.g. 28080,28443 on a host shared with other users
  --behind-proxy        Another proxy in front handles HTTPS: the Pods proxy serves plain HTTP
  --port PORT           The port Pods listens on, on 127.0.0.1 (default 9393, or the one an
                        existing install has)
  --sleep[=TIME]        Let Pods sleep after TIME without a connection to its port (default
                        15min, or such as 30min or 2h), and start on the next one, like
                        cockpit.socket. Not while Pods has a route through the proxy
  --no-sleep            Run Pods all the time again (the default)
  --name NAME           With --email and PODS_OWNER_PASSWORD, create the owner here
  --email EMAIL         instead of on Pods' setup page
  --uninstall           Remove Pods (and with --proxy, the proxy). Keeps its data
  --purge               With --uninstall, also remove Pods' data and its pods-env secret
  -h, --help            Show this help

Environment: PODS_REF (default v2.0.2) and LPOD_REF (default v4.5.1) pick the
versions to install. PODS_OWNER_PASSWORD is the owner's password, with --name
and --email, for unattended installs.

Running this again keeps the install's setup: its port, whether it sleeps,
and the proxy with its settings and Pods' route as set in Pods. Options given
again change the port or the sleep; the proxy's settings are changed in Pods.
To update, run pods-update (in ~/.local/bin), which runs the newest release's
install.sh with the options you give it.

Pods listens on 127.0.0.1:9393 (or --port) only. Reach it on this machine,
through an SSH tunnel (ssh -L 9393:127.0.0.1:9393 HOST), or through the
proxy (--proxy --host), which reaches its container on pods.network.

lpod is installed (or upgraded, when it's older) at LPOD_REF, a release or a
pre-release. A git checkout of lpod is kept.
EOF
}

info() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mwarning:\033[0m %s\n' "$*" >&2; }
fail() { printf '\033[1;31merror:\033[0m %s\n' "$*" >&2; exit 1; }

parse_arguments() {
    while [ $# -gt 0 ]; do
        case "$1" in
            --proxy) PROXY=true ;;
            --host) HOST="${2:-}"; shift ;;
            --proxy-ports)
                [[ "${2:-}" == *,* ]] || fail "--proxy-ports takes two port numbers, e.g. 28080,28443"
                HTTP_PORT="${2%%,*}"
                HTTPS_PORT="${2#*,}"
                shift
                ;;
            --behind-proxy) BEHIND_PROXY=true ;;
            --port) LOCAL_PORT="${2:-}"; shift ;;
            --sleep) SLEEP=true ;;
            --sleep=*) SLEEP=true; SLEEP_AFTER="${1#--sleep=}" ;;
            --no-sleep) SLEEP=false ;;
            --no-idle|--idle) warn "$1 is gone: it meant 1.x's on-demand, which lpod no longer has. To let Pods sleep while nobody uses it, use --sleep." ;;
            --no-pods) PODS=false ;;
            --authorized-key) AUTHORIZED_KEY="${2:-}"; shift ;;
            --name) OWNER_NAME="${2:-}"; shift ;;
            --email) OWNER_EMAIL="${2:-}"; shift ;;
            --uninstall) UNINSTALL=true ;;
            --purge) PURGE=true ;;
            -h|--help) usage; exit 0 ;;
            *) usage >&2; fail "Unknown option: $1" ;;
        esac

        shift
    done

    if [ "$PODS" = false ]; then
        if [ "$PROXY" = true ] || [ "$UNINSTALL" = true ] || [ -n "$HOST" ] || [ -n "$OWNER_NAME" ] || [ -n "$OWNER_EMAIL" ] || [ -n "$SLEEP" ]; then
            fail "--no-pods only installs lpod (and --authorized-key). Install the proxy from Pods, in the host's settings."
        fi
    fi

    # One line of a known key type, so nothing else ends up in authorized_keys.
    if [ -n "$AUTHORIZED_KEY" ] && ! [[ "$AUTHORIZED_KEY" =~ ^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com)\ [A-Za-z0-9+/]+={0,3}(\ [^[:cntrl:]]*)?$ ]]; then
        fail "--authorized-key takes one SSH public key, e.g. 'ssh-ed25519 AAAA... pods'"
    fi

    if [ "$PROXY" = true ] && [ "$UNINSTALL" = false ] && ! [[ "$HOST" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]]; then
        fail "--proxy needs --host with the hostname Pods is reached at, e.g. --host pods.example.com"
    fi

    if [ -n "$LOCAL_PORT" ] && { ! [[ "$LOCAL_PORT" =~ ^[1-9][0-9]{0,4}$ ]] || [ "$LOCAL_PORT" -lt 1024 ] || [ "$LOCAL_PORT" -gt 65535 ]; }; then
        fail "--port takes a port number from 1024 to 65535, e.g. --port 9393"
    fi

    # A systemd time span that systemd-socket-proxyd's --exit-idle-time reads
    # too, without spaces, which would split its ExecStart=. Minutes at
    # least: the install's own steps run in Pods' container right after it
    # starts, which no connection keeps awake.
    if [ -n "$SLEEP_AFTER" ] && ! [[ "$SLEEP_AFTER" =~ ^[1-9][0-9]{0,3}(min|h)$ ]]; then
        fail "--sleep takes a time such as 15min, 30min or 2h, e.g. --sleep=15min"
    fi

    if [ "$SLEEP" = true ] && [ "$PROXY" = true ] && [ "$UNINSTALL" = false ]; then
        fail "Pods can't sleep behind the proxy yet: the proxy would answer 502 while Pods sleeps. Leave out --sleep or --proxy."
    fi

    for port in "$HTTP_PORT" "$HTTPS_PORT"; do
        if ! [[ "$port" =~ ^[0-9]{1,5}$ ]]; then
            fail "--proxy-ports takes two port numbers, e.g. 28080,28443"
        fi
    done
}

# Pods runs rootless, as the user that owns the Quadlets, and reaches this
# host over SSH like any other.
check_requirements() {
    if [ "$(id -u)" -eq 0 ]; then
        fail "Run this as the user that should own Pods (or with --no-pods, its applications), not as root."
    fi

    # What this script needs itself, before lpod is there to check the host.
    # The rest it reads as text, so it needs no jq.
    command -v curl > /dev/null 2>&1 || fail "curl is required. Install it first."
}

# Checks the host with lpod's doctor, once lpod is installed: Podman and
# Quadlet, cgroups, the systemd user manager, lingering, subordinate IDs,
# the ports and the rest it knows, with how to fix each problem. Its report
# is shown when a check fails, which stops here, or warns. Then what only
# Pods needs: catatonit for its units (RunInit=true), and an SSH server to
# reach the host through.
check_host() {
    local report

    if ! report="$("$LPOD" doctor 2>&1)"; then
        printf '%s\n' "$report" >&2
        fail "lpod doctor found problems that keep Pods' units from running. Fix them, then run this again."
    fi

    # A warning is a line marked "!", followed by its fix.
    if grep -q '^  ! ' <<< "$report"; then
        printf '%s\n' "$report" >&2
        warn "lpod doctor found warnings. Pods runs, but fix them when you can."
    fi

    if [ "$PODS" = true ]; then
        has_container_init || fail "Podman's container init (catatonit) is required: Pods' units use RunInit=true. Install the catatonit package first."
    fi

    if ! systemctl is-active --quiet sshd 2> /dev/null && ! systemctl is-active --quiet ssh 2> /dev/null; then
        warn "No SSH server seems to run. Pods reaches this host over SSH, so start sshd (or ssh) first."
    fi
}

# Whether Podman finds catatonit for RunInit=true, in the helper
# directories it searches or on the PATH.
has_container_init() {
    local path

    for path in /usr/local/libexec/podman /usr/local/lib/podman /usr/libexec/podman /usr/lib/podman; do
        if [ -x "${path}/catatonit" ]; then
            return 0
        fi
    done

    command -v catatonit > /dev/null 2>&1
}

# Whether release A (such as 4.0.0-rc.1) is older than release B, where a
# pre-release comes before the release itself.
version_lt() {
    local a="${1#v}" b="${2#v}"
    local a_base="${a%%-*}" b_base="${b%%-*}"

    if [ "$a" = "$b" ]; then
        return 1
    fi

    if [ "$a_base" != "$b_base" ]; then
        [ "$(printf '%s\n%s\n' "$a_base" "$b_base" | sort -V | head -n 1)" = "$a_base" ]

        return
    fi

    # The same release: 4.0.0-rc.2 comes before 4.0.0.
    if [ "$a" = "$a_base" ]; then
        return 1
    fi

    if [ "$b" = "$b_base" ]; then
        return 0
    fi

    [ "$(printf '%s\n%s\n' "${a#*-}" "${b#*-}" | sort -V | head -n 1)" = "${a#*-}" ]
}

is_release() {
    [[ "${1#v}" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]]
}

# Installs lpod at LPOD_REF with lpod's own installer, which verifies a
# release against its checksums and bakes its version in (a raw bin/lpod
# reports "dev"). lpod installs releases only, since 4.4.0-rc.5: a branch
# has no binary or checksums, so a pre-release is how to try lpod's main.
fetch_lpod() {
    local installer

    is_release "$LPOD_REF" \
        || fail "LPOD_REF is ${LPOD_REF}, which isn't an lpod release. Set it to a release or a pre-release, such as v4.4.0-rc.6."

    installer="$(mktemp)"
    curl -fsSL "${LPOD_REPOSITORY}/releases/download/v${LPOD_REF#v}/install.sh" -o "$installer" \
        || { rm -f "$installer"; fail "lpod ${LPOD_REF} isn't released. Set LPOD_REF to a release or a pre-release."; }
    LPOD_INSTALL_DIR="$BIN_DIR" LPOD_VERSION="$LPOD_REF" bash "$installer" < /dev/null > /dev/null

    rm -f "$installer"
    LPOD="${BIN_DIR}/lpod"
}

# Pods needs lpod at LPOD_REF or newer. An older release, or a plain copy that
# reports "dev" (as earlier install.sh versions installed it), is upgraded. A
# git checkout, or a build of a branch ("dev-main"), is kept as it is. Every
# lpod prints "lpod VERSION" for --version, the bash script of 4.x too.
install_lpod() {
    local installed=""

    if command -v lpod > /dev/null 2>&1; then
        LPOD="$(command -v lpod)"
        installed="$("$LPOD" --version 2> /dev/null | sed -n 's/^lpod //p' | head -n 1)"
    fi

    if [ -z "$installed" ]; then
        info "Installing lpod (${LPOD_REF}) in ${BIN_DIR}..."
        fetch_lpod

        return
    fi

    if [ "$installed" = "dev" ] && git -C "$(dirname "$(readlink -f "$LPOD")")" rev-parse --is-inside-work-tree > /dev/null 2>&1; then
        info "lpod is a git checkout ($(dirname "$(readlink -f "$LPOD")")); keeping it."

        return
    fi

    if [ "$installed" != "dev" ] && { ! is_release "$installed" || ! is_release "$LPOD_REF" || ! version_lt "$installed" "$LPOD_REF"; }; then
        info "lpod is installed (${installed})."

        return
    fi

    if [ "$LPOD" != "${BIN_DIR}/lpod" ]; then
        warn "lpod ${installed} in ${LPOD} is older than ${LPOD_REF}. Installing ${LPOD_REF} in ${BIN_DIR}; make sure it comes first on your PATH."
    fi

    info "Updating lpod (${installed}) to ${LPOD_REF}..."
    fetch_lpod
}

# Pods' units of PODS_REF, fetched from its repository by lpod, which checks
# every path and refuses symlinks, as for any repository: the files of
# containers/quadlets/production as JSON, for quadlet install.
fetch_units() {
    info "Fetching Pods' units (${PODS_REF})..."
    UNITS="$("$LPOD" quadlet fetch "$REPOSITORY" --ref "$PODS_REF" --path containers/quadlets/production --json)" \
        || fail "lpod couldn't fetch Pods' units at ${PODS_REF}."
}

# Reverb, which tells open pages when Pods changes a host. Pods reaches it
# on pods.network, and forwards browsers to it on its own address
# (OCTANE_REVERB_UPSTREAM), so VITE_REVERB_HOST stays empty.
reverb_env() {
    cat <<EOF
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=pods
REVERB_APP_KEY=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
REVERB_APP_SECRET=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
REVERB_HOST=systemd-pods-reverb
REVERB_PORT=8080
REVERB_SCHEME=http
VITE_REVERB_HOST=
OCTANE_REVERB_UPSTREAM=systemd-pods-reverb:8080
EOF
}

# A pods-env secret from before Reverb gets its settings once, in place of
# BROADCAST_CONNECTION=null; the rest of it stays as it is.
add_reverb_env() {
    local current
    current="$(podman secret inspect --showsecret --format '{{.SecretData}}' pods-env)"

    if grep -q '^REVERB_APP_KEY=' <<< "$current"; then
        return
    fi

    info "Adding Reverb to the pods-env secret..."

    local file
    file="$(mktemp)"
    chmod 600 "$file"

    {
        grep -v '^BROADCAST_CONNECTION=' <<< "$current" || true
        reverb_env
    } > "$file"

    "$LPOD" secret create pods-env --stdin --replace --json < "$file" > /dev/null
    rm -f "$file"
}

# A pods-env secret from before the queue worker ran its jobs in the request
# (QUEUE_CONNECTION=sync); pods-queue runs them now, such as volume exports.
use_queue_worker() {
    local current
    current="$(podman secret inspect --showsecret --format '{{.SecretData}}' pods-env)"

    if ! grep -q '^QUEUE_CONNECTION=sync$' <<< "$current"; then
        return
    fi

    info "Letting pods-queue run Pods' jobs..."

    local file
    file="$(mktemp)"
    chmod 600 "$file"

    {
        grep -v '^QUEUE_CONNECTION=' <<< "$current" || true
        echo "QUEUE_CONNECTION=database"
    } > "$file"

    "$LPOD" secret create pods-env --stdin --replace --json < "$file" > /dev/null
    rm -f "$file"
}

# Whether the secret NAME is on the host.
has_secret() {
    podman secret exists "$1" 2> /dev/null
}

# The app's .env, as the pods-env secret. It's only created once: run with
# --uninstall --purge to start over.
create_env_secret() {
    if has_secret pods-env; then
        info "The pods-env secret exists; keeping it."
        add_reverb_env
        use_queue_worker

        return
    fi

    local url="http://127.0.0.1:${LOCAL_PORT}"

    if [ "$PROXY" = true ]; then
        url="https://${HOST}"
    fi

    info "Creating the pods-env secret..."

    {
        cat <<ENV
APP_NAME=Pods
APP_ENV=production
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_DEBUG=false
APP_URL=${url}
LOG_CHANNEL=stderr
DB_CONNECTION=sqlite
DB_DATABASE=/app/storage/app/private/database.sqlite
SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
SCOUT_DRIVER=database
MAIL_MAILER=log
OCTANE_SERVER=frankenphp
PODS_LOCAL_SSH_HOST=host.containers.internal
PODS_LOCAL_SSH_USER=${USER}
ENV
        reverb_env
    } | "$LPOD" secret create pods-env --stdin --json > /dev/null
}

# Installs Pods' units as the application pods, pulls its image, and
# (re)starts it, waiting for systemd: lpod's quadlet install, image pull
# and restart, with the port's drop-in in between.
install_pods() {
    info "Installing Pods' units..."
    # quadlet install reads the "files" of what quadlet fetch printed, and
    # leaves its other keys.
    "$LPOD" quadlet install pods --stdin --replace --json <<< "$UNITS" > /dev/null

    local image
    image="$(sed -n 's/^Image=//p' "$(quadlet_path pods.container)" | tail -n 1)"

    info "Pulling the Pods image..."
    "$LPOD" image pull "$image" --json > /dev/null

    publish_port
    configure_sleep

    info "Starting Pods..."
    "$LPOD" pods restart --json > /dev/null || fail "Pods didn't start. See: journalctl --user -u pods -n 50"

    restart_queue_worker
    restart_scheduler
}

# pods-schedule isn't part of pods.container either, so it keeps running
# while Pods sleeps, and restarting Pods leaves it on the unit, and the image,
# it started with.
restart_scheduler() {
    systemctl --user restart pods-schedule.service \
        || warn "pods-schedule didn't restart. See: journalctl --user -u pods-schedule -n 50"
}

# Where systemd keeps this user's own units, which Pods' sleep units are:
# they're Pods' install, not an application's Quadlets.
user_unit_dir() {
    echo "${XDG_CONFIG_HOME:-${HOME}/.config}/systemd/user"
}

# Pods' sleep drop-in, when it has one.
sleep_dropin_path() {
    local unit
    unit="$(quadlet_path pods.container)"

    if [ -n "$unit" ] && [ -f "$(dirname "$unit")/${SLEEP_DROPIN}" ]; then
        echo "$(dirname "$unit")/${SLEEP_DROPIN}"
    fi
}

# A setting of the sleep drop-in's "# pods-sleep:" line, such as after, port
# or since, or nothing without one. Pods reads the same line for the host's
# settings.
installed_sleep() {
    local dropin
    dropin="$(sleep_dropin_path)"

    if [ -z "$dropin" ]; then
        return
    fi

    sed -n 's/^# pods-sleep:.* '"$1"'=\([^ ]*\).*$/\1/p' "$dropin" | head -n 1
}

# Where systemd-socket-proxyd is, which isn't on the PATH.
socket_proxy() {
    local path

    for path in /usr/lib/systemd/systemd-socket-proxyd /lib/systemd/systemd-socket-proxyd /usr/libexec/systemd/systemd-socket-proxyd; do
        if [ -x "$path" ]; then
            echo "$path"

            return 0
        fi
    done

    return 1
}

# Whether Pods has a route through the proxy: the proxy reads the routes Pods
# delivers from its site file, which would answer 502 while Pods sleeps.
has_proxy_route() {
    local sites="${HOME}/.config/pods-proxy/sites"

    [ -f "${sites}/pods.Caddyfile" ] || [ -f "${sites}/pods.caddy" ]
}

# Decides whether Pods sleeps, and after how long: what was asked, or else
# what the install has. Pods only sleeps behind its own port, since the proxy
# can't wake it yet, so a route through the proxy refuses --sleep, and turns
# a sleep the install had off. Run it before the install replaces the unit.
resolve_sleep() {
    local installed
    installed="$(installed_sleep after)"
    SLEPT="$installed"
    SLEEP_SINCE="$(installed_sleep since)"

    if [ -z "$SLEEP" ]; then
        SLEEP=false

        if [ -n "$installed" ]; then
            SLEEP=true

            if has_proxy_route; then
                warn "Pods has a route through the proxy now, which would answer 502 while Pods sleeps, so Pods runs all the time again."
                SLEEP=false
            fi
        fi
    elif [ "$SLEEP" = true ] && has_proxy_route; then
        fail "Pods has a route through the proxy, which would answer 502 while Pods sleeps. Remove it on the Routes card of the pods application first, or leave out --sleep."
    fi

    if [ "$SLEEP" = false ]; then
        return
    fi

    SLEEP_AFTER="${SLEEP_AFTER:-${installed:-$DEFAULT_SLEEP_AFTER}}"

    # Pods itself moves 10000 ports up, behind the socket.
    if [ "$LOCAL_PORT" -gt 55535 ]; then
        fail "Pods sleeps behind its port and listens 10000 ports higher, so --sleep needs a --port of 55535 or lower."
    fi

    socket_proxy > /dev/null || fail "Pods sleeps through systemd-socket-proxyd, which this host doesn't have. Install systemd's socket proxy first, or leave out --sleep."
}

# Lets Pods sleep, or makes it run all the time again. Sleeping, the socket
# pods-socket.socket listens on Pods' port, and its first connection starts
# pods-socket.service, which needs Pods (Notify=healthy, so it waits until
# Pods answers /up) and forwards to Pods 10000 ports up. That proxy exits
# after the idle time without a connection, and Pods with it (BindsTo= in the
# drop-in), and pods-reverb with Pods (PartOf=). An open tab keeps Reverb's
# WebSocket open, and so Pods awake. pods-queue and pods-schedule keep running.
configure_sleep() {
    local dir
    dir="$(user_unit_dir)"

    # The old units let go of the port first: Pods publishes it without
    # sleep, the socket with it, and either may change. Stopping the socket's
    # service stops a sleeping Pods with it, which the restart starts again.
    systemctl --user stop "${SLEEP_UNITS[@]}" 2> /dev/null || true

    if [ "$SLEEP" = false ]; then
        if [ -n "$SLEPT" ]; then
            info "Running Pods all the time..."
        fi

        if [ -n "$(sleep_dropin_path)" ]; then
            "$LPOD" pods files remove "$SLEEP_DROPIN" --json > /dev/null
        fi

        remove_sleep_units

        return
    fi

    info "Letting Pods sleep after ${SLEEP_AFTER} without a connection..."

    # Pods publishes its port while it doesn't sleep yet, which the socket
    # can only take once Pods let go of it.
    if [ -z "$SLEPT" ]; then
        systemctl --user stop pods.service 2> /dev/null || true
    fi

    local since="${SLEEP_SINCE:-$(date -u +%Y-%m-%dT%H:%M:%SZ)}"
    local port=$((LOCAL_PORT + 10000))

    mkdir -p "$dir"

    cat > "${dir}/pods-socket.socket" <<EOF
# Written by Pods' install.sh --sleep, and removed by --no-sleep. Listens on
# Pods' port while Pods sleeps, and wakes it on the next connection.
[Unit]
Description=Pods' port, which wakes Pods

[Socket]
ListenStream=127.0.0.1:${LOCAL_PORT}
EOF

    cat > "${dir}/pods-socket.service" <<EOF
# Written by Pods' install.sh --sleep, and removed by --no-sleep. Forwards
# Pods' port to Pods, which it starts and waits for, and exits after
# ${SLEEP_AFTER} without a connection, which lets Pods sleep.
[Unit]
Description=Pods, woken by a connection to its port
Requires=pods.service pods-socket.socket
After=pods.service pods-socket.socket

[Service]
ExecStart=$(socket_proxy) --exit-idle-time=${SLEEP_AFTER} 127.0.0.1:${port}
EOF

    # lpod reloads systemd after writing it, which loads the units above too.
    cat <<EOF | "$LPOD" pods files write "$SLEEP_DROPIN" --stdin --json > /dev/null
# Written by install.sh --sleep, and removed by --no-sleep. Pods sleeps after
# ${SLEEP_AFTER} without a connection to 127.0.0.1:${LOCAL_PORT}, which
# pods-socket.socket listens on, and wakes on the next one, which
# pods-socket.service forwards to Pods ${port}.
# pods-sleep: after=${SLEEP_AFTER} port=${LOCAL_PORT} since=${since}
[Unit]
BindsTo=pods-socket.service

[Container]
PublishPort=
PublishPort=127.0.0.1:${port}:8000
EOF
}

# Removes Pods' sleep units, when it has them.
remove_sleep_units() {
    local dir
    dir="$(user_unit_dir)"

    if [ ! -f "${dir}/pods-socket.socket" ] && [ ! -f "${dir}/pods-socket.service" ]; then
        return
    fi

    systemctl --user stop "${SLEEP_UNITS[@]}" 2> /dev/null || true
    rm -f "${dir}/pods-socket.socket" "${dir}/pods-socket.service"
    systemctl --user daemon-reload
}

# pods-queue isn't part of pods.container, so restarting Pods leaves it on
# the unit, and the image, it started with. queue:restart lets the worker
# finish its job and exit, and systemd starts it again (Restart=always) from
# the unit just installed. A worker that isn't running, such as one suspend
# paused, starts from it anyway.
restart_queue_worker() {
    artisan queue:restart --no-interaction > /dev/null \
        || warn "pods-queue still runs the version it started with. Restart it with: systemctl --user restart pods-queue.service"
}

# Where the Quadlet NAME (such as pods.container) is installed, or nothing
# when it isn't. Its drop-ins are in the NAME.d folder next to it.
quadlet_path() {
    local list
    list="$(podman quadlet list --format '{{.Name}} {{.Path}}' 2> /dev/null || true)"

    awk -v name="$1" '$1 == name { sub(/^[^ ]+ /, ""); print; exit }' <<< "$list"
}

# The port an earlier install publishes Pods on: the sleep socket's, the
# on-demand socket's, from Pods 1.x, else the last PublishPort= of its unit
# and drop-ins. Run it before the install replaces the unit. It prints
# nothing, and succeeds, when it finds none.
installed_port() {
    local listen

    listen="$(installed_sleep port)"

    if [ -n "$listen" ]; then
        echo "$listen"

        return
    fi

    if is_on_demand; then
        # Such as "127.0.0.1:9393 (Stream)".
        listen="$(systemctl --user show --property=Listen --value pods-ondemand.socket 2> /dev/null || true)"
        sed -n 's/^\(.*:\)\{0,1\}\([0-9]\{1,5\}\) (Stream).*$/\2/p' <<< "$listen" | head -n 1

        return
    fi

    local unit
    unit="$(quadlet_path pods.container)"

    if [ -z "$unit" ]; then
        return
    fi

    # A unit without drop-ins leaves the glob as it is, which cat can't read.
    { cat "$unit" "${unit}.d"/*.conf 2> /dev/null || true; } \
        | sed -n 's/^PublishPort=127\.0\.0\.1:\([0-9]*\):8000$/\1/p' | tail -n 1
}

# The unit publishes the default port; another one goes in a drop-in, which
# resets PublishPort= first.
publish_port() {
    local dropin=pods.container.d/install-port.conf

    if [ "$LOCAL_PORT" = "$DEFAULT_PORT" ]; then
        if [ -f "$(dirname "$(quadlet_path pods.container)")/${dropin}" ]; then
            "$LPOD" pods files remove "$dropin" --json > /dev/null
        fi

        return
    fi

    printf '# Written by install.sh --port.\n[Container]\nPublishPort=\nPublishPort=127.0.0.1:%s:8000\n' "$LOCAL_PORT" \
        | "$LPOD" pods files write "$dropin" --stdin --json > /dev/null
}

# Whether an application is installed for this user, such as pods-proxy, by
# its main Quadlet.
is_installed() {
    [ -n "$(quadlet_path "${1}.container")" ]
}

# Whether Pods runs on demand, from Pods 1.x: lpod 4.x wrote a socket for
# it, which systemd still listens on.
is_on_demand() {
    [ -n "$(systemctl --user show --property=Listen --value pods-ondemand.socket 2> /dev/null)" ]
}

# Pods runs all the time since 2.0, so an on-demand Pods from 1.x goes back
# to a normal one, before its units are replaced.
turn_off_on_demand() {
    if is_on_demand; then
        info "Running Pods all the time, which it does since 2.0, instead of on demand..."
        "$LPOD" pods ondemand disable --json > /dev/null
    fi
}

# pods-update runs the newest release's install.sh (or PODS_REF's), so an
# update needs no options or version: install.sh keeps the setup it finds.
# It's written next to the old one and renamed over it: pods-update runs this
# script, and bash reads it as it goes, so rewriting the file in place would
# make the old one go on reading the new text from where it was.
install_update_command() {
    mkdir -p "$BIN_DIR"

    cat > "${BIN_DIR}/pods-update.new" <<'UPDATE'
#!/usr/bin/env bash
# Written by Pods' install.sh. Updates Pods to its newest release (or to
# PODS_REF), keeping this install's setup. Options go to install.sh, such as
# pods-update --port 9494; "pods-update --help" lists them.
set -euo pipefail

ref="${PODS_REF:-}"

if [ -z "$ref" ]; then
    ref="$(curl -fsSL 'https://api.github.com/repos/foxws/pods/releases?per_page=1' | sed -n 's/^ *"tag_name": *"\([^"]*\)".*/\1/p' | head -n 1)"
fi

if [ -z "$ref" ]; then
    echo "error: Pods' newest release wasn't found. Name one, e.g. PODS_REF=v2.0.0 pods-update" >&2
    exit 1
fi

script="$(mktemp)"
trap 'rm -f "$script"' EXIT

curl -fsSL "https://raw.githubusercontent.com/foxws/pods/${ref}/install.sh" -o "$script" 2> /dev/null \
    || { echo "error: Pods has no release or branch ${ref}." >&2; exit 1; }
PODS_REF="$ref" bash "$script" "$@"
UPDATE

    chmod 755 "${BIN_DIR}/pods-update.new"
    mv -f "${BIN_DIR}/pods-update.new" "${BIN_DIR}/pods-update"
}

# Runs a command in Pods' container as its user. With ARTISAN_INPUT set, the
# command reads it on stdin, so a password never shows in the arguments. Its
# output and exit code are the command's. This is podman's own exec: lpod's
# prints JSON only, which this script would need jq to read.
pods_exec() {
    if [ -n "${ARTISAN_INPUT:-}" ]; then
        printf '%s' "$ARTISAN_INPUT" | podman exec --interactive --user docker systemd-pods "$@"
    else
        podman exec --user docker systemd-pods "$@" < /dev/null
    fi
}

artisan() {
    pods_exec php artisan "$@"
}

# Adds a public key to this user's authorized_keys, once.
authorize_key() {
    local key="$1"

    mkdir -p "${HOME}/.ssh"
    chmod 700 "${HOME}/.ssh"
    touch "${HOME}/.ssh/authorized_keys"
    chmod 600 "${HOME}/.ssh/authorized_keys"

    if ! grep -qxF "$key" "${HOME}/.ssh/authorized_keys"; then
        # Start on a new line, or the key would be glued onto the last one.
        if [ -s "${HOME}/.ssh/authorized_keys" ] && [ -n "$(tail -c 1 "${HOME}/.ssh/authorized_keys")" ]; then
            echo >> "${HOME}/.ssh/authorized_keys"
        fi

        echo "$key" >> "${HOME}/.ssh/authorized_keys"
        info "Added the key to ~/.ssh/authorized_keys."
    else
        info "The key is in ~/.ssh/authorized_keys."
    fi
}

# Pods' SSH key lives in its storage volume. Its public key goes into this
# user's authorized_keys, so Pods can reach this host as a local environment.
connect_local_host() {
    info "Setting up Pods' SSH key and the local environment..."
    artisan pods:install --no-interaction > /dev/null 2>&1 || true

    authorize_key "$(pods_exec cat /app/storage/app/private/ssh/id_ed25519.pub 2> /dev/null)"

    artisan pods:install --no-interaction || warn "The local environment isn't connected yet. Fix the problem above, then run: podman exec --user docker systemd-pods php artisan pods:verify"
}

# Without --name, --email and PODS_OWNER_PASSWORD, the owner is created on
# Pods' setup page, with the one-time code it asks for.
create_owner() {
    if artisan users:exists --super-admin > /dev/null 2>&1; then
        info "Pods has an owner."

        return
    fi

    if [ -z "$OWNER_NAME" ] || [ -z "$OWNER_EMAIL" ] || [ -z "${PODS_OWNER_PASSWORD:-}" ]; then
        SETUP_CODE="$(artisan pods:setup --code --no-interaction | tr -d '[:space:]')"

        return
    fi

    info "Creating the owner..."
    ARTISAN_INPUT="$PODS_OWNER_PASSWORD" artisan users:create --super-admin --no-interaction --name="$OWNER_NAME" --email="$OWNER_EMAIL" --password-stdin
}

# The proxy is Pods' to set up, as in the Proxy section of a host's settings:
# Pods installs it, gives it its settings (the first time only, so what was
# changed in Pods since stays), and routes --host to itself while it has no
# routes yet. "pods:proxy" does it, inside Pods.
install_proxy() {
    info "Setting up the Pods proxy..."

    local mode=letsencrypt

    if [ "$BEHIND_PROXY" = true ]; then
        mode=http
    fi

    artisan pods:proxy --no-interaction --mode="$mode" --http-port="$HTTP_PORT" --https-port="$HTTPS_PORT" --host="$HOST" \
        || warn "The proxy isn't set up yet. Fix the problem above, then set it up in the host's settings in Pods."
}

# Takes Pods' routes off the proxy, when there's one: its site file and the
# drop-in that joins pods.network, which would keep the proxy from starting
# once that network is gone. Pods kept them in its own database, which goes
# with it.
remove_pods_routes() {
    is_installed pods-proxy || return 0

    "$LPOD" pods-proxy mount remove /etc/caddy/sites/pods.Caddyfile /etc/caddy/sites/pods.caddy --json > /dev/null 2>&1 || true

    if [ -f "$(dirname "$(quadlet_path pods-proxy.container)")/pods-proxy.container.d/pods-routes-pods.conf" ]; then
        "$LPOD" pods-proxy files remove pods-proxy.container.d/pods-routes-pods.conf --json > /dev/null 2>&1 || true
        "$LPOD" pods-proxy restart --no-block --json > /dev/null 2>&1 || true
    else
        "$LPOD" pods-proxy reload --json > /dev/null 2>&1 || true
    fi
}

uninstall() {
    info "Removing Pods..."

    if command -v lpod > /dev/null 2>&1; then
        LPOD="$(command -v lpod)"
    fi

    [ -x "$LPOD" ] || fail "lpod isn't installed, so this can't remove Pods. Install lpod first, or remove Pods' Quadlets with podman quadlet rm."

    turn_off_on_demand
    remove_pods_routes
    remove_sleep_units

    local remove=(pods remove --json)

    if [ "$PURGE" = true ]; then
        remove+=(--volumes --secrets)
    fi

    "$LPOD" "${remove[@]}" > /dev/null || warn "lpod couldn't remove all of Pods. See: lpod pods files --json"

    if [ "$PROXY" = true ] && is_installed pods-proxy; then
        info "Removing the Pods proxy..."
        "$LPOD" pods-proxy remove --json > /dev/null || warn "lpod couldn't remove all of the proxy."
    fi

    if [ "$PURGE" = true ]; then
        info "Removed Pods' data (the pods-data volume) and the pods-env secret."
    else
        info "Kept Pods' data (the pods-data volume) and the pods-env secret. Add --purge to remove them."
    fi

    rm -f "${BIN_DIR}/pods-update"
}

# With --no-pods: lpod and the key only, for a Pods elsewhere to manage this
# user. A Pods on this machine as another user reaches it as
# host.containers.internal; one elsewhere by this host's name.
prepare_host() {
    install_lpod
    check_host

    if [ -n "$AUTHORIZED_KEY" ]; then
        authorize_key "$AUTHORIZED_KEY"
    fi

    echo
    info "This host is ready for Pods. In Pods, use Hosts, Add environment with:"
    echo
    echo "    User: ${USER}"
    echo "    Host: host.containers.internal (Pods on this machine, as another user), or $(hostname) (Pods elsewhere)"
    echo

    if [ -z "$AUTHORIZED_KEY" ]; then
        info "First add Pods' public key (Hosts, Copy public key) to ~/.ssh/authorized_keys, or run this again with --authorized-key."
    fi
}

main() {
    parse_arguments "$@"
    check_requirements

    if [ "$UNINSTALL" = true ]; then
        uninstall

        return
    fi

    if [ "$PODS" = false ]; then
        prepare_host

        return
    fi

    install_lpod
    check_host

    if [ -n "$AUTHORIZED_KEY" ]; then
        authorize_key "$AUTHORIZED_KEY"
    fi

    if [ -z "$LOCAL_PORT" ]; then
        LOCAL_PORT="$(installed_port)"
        LOCAL_PORT="${LOCAL_PORT:-$DEFAULT_PORT}"
    elif [ -n "$(installed_port)" ] && [ "$(installed_port)" != "$LOCAL_PORT" ]; then
        warn "Pods moves from port $(installed_port) to ${LOCAL_PORT}. The APP_URL in the pods-env secret still has the old one."
    fi

    resolve_sleep
    turn_off_on_demand
    fetch_units
    create_env_secret
    install_pods
    connect_local_host
    create_owner

    if [ "$PROXY" = true ]; then
        install_proxy
    fi

    install_update_command

    local url="http://127.0.0.1:${LOCAL_PORT}"

    if [ "$PROXY" = true ]; then
        url="https://${HOST}"
    fi

    echo
    info "Pods is running at ${url}"

    if [ "$PROXY" = true ]; then
        info "Point ${HOST} at this host first."
    else
        info "It only listens on this host. From elsewhere, tunnel to it: ssh -L ${LOCAL_PORT}:127.0.0.1:${LOCAL_PORT} $(hostname)"
    fi

    if [ "$SLEEP" = true ]; then
        info "It sleeps after ${SLEEP_AFTER} without a connection, and starts on the next one, which waits until it's up."
    fi

    if [ -n "$SETUP_CODE" ]; then
        echo
        info "Create the owner at ${url}/setup with this setup code:"
        echo
        echo "    ${SETUP_CODE}"
        echo
    fi

    info "To update Pods later, run: pods-update"
}

main "$@"
