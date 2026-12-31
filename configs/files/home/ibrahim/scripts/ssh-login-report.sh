#!/usr/bin/env bash
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
  printf 'Run this report with sudo: sudo %s\n' "$0" >&2
  exit 1
fi

python3 - "$@" <<'PY'
import glob
import gzip
import json
import os
import re
import sys
from collections import defaultdict
from datetime import datetime, timedelta

arguments = set(sys.argv[1:])
if arguments - {"--all", "--json"}:
    print(f"Usage: sudo {sys.argv[0]} [--all] [--json]", file=sys.stderr)
    sys.exit(2)

show_all = "--all" in arguments
json_output = "--json" in arguments
now = datetime.now()
cutoff = now - timedelta(days=364)
months = {
    name: number
    for number, name in enumerate(
        ("Jan", "Feb", "Mar", "Apr", "May", "Jun",
         "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"),
        start=1,
    )
}
timestamp_pattern = re.compile(
    r"^(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)"
    r"\s+(\d{1,2})\s+(\d{2}:\d{2}:\d{2})\s+(.*)$"
)
iso_timestamp_pattern = re.compile(r"^(\d{4}-\d{2}-\d{2}T\S+)\s+(.*)$")


def parse_timestamp(line):
    iso_match = iso_timestamp_pattern.match(line)
    if iso_match:
        timestamp_text, message = iso_match.groups()
        try:
            timestamp = datetime.fromisoformat(timestamp_text.replace("Z", "+00:00"))
        except ValueError:
            pass
        else:
            if timestamp.tzinfo is not None:
                timestamp = timestamp.astimezone().replace(tzinfo=None)
            return timestamp, message

    match = timestamp_pattern.match(line)
    if not match:
        return None, line

    month_name, day, clock, message = match.groups()
    parsed_clock = datetime.strptime(clock, "%H:%M:%S").time()
    candidates = []
    for year in (now.year, now.year - 1):
        try:
            timestamp = datetime(
                year, months[month_name], int(day),
                parsed_clock.hour, parsed_clock.minute, parsed_clock.second,
            )
        except ValueError:
            continue
        if timestamp <= now + timedelta(minutes=2):
            candidates.append(timestamp)

    return (max(candidates) if candidates else None), message


paths = set()
for pattern in (
    "/var/log/auth.log",
    "/var/log/auth.log.*",
    "/var/log/secure",
    "/var/log/secure.*",
):
    paths.update(path for path in glob.glob(pattern) if os.path.isfile(path))

if not paths:
    if json_output:
        json.dump(
            {
                "generated_at": now.strftime("%Y-%m-%d %H:%M:%S"),
                "period": {
                    "from": cutoff.strftime("%Y-%m-%d %H:%M:%S"),
                    "to": now.strftime("%Y-%m-%d %H:%M:%S"),
                },
                "logs_scanned": 0,
                "successful_events": 0,
                "failed_events": 0,
                "groups": [],
                "omitted_failed_groups": 0,
                "errors": ["No SSH authentication log files found."],
            },
            sys.stdout,
            indent=2,
        )
        print()
        sys.exit(1)
    print("No SSH authentication log files found.", file=sys.stderr)
    sys.exit(1)

events = {}
read_errors = []

for path in sorted(paths):
    opener = gzip.open if path.endswith(".gz") else open
    try:
        with opener(path, "rt", encoding="utf-8", errors="replace") as log_file:
            for line in log_file:
                timestamp, message = parse_timestamp(line)
                if timestamp is None or not cutoff <= timestamp <= now:
                    continue

                ssh_match = re.search(r"\bsshd(?:\[\d+\])?:\s*(.*)$", message, re.IGNORECASE)
                if not ssh_match:
                    continue

                login = re.search(
                    r"\b(Accepted|Failed)\s+([A-Za-z0-9][A-Za-z0-9._/-]*)"
                    r"\s+for\s+(?:invalid user\s+)?(\S+)\s+from\s+(\S+)"
                    r"(?:\s+port\s+\d+)?(?:\s|$)",
                    ssh_match.group(1),
                    re.IGNORECASE,
                )
                if login:
                    status, method, username, ip = login.groups()
                    status = "SUCCESS" if status.lower() == "accepted" else "FAILED"
                    event = (
                        timestamp,
                        status,
                        "ssh",
                        method.lower(),
                        username,
                        ip,
                    )
                    events[event] = event
    except OSError as error:
        read_errors.append(f"{path}: {error}")

if read_errors:
    for error in read_errors:
        print(f"Could not read SSH log: {error}", file=sys.stderr)

groups = defaultdict(list)
for timestamp, status, service, method, username, ip in events:
    groups[(status, service, method, username, ip)].append(timestamp)

success_count = sum(event[1] == "SUCCESS" for event in events)
failure_count = sum(event[1] == "FAILED" for event in events)
success_groups = []
failure_groups = []
for key, timestamps in groups.items():
    (success_groups if key[0] == "SUCCESS" else failure_groups).append((key, timestamps))

success_groups.sort(
    key=lambda item: (item[0][2], item[0][3].lower(), item[0][4], item[0][1])
)
failure_groups.sort(
    key=lambda item: (-len(item[1]), item[0][2], item[0][3].lower(), item[0][4])
)
shown_failures = failure_groups if show_all else failure_groups[:100]

omitted = len(failure_groups) - len(shown_failures)
if json_output:
    report_groups = []
    for (status, service, method, username, ip), timestamps in success_groups + shown_failures:
        times = sorted(timestamps)
        report_groups.append(
            {
                "status": status,
                "service": service,
                "method": method,
                "username": username,
                "source_ip": ip,
                "event_count": len(times),
                "first_seen": times[0].strftime("%Y-%m-%d %H:%M:%S"),
                "last_seen": times[-1].strftime("%Y-%m-%d %H:%M:%S"),
            }
        )

    json.dump(
        {
            "generated_at": now.strftime("%Y-%m-%d %H:%M:%S"),
            "period": {
                "from": cutoff.strftime("%Y-%m-%d %H:%M:%S"),
                "to": now.strftime("%Y-%m-%d %H:%M:%S"),
            },
            "logs_scanned": len(paths),
            "successful_events": success_count,
            "failed_events": failure_count,
            "groups": report_groups,
            "omitted_failed_groups": omitted,
            "errors": read_errors,
        },
        sys.stdout,
        indent=2,
    )
    print()
    sys.exit(1 if read_errors else 0)

if not events:
    print(
        f"No matching SSH login events found from "
        f"{cutoff:%Y-%m-%d %H:%M} to {now:%Y-%m-%d %H:%M}."
    )
    sys.exit(1 if read_errors else 0)

print(f"SSH login events (server local time), {cutoff:%Y-%m-%d %H:%M} to {now:%Y-%m-%d %H:%M}")
print(
    f"Logs scanned: {len(paths)}; successful events: {success_count}; "
    f"failed events: {failure_count}"
)
print("STATUS    METHOD                    USERNAME                       SOURCE IP           EVENTS  FIRST SEEN          LAST SEEN")

for (status, service, method, username, ip), timestamps in success_groups + shown_failures:
    times = sorted(timestamps)
    print(
        f"{status:<9} {method:<25} {username:<30} {ip:<19} "
        f"{len(times):>6}  {times[0]:%Y-%m-%d %H:%M:%S}  {times[-1]:%Y-%m-%d %H:%M:%S}"
    )

if omitted:
    print(
        f"... {omitted} additional failed username/IP groups omitted; "
        f"run with --all to show every group."
    )

if read_errors:
    sys.exit(1)
PY
