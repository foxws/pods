#!/bin/sh
# Writes one application's routes into the Pods proxy's sites folder, inside the
# proxy's container (/etc/caddy/sites is ~/.config/pods-proxy/sites on the host).
# Pods runs it with "lpod container systemd-pods-proxy exec [--stdin] -- sh -c SCRIPT
# sh APP FILE", from DeliverRoutes.
#
#   APP   the application, whose APP.Caddyfile and APP.caddy are replaced
#   FILE  the file to write from stdin (APP.Caddyfile or APP.caddy, by the
#         proxy's layout), or "none" to remove both
#
# The new file is written next to the old one and moved into place, so Caddy never
# reads half a file. Pods reloads Caddy afterwards.
set -e
mkdir -p /etc/caddy/sites
cd /etc/caddy/sites

if [ "$2" = none ]; then
    rm -f -- "$1.caddy" "$1.Caddyfile"
    exit 0
fi

cat > ".$2.pods"
rm -f -- "$1.caddy" "$1.Caddyfile"
mv -f -- ".$2.pods" "$2"
