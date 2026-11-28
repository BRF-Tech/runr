# The weekly summary of the dependency bots: jq functions of ci/deps-digest.sh (docs/development.md
# → Dependency test bot → The weekly summary). Included with jq -L ci/deps 'include "digest"; …'.
#
# The format is shared with filex's dependency bot (the bot's name: runr-deps):
#   - one issue per ISO week (UTC) with movement, titled "deps: week 2026-W46", its body's last
#     line <!-- runr-deps:digest:2026-W46 -->;
#   - a table "Dependency | Version | State | Item | Note", one row per dependency, its first cell
#     `<id>` <!-- runr-deps:row:<id> -->: <id> is the package group, the chart or knative (one row
#     per group: a newer finding replaces it), <group>/<package> for a release outside the
#     constraint that a hold keeps;
#   - a bot's marker (summary, major versions, a run's issue) counts only as the body's last line:
#     one quoted in a person's text is none, and none of them is the deps-bot data marker;
#   - State: new | testing | green | green → shipped in vX.Y.Z | next update required | needs
#     attention | held (<reason>) | closed (red: the earlier word for next update required); Item:
#     the issue a person acts in (#N), else the last run or release; Note: security: <advisory
#     ids> for a finding with an advisory, else why;
#   - after the table, when it has any, a section "### Next update required": one line per update
#     the bot could not move mechanically or whose suites failed (its issue of its own is labelled
#     "next update required"; the bot tries it again on every weekly run) and one line per major a
#     hold keeps, with its reason;
#   - closing: "Continued in #N." (open rows carried over), "Closed at the end of the week: nothing
#     was left open."; a folded issue: "Folded into the weekly summary #N: the bot opens a separate
#     issue only when a person has to do something.";
#   - a release outside a constraint (a major, an exact pin, a new Go major path) is a package
#     group's finding of its own, id <group>--<package> (npm-vue--vite; its updates "outside":
#     true), a row like any other that the test bot attempts; the "deps: <group> major versions need
#     a decision" issues of the earlier bot are closed with a pointer to the summary, and so is a
#     single "deps: <group> <name> <line> released (outside …)" issue unless it is labelled "next
#     update required" (a person marked it: the bot leaves it).
# The bot edits bodies, it writes no comment on a summary. RunR keeps each row's data (its updates,
# fingerprint, found date, …) in one hidden <!-- deps-bot {…} --> per row above the summary's
# marker: {id, kind, group, version, state, …}
#   kind     group (a package group's minor and patch updates, or one release outside a constraint
#            under <group>--<package>: version its fingerprint, updates, urgent, advisories), chart
#            (version), knative (version: its newest minor), held (name, line, from, to, note: the
#            hold's reason), base (a base image series RunR names from the reqs mirror,
#            ci/check-base-images.sh: base-<name>-<series> "end of life <date>", base-<name> the
#            newer series upstream; report only, the plan tests no such row, closed once the check
#            no longer reports it)
#   state    new | testing | green | landed (green, on next: ships with the next release) |
#            shipped (release, url) | next update required (red: the earlier word) | needs
#            attention | held | closed
#   issue    the issue the row lives in: item_kind "issue" (an update the bot could not move or
#            that failed, labelled "next update required": the bot tests it there every week) or
#            "incident" (a run that needs a person: the row waits)

def final_states: ["shipped", "closed"];
def is_final: (.state // "new") as $s | final_states | index($s) != null;
# a row someone (the bot or a person) still acts on
def is_open: (is_final | not) and .state != "held";
def lkey: "\(.id)|\(.version)";
# the package group a row's group belongs to: npm-vue of npm-vue--vite (a release outside a
# constraint is a finding of its own; the check reads, and lists as checked, its group)
def base_group: tostring | split("--")[0];
# an update the bot tries again every week; a run-level problem a person acts on
def next_label: "next update required";
def attention_label: "needs attention";
# a row that waits for a newer release (or a fix): the earlier bot's red and needs attention rows
# of an issue of their own too
def is_next_required: .state == "next update required" or ((.state | IN("red", "needs attention")) and .item_kind == "issue");
# the state of a row whose issue of its own carries LABELS
def issue_state($labels): if ($labels | any(.[]; IN(next_label, attention_label))) then "next update required" else "new" end;
def ikey: "\(.name) \(.line)";

def markers: [(. // "") | scan("<!-- deps-bot (\\{[^\n]*\\}) -->") | .[0] | fromjson? // empty];
def marker_text: "<!-- deps-bot " + (tojson | gsub("-->"; "--\\u003e")) + " -->";
# a body's last line: where a bot's own marker is (one quoted in the text is no marker)
def last_line: (. // "") | sub("\\s+$"; "") | split("\n") | last // "";
def digest_week: last_line | (capture("^<!-- runr-deps:digest:(?<w>[0-9]{4}-W[0-9]{2}) -->$")? | .w) // null;
def majors_group: last_line | (capture("^<!-- runr-deps:majors:(?<g>[a-z0-9-]+) -->$")? | .g) // null;
def is_incident: last_line == "<!-- runr-deps:incident -->";
def previous_of: [(. // "") | scan("Continued from #([0-9]+)\\.") | .[0] | tonumber] | .[0];
def dates_of: [(. // "") | capture("\\((?<monday>[0-9]{4}-[0-9]{2}-[0-9]{2}) to (?<sunday>[0-9]{4}-[0-9]{2}-[0-9]{2})")] | (.[0] // {});

def norm_issue: if . == null then null else (tostring | tonumber? // .) end;
def normline: .issue |= norm_issue | .state = (.state // "new") | .id = (.id // .group);

# versions: 1.10.2 > 1.9, v-prefix ignored; the numeric parts compare as numbers
def vparts: tostring | sub("^v"; "") | [splits("[.+-]")] | map(tonumber? // .);
def vnewer($a; $b): ($a | vparts) > ($b | vparts);
def plural($n; $word): "\($n) \($word)\(if $n == 1 then "" else "s" end)";
def knative_newest: [scan("1\\.[0-9]+")] | sort_by(vparts) | last;

# ── issues ───────────────────────────────────────────────────────────────────
# one issue of gh issue list --json number,title,state,labels,body,createdAt: what it is to the bots
def parse_issue:
  . as $i
  | ($i.title // "") as $t
  | ($i.body // "") as $b
  | ($b | markers) as $ms
  | {number: $i.number, state: ($i.state // "OPEN"), labels: [$i.labels[]?.name], title: $t,
     created: (($i.createdAt // "")[0:10]), body: $b}
  + (if ($b | digest_week) != null or ($t | test("^deps: week [0-9]{4}-W[0-9]{2}$")) then
       {kind: "digest", lines: [$ms[] | select(.group != null and .kind != null) | normline],
        meta: ({week: (($b | digest_week) // ($t | ltrimstr("deps: week "))), previous: ($b | previous_of)} + ($b | dates_of))}
     elif ($b | majors_group) != null or ($t | test("^deps: [a-z0-9-]+ major versions need a decision$")) then
       {kind: "majors", group: (($b | majors_group) // ($t | capture("^deps: (?<g>[a-z0-9-]+) ").g)),
        items: [$ms[] | select(.kind == "outside") | .items[]?]}
     elif ($b | is_incident) then {kind: "incident"}
     elif ($t | test("^deps: [a-z0-9-]+ \\[[0-9a-f]{8}\\]: ")) then
       ($t | capture("^deps: (?<group>[a-z0-9-]+) \\[(?<version>[0-9a-f]{8})\\]: ")) + {kind: "group", marker: ($ms[0] // null)}
     elif ($t | test("^deps: [a-z0-9-]+ .+ [^ ]+ released \\(outside .*\\)$")) then
       ($t | capture("^deps: (?<group>[a-z0-9-]+) (?<name>.+) (?<line>[^ ]+) released \\(outside (?<constraint>.*)\\)$"))
       | {kind: "outside-legacy", group, items: [{name, line, constraint}]}
     elif ($t | test("^deps: [a-z0-9-]+ v?[0-9][0-9A-Za-z.-]* released$")) then
       ($t | capture("^deps: (?<group>[a-z0-9-]+) (?<version>v?[0-9][0-9A-Za-z.-]*) released$")) + {kind: "chart"}
     elif ($t | test("^Knative 1\\.[0-9]+(, 1\\.[0-9]+)* released: update KNATIVE_K8S_COMPAT$")) then
       {kind: "knative", group: "knative", version: ($t | knative_newest)}
     elif ($t | test("^Knative 1\\.[0-9]+ is not in KNATIVE_K8S_COMPAT$")) then
       {kind: "knative-missing", group: "knative", version: ($t | capture("^Knative (?<v>1\\.[0-9]+)").v)}
     else {kind: "other"} end)
  | if (.kind | IN("group", "chart", "knative", "knative-missing")) then
      .id = .group
      | .key = lkey
      | .separate = (($ms[0].separate // false) == true)
      # a finding filed as an issue of its own before the weekly summary: folded into it
      | .loose = (.state == "OPEN" and (.separate | not) and (.kind | IN("group", "chart", "knative"))
                  and ([.labels[] | select(IN(attention_label, next_label, "deps: passed"))] | length == 0))
    else . end;

# ── findings (RELEASES_REPORT_DIR: {title, body} of each *.md) ───────────────
def parse_finding:
  .title as $t | (.body | markers) as $ms | ($ms[0] // {}) as $m | .body as $b
  # a release outside a constraint as an earlier check filed it: none (the check files it as a
  # package group's finding of its own, <group>--<package>)
  | if ($m.kind // "") == "outside" then empty
    elif ($t | test("^deps: [a-z0-9-]+ \\[[0-9a-f]{8}\\]: ")) then
      ($t | capture("^deps: (?<group>[a-z0-9-]+) \\[(?<version>[0-9a-f]{8})\\]: "))
      + {type: "finding", kind: "group", title: $t, body: $b, updates: ($m.updates // []), urgent: ($m.urgent // false), advisories: ($m.advisories // [])}
    elif ($t | test("^deps: [a-z0-9-]+ .+ [^ ]+ released \\(outside .*\\)$")) then empty
    # a base image series of ci/check-base-images.sh (report only): its end of life, one row per
    # series (base-alpine-3.21), or a newer series upstream, one row per image (base-alpine)
    elif ($t | test("^deps: base [a-z]+ [0-9]+(\\.[0-9]+)? end of life [0-9]{4}-[0-9]{2}-[0-9]{2}$")) then
      ($t | capture("^deps: base (?<n>[a-z]+) (?<s>[0-9.]+) end of life (?<d>[0-9-]+)$"))
      | {type: "finding", kind: "base", group: "base-\(.n)-\(.s)", version: "end of life \(.d)", title: $t, body: $b}
    elif ($t | test("^deps: base [a-z]+ [0-9]+(\\.[0-9]+)? available$")) then
      ($t | capture("^deps: base (?<n>[a-z]+) (?<s>[0-9.]+) available$"))
      | {type: "finding", kind: "base", group: "base-\(.n)", version: .s, title: $t, body: $b}
    elif ($t | test("^deps: [a-z0-9-]+ v?[0-9][0-9A-Za-z.-]* released$")) then
      ($t | capture("^deps: (?<group>[a-z0-9-]+) (?<version>v?[0-9][0-9A-Za-z.-]*) released$")) + {type: "finding", kind: "chart", title: $t, body: $b}
    elif ($t | test("^Knative 1\\.[0-9]+(, 1\\.[0-9]+)* released: update KNATIVE_K8S_COMPAT$")) then
      {type: "finding", kind: "knative", group: "knative", version: ($t | knative_newest), title: $t, body: $b}
    elif ($t | test("^Knative 1\\.[0-9]+ is not in KNATIVE_K8S_COMPAT$")) then
      {type: "finding", kind: "knative-missing", group: "knative", version: ($t | capture("^Knative (?<v>1\\.[0-9]+)").v), title: $t, body: $b}
    else empty end
  | if .type == "finding" then .id = .group else . end;

# a finding as a new row
def line_new($date):
  {id, kind, group, version, title, state: "new", found: $date}
  + (if .kind == "group" then {updates, urgent, advisories} else {} end)
  + (if .kind == "base" then {note: "report only: a person moves the references (the test bot moves no base image)"} else {} end);

# the marker of a finding's issue of its own (a bump that needs a person): the plan reads its
# group and updates as a package group's issue's
def sep_marker($date):
  {group, kind, version, separate: true, found: (.found // $date)}
  + (if .kind == "group" then {updates: (.updates // []), urgent: (.urgent // false), advisories: (.advisories // [])} else {} end);

# BODY with its deps-bot markers replaced by MARKER
def with_marker($m):
  ([splits("\n")] | map(select(test("^<!-- deps-bot ") | not)) | join("\n") | sub("\\s+$"; ""))
  + "\n\n" + ($m | marker_text) + "\n";
# BODY with TEXT added (an issue's closing text: the bot writes no comment), above a bot's marker
# that ends it (which stays the last line)
def appended($text):
  sub("\\s+$"; "") as $b
  | ($b | split("\n")) as $l
  | if ($l | last // "" | startswith("<!-- runr-deps:")) then ($l[:-1] | join("\n") | sub("\\s+$"; "")) + "\n\n" + $text + "\n\n" + ($l | last) + "\n"
    else $b + "\n\n" + $text + "\n" end;

def cell: tostring | gsub("\\|"; "\\|") | gsub("[\r\n]+"; " ");

# ── the earlier bot's issues of major versions, retired ─────────────────────
# the text an open "major versions need a decision" issue (or a single "released (outside …)" one)
# gets when it closes: the test bot attempts every release outside a constraint now. Without a
# summary to point at (none open, none opened by this run), the number is left out (retired_text)
def retire_text: "The dependency test bot now attempts every release outside a constraint on its weekly run: each one is a row of the weekly summary #{{digest}}; one it cannot move or that fails its suites gets `next update required` there.";
def retire_unpointed: gsub("the weekly summary #\\{\\{digest\\}\\}"; "the weekly summary");

# ── the summary's body ───────────────────────────────────────────────────────
def rank:
  {"red": 0, "needs attention": 0, "next update required": 0, "new": 1, "testing": 1, "green": 1, "landed": 2, "held": 3, "shipped": 4, "closed": 5}[.state // "new"] // 1;

def version_cell($max):
  if .kind == "group" then
    if (.updates // []) | length > 0 then
      (.updates) as $u
      | (if ($u | length) > 1 then "\($u | length) updates: " else "" end)
        + ([$u[:$max][] | "`\(.name)` \(.from) → \(.to)"] | join(", "))
        + (if ($u | length) > $max then " and \(($u | length) - $max) more" else "" end)
    else (.title // "" | sub("^deps: [a-z0-9-]+ \\[[0-9a-f]{8}\\]: "; "")) end
  elif .kind == "held" then "\(if (.from // "") != "" then .from else "?" end) → \(.to // .line)"
  else (.version | tostring) end;
def state_cell:
  if .state == "shipped" then "green → shipped in \(.release // "?")"
  elif .state == "landed" then "green"
  elif .state == "held" then "held (\(.note // "no reason written"))"
  else .state end;
def note_cell:
  [(if .urgent == true then "security: " + ([.advisories[]?.id] | unique | join(", ") | if . == "" then "an advisory" else . end) else empty end),
   (if .state == "landed" then "landed on next: ships with the next release" else empty end),
   (if .state != "held" and (.note // "") != "" then .note else empty end)] | join("; ");
def item_cell:
  if .issue != null then "#\(.issue)"
  elif (.url // "") != "" then "[\(if .state == "shipped" then (.release // "release") else "run" end)](\(.url))"
  else "" end;

# the section "Next update required" (sorted rows; none when nothing is in it): a line per update the
# bot could not move or whose suites failed, a line per major a hold keeps
def oneline: tostring | gsub("[\r\n]+"; " ") | sub("\\s+$"; "");
def next_section($ls; $max):
  [$ls[] | select(is_next_required)] as $n
  | [$ls[] | select(.state == "held")] as $h
  | if ($n | length) + ($h | length) == 0 then ""
    else "### Next update required\n\n"
      + ([$n[] | "- `\(.id)` \(version_cell($max) | oneline)"
                 + (if (.note // "") != "" then ": \(.note | oneline)" else "" end)
                 + ([(if .issue != null then "#\(.issue)" else empty end), (if (.url // "") != "" then "[run](\(.url))" else empty end)]
                    | if length > 0 then " (" + join(", ") + ")" else "" end)]
         + [$h[] | "- `\(.id)` \(version_cell($max) | oneline): held, \(.note // "no reason written" | oneline)"]
         | join("\n"))
      + "\n\n"
      + ([(if ($n | length) > 0 then "The bot tries these updates again on every weekly run (a newer release may fix them): once one passes, it ships, loses the label `next update required` and its issue closes." else empty end),
          (if ($h | length) > 0 then "A held one is a person's decision (`ci/deps/holds.txt`, with its reason): the bot leaves it until the hold is removed." else empty end)]
         | join(" "))
      + "\n" end;

def render($meta; $lines; $max; $closing):
  ($lines | sort_by(rank, .id)) as $ls
  | next_section($ls; $max) as $next
  | "What the dependency bots found and did in **\($meta.week)** (\($meta.monday // "?") to \($meta.sunday // "?"), UTC), one row per dependency. The bots edit this issue as they work and do not comment on it: `upstream-releases.yml` adds each finding once (daily), `deps-test.yml` attempts every open row (Saturdays; a security finding the same day), majors and releases outside a constraint too, and writes here what became of them. An update the bot cannot move mechanically, or whose suites fail, gets `next update required` (an issue of its own, which its row links) and is listed under **Next update required** below: the bot tries it again every week. A row also links the issue of a test run that needs a person. Rows still open when a later week has movement move to that week's summary. To test again now: **Actions → Dependency tests → Run workflow** with `issue` = this issue's number (its open rows) or `<number>:<id>` (one row). docs/development.md → Dependency test bot.\n\n"
  + (if $meta.previous != null then "Continued from #\($meta.previous).\n\n" else "" end)
  + (if ($ls | length) == 0 then "Nothing is open.\n"
     else "| Dependency | Version | State | Item | Note |\n|---|---|---|---|---|\n"
       + ([$ls[] | "| `\(.id | cell)` <!-- runr-deps:row:\(.id) --> | \(version_cell($max) | cell) | \(state_cell | cell) | \(item_cell | cell) | \(note_cell | cell) |"] | join("\n")) + "\n" end)
  + (if $next != "" then "\n" + $next else "" end)
  + "\n" + ([$ls[] | marker_text] | join("\n")) + "\n"
  + (if $closing != null then "\n\($closing)\n" else "" end)
  + "\n<!-- runr-deps:digest:\($meta.week) -->\n";
# GitHub takes 65536 characters: a long summary names fewer updates per row
def render_fit($meta; $lines; $closing):
  render($meta; $lines; 8; $closing) as $b | if ($b | length) > 60000 then render($meta; $lines; 2; $closing) else $b end;

# ── state of a run: {lines, ops, digest, late, dispatch, dispatches, move, touched, gone} ──
def has_key($k): any(.lines[]; lkey == $k);
def has_id($id): any(.lines[]; .id == $id);
def touch($k): .touched += [$k];
# a row replaced: a newer finding of its dependency
def drop_id($id): .lines |= map(select(.id != $id));

# the week's summary: the open one edited; in a later week, the last one closes (its open rows
# carried over into the week's summary when the week has movement, "Continued in #N."; nothing
# open: "Closed at the end of the week: nothing was left open."), a quiet week opens none
# $cur: the open summary (parsed) or null; $others: more open ones (a race), merged and closed
def publish($cur; $others; $week):
  . as $s
  | ($s.lines | sort_by(.id)) as $now
  | ($s.touched) as $t
  | ([$now[] | select(is_open)] | length > 0) as $open
  | ($others | map({op: "edit", issue: .number, title: .title, body: render_fit(.meta; .lines; "Continued in #{{digest}}.")},
                    {op: "close", issue: .number, reason: "completed"})) as $merge
  | if $cur == null then
      .digest = (if $s.move and ($now | length) > 0 then
                   [{op: "create", key: "digest", title: "deps: week \($week.week)", labels: ["deps"], body: render_fit($week + {previous: null}; $now; null)}]
                 else [] end)
    elif ($cur.meta.week // "") == $week.week then
      .digest = [{op: "alias", key: "digest", issue: $cur.number}]
        + (if ($cur.lines | sort_by(.id)) != $now then [{op: "edit", issue: $cur.number, title: $cur.title, body: render_fit($cur.meta; $now; null)}] else [] end)
    elif $s.move then
      [$now[] | select((is_final | not) or (lkey | IN($t[])))] as $carry
      | .digest = [{op: "create", key: "digest", title: "deps: week \($week.week)", labels: ["deps"],
                    body: render_fit($week + {previous: (if $open then $cur.number else null end)}; $carry; null)}]
      | .late += [{op: "edit", issue: $cur.number, title: $cur.title,
                   body: render_fit($cur.meta; (if $open then $cur.lines else $now end);
                                    (if $open then "Continued in #{{digest}}." else "Closed at the end of the week: nothing was left open." end))},
                  {op: "close", issue: $cur.number, reason: "completed"}]
    elif $open | not then
      .digest = [{op: "alias", key: "digest", issue: $cur.number},
                 {op: "edit", issue: $cur.number, title: $cur.title, body: render_fit($cur.meta; $now; "Closed at the end of the week: nothing was left open.")},
                 {op: "close", issue: $cur.number, reason: "completed"}]
    else
      .digest = [{op: "alias", key: "digest", issue: $cur.number}]
        + (if ($cur.lines | sort_by(.id)) != $now then [{op: "edit", issue: $cur.number, title: $cur.title, body: render_fit($cur.meta; $now; null)}] else [] end)
    end
  | .late += $merge;

# the open summaries of the parsed issues: the newest is the current one, the others' open rows join it
def open_digests: [.[] | select(.kind == "digest" and .state == "OPEN")] | sort_by(.number) | reverse;
def start_lines($cur; $others):
  ($cur.lines // []) as $l
  | ([$l[] | .id]) as $ids
  | $l + [$others[] | .lines[] | select((is_final | not) and ((.id | IN($ids[])) | not))] | unique_by(.id);
def run_state($cur; $others):
  {lines: start_lines($cur; $others), ops: [], late: [], digest: [], dispatch: [], dispatches: [],
   incident: [], move: false, touched: [], gone: []};

# an incident (a run that needs a person) whose rows all moved on: closed
def close_incidents($all):
  . as $s
  | .late += [$all[] | select(.kind == "incident" and .state == "OPEN") | .number as $n
              | select(any($s.lines[]; .issue == $n) | not)
              | {op: "edit", issue: $n, title: .title, body: (.body | appended("Nothing it held is open any more: closed by the dependency bot."))},
                {op: "close", issue: $n, reason: "completed"}];

# the operations in order: issues of their own first, the summary, what points at it, the dispatch
def all_ops($dispatch_ref):
  .ops + .digest + .late
  + (if (.dispatch | length) > 0 then [{op: "dispatch", refs: (.dispatch | join(",")), attempt: "1", ref: $dispatch_ref}] else [] end)
  + .dispatches;

# ── file: the daily check's findings into the summary (upstream-releases.yml) ──
# input {findings: [{title, body}], held: [{group, name, version, line, from, constraint, reason}],
# checked: [group or chart], issues: [every issue, open and closed], date, week: {week, monday,
# sunday}, release: the version of the last release (helm/Chart.yaml's appVersion)}
def file_main:
  . as $in
  | ($in.date) as $date
  | ($in.issues | map(parse_issue)) as $all
  | ($all | open_digests) as $od
  | ($od[0] // null) as $cur
  | ($od[1:]) as $others
  | ($in.checked // []) as $checked
  | ([$all[] | select(.state == "OPEN") | .number]) as $open
  | ([$all[] | select(.kind | IN("group", "chart", "knative", "knative-missing")) | .key]
     + [$all[] | select(.kind == "digest") | .lines[] | lkey] | unique) as $known
  | ([$all[] | select(.state == "OPEN" and (.kind | IN("group", "chart", "knative", "knative-missing")) and (.loose | not)
                       and ((.labels | index("deps: passed")) == null))]) as $sep
  | ([$all[] | select(.loose == true)] | sort_by(.number)) as $loose
  | ([$in.findings[] | parse_finding]) as $parsed
  | ($in.heldcharts // []) as $HC
  # a chart's or Knative's release a hold keeps carries the hold's reason (held)
  | ([$parsed[] | select(.type == "finding")] | unique_by(lkey)
     | map(. as $f | ([$HC[] | select(.id == $f.id and (.version | tostring) == ($f.version | tostring))][0]) as $h
           | if $h != null and ($f.kind | IN("chart", "knative")) then . + {held: $h.reason} else . end)) as $F
  | ([$F[] | .id]) as $fids
  | ($in.held // []) as $H
  # the earlier bot's issues of major versions: an open "major versions need a decision" issue, and a
  # single "released (outside …)" one that no person labelled next update required
  | ([$all[] | select(.state == "OPEN" and (.kind == "majors" or (.kind == "outside-legacy" and ((.labels | index(next_label)) == null))))]
     | sort_by(.number)) as $retire
  | ([$F[] | select((lkey | IN($known[])) | not)]) as $new
  | run_state($cur; $others)

  # 1. a finding filed as an issue of its own before the summary: a row now (unless a newer finding
  #    of its dependency replaces it), its issue closed with the pointer in its body
  | reduce $loose[] as $l (.;
      ([$F[] | select(.id == $l.id and lkey != $l.key)] | length > 0) as $newer_f
      | ([$loose[] | select(.id == $l.id and .number > $l.number)] | length > 0) as $newer_l
      | .move = true
      | (if ($newer_f or $newer_l) or has_key($l.key) then .
         else drop_id($l.id)
           | .lines += [{id: $l.id, kind: $l.kind, group: $l.group, version: $l.version, title: $l.title, state: "new", found: $l.created}
                        + (if $l.kind == "group" then {updates: ($l.marker.updates // []), urgent: ($l.marker.urgent // false), advisories: ($l.marker.advisories // [])} else {} end)]
           | touch($l.key) end)
      | .late += [{op: "edit", issue: $l.number, title: $l.title,
                   body: ($l.body | appended("Folded into the weekly summary #{{digest}}: the bot opens a separate issue only when a person has to do something."))},
                  {op: "close", issue: $l.number, reason: "not planned"}])

  # 2. an issue of its own (a bump a person acts on) that a new finding of its dependency
  #    supersedes: closed, its row replaced below
  | reduce $sep[] as $s (.;
      ([$new[] | select(.id == $s.id and .kind == $s.kind and .kind != "knative-missing"
                        and (if .kind == "group" then true else vnewer(.version; $s.version) end))][0]) as $f
      | if $f == null then .
        else .gone += [$s.number] | .move = true
          | .late += [{op: "edit", issue: $s.number, title: $s.title,
                       body: ($s.body | appended("Superseded by \($f.id) \($f.version) (the check of \($date)), a row of the weekly summary #{{digest}}: the bot tests the newest finding only."))},
                      {op: "close", issue: $s.number, reason: "not planned"}] end)

  # 3. the findings: one an open issue holds keeps its row (pointing at it), one the summary has
  #    stays as it is, one any summary or issue had is not listed again; a new one replaces its
  #    dependency's row (a security finding is flagged and tested today); a Knative minor without
  #    its row is an issue for a person
  | reduce $F[] as $f (.;
      ($f | lkey) as $k
      | . as $st
      | ([$sep[] | select(.key == $k and ((.number | IN($st.gone[])) | not))][0]) as $s
      # a chart's release a hold keeps: its row "held (<reason>)", never tested (ci/deps-plan.sh
      # tests no held row); one the hold no longer keeps is new again
      | if ($f.held // null) != null then
          (if any(.lines[]; lkey == $k and .state == "held" and .note == $f.held) then .
           else (([.lines[] | select(.id == $f.id) | .found][0]) // $date) as $fd
             | drop_id($f.id) | .lines += [$f | line_new($fd) | .state = "held" | .note = $f.held]
             | (if ($k | IN($known[])) then . else .move = true | touch($k) end) end)
        elif any(.lines[]; lkey == $k and .state == "held" and .kind != "held") then
          .lines |= map(if lkey == $k then .state = "new" | del(.note) else . end) | .move = true | touch($k)
        elif $s != null then
          (if has_key($k) then .
           else drop_id($f.id) | .lines += [$f | line_new($date) | .issue = $s.number | .item_kind = "issue"
                  | .state = issue_state($s.labels)] end)
        elif has_key($k) or ($k | IN($known[])) then .
        elif $f.kind == "knative-missing" then
          .ops += [{op: "create", key: "knative-\($f.version)", title: $f.title, labels: ["deps", "needs attention"],
                    body: ($f.body | with_marker($f | sep_marker($date)))}]
        else
          .move = true | touch($k)
          | drop_id($f.id)
          | .lines += [$f | line_new($date)]
          | if $f.kind == "group" and $f.urgent then .dispatch += ["{{digest}}:\($f.id)"] else . end
        end)

  # 4. the earlier bot's issues of major versions, retired: the test bot attempts every release
  #    outside a constraint (the check files each as a group's finding of its own, a row above);
  #    each open one is closed with a pointer to the summary (a single one labelled next update
  #    required is a person's and stays)
  | reduce $retire[] as $r (.;
      .late += [{op: "edit", issue: $r.number, title: $r.title, body: ($r.body | appended(retire_text))},
                {op: "close", issue: $r.number, reason: "not planned"}])

  # 5. a major a hold keeps (with its reason): a row "held (<reason>)" and no issue; one of a
  #    checked group the check no longer reports leaves; a hold the summaries had is no movement
  | ([$H[] | "\(.group)/\(.name)"]) as $hids
  | reduce $H[] as $h (.;
      {id: "\($h.group)/\($h.name)", kind: "held", group: $h.group, name: $h.name, version: $h.line, line: $h.line,
       from: ($h.from // ""), to: $h.version, state: "held", note: $h.reason} as $nl
      | ($nl | lkey) as $k
      | if has_id($nl.id) then .lines |= map(if .id == $nl.id then . + $nl else . end)
        else .lines += [$nl] | (if ($k | IN($known[])) then . else .move = true | touch($k) end) end)
  | .lines |= map(select(.kind != "held" or (.group | base_group | IN($checked[]) | not) or (.id | IN($hids[]))))

  # 6. a finding the check of a read group no longer reports (a release outside a constraint: its
  #    group read, npm-vue for npm-vue--vite): landed on next and now in a release → shipped in it;
  #    one nobody acts on yet, or one that waits for a run that needs a person (its incident: a
  #    release a person made has it, or the dependency moved on) → closed, and an incident none of
  #    whose rows waits any more closes below
  | reduce (.lines[] | select((.kind | IN("group", "chart")) and (.issue == null or .item_kind == "incident") and (.group | base_group | IN($checked[])) and ((.id | IN($fids[])) | not))) as $r (.;
      if $r.state == "landed" then
        .lines |= map(if .id == $r.id then .state = "shipped" | .release = "v\($in.release)" | del(.note, .url, .issue, .item_kind) else . end)
        | .move = true | touch($r | lkey)
      elif ($r | is_open) then
        .lines |= map(if .id == $r.id then .state = "closed" | .note = "no longer found by the check of \($date)" | del(.issue, .item_kind) else . end)
      else . end)

  # 6b. a base image series (ci/check-base-images.sh, report only) that the check, which read every
  #     upstream ("base" checked), no longer reports: the references moved, closed
  | (if ("base" | IN($checked[])) then
       .lines |= map(if .kind == "base" and ((.id | IN($fids[])) | not) and is_open then
                       .state = "closed" | .note = "no longer found by the check of \($date)" else . end)
     else . end)

  # 7. a row whose issue was closed: closed (an incident's: back to new); the earlier bot's red and
  #    needs attention row of an open issue of its own: next update required; an open issue of a
  #    finding without its row: pointed at; an incident none points at: closed
  | . as $st
  | ([$all[] | select(.state == "OPEN" and (.labels | any(.[]; IN(next_label, attention_label)))) | .number]) as $labelled
  | .lines |= map(if (.issue | type) == "number" and ((.issue | IN($open[])) | not) and (.issue | IN($st.gone[]) | not) then
                    if .item_kind == "incident" then .state = "new" | .note = "#\(.issue) was closed" | del(.issue, .item_kind)
                    elif is_final then . else .state = "closed" | .note = "#\(.issue) was closed" end
                  elif .item_kind == "issue" and (.state | IN("red", "needs attention")) and (.issue | IN($labelled[])) then
                    .state = "next update required"
                  else . end)
  | reduce ($sep[] | select(.kind != "knative-missing" and ((.number | IN($st.gone[])) | not))) as $s (.;
      if any(.lines[]; .issue == $s.number) or has_id($s.id) then .
      else .lines += [{id: $s.id, kind: $s.kind, group: $s.group, version: $s.version, title: $s.title, issue: $s.number, item_kind: "issue",
                       found: $s.created, state: issue_state($s.labels)}
                      + (if $s.kind == "group" then {updates: ($s.marker.updates // []), urgent: ($s.marker.urgent // false), advisories: ($s.marker.advisories // [])} else {} end)] end)
  | close_incidents($all)

  | publish($cur; $others; $in.week)
  # no summary to point at: the retired issues' text without its number
  | (if any(.digest[]; .key == "digest") then . else .late |= map(if .body? then .body |= retire_unpointed else . end) end)
  | all_ops(null);

# ── report: what the dependency test bot did, into the summary (deps-test.yml) ─
# input {issues: [the open issues], updates: [{ref, kind, group, version, state, mode, note, body,
# release, url}], actions: [ops on issues of their own], date, week, dispatch_ref}. A ref N:id is a
# row of the summary, N an issue of its own (its row mirrors it). mode: line, quiet (no movement: a
# run that starts, a bump job that failed), split (the row moves to an issue of its own, body its
# report), incident (the run needs a person: one issue for all such rows, body its text)
def report_main:
  . as $in
  | ($in.issues | map(parse_issue)) as $all
  | ($all | open_digests) as $od
  | ($od[0] // null) as $cur
  | ($od[1:]) as $others
  | run_state($cur; $others)
  | .ops += [$in.actions[] | select(.op != "dispatch")]
  | .dispatches = [$in.actions[] | select(.op == "dispatch") | .ref = $in.dispatch_ref]
  | reduce $in.updates[] as $u (.;
      ($u.ref | test(":")) as $dl
      | ($u.ref | split(":")[0] | tonumber) as $n
      | ({state: $u.state, note: (if ($u.note // "") != "" then $u.note else null end), url: (if ($u.url // "") != "" then $u.url else null end)}
         + (if $u.state == "shipped" then {release: $u.release} else {} end)) as $set
      | ([.lines | to_entries[] | select(.value as $l
           | if $dl then $l.id == $u.group and (($u.version // "") == "" or ($l.version | tostring) == $u.version)
             else $l.issue == $n end) | .key][0]) as $idx
      | (if $u.mode != "quiet" then .move = true else . end)
      | if $idx != null then
          .lines[$idx] |= (. + $set
            | if .note == null then del(.note) else . end | if .url == null then del(.url) else . end
            | if .state != "needs attention" and .item_kind == "incident" then del(.issue, .item_kind) else . end)
          | touch(.lines[$idx] | lkey)
          # split: an update the bot could not move or that failed (next update required; the
          # earlier bot's red and needs attention lines too) gets an issue of its own, labelled
          # next update required: the plan tests it there on every weekly run. Its row keeps the
          # run, which the section Next update required links
          | if $u.mode == "split" and $dl then
              ("split-\($u.group)") as $key
              | (.lines[$idx]) as $line
              | .ops += [{op: "create", key: $key, title: ($line.title // "deps: \($u.group) \($u.version) released"),
                          labels: (["deps", next_label] + (if $line.urgent == true then ["security"] else [] end)),
                          body: ((($u.body // "") + "\n\nFrom the weekly summary of \($in.week.week): `next update required`. The dependency test bot tries it again on every weekly run (a newer release may fix it); once it passes, it ships and this issue closes.")
                                 | with_marker($line | sep_marker($in.date)))}]
              | .lines[$idx] |= (.issue = "{{\($key)}}" | .item_kind = "issue")
            elif $u.mode == "incident" and $dl then
              .incident = (.incident + [$u.body // ""] | unique)
              | .lines[$idx] |= (.issue = "{{incident}}" | .item_kind = "incident")
            else . end
        elif $dl then .
        else
          ([$all[] | select(.number == $n)][0]) as $i
          | if $i == null or ($i.id // null) == null or ($i.kind == "knative-missing") or has_id($i.id // "") then .
            else ({id: $i.id, kind: $i.kind, group: $i.group, version: $i.version, title: $i.title, issue: $n, item_kind: "issue", found: $i.created} + $set
                 | if .note == null then del(.note) else . end | if .url == null then del(.url) else . end) as $nl
              | .lines += [$nl] | touch($nl | lkey) end
        end)
  | (if (.incident | length) > 0 then
       ([.lines[] | select(.issue == "{{incident}}") | "`\(.id)`"] | join(", ")) as $rows
       | .ops += [{op: "create", key: "incident", title: "deps: a dependency test run needs a person (\($in.week.week))", labels: ["deps", "needs attention"],
                   body: ((.incident | join("\n\n---\n\n")) + "\n\nRows of the weekly summary it holds: \($rows). The dependency bot closes this issue when none of them waits for it any more.\n\n<!-- runr-deps:incident -->\n")}]
     else . end)
  | close_incidents($all)
  | publish($cur; $others; $in.week)
  | all_ops($in.dispatch_ref);
