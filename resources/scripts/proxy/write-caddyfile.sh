#!/bin/sh
# Replaces the Pods proxy's root Caddyfile with the one on stdin, inside the proxy's
# container (/etc/caddy is ~/.config/pods-proxy on the host). Pods runs it with
# "lpod container systemd-pods-proxy exec --stdin -- sh -c SCRIPT", from ConfigureProxy.
#
# The new Caddyfile is checked with caddy validate next to the old one, so its
# imports (sites/*.Caddyfile, sites/*.caddy) resolve as they will. One it refuses
# is never used: the errors go to stderr, and it exits 1. A Caddyfile neither Pods
# nor lpod wrote is kept as Caddyfile.DATE.backup first. It prints that name, or
# nothing.
set -e
cd /etc/caddy
cat > .Caddyfile.pods

if ! caddy validate --config .Caddyfile.pods --adapter caddyfile > /dev/null 2> .Caddyfile.pods.err; then
    cat .Caddyfile.pods.err >&2
    rm -f .Caddyfile.pods .Caddyfile.pods.err
    exit 1
fi

rm -f .Caddyfile.pods.err
backup=

if [ -f Caddyfile ] && ! grep -q -e '^# Written by Pods' -e '^# lpod-proxy:' Caddyfile; then
    backup="Caddyfile.$(date -u +%Y%m%d%H%M%S).backup"
    cp -p Caddyfile "$backup"
fi

mv -f .Caddyfile.pods Caddyfile
printf '%s' "$backup"
