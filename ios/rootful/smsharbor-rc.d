#!/bin/sh
mkdir -p /var/mobile/Library/SMSHarbor /var/log/smsharbor /var/run/smsharbor
chmod 0750 /var/mobile/Library/SMSHarbor
chmod 0755 /var/log/smsharbor /var/run/smsharbor
chown mobile:mobile /var/mobile/Library/SMSHarbor 2>/dev/null || true
/bin/launchctl load -w /Library/LaunchDaemons/io.smsharbor.gateway.daemon.plist 2>/dev/null || true
