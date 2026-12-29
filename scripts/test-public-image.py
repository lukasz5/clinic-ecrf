#!/usr/bin/env python3
"""Check on a real Nginx that the public image shows every blog article exactly on time.

Usage: python3 scripts/test-public-image.py IMAGE

1. The image runs unchanged, with the restrictions of docker-compose.public.yml. It has to show
   the articles due now, and its Nginx has to use UTC, because the date map compares UTC times.
2. The same image runs with one difference: the date map reads the time from the X-Clock request
   header. Every publication is requested one second early and on time.

Publication times come from the RSS feed of the newest state, not from the map under test.
Requests run inside the container, so the check works in CI jobs that only share the Docker socket.
"""

import re
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timedelta, timezone
from email.utils import parsedate_to_datetime
from pathlib import Path

CONTENT = Path(__file__).resolve().parent.parent / "resources/content/blog"
SITE = "http://127.0.0.1:8080"
STATES = "/usr/share/nginx/states"
MAP_FILE = "/etc/nginx/conf.d/site-state.conf"
RESTRICTIONS = [
    "--read-only",
    "--cap-drop=ALL",
    "--security-opt=no-new-privileges:true",
    "--tmpfs=/tmp:size=16m,mode=0700,uid=101,gid=101",
    "--tmpfs=/var/cache/nginx:size=32m,mode=0755,uid=101,gid=101",
]
# Every page that lists articles. They have to change together.
LISTS = ["/blog", "/blog/feed.xml", "/sitemap.xml", "/llms.txt"]

containers = []


def docker(*arguments, stdin=None):
    result = subprocess.run(["docker", *arguments], input=stdin, capture_output=True, text=True)
    if result.returncode != 0:
        raise SystemExit(f"docker {arguments[0]} failed:\n{result.stdout}{result.stderr}")
    return result.stdout + (result.stderr if arguments[0] == "logs" else "")


def start(image, *options, date_map=None):
    container = docker("create", *options, image).strip()
    containers.append(container)
    if date_map is not None:
        with tempfile.TemporaryDirectory() as directory:
            file = Path(directory) / "site-state.conf"
            file.write_text(date_map, encoding="utf-8")
            file.chmod(0o644)
            docker("cp", str(file), f"{container}:{MAP_FILE}")
    docker("start", container)

    for _ in range(30):
        ready = subprocess.run(
            ["docker", "exec", container, "curl", "-fsS", f"{SITE}/healthz"], capture_output=True
        )
        if ready.returncode == 0:
            return container
        time.sleep(1)
    raise SystemExit(f"Nginx did not start:\n{docker('logs', container)}")


def fetch(container, slugs, clocks):
    """Return {clock: ({path: listed slugs}, {slug: status code})}; clock None sends no header."""
    script = ["set -e"]
    for clock in clocks:
        header = "" if clock is None else f"-H 'X-Clock: {clock}'"
        for path in LISTS:
            script.append(f"curl -sS {header} -w '\\n=== list %{{http_code}} {path}\\n' '{SITE}{path}'")
        script.append(
            f"curl -sS {header} -o /dev/null -w '=== page %{{http_code}} %{{url_effective}}\\n' "
            f"'{SITE}/blog/{{{','.join(slugs)}}}'"
        )
        script.append("echo '=== end 0 -'")

    answers, lists, pages, body = [], {}, {}, []
    for line in docker("exec", "-i", container, "sh", "-s", stdin="\n".join(script)).splitlines():
        if not line.startswith("=== "):
            body.append(line)
            continue
        _, kind, code, target = line.split(" ", 3)
        if kind == "list":
            listed = set(re.findall(r'/blog/([a-z0-9-]+)(?=["<)])', "\n".join(body)))
            lists[target] = listed if code == "200" else f"HTTP {code}"
        elif kind == "page":
            pages[target.rsplit("/", 1)[1]] = code
        else:
            answers.append((lists, pages))
            lists, pages = {}, {}
        body = []
    if len(answers) != len(clocks):
        raise SystemExit("The container did not answer every request.")
    return dict(zip(clocks, answers))


def compare(when, answer, visible, slugs):
    lists, pages = answer
    errors = []
    for path in LISTS:
        found = lists.get(path)
        if found != visible:
            shown = found if isinstance(found, str) else sorted((found or set()) ^ visible)
            errors.append(f"{when}: {path} differs: {shown}")
    for slug in slugs:
        expected = "200" if slug in visible else "404"
        if pages.get(slug) != expected:
            errors.append(f"{when}: /blog/{slug} returned {pages.get(slug)}, expected {expected}")
    return errors


def check(image):
    container = start(image, *RESTRICTIONS)
    if not CONTENT.is_dir():
        # The public source release has no articles, so there is no calendar to check.
        docker("exec", container, "curl", "-fsS", "-o", "/dev/null", f"{SITE}/")
        return "The site starts. This source tree has no blog."

    newest = max(docker("exec", container, "ls", STATES).split())
    feed = docker("exec", container, "cat", f"{STATES}/{newest}/blog/feed.xml")
    items = re.findall(r"<item>.*?/blog/([a-z0-9-]+)</link>.*?<pubDate>(.*?)</pubDate>", feed, re.S)
    published = {slug: parsedate_to_datetime(date).astimezone(timezone.utc) for slug, date in items}
    slugs = sorted(published, key=published.get)
    sources = {file.stem for file in CONTENT.glob("*.md")}
    if not slugs or set(slugs) != sources:
        raise SystemExit(f"The feed and the source articles differ: {sorted(set(slugs) ^ sources)}")

    def visible(moment):
        # The first article is public from deployment, whatever its date says.
        return {slug for slug in slugs if published[slug] <= moment} | {slugs[0]}

    # 1. The unchanged image, now. A publication may fall between the two readings of the clock.
    before = datetime.now(timezone.utc)
    answer = fetch(container, slugs, [None])[None]
    after = datetime.now(timezone.utc)
    errors = compare("now", answer, visible(before), slugs)
    if errors and visible(before) != visible(after):
        errors = compare("now", answer, visible(after), slugs)

    hidden = docker(
        "exec", container, "curl", "-sS", "-o", "/dev/null", "-w", "%{http_code}",
        f"{SITE}/states/{newest}/sitemap.xml",
    )
    if hidden != "404":
        errors.append(f"/states/{newest}/sitemap.xml returned {hidden}, expected 404")
    zones = set(re.findall(r"\[\d+/\w+/\d+(?::\d+){3} ([+-]\d{4})\]", docker("logs", container)))
    if zones != {"+0000"}:
        errors.append(f"Nginx has to log in UTC, found {sorted(zones) or 'no requests'}")

    # 2. The same image with the clock taken from a request header.
    date_map = docker("exec", container, "cat", MAP_FILE)
    if date_map.count("map $time_iso8601 ") != 1:
        raise SystemExit("The date map does not read $time_iso8601.")
    clocked = start(image, date_map=date_map.replace("map $time_iso8601 ", "map $http_x_clock "))

    second = timedelta(seconds=1)
    moments = [datetime(2020, 1, 1, tzinfo=timezone.utc)]
    for slug in slugs:
        moments += [published[slug] - second, published[slug]]
    moments += [published[slugs[-1]] + timedelta(days=days) for days in (1, 365, 3650)]
    clocks = {moment.isoformat(): moment for moment in moments}
    for clock, answer in fetch(clocked, slugs, list(clocks)).items():
        errors += compare(clock, answer, visible(clocks[clock]), slugs)

    if errors:
        raise SystemExit("\n".join(errors[:40]) + f"\n{len(errors)} errors")
    first, last = published[slugs[0]], published[slugs[-1]]
    return (
        f"{len(slugs)} articles from {first:%Y-%m-%d %H:%M} to {last:%Y-%m-%d %H:%M} UTC appear on "
        f"time, checked at {len(clocks)} moments. Visible now: {len(visible(after))}."
    )


if __name__ == "__main__":
    if len(sys.argv) != 2:
        raise SystemExit(__doc__)
    try:
        print(check(sys.argv[1]))
    finally:
        for name in containers:
            subprocess.run(["docker", "rm", "--force", name], capture_output=True)
