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

def parse_timestamp(line):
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

def field(pattern, message, default="unknown"):
    match = re.search(pattern, message, re.IGNORECASE)
    return match.group(1) if match else default

paths = set()
for pattern in (
    "/var/log/maillog",
    "/var/log/maillog.*",
    "/var/log/maillog.processed*",
    "/var/log/mail.log*",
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
                "errors": ["No mail log files found."],
            },
            sys.stdout,
            indent=2,
        )
        print()
        sys.exit(1)
    print("No mail log files found.", file=sys.stderr)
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

                event = None
                dovecot = "dovecot" in message.lower()
                if dovecot:
                    success = re.search(
                        r"\b(imap|pop3|submission|managesieve)-login:"
                        r"\s+Logged in: user=<([^>]*)>.*?\brip=([^,\s]+)",
                        message,
                        re.IGNORECASE,
                    )
                    if success:
                        service, account, ip = success.groups()
                        event = (timestamp, "SUCCESS", service.lower(), account, ip)
                    elif re.search(
                        r"(?:auth failed|auth_failed|authentication failure|"
                        r"pam_authenticate\(\) failed|unknown user|"
                        r"invalid credentials|password mismatch)",
                        message,
                        re.IGNORECASE,
                    ):
                        account = field(r"\buser=<([^>]*)>", message)
                        if account == "unknown":
                            account = field(r"\bruser=([^,\s]*)", message)
                        ip = field(r"\b(?:rip|rhost)=([^,\s]+)", message)
                        service = field(
                            r"\b(imap|pop3|submission|managesieve)-login:",
                            message,
                        ).lower()
                        event = (timestamp, "FAILED", service, account, ip)

                if event is None and "postfix/smtpd" in message.lower():
                    success = re.search(
                        r"postfix/smtpd.*?:\s*[A-Za-z0-9]+:\s+client=.*?"
                        r"\[([^\]]+)\].*?\bsasl_username=([^\s,]+)",
                        message,
                        re.IGNORECASE,
                    )
                    failure = re.search(
                        r"postfix/smtpd.*SASL .*authentication failed",
                        message,
                        re.IGNORECASE,
                    )
                    if success:
                        ip, account = success.groups()
                        event = (timestamp, "SUCCESS", "smtp", account, ip)
                    elif failure:
                        account = field(r"\bsasl_username=([^\s,]+)", message)
                        ip = field(r"warning: [^\[]*\[([^\]]+)\]", message)
                        event = (timestamp, "FAILED", "smtp", account, ip)

                if event is not None:
                    events[event] = event
    except OSError as error:
        read_errors.append(f"{path}: {error}")

if read_errors:
    for error in read_errors:
        print(f"Could not read mail log: {error}", file=sys.stderr)

groups = defaultdict(list)
for timestamp, status, service, account, ip in events:
    groups[(status, service, account, ip)].append(timestamp)

success_count = sum(event[1] == "SUCCESS" for event in events)
failure_count = sum(event[1] == "FAILED" for event in events)
success_groups = []
failure_groups = []
for key, timestamps in groups.items():
    (success_groups if key[0] == "SUCCESS" else failure_groups).append((key, timestamps))

success_groups.sort(key=lambda item: (item[0][1], item[0][2].lower(), item[0][3]))
failure_groups.sort(
    key=lambda item: (-len(item[1]), item[0][1], item[0][2].lower(), item[0][3])
)
shown_failures = failure_groups if show_all else failure_groups[:100]

omitted = len(failure_groups) - len(shown_failures)
if json_output:
    report_groups = []
    for (status, service, account, ip), timestamps in success_groups + shown_failures:
        times = sorted(timestamps)
        report_groups.append(
            {
                "status": status,
                "service": service,
                "mailbox": account,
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
    print(f"No matching email login events found from {cutoff:%Y-%m-%d %H:%M} to {now:%Y-%m-%d %H:%M}.")
    sys.exit(1 if read_errors else 0)

print(f"Email login events (server local time), {cutoff:%Y-%m-%d %H:%M} to {now:%Y-%m-%d %H:%M}")
print(
    f"Logs scanned: {len(paths)}; successful events: {success_count}; "
    f"failed events: {failure_count}"
)
print("STATUS  SERVICE       MAILBOX                              SOURCE IP           EVENTS  FIRST SEEN          LAST SEEN")

for (status, service, account, ip), timestamps in success_groups + shown_failures:
    times = sorted(timestamps)
    print(
        f"{status:<7} {service:<13} {account:<36} {ip:<19} "
        f"{len(times):>6}  {times[0]:%Y-%m-%d %H:%M:%S}  {times[-1]:%Y-%m-%d %H:%M:%S}"
    )

if omitted:
    print(
        f"... {omitted} additional failed mailbox/IP groups omitted; "
        f"run with --all to show every group."
    )

if read_errors:
    sys.exit(1)
PY
