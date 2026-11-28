#!/usr/bin/env bash
# Tests ci/check-base-images.sh without a network: curl is a script on PATH that answers like
# endoflife.date and Docker Hub, from one file per URL. The check runs on a throwaway git tree with
# references to the reqs mirror, so nothing here depends on the images RunR names. Checks that a
# series past its end of life (or near it) is a finding with its places and a supported one is
# none; that a newer released series upstream is a finding (not a series without a release yet,
# not node's odd majors); that a reference in a test is none; that "base" is checked when every
# upstream answered; and that an upstream that does not answer fails the check, the rest checked.
#
#   bash runtime/test/base_images_check_test.sh
set -euo pipefail

here="$(cd "$(dirname "$0")/.." && pwd)"
root="$(cd "$here/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
# the throwaway tree is a repository of its own, whatever repository the caller points git at
unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE GIT_COMMON_DIR

# curl: the answer of a URL is the file $FAKE_WEB/<URL, every character but [A-Za-z0-9._-] as _>;
# <file>@500 is a server error, no file a 404
export FAKE_WEB="$tmp/web"
mkdir -p "$FAKE_WEB" "$tmp/bin"
cat > "$tmp/bin/curl" <<'CURL'
#!/usr/bin/env bash
out="" fmt="" url=""
while [ "$#" -gt 0 ]; do
  case "$1" in
    -o) out="$2"; shift 2 ;;
    -w) fmt="$2"; shift 2 ;;
    --retry|--retry-delay|--connect-timeout) shift 2 ;;
    -*) shift ;;
    *) url="$1"; shift ;;
  esac
done
f="${FAKE_WEB}/${url//[^A-Za-z0-9._-]/_}"
if [ -f "$f" ]; then cp "$f" "$out"; code=200
elif [ -f "${f}@500" ]; then code=500
else code=404; fi
[ -z "$fmt" ] || printf '%s' "$code"
[ "$code" = 200 ] || exit 22
CURL
chmod +x "$tmp/bin/curl"
export PATH="$tmp/bin:$PATH"
web() { printf '%s\n' "$2" > "${FAKE_WEB}/${1//[^A-Za-z0-9._-]/_}"; }
eol() { web "https://endoflife.date/api/$1/$2.json" "{\"cycle\": \"$2\", \"eol\": $3}"; }
hub() {
  local repo="$1"; shift
  web "https://hub.docker.com/v2/repositories/${repo}/tags/?page_size=100" "$(printf '%s\n' "$@" | jq -R . | jq -s -c '{results: map({name: .}), next: null}')"
}

# a tree with references: code, a chart, a script; a test's and a Go test's reference are none
repo="$tmp/repo"
mkdir -p "$repo/ci" "$repo/api/app/Services" "$repo/api/config" "$repo/helm" "$repo/runtime/lib" "$repo/api/tests" "$repo/cli"
cp "$root/ci/check-base-images.sh" "$repo/ci/"
printf '%s\n' '<?php' 'class A' '{' "    public const IMAGE = 'ghcr.io/brf-tech/runr/reqs/alpine:3.21';" "    public const NEXT = 'ghcr.io/brf-tech/runr/reqs/alpine:3.24';" '}' > "$repo/api/app/Services/A.php"
printf '%s\n' '<?php' "return ['image' => 'ghcr.io/brf-tech/runr/reqs/python:3.12-slim'];" > "$repo/api/config/x.php"
printf '%s\n' 'image: ghcr.io/brf-tech/runr/reqs/node:22-alpine' > "$repo/helm/values.yaml"
printf '%s\n' 'RUST="${RUST:-ghcr.io/brf-tech/runr/reqs/rust:1.95.0-slim-bookworm@sha256:1234}"' > "$repo/runtime/lib/x.sh"
printf '%s\n' "<?php // 'ghcr.io/brf-tech/runr/reqs/alpine:3.20'" > "$repo/api/tests/T.php"
printf '%s\n' 'package x // "ghcr.io/brf-tech/runr/reqs/golang:1.23-alpine"' > "$repo/cli/x_test.go"
(cd "$repo" && git init -q && git add -A && git -c user.name=t -c user.email=t@example.test commit -q -m tree)

export BASE_TODAY=2026-11-28
eol alpine 3.21 '"2026-11-01"'
eol alpine 3.24 '"2028-06-01"'
eol nodejs 22 '"2027-04-30"'
eol python 3.12 '"2028-10-31"'
eol debian 12 '"2028-06-30"'
eol alpine 3.20 '"2026-04-01"'
eol go 1.23 '"2025-08-13"'
hub library/alpine 3.24 3.24.4 3.25 edge latest
hub library/node 22-slim 22.23-slim 22.23.5-slim 24-slim 24.1-slim 25-slim 25.1-slim 26-slim 26.13-slim 26.13.1-slim 27-slim
hub library/python 3.12-slim 3.12.11-slim 3.15-slim 3.16-slim 3.16.0rc1-slim
hub library/debian 12 12.12 bookworm 13 13.1 trixie 14 forky
hub library/golang 1.27-alpine 1.27.4-alpine

out="$tmp/report"
rc=0
(cd "$repo" && RELEASES_REPORT_DIR="$out" bash ci/check-base-images.sh) > "$tmp/out" 2>&1 || rc=$?
[ "$rc" = 0 ] || fail "check: exit ${rc}: $(cat "$tmp/out")"
titles="$(for f in "$out"/*.md; do head -n 1 "$f"; done | sort)"
[ "$titles" = "deps: base alpine 3.21 end of life 2026-11-01
deps: base debian 13 available
deps: base node 26 available" ] || fail "findings: ${titles} $(cat "$tmp/out")"
grep -qF -- '- `api/app/Services/A.php:4`: `ghcr.io/brf-tech/runr/reqs/alpine:3.21`' "$out/base-alpine-3.21-eol.md" \
  && grep -qF 'reached its end of life on 2026-11-01' "$out/base-alpine-3.21-eol.md" && grep -qF 'Report only' "$out/base-alpine-3.21-eol.md" \
  || fail "the end of life's places: $(cat "$out/base-alpine-3.21-eol.md")"
grep -qF '**13 (trixie)**' "$out/base-debian-13.md" && grep -qF 'The newest one RunR names is 12.' "$out/base-debian-13.md" || fail "debian: $(cat "$out/base-debian-13.md")"
grep -qF '✓ alpine 3.24: supported until 2028-06-01' "$tmp/out" && grep -qF '✓ python: RunR references up to 3.12, the newest upstream is 3.12' "$tmp/out" \
  && grep -qF '✓ golang: RunR references no series of it' "$tmp/out" && ! grep -qF 'alpine 3.20' "$tmp/out" || fail "the rest: $(cat "$tmp/out")"
[ "$(cat "$out/checked")" = base ] || fail "checked: $(cat "$out/checked" 2>/dev/null)"
echo "ok - findings: an end-of-life series with its places, a newer released series (not a release candidate, not an odd node major); a supported series, a test's reference and an unnamed image none; base checked"

# a near end of life is one too
eol nodejs 22 '"2027-01-10"'
rm -rf "$out"
(cd "$repo" && RELEASES_REPORT_DIR="$out" bash ci/check-base-images.sh) > "$tmp/out" 2>&1 || fail "check: $(cat "$tmp/out")"
grep -qF 'reaches its end of life on 2027-01-10, in 43 days' "$out/base-node-22-eol.md" && grep -qF -- '- `helm/values.yaml:1`: `ghcr.io/brf-tech/runr/reqs/node:22-alpine`' "$out/base-node-22-eol.md" \
  || fail "a near end of life: $(cat "$out/base-node-22-eol.md" 2>/dev/null) $(cat "$tmp/out")"
eol nodejs 22 '"2027-04-30"'
echo "ok - a series within 60 days of its end of life is a finding"

# an upstream that does not answer fails the check, the rest is still checked; base is not checked
rm -f "${FAKE_WEB}/https___hub.docker.com_v2_repositories_library_debian_tags__page_size_100"
touch "${FAKE_WEB}/https___hub.docker.com_v2_repositories_library_debian_tags__page_size_100@500"
rm -f "${FAKE_WEB}/https___endoflife.date_api_python_3.12.json"
touch "${FAKE_WEB}/https___endoflife.date_api_python_3.12.json@500"
rm -rf "$out"
rc=0
(cd "$repo" && RELEASES_REPORT_DIR="$out" bash ci/check-base-images.sh) > "$tmp/out" 2>&1 || rc=$?
[ "$rc" = 1 ] && grep -qF '✗ debian: the tags of library/debian cannot be read' "$tmp/out" && grep -qF '✗ python 3.12: endoflife.date (python) cannot be read' "$tmp/out" \
  && [ -f "$out/base-alpine-3.21-eol.md" ] && [ -f "$out/base-node-26.md" ] && [ ! -f "$out/checked" ] || fail "an upstream that does not answer: exit ${rc} $(cat "$tmp/out")"
echo "ok - an upstream that does not answer fails the check with the rest checked, and base is not checked"
