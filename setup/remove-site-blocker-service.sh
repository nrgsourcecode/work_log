#!/bin/bash
# Removes the site blocker - but only once it blocks nothing any more, so that removing it is no
# shortcut around the cooling-off. To get there, empty blockedWebsites in settings.json, install a
# version with an empty ALWAYS_BLOCKED list, and wait until php site-blocker-status.php shows that
# nothing is blocked.
#
# Stopping the blocker would power the machine off (shutdown guard), so this takes two runs: the
# first one disables the service, which then ends with the next reboot; the second one, after the
# reboot, deletes what is left.
set -euo pipefail

user=${USER:-$(id -un)}
service_name=site-blocker
install_dir=/opt/work-log
state_dir=/var/lib/work-log
setup_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
project_dir="$(dirname "$setup_dir")"
firefox_policies=/etc/firefox/policies/policies.json

if [ -f "$state_dir/blocked.json" ]; then
    blocked=$(jq -r '(.entries // {}) | length' "$state_dir/blocked.json" 2>/dev/null || echo "an unknown number of")
    if [ "$blocked" != 0 ]; then
        echo "The site blocker still blocks $blocked site(s), see php $project_dir/site-blocker-status.php. Nothing was changed." >&2
        exit 1
    fi
fi

if [ "$(systemctl is-active "$service_name.service" || true)" = active ]; then
    sudo systemctl disable "$service_name.service"
    sudo rm -f "/etc/systemd/system/$service_name.service" "/etc/sudoers.d/$user"
    sudo systemctl daemon-reload
    echo "Disabled. Reboot, then run this again to delete what is left."
    exit 0
fi

sudo chattr -R -i "$install_dir" 2>/dev/null || true
sudo rm -rf "$install_dir"
# The boot history's keys and last row stay, so that the rows recorded so far can still be checked.
if sudo test -d "$state_dir"; then
    sudo find "$state_dir" -mindepth 1 -maxdepth 1 ! -name 'boot-history.*' -exec rm -rf {} +
fi
sudo rm -f /etc/opt/chrome/policies/managed/work-log.json
sudo sed -i '/^# BLOCK MANAGED BY WORK_LOG$/,/^# END BLOCK$/d' /etc/hosts
sudo /usr/sbin/nft delete table inet work_log 2>/dev/null || true

if [ -f "$firefox_policies" ]; then
    remaining=$(jq 'del(.policies.WebsiteFilter)' "$firefox_policies")
    if [ "$(jq -c . <<< "$remaining")" = '{"policies":{}}' ]; then
        sudo rm -f "$firefox_policies"
    else
        sudo tee "$firefox_policies" <<< "$remaining" > /dev/null
    fi
fi

echo "The site blocker is removed. Boots are no longer recorded; the boot history's keys stay in $state_dir."
