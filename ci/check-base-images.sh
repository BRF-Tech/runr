#!/bin/bash
set -euo pipefail

# ── Base image series check ──────────────────────────────────────────────────
# The base images RunR names from the reqs mirror (ghcr.io/brf-tech/runr/reqs/<image>:<tag>, which
# BRF-Tech/runr-runtimes mirrors): every tracked file but the tests, so the code, the charts, the
# scripts, the examples, the docs and the console's templates. Of each reference its series:
# alpine 3.N, node N, python 3.N, golang 1.N, and debian N by its codename in any tag
# (python:3.13-slim-bookworm, rust:1.95.0-slim-bookworm: 12).
#
#   - a series past its end of life or within BASE_EOL_DAYS (default 60) of it (endoflife.date:
#     alpine, nodejs, python, go, debian) is a finding "deps: base <name> <series> end of life
#     <date>", with the places that reference it;
#   - a newer released series upstream than the newest one RunR references (Docker Hub's tags of
#     library/<name>: a series counts once a release of it is tagged, alpine 3.25.0, node
#     28.0.0-slim; node its even majors) is a finding "deps: base <name> <series> available".
#
# Report only: ci/deps-digest.sh lists each finding as a row of the weekly summary (kind base),
# which the dependency test bot never moves (ci/deps-plan.sh tests groups, charts and Knative): a
# person moves the references, once BRF-Tech/runr-runtimes mirrors the series (REQS_IMAGES of its
# lib/mirror.sh). The row closes once the check no longer reports it: when every upstream
# answered, "base" is a line of RELEASES_REPORT_DIR/checked. Each finding is printed, and with
# RELEASES_REPORT_DIR set written there: a Markdown file whose first line is its title.
#
#   bash ci/check-base-images.sh
#   RELEASES_REPORT_DIR=DIR bash ci/check-base-images.sh
#
# BASE_TODAY (default: today, UTC), BASE_EOL_DAYS. Exit 1 when an upstream did not answer (the
# others are still checked and reported). Needs bash, curl, jq, git, GNU grep, sed, sort and date.
# ─────────────────────────────────────────────────────────────────────────────

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

EOL_API="https://endoflife.date/api"
HUB="https://hub.docker.com/v2/repositories"
BASE_EOL_DAYS="${BASE_EOL_DAYS:-60}"
TODAY="${BASE_TODAY:-$(date -u +%Y-%m-%d)}"
DEBIAN_CODENAMES="10:buster 11:bullseye 12:bookworm 13:trixie 14:forky 15:duke"

# The series RunR follows: NAME;ERE of the series in a reference (group 1);endoflife.date product;
# Docker Hub repository;ERE of a series in its tags;tag suffix of a series' release
BASES=(
  "alpine;^alpine:(3\.[0-9]+)([-.@]|$);alpine;library/alpine;3\.[0-9]+;"
  "node;^node:([0-9]+)([-.@]|$);nodejs;library/node;[0-9]*[02468];-slim"
  "python;^python:(3\.[0-9]+)([-.@]|$);python;library/python;3\.[0-9]+;-slim"
  "golang;^golang:(1\.[0-9]+)([-.@]|$);go;library/golang;1\.[0-9]+;-alpine"
  "debian;[-:](buster|bullseye|bookworm|trixie|forky|duke)([-@]|$);debian;library/debian;[0-9]+;"
)

unread=0
findings=0

# report NAME TITLE BODY — one finding as RELEASES_REPORT_DIR/NAME.md
report() {
  echo "▶ $2"
  findings=$((findings + 1))
  [ -n "${RELEASES_REPORT_DIR:-}" ] || return 0
  mkdir -p "$RELEASES_REPORT_DIR"
  printf '%s\n\n%s\n' "$2" "$3" > "${RELEASES_REPORT_DIR}/$1.md"
}

# get URL — the body of URL; status 3: HTTP 404, 1: no answer (after curl's retries)
get() {
  local out code
  out="$(mktemp)"
  code="$(curl -sSL --retry 3 --retry-delay 5 --connect-timeout 30 -o "$out" -w '%{http_code}' "$1" 2>/dev/null)" || code="${code:-000}"
  code="${code: -3}"
  case "$code" in
    200) cat "$out"; rm -f -- "$out"; return 0 ;;
    404) rm -f -- "$out"; return 3 ;;
    *) rm -f -- "$out"; return 1 ;;
  esac
}

# debian NUMBER|CODENAME — the other of the pair
debian() {
  local pair
  for pair in $DEBIAN_CODENAMES; do
    if [ "${pair#*:}" = "$1" ]; then echo "${pair%%:*}"; return 0; fi
    if [ "${pair%%:*}" = "$1" ]; then echo "${pair#*:}"; return 0; fi
  done
  return 1
}

# days_until DATE — whole days from TODAY (negative when past)
days_until() { echo $(( ( $(date -u -d "$1" +%s) - $(date -u -d "$TODAY" +%s) ) / 86400 )); }

# references — "FILE:LINE<TAB>IMAGE:TAG" of every reference to the reqs mirror outside the tests
references() {
  git -c safe.directory="$ROOT" grep -n -o -I -E 'ghcr\.io/brf-tech/runr/reqs/[a-z0-9._/-]+:[A-Za-z0-9._-]+' -- . \
    ':!api/tests/**' ':!runtime/test/**' ':!**/*_test.go' ':!vue/src/test-support/**' ':!vue/e2e/**' \
    ':!vue/src/**/*.spec.*' ':!vue/tests/**' ':!cli/pkg/runr/runrtest/**' ':!CHANGELOG.md' ':!**/*.lock' ':!**/package-lock.json' \
    ':!ci/check-base-images.sh' 2>/dev/null \
    | sed -E 's#^([^:]+):([0-9]+):ghcr\.io/brf-tech/runr/reqs/#\1:\2\t#' || true
}

# hub_tags REPO — Docker Hub's tags of REPO, the newest 10 pages of 100 (a page after the first
# that does not answer ends the list there)
hub_tags() {
  local url="${HUB}/${1}/tags/?page_size=100" page=0 body
  while [ -n "$url" ] && [ "$url" != null ] && [ "$page" -lt 10 ]; do
    if ! body="$(get "$url")"; then
      [ "$page" -gt 0 ] && return 0
      return 1
    fi
    jq -r '.results[]?.name' <<< "$body"
    url="$(jq -r '.next // empty' <<< "$body")"
    page=$((page + 1))
  done
}

refs="$(references)"
declare -A where=() newest=()
for def in "${BASES[@]}"; do
  IFS=';' read -r name ref product repo series suffix <<< "$def"
  while IFS=$'\t' read -r place img; do
    [ -n "$img" ] || continue
    ours="$(sed -nE "s/.*${ref}.*/\\1/p" <<< "$img" | head -n 1)"
    [ -n "$ours" ] || continue
    if [ "$name" = debian ]; then ours="$(debian "$ours")" || continue; fi
    where["${name}|${ours}"]="${where["${name}|${ours}"]:-}"$'\n'"- \`${place}\`: \`ghcr.io/brf-tech/runr/reqs/${img}\`"
    if [ -z "${newest[$name]:-}" ] || [ "$(printf '%s\n%s\n' "${newest[$name]}" "$ours" | sort -V | tail -n 1)" = "$ours" ]; then
      newest[$name]="$ours"
    fi
  done <<< "$refs"
done

# 1. the end of life of every series RunR references
for key in $(printf '%s\n' "${!where[@]}" | sort -V); do
  name="${key%%|*}"
  ours="${key#*|}"
  for def in "${BASES[@]}"; do [ "${def%%;*}" = "$name" ] && break; done
  IFS=';' read -r _ _ product _ _ _ <<< "$def"
  rc=0
  body="$(get "${EOL_API}/${product}/${ours}.json")" || rc=$?
  if [ "$rc" = 3 ]; then
    echo "✓ ${name} ${ours}: endoflife.date has no cycle ${ours} (${product})"
    continue
  fi
  if [ "$rc" != 0 ] || ! eol="$(jq -r '.eol | if type == "string" then . elif . == true then "true" else "false" end' <<< "$body" 2>/dev/null)"; then
    echo "✗ ${name} ${ours}: endoflife.date (${product}) cannot be read"
    unread=$((unread + 1))
    continue
  fi
  if ! [[ "$eol" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
    echo "✓ ${name} ${ours}: no end-of-life date (${eol})"
    continue
  fi
  days="$(days_until "$eol")"
  if [ "$days" -gt "$BASE_EOL_DAYS" ]; then
    echo "✓ ${name} ${ours}: supported until ${eol}"
    continue
  fi
  places="$(sort -u <<< "${where[$key]}" | sed '/^$/d')"
  report "base-${name}-${ours}-eol" "deps: base ${name} ${ours} end of life ${eol}" \
"${name} ${ours} $([ "$days" -lt 0 ] && echo "reached its end of life on ${eol}" || echo "reaches its end of life on ${eol}, in ${days} days") (endoflife.date), and RunR still names it:
${places}

Move these references to a supported series once BRF-Tech/runr-runtimes mirrors it (\`REQS_IMAGES\` of its \`lib/mirror.sh\`); the mirror keeps the old series while a release's installs still pull it. Report only: the dependency test bot moves no base image. The row closes once the check no longer finds the series.

Reported by ci/check-base-images.sh."
done

# 2. a newer released series upstream than the newest one RunR references
for def in "${BASES[@]}"; do
  IFS=';' read -r name _ _ repo series suffix <<< "$def"
  have="${newest[$name]:-}"
  [ -n "$have" ] || { echo "✓ ${name}: RunR references no series of it"; continue; }
  if ! tags="$(hub_tags "$repo")"; then
    echo "✗ ${name}: the tags of ${repo} cannot be read"
    unread=$((unread + 1))
    continue
  fi
  upstream="$(grep -E "^${series}${suffix}$" <<< "$tags" | sed "s/${suffix}$//" | sort -V -u | while read -r s; do
    if grep -qE "^${s//./\\.}\.[0-9]+${suffix}$" <<< "$tags"; then echo "$s"; fi
  done | sort -V | tail -n 1)"
  if [ -z "$upstream" ]; then
    echo "✗ ${name}: no released series in the tags of ${repo}"
    unread=$((unread + 1))
    continue
  fi
  if [ "$(printf '%s\n%s\n' "$have" "$upstream" | sort -V | tail -n 1)" = "$have" ]; then
    echo "✓ ${name}: RunR references up to ${have}, the newest upstream is ${upstream}"
    continue
  fi
  label="$upstream"
  if [ "$name" = debian ] && codename="$(debian "$upstream")"; then label="${upstream} (${codename})"; fi
  report "base-${name}-${upstream}" "deps: base ${name} ${upstream} available" \
"Upstream has a newer released series of ${name}: **${label}** (\`${repo#library/}:${upstream}${suffix}\`). The newest one RunR names is ${have}.

A person decides whether and when RunR follows it: BRF-Tech/runr-runtimes mirrors it first (\`REQS_IMAGES\` of its \`lib/mirror.sh\`), then RunR's references move. Report only: the dependency test bot moves no base image. The row closes once RunR names the series (or a newer one replaces it).

Reported by ci/check-base-images.sh."
done

echo ""
echo "${findings} finding(s)."
if [ "$unread" -gt 0 ]; then
  echo "${unread} upstream(s) could not be read: see above."
  exit 1
fi
[ -z "${RELEASES_REPORT_DIR:-}" ] || { mkdir -p "$RELEASES_REPORT_DIR"; echo base >> "$RELEASES_REPORT_DIR/checked"; }
echo "Every base image checked."
