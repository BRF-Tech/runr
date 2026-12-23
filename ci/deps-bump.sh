#!/usr/bin/env bash
set -euo pipefail

# ── Dependency bump ──────────────────────────────────────────────────────────
# Moves one dependency of a region to a newer version in this checkout, for the dependency test
# bot (.github/workflows/deps-test.yml), or by hand to see what it would commit. It commits
# nothing: the workflow commits the change, runs the dependency's suites on it and lands it on
# next only when they pass.
#
#   bash ci/deps-bump.sh DEP VERSION [--report=DIR] [--values=FILE] [--no-render] [--run-url=URL]
#   bash ci/deps-bump.sh GROUP FINGERPRINT --updates=FILE [--report=DIR] [--run-url=URL]
#
#   DEP       a chart of ci/check-helm-releases.sh (traefik, kube-prometheus-stack, loki-stack, zot,
#             kata-deploy) or knative (VERSION is then a minor, 1.25)
#   GROUP     a package group of ci/deps/packages.sh (composer-api, npm-vue, go-agent, actions,
#             docker, …): FILE holds its finding's updates (ci/deps/bump-packages.sh)
#   --report  where the result goes (default: a new directory under TMPDIR, printed at the end):
#               result          bumped | attention | current
#               summary.md      what the bot found and did, for the issue comment
#               commit-msg.txt  the commit message (bumped)
#               suites.json     the suites the change must pass, with their ci.sh commands (bumped);
#                               job: kind (kind-suite.yml), check (ci/deps-check.sh), ui
#                               (ui-tests.yml) or ui-stack (ui-stack-suite.yml)
#               path            release | next: a package group's bump that ships nothing lands on
#                               next only (a chart's is always release)
#               unit            1 when PHPUnit runs on it (every chart's; a group's when its suites say)
#               mirror          a chart whose image RunR pins from the reqs mirror, with a new app
#                               version: "TARGET SOURCE" per image the mirror must have before the
#                               suites run (the reqs mirror's traefik:<new app version> and Docker
#                               Hub's docker.io/library/traefik:<new app version>); deps-test.yml
#                               copies it
#               major           1 when the chart's major moved (the changelog line says so)
#               edits.log       every line edited or kept
#   --values  RunR's values of the chart as a YAML file, instead of ci/deps/helm-values.php
#   --no-render  no chart is downloaded or rendered (the shell tests)
#   --run-url the workflow run, named in the commit message
#
# Exit status: 0 bumped, 2 not mechanical (summary.md says why, nothing is left changed: the bot
# labels it `next update required` and tries again every week), 3 nothing to do (the checkout pins
# VERSION or a newer one already), 1 the bump could not be checked.
#
# Every newer chart is attempted, a new major too: the suites decide. A chart bump is mechanical
# when the new chart takes RunR's values on Kubernetes 1.30 and 1.37 (which also holds its
# kubeVersion to RunR's), still has and reads every value RunR sets (ci/deps/dead-values.php: a
# value whose change renders nothing is one the chart dropped), and, for kata-deploy (whose
# DaemonSet RunR renders itself), renders the same objects; the console and the landing page must
# not name the pin (the bot does not edit them). Then the pin moves, and with it every test and
# doc that names the pinned version as the current one (ci/deps/lib.sh: deps_replace_version), the
# image pin with a new app version (direct: from upstream; reqs: from the reqs mirror, whose copy
# REPORT/mirror names), and the changelog gets a line under [Unreleased] → Changed that says what
# an installed region does: a new major says so ("a new major version"), and CRDs of crds/ that
# changed (Helm never upgrades them) get the command that applies them. Objects the new chart adds
# or no longer renders, its templated CRDs and its kubeVersion are written down, not refused.
# Anything that is not mechanical exits 2.
#
# Needs bash, git, GNU sed and awk, jq, curl, helm and, for the charts RunR passes values to, php
# with the API's dependencies (composer install in api/).
# ─────────────────────────────────────────────────────────────────────────────

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
# shellcheck disable=SC2034 # read by ci/deps/lib.sh
DEPS_ROOT="$ROOT"
# shellcheck source=ci/deps/lib.sh
source "$ROOT/ci/deps/lib.sh"

# Kubernetes versions the charts are rendered for: RunR's minimum (KNATIVE_MIN_K8S_MINOR) and the
# newest, the one the e2e runs
DEPS_KUBE_VERSIONS="${DEPS_KUBE_VERSIONS:-1.30.0 1.37.0}"
# the Kind node image of the e2e (kind-suite.yml, lib/test.sh): CI runs the newest Kubernetes only
DEPS_DEFAULT_K8S="${DEPS_DEFAULT_K8S:-1.37.0}"
SCHEDULE_URL="https://github.com/knative/community/blob/main/mechanics/RELEASE-SCHEDULE.md"

dep="${1:-}"
version="${2:-}"
shift 2 || true
report=""
values_file=""
render=1
run_url=""
for arg in "$@"; do
  case "$arg" in
    --report=*) report="${arg#--report=}" ;;
    --values=*) values_file="${arg#--values=}" ;;
    --no-render) render=0 ;;
    --run-url=*) run_url="${arg#--run-url=}" ;;
    --updates=*) updates_file="${arg#--updates=}" ;;
    *) echo "unknown argument: ${arg}" >&2; exit 1 ;;
  esac
done
bot_row="$(deps_bot_row "$dep" || true)"
# a package group (ci/deps/packages.sh): VERSION is its finding's fingerprint, --updates its updates
pkg_row=""
[ -z "$dep" ] || pkg_row="$(deps_pkg_row "$dep" || true)"
if [ -z "$dep" ] || { [ -z "$bot_row" ] && [ -z "$pkg_row" ]; }; then
  echo "usage: ci/deps-bump.sh DEP VERSION [--report=DIR] [--updates=FILE] (DEP: $(deps_names | paste -sd, -))" >&2
  exit 1
fi
if [ -n "$pkg_row" ]; then
  [[ "$version" =~ ^[0-9a-f]{8}$ ]] || { echo "${dep}: '${version}' is not a finding's fingerprint" >&2; exit 1; }
elif ! deps_version_valid "$version"; then
  echo "${dep}: '${version}' is not a version" >&2
  exit 1
fi
# a bump that gives up puts back what it edited: only a clean checkout tells its edits apart
if [ -n "$(git -C "$ROOT" status --porcelain --untracked-files=no)" ]; then
  echo "ci/deps-bump.sh needs a checkout without changes (git status): commit or stash them first" >&2
  exit 1
fi
[ -n "$report" ] || report="$(mktemp -d "${TMPDIR:-/tmp}/deps-bump-${dep}.XXXXXX")"
mkdir -p "$report"
: > "$report/edits.log"
rm -f -- "$report/result" "$report/summary.md" "$report/commit-msg.txt" "$report/suites.json" "$report/path" "$report/mirror" "$report/major"
# a chart's bump is always a release, with PHPUnit (a package group's: ci/deps/bump-packages.sh)
echo release > "$report/path"
echo 1 > "$report/unit"
work="$(mktemp -d "${TMPDIR:-/tmp}/deps-work.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT

scope="$(deps_field "$bot_row" 2)"
label="$(deps_field "$bot_row" 3)"
names="$(deps_field "$bot_row" 4)"
image="$(deps_field "$bot_row" 5)"
release="$(deps_field "$bot_row" 6)"
suites="$(deps_field "$bot_row" 7)"
reasons=()
notes=()
# what the changelog adds for an installed region (the CRDs a chart changed, the mirrored image)
more=()

# finish RESULT STATUS — the result file, the summary's end, and the exit status
finish() {
  echo "$1" > "$report/result"
  echo "${dep} ${version}: $1 (report: ${report})"
  exit "$2"
}

# attention — every reason found: the summary, the checkout put back as it was, status 2
attention() {
  {
    echo "**${dep} ${version} cannot be moved mechanically: it waits for its next update (\`next update required\`).**"
    echo ""
    printf -- '- %s\n' "${reasons[@]}"
    if [ "${#notes[@]}" -gt 0 ]; then
      echo ""
      echo "What the bot compared:"
      echo ""
      printf -- '- %s\n' "${notes[@]}"
    fi
  } > "$report/summary.md"
  deps_revert "$report/edits.log"
  finish attention 2
}

# suite_json SUITE COMMAND K8S KVM ENV — one entry of suites.json
suite_json() {
  jq -nc --arg suite "$1" --arg command "$2" --arg k8s "$3" --argjson kvm "$4" --arg env "$5" \
    '{suite: $suite, command: $command, k8s: $k8s, kvm: $kvm, env: $env}'
}

# write_suites TAG K8S EXPECT — suites.json: the ci.sh command of each suite of the dependency
# (unit: PHPUnit and the shell tests, run by the workflow itself, not listed)
write_suites() {
  local tag="$1" k8s="$2" expect="$3" suite after="TEST_AFTER_E2E=ci/deps/after-e2e.sh DEPS_EXPECT=${3}"
  {
    for suite in $suites; do
      case "$suite" in
        unit) ;;
        e2e) suite_json e2e "test" "$k8s" false "$after" ;;
        network) suite_json network "test-network" "$k8s" false "$after" ;;
        observability) suite_json observability "test-observability" "$k8s" false "$after" ;;
        upgrade) suite_json upgrade "test-helm-upgrade --from=${tag} --expect-release=${expect}" "$k8s" false "" ;;
        upgrade-observability)
          suite_json upgrade "test-helm-upgrade --from=${tag} --after-upgrade=cluster:patch-observability,{region} --expect-release=${expect}" "$k8s" false "" ;;
        upgrade-zot)
          suite_json upgrade "test-helm-upgrade --from=${tag} --after-upgrade=registry:upgrade-zot,{region} --expect-release=${expect}" "$k8s" false "" ;;
        sandbox-kata) suite_json sandbox-kata "test-sandbox-api" "$k8s" true "SANDBOX_KATA=1 RUNR_E2E_SANDBOX_CASES=kata" ;;
        upgrade-kata) suite_json upgrade-kata "test-helm-upgrade --from=${tag} --kata" "$k8s" true "" ;;
        e2e-knative) suite_json e2e "test" "$k8s" false "TEST_AFTER_E2E=ci/deps/after-e2e.sh DEPS_EXPECT_KNATIVE=${version}" ;;
        *) echo "deps-bump: unknown suite ${suite}" >&2; return 1 ;;
      esac
    done
  } | jq -s -c . > "$report/suites.json"
}

# suite_names — the suites of the dependency as the commit message lists them
suite_names() {
  local suite out=()
  for suite in $suites; do
    case "$suite" in
      unit) out+=("PHPUnit and runtime/test") ;;
      e2e|e2e-knative) out+=("ci.sh test (Kind e2e)") ;;
      network) out+=("ci.sh test-network") ;;
      observability) out+=("ci.sh test-observability") ;;
      upgrade) out+=("ci.sh test-helm-upgrade from the last release") ;;
      upgrade-observability) out+=("ci.sh test-helm-upgrade from the last release with cluster:patch-observability") ;;
      upgrade-zot) out+=("ci.sh test-helm-upgrade from the last release with registry:upgrade-zot") ;;
      sandbox-kata) out+=("ci.sh test-sandbox-api with Kata") ;;
      upgrade-kata) out+=("ci.sh test-helm-upgrade from the last release with Kata installed") ;;
    esac
  done
  local IFS=';'
  echo "${out[*]}" | sed 's/;/, /g'
}

# ── A package group: ci/deps/bump-packages.sh ──
if [ -n "$pkg_row" ]; then
  # shellcheck source=ci/deps/bump-packages.sh
  source "$ROOT/ci/deps/bump-packages.sh"
  bump_packages
fi

# chart_field DIR KEY — a top-level key of DIR/Chart.yaml, without quotes
chart_field() {
  sed -n "s/^${2}:[[:space:]]*//p" "$1/Chart.yaml" | head -n 1 | sed -E "s/^[\"']//; s/[\"'][[:space:]]*$//; s/[[:space:]]+$//"
}

# pull_chart VERSION DIR — the chart at VERSION, unpacked in DIR/<chart>
pull_chart() {
  local v="$1" dir="$2"
  mkdir -p "$dir"
  if [ "$type" = oci ]; then
    helm pull "oci://${repo}" --version "$v" --untar --untardir "$dir" >/dev/null 2>"$work/pull.err"
  else
    helm repo add "deps-${dep}" "$repo" --force-update >/dev/null 2>&1 || true
    helm repo update "deps-${dep}" >/dev/null 2>&1 || true
    helm pull "deps-${dep}/${chart}" --version "$v" --untar --untardir "$dir" >/dev/null 2>"$work/pull.err"
  fi
}

# render DIR OUT KUBE — helm template of the chart in DIR with RunR's values (none for kata-deploy)
render() {
  local args=("${rel_name}" "$1" -n "${rel_ns}" --kube-version "$3")
  if [ -s "$work/values.yaml" ]; then args+=(-f "$work/values.yaml"); fi
  local line
  while IFS= read -r line; do
    [ -n "$line" ] && args+=(--set-json "$line")
  done < "$work/set-json"
  helm template "${args[@]}" > "$2" 2>"$2.err"
}

# ── Knative: the unreleased row of the minor, through ci/check-knative-releases.sh ──
bump_knative() {
  local compat="api/app/Services/Helpers/KnativeVersionHelper.php" minor min tag enabled m k
  if ! [[ "$version" =~ ^1\.([0-9]+)$ ]]; then
    echo "knative: '${version}' is not a Knative minor (1.25)" >&2
    exit 1
  fi
  minor="${BASH_REMATCH[1]}"
  if grep -qE "^[[:space:]]+${minor}[[:space:]]*=>[[:space:]]*[0-9]+," "$compat"; then
    echo "next offers Knative ${version} already (\`KNATIVE_K8S_COMPAT\` in \`${compat}\`)." > "$report/summary.md"
    finish current 3
  fi
  min="$(sed -nE "s|^[[:space:]]*//[[:space:]]*${minor}[[:space:]]*=>[[:space:]]*([0-9]+),.*unreleased.*|\1|p" "$compat" | head -n 1)"
  if [ -z "$min" ]; then
    reasons+=("\`KNATIVE_K8S_COMPAT\` has no unreleased row for Knative ${version}: its minimum Kubernetes minor is a person's call ([release schedule](${SCHEDULE_URL})); add \`// ${minor} => <minor>, // unreleased\` and the bot turns it on.")
    attention
  fi
  # the script turns on every unreleased row whose minor the chart repository has
  echo "edit ${compat}" >> "$report/edits.log"
  RELEASES_REPORT_DIR="" bash ci/check-knative-releases.sh > "$work/knative.log" 2>&1 || {
    reasons+=("\`ci/check-knative-releases.sh\` failed: $(tail -n 3 "$work/knative.log" | tr '\n' ' ')")
    attention
  }
  if ! grep -qE "^[[:space:]]+${minor}[[:space:]]*=>[[:space:]]*${min}," "$compat"; then
    reasons+=("the Knative Operator chart repository has no ${version} chart yet: \`ci/check-knative-releases.sh\` left the row commented out")
    attention
  fi
  # every row on now, newest first: the docs table gets the ones it lacks
  enabled="$(sed -nE 's/^[[:space:]]+([0-9]+)[[:space:]]*=>[[:space:]]*([0-9]+),.*/\1 \2/p' "$compat")"
  while read -r m k; do
    [ -n "$m" ] || continue
    grep -qE "^\| 1\.${m} \|" docs/regions.md && continue
    awk -v row="| 1.${m} | 1.${k} |" '
      !done && prev ~ /^\| Knative \| Kubernetes, at least \|/ && $0 ~ /^\|---/ { print; print row; done = 1; prev = $0; next }
      { print; prev = $0 }
    ' docs/regions.md > "$work/regions.md"
    cat "$work/regions.md" > docs/regions.md
    echo "edit docs/regions.md: | 1.${m} | 1.${k} |" >> "$report/edits.log"
  done <<< "$(printf '%s\n' "$enabled" | sort -n)"

  # the e2e runs the newest Kubernetes only (DEPS_DEFAULT_K8S, the Kind node of kind-suite.yml):
  # the minor must support it
  tag="$DEPS_DEFAULT_K8S"
  if ! [[ "$tag" =~ ^1\.([0-9]+)\. ]] || [ "${BASH_REMATCH[1]}" -lt "$min" ]; then
    reasons+=("Knative ${version} needs Kubernetes 1.${min}, newer than the Kubernetes ${tag} of the e2e's Kind node: the e2e cannot run it. Kind moves to a release with a node image of Kubernetes 1.${min} or newer first (\`KIND_VERSION\` of kind-suite.yml, \`kindest/node:v1.${min}.x\` in the reqs mirror of BRF-Tech/runr-runtimes, \`DEPS_DEFAULT_K8S\` here); then run this again.")
    attention
  fi

  local line
  line="$(deps_changelog_line knative "" "$version" "" "")"
  deps_changelog_add CHANGELOG.md "- **Knative ${version}** " "$line"
  write_suites "" "$tag" ""
  {
    echo "fix(regions): Knative ${version}"
    echo ""
    echo "KNATIVE_K8S_COMPAT turns on its unreleased row (${minor} => ${min}: Kubernetes 1.${min} or"
    echo "newer) and FALLBACK_CHART_VERSIONS pins the minor's newest Operator chart, as"
    echo "ci/check-knative-releases.sh does; docs/regions.md lists it. A cluster below Kubernetes 1.${min}"
    echo "sees no change."
    echo ""
    echo "The dependency test bot ran these suites on this commit before it landed: $(suite_names)"
    echo "(the e2e on a Kind node of Kubernetes ${tag})${run_url:+, ${run_url}}."
  } > "$report/commit-msg.txt"
  {
    echo "Knative ${version}: the unreleased row \`${minor} => ${min}\` of \`KNATIVE_K8S_COMPAT\` is on, its Operator chart pinned in \`FALLBACK_CHART_VERSIONS\`, and docs/regions.md lists it. The e2e runs on Kubernetes ${tag}."
    echo ""
    echo "Other mentions of Knative minors in docs are prose about a cluster's Kubernetes version and stay as they are; check them in the diff."
  } > "$report/summary.md"
  finish bumped 0
}

if [ "$dep" = knative ]; then
  bump_knative
fi

# ── A Helm chart ──
helm_row="$(deps_helm_row "$dep")"
[ -n "$helm_row" ] || { echo "${dep}: no DEPS row in ci/check-helm-releases.sh" >&2; exit 1; }
repo="$(deps_field "$helm_row" 2)"
chart="$(deps_field "$helm_row" 3)"
type="$(deps_field "$helm_row" 4)"
pin_file="$(deps_field "$helm_row" 5)"
pin_constant="$(deps_field "$helm_row" 6)"
pin="$(deps_read_pin "$pin_file" "$pin_constant")"
[ -n "$pin" ] || { echo "${dep}: no version in ${pin_constant} of ${pin_file}" >&2; exit 1; }
if ! deps_is_newer "$version" "$pin"; then
  echo "next pins ${dep} ${pin} already (\`${pin_constant}\` in \`${pin_file}\`): ${version} is not newer." > "$report/summary.md"
  finish current 3
fi
rel_ns="${release%%/*}"
rel_name="${release#*/}"
if [ "$release" = "-" ]; then rel_ns="kube-system"; rel_name="$chart"; fi

app_old=""
app_new=""
if [ "$render" = 1 ]; then
  if ! pull_chart "$pin" "$work/old"; then
    echo "${dep}: the pinned chart ${pin} cannot be downloaded: $(cat "$work/pull.err")" >&2
    exit 1
  fi
  if ! pull_chart "$version" "$work/new"; then
    echo "${dep}: chart ${version} cannot be downloaded: $(cat "$work/pull.err")" >&2
    exit 1
  fi
  old_dir="$work/old/${chart##*/}"
  new_dir="$work/new/${chart##*/}"
  app_old="$(chart_field "$old_dir" appVersion)"
  app_new="$(chart_field "$new_dir" appVersion)"
  kube_old="$(chart_field "$old_dir" kubeVersion)"
  kube_new="$(chart_field "$new_dir" kubeVersion)"
  notes+=("chart ${pin} → ${version}, app version ${app_old:-none} → ${app_new:-none}, kubeVersion ${kube_old:-none} → ${kube_new:-none}")

  # the chart's kubeVersion must take RunR's Kubernetes: helm template refuses a --kube-version
  # outside it, so the renders below hold it (a refusal is a reason there)
  if [ "$kube_old" != "$kube_new" ]; then
    notes+=("the chart's kubeVersion changed (\`${kube_old:-none}\` → \`${kube_new:-none}\`): it must render on Kubernetes ${DEPS_KUBE_VERSIONS// / and } (below)")
  fi

  # RunR's values: the file the install writes, and its --set-json values
  : > "$work/set-json"
  : > "$work/values.yaml"
  case "$dep" in
    traefik|kube-prometheus-stack|loki-stack|zot)
      if [ -n "$values_file" ]; then
        cp "$values_file" "$work/values.yaml"
      elif ! php ci/deps/helm-values.php "$dep" > "$work/values.yaml" 2>"$work/values.err" \
        || ! php ci/deps/helm-values.php "$dep" --set-json > "$work/set-json" 2>>"$work/values.err"; then
        echo "${dep}: RunR's values could not be rendered (ci/deps/helm-values.php): $(cat "$work/values.err")" >&2
        exit 1
      fi ;;
  esac

  rendered=0
  for kube in $DEPS_KUBE_VERSIONS; do
    if ! render "$old_dir" "$work/old-${kube}.yaml" "$kube"; then
      echo "${dep}: the pinned chart ${pin} does not render with RunR's values on Kubernetes ${kube}: $(tail -n 5 "$work/old-${kube}.yaml.err")" >&2
      exit 1
    fi
    if ! render "$new_dir" "$work/new-${kube}.yaml" "$kube"; then
      reasons+=("chart ${version} refuses RunR's values on Kubernetes ${kube}: \`$(tail -n 3 "$work/new-${kube}.yaml.err" | tr '\n' ' ' | cut -c1-400)\`")
      continue
    fi
    rendered=1
    php ci/deps/render-diff.php objects "$work/old-${kube}.yaml" "$work/new-${kube}.yaml" "$pin" "$version" "$app_old" "$app_new" > "$work/diff-${kube}.json"
    added="$(jq -r '.added | join(", ")' "$work/diff-${kube}.json")"
    removed="$(jq -r '.removed | join(", ")' "$work/diff-${kube}.json")"
    crds="$(jq -r '.crds | join(", ")' "$work/diff-${kube}.json")"
    # new or gone objects and templated CRDs (Helm upgrades those): the suites decide; kata-deploy,
    # whose DaemonSet RunR renders itself, cannot take them
    [ -z "$added" ] || notes+=("on Kubernetes ${kube} chart ${version} renders objects ${pin} does not: ${added}")
    [ -z "$removed" ] || notes+=("on Kubernetes ${kube} chart ${version} no longer renders: ${removed}")
    [ -z "$crds" ] || notes+=("on Kubernetes ${kube} the chart's templated CRDs changed: ${crds}")
    if [ "$dep" = kata-deploy ] && [ -n "${added}${removed}" ]; then
      reasons+=("RunR renders kata-deploy's DaemonSet itself, after the chart's daemonset mode (KataManifestTrait): on Kubernetes ${kube} the chart's objects changed (${added:+added ${added}}${added:+${removed:+; }}${removed:+gone ${removed}}), which RunR's code must carry over")
    fi
    changed="$(jq -r '.changed[] | "\(.id) (\(.paths | join(", ")))"' "$work/diff-${kube}.json" | paste -sd ';' - | sed 's/;/; /g')"
    if [ "$dep" = kata-deploy ] && [ -n "$changed" ]; then
      reasons+=("RunR renders kata-deploy's DaemonSet itself, after the chart's daemonset mode (KataManifestTrait): the chart's objects changed on Kubernetes ${kube} beyond its version and image (${changed}), which RunR's code must carry over")
    fi
    notes+=("Kubernetes ${kube}: $(jq -r '.old' "$work/diff-${kube}.json") objects with ${pin}, $(jq -r '.new' "$work/diff-${kube}.json") with ${version}; apart from version labels and images: ${changed:-nothing changes}")
  done
  if [ "$rendered" = 1 ]; then
    php ci/deps/render-diff.php crds "$old_dir" "$new_dir" > "$work/crds.json"
    crd_change="$(jq -r '[.added[] | "added \(.)"] + [.removed[] | "removed \(.)"] + [.changed[] | "changed \(.)"] | join(", ")' "$work/crds.json")"
    if [ -n "$crd_change" ]; then
      # Helm installs a chart's crds/ once and never upgrades them: the suites run on an installed
      # region with the old ones (the upgrade suite), and the changelog says how to take the new ones
      crd_names="$(jq -r '[.added[], .removed[], .changed[]] | unique | join(", ")' "$work/crds.json")"
      notes+=("the chart's CRDs (crds/) changed: ${crd_change}")
      if [ "$type" = oci ]; then crd_cmd="helm show crds oci://${repo} --version ${version}"; else crd_cmd="helm show crds ${chart} --repo ${repo} --version ${version}"; fi
      more+=("Its CRDs changed (${crd_names}): Helm never upgrades a chart's CRDs, so an installed region keeps the old ones, with which the upgrade suite passed; to take the new ones, apply them on the region's cluster before that step: \`${crd_cmd} | kubectl apply --server-side --force-conflicts -f -\`.")
    else
      notes+=("CRDs (crds/): the same, labels and annotations aside")
    fi
    if [ -s "$work/values.yaml" ]; then
      php ci/deps/render-diff.php keys "$work/values.yaml" "$old_dir/values.yaml" "$new_dir/values.yaml" > "$work/keys.json"
      dropped="$(jq -r '.dropped | join(", ")' "$work/keys.json")"
      [ -z "$dropped" ] || reasons+=("chart ${version} no longer has values RunR sets: ${dropped}")
      # a value whose change renders nothing new is one the chart does not read (a rename without a
      # schema to refuse the old key): one the pinned chart reads and the new one does not is a value
      # the new chart dropped; one neither reads is noted (it waits for a condition, such as
      # replicas under autoscaling)
      kube="${DEPS_KUBE_VERSIONS##* }"
      php ci/deps/dead-values.php "$old_dir" "$work/values.yaml" "$rel_name" "$rel_ns" "$kube" "$work/set-json" > "$work/dead-old.json"
      php ci/deps/dead-values.php "$new_dir" "$work/values.yaml" "$rel_name" "$rel_ns" "$kube" "$work/set-json" > "$work/dead-new.json"
      ignored="$(jq -r --slurpfile old "$work/dead-old.json" '.dead - $old[0].dead | join(", ")' "$work/dead-new.json")"
      [ -z "$ignored" ] || reasons+=("chart ${version} ignores values RunR sets that ${pin} reads: ${ignored}")
      unread="$(jq -r '.dead | join(", ")' "$work/dead-old.json")"
      [ -z "$unread" ] || notes+=("values neither chart reads on Kubernetes ${kube} (a condition they wait for, or a key to look at): ${unread}")
    fi
  fi
fi

# the console and the landing page are never edited: a pin named there goes to a person
outside="$(deps_outside_mentions "$pin" "$names")"
if [ -n "$outside" ]; then
  reasons+=("the console or the landing page names ${pin}, which the bot does not edit (their commits carry other authors): ${outside//$'\n'/; }")
fi
[ "${#reasons[@]}" -eq 0 ] || attention

# ── The bump ──
deps_replace_version "$pin" "$version" "$names" "$report/edits.log" > /dev/null
case "$image" in
  direct:*|reqs:*)
    if [ -n "$app_new" ] && [ "$app_old" != "$app_new" ]; then
      deps_replace_version "${app_old#v}" "${app_new#v}" "$names" "$report/edits.log" > /dev/null
    fi ;;
esac
# an image RunR pins ahead of its chart (a patch release the chart did not name yet) moves from its
# own version, and stays when the new chart names an older one
image_moves=0
if [ -n "$app_new" ] && [ "$app_old" != "$app_new" ]; then image_moves=1; fi
case "$image" in
  reqs:*)
    mirror_repo="${image#reqs:}"
    app_pin="$(sed -n "s|.*['\"]${mirror_repo%%=*}:\([^'\"@]*\).*|\1|p" "$pin_file" | head -n 1)"
    if [ -n "$app_new" ] && [ -n "$app_pin" ] && [ "$app_pin" != "$app_new" ]; then
      if [ "$(printf '%s\n' "${app_pin#v}" "${app_new#v}" | sort -V | tail -n 1)" = "${app_new#v}" ]; then
        deps_replace_version "${app_pin#v}" "${app_new#v}" "$names" "$report/edits.log" > /dev/null
        image_moves=1
      else
        image_moves=0
        notes+=("RunR's image stays ${mirror_repo%%=*}:${app_pin}, newer than the chart's ${app_new}")
      fi
    fi ;;
esac
# the image from the reqs mirror: the copy the mirror needs before the suites (deps-test.yml makes
# it; a dry run loads the upstream image under the mirror's name instead)
case "$image" in
  reqs:*)
    if [ "$image_moves" = 1 ]; then
      echo "${mirror_repo%%=*}:${app_new} ${mirror_repo#*=}:${app_new}" > "$report/mirror"
      notes+=("the image moves to ${mirror_repo%%=*}:${app_new}, a copy of ${mirror_repo#*=}:${app_new} that the reqs mirror gets before the suites run")
      more+=("Its image is \`${mirror_repo%%=*}:${app_new}\`, which the dependency test bot copied into the reqs mirror from \`${mirror_repo#*=}:${app_new}\`.")
    fi ;;
esac
major=0
if [ "$(deps_major "$version")" != "$(deps_major "$pin")" ]; then
  major=1
  echo 1 > "$report/major"
  notes+=("a new major version (${pin} → ${version}): the suites decide; its release notes say what else changes")
fi
now="$(deps_read_pin "$pin_file" "$pin_constant")"
if [ "$now" != "$version" ]; then
  echo "${dep}: ${pin_constant} of ${pin_file} reads '${now}' after the bump, not ${version}" >&2
  deps_revert "$report/edits.log"
  exit 1
fi

more_text="${more[*]:-}"
key_label="$(deps_changelog_line "$dep" "$pin" "$version" "$app_old" "$app_new" | sed -E 's/^(- \*\*[^0-9]*)[0-9].*/\1/')"
deps_changelog_add CHANGELOG.md "$key_label" "$(deps_changelog_line "$dep" "$pin" "$version" "$app_old" "$app_new" "$major" "$more_text")"
echo "edit CHANGELOG.md: [Unreleased] → Changed" >> "$report/edits.log"

tag="$(deps_last_release_tag HEAD || true)"
if [ -z "$tag" ]; then
  echo "${dep}: no release tag v<x.y.z> in this checkout's history: the upgrade suites need the last release (fetch the tags)" >&2
  deps_revert "$report/edits.log"
  exit 1
fi
expect=""
[ "$release" = "-" ] || expect="${release}=${chart##*/}-${version}"
write_suites "$tag" "$DEPS_DEFAULT_K8S" "$expect"

edited="$(grep -c '^edit ' "$report/edits.log" || true)"
kept="$(grep '^kept ' "$report/edits.log" | sed 's/^kept /  - /' || true)"
touched="$(git -C "$ROOT" diff --name-only | paste -sd ',' - | sed 's/,/, /g')"
subject="fix(${scope}): ${label} ${version}"
if [ "$dep" = zot ] && [ -n "$app_new" ]; then subject="${subject} (zot ${app_new})"; fi
[ "$major" != 1 ] || subject="${subject} (a new major version)"
{
  echo "$subject"
  echo ""
  if [ -n "$app_new" ]; then
    if [ "$app_old" = "$app_new" ]; then
      echo "${label^} ${pin} → ${version}; the app version stays ${app_new}."
    else
      echo "${label^} ${pin} → ${version}, app version ${app_old} → ${app_new}."
    fi
  else
    echo "${label^} ${pin} → ${version}."
  fi
  if [ "${#notes[@]}" -gt 0 ]; then
    echo ""
    echo "Rendered with RunR's values$([ "$release" = "-" ] && echo " (the chart's defaults)" || echo " (release ${rel_name} in ${rel_ns})"):"
    printf -- '- %s\n' "${notes[@]}" | fold -s -w 100 | sed -E '/^- /!s/^/  /'
  fi
  echo ""
  echo "The pin moves in ${pin_file} (${pin_constant}), with the tests and docs that name it as the"
  echo "current one (${edited} lines in ${touched})."
  if [ -n "$kept" ]; then
    echo "Lines that record the past keep ${pin}:"
    echo "$kept"
  fi
  echo ""
  echo "The dependency test bot ran these suites on this commit before it landed on next:"
  echo "$(suite_names)${run_url:+ (${run_url})}."
} > "$report/commit-msg.txt"
{
  echo "**${dep} ${pin} → ${version}**${app_new:+ (app version ${app_old:-none} → ${app_new})}: a mechanical bump$([ "$major" = 1 ] && echo ", a new major version")."
  echo ""
  if [ "${#notes[@]}" -gt 0 ]; then
    echo "Rendered with RunR's values:"
    echo ""
    printf -- '- %s\n' "${notes[@]}"
    echo ""
  fi
  echo "Edited (${edited} lines): ${touched}."
  if [ -n "$kept" ]; then
    echo ""
    echo "Kept as history:"
    echo ""
    echo "$kept"
  fi
} > "$report/summary.md"
finish bumped 0
