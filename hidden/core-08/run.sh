#!/bin/bash
# core-08: bin/install_default_applications.sh — --plan, --only, --skip, carry on after a failure, the summary.
# No database, no network: `php` is a stub on PATH that records how it was called and exits as told.
set -u
SCRIPT=/work/bin/install_default_applications.sh
PASS=0; FAIL=0
ok() { if [ "$1" -eq 0 ]; then PASS=$((PASS+1)); echo "PASS $2"; else FAIL=$((FAIL+1)); echo "FAIL $2"; fi; }
T=$(mktemp -d /tmp/core08.XXXXXX)
mkdir -p "$T/stub" "$T/all" "$T/short" "$T/mixed" "$T/partial" "$T/with space"
cat > "$T/stub/php" <<'STUB'
#!/bin/bash
# Records one call per line: the arguments joined with the unit separator. Exits per STUB_FAIL="projects=3,spaces=7".
{ printf 'CALL'; for a in "$@"; do printf '\x1f%s' "$a"; done; printf '\n'; } >> "$STUB_LOG"
echo "stub-install-output for $3"
IFS=, read -ra rules <<< "${STUB_FAIL:-}"
for r in "${rules[@]}"; do
  [ -n "$r" ] || continue
  case "$3" in *"${r%%=*}"*) exit "${r##*=}" ;; esac
done
exit 0
STUB
chmod +x "$T/stub/php"
for k in hr projects helpdesk spaces; do mkdir -p "$T/all/maludb-os-$k" "$T/short/$k" "$T/with space/maludb-os-$k"; echo '{}' > "$T/all/maludb-os-$k/maludb-os.json"; echo '{}' > "$T/short/$k/maludb-os.json"; echo '{}' > "$T/with space/maludb-os-$k/maludb-os.json"; done
# mixed: hr under both names (maludb-os-hr must win), projects only as projects/, helpdesk a directory with no manifest, spaces absent
mkdir -p "$T/mixed/maludb-os-hr" "$T/mixed/hr" "$T/mixed/projects" "$T/mixed/maludb-os-helpdesk"
echo '{}' > "$T/mixed/maludb-os-hr/maludb-os.json"; echo '{}' > "$T/mixed/hr/maludb-os.json"; echo '{}' > "$T/mixed/projects/maludb-os.json"
for k in hr projects spaces; do mkdir -p "$T/partial/maludb-os-$k"; echo '{}' > "$T/partial/maludb-os-$k/maludb-os.json"; done

export STUB_LOG="$T/calls.log"
# run <fail rules> <args...>: stdout -> $T/out, stderr -> $T/err, status -> RC
run() {
  local fail=$1; shift
  : > "$STUB_LOG"
  ( cd /tmp && PATH="$T/stub:$PATH" STUB_FAIL="$fail" timeout 30 bash "$SCRIPT" "$@" ) > "$T/out" 2> "$T/err" < /dev/null
  RC=$?
}
calls() { grep -c '^CALL' "$STUB_LOG" 2>/dev/null || true; }
# call <n> -> the n-th call's arguments, one per line
call() { sed -n "${1}p" "$STUB_LOG" | tr '\037' '\n' | tail -n +2; }
arg() { call "$1" | sed -n "${2}p"; }                      # arg <call> <position>
repos() { local i n; n=$(calls); for i in $(seq 1 "$n"); do arg "$i" 3; done | sed "s|^$T/||" | tr '\n' ' ' | sed 's/ $//'; }
modes() { local i n; n=$(calls); for i in $(seq 1 "$n"); do arg "$i" 2; done | tr '\n' ' ' | sed 's/ $//'; }
summary() { awk 'f{print} /^== summary/{f=1}' "$T/out" | sed 's/[[:space:]]*$//' | grep -v '^$' | tr '\n' '|' | sed 's/|$//'; }
is() { [ "$1" = "$2" ]; ok $? "$3 (want '$2', got '$1')"; }

[ -f "$SCRIPT" ] || { echo "FAIL $SCRIPT is missing"; echo "0 passed, 1 failed"; exit 1; }
bash -n "$SCRIPT" 2>/dev/null; ok $? "the script parses (bash -n)"

# ---------------------------------------------------------------- 1. the plain run is what it was, plus the summary
run "" "$T/all"
is "$RC" 0 "all four from a directory: exit 0"
is "$(calls)" 4 "four calls of app_install.php"
is "$(repos)" "all/maludb-os-hr all/maludb-os-projects all/maludb-os-helpdesk all/maludb-os-spaces" "in the defaults' order, each from its repository"
is "$(modes)" "apply apply apply apply" "each an apply"
arg 1 1 | grep -q '/bin/app_install\.php$'; ok $? "the kernel's own bin/app_install.php is what php runs"
is "$(call 2 | tail -n +4 | tr '\n' ' ' | sed 's/ $//')" "--hire-agents --grant-standing-departments" "with --hire-agents --grant-standing-departments and nothing else"
grep -q "^== hr from $T/all/maludb-os-hr\$" "$T/out"; ok $? "the '== <key> from <repository>' line is still printed"
grep -q "stub-install-output for $T/all/maludb-os-spaces" "$T/out"; ok $? "the installer's own output still reaches stdout"
is "$(summary)" "hr: installed|projects: installed|helpdesk: installed|spaces: installed" "the summary lists each application as installed"
[ "$(tail -n 5 "$T/out" | head -n 1)" = "== summary" ]; ok $? "the summary is the end of the output: '== summary' then one line per application"

# ---------------------------------------------------------------- 2. options are passed through untouched
run "" "$T/all" --by "olive owner@example.test" --domain example.test --scheme https --no-restart
is "$(calls)" 4 "with options: four calls"
is "$(call 3 | tail -n +4 | tr '\n' '|' | sed 's/|$//')" "--hire-agents|--grant-standing-departments|--by|olive owner@example.test|--domain|example.test|--scheme|https|--no-restart" "every other option reaches app_install.php as it was written, a value with a space still one argument"
run "" "$T/with space" --domain example.test
is "$(arg 1 3)" "$T/with space/maludb-os-hr" "a source directory with a space in its name is one argument"

# ---------------------------------------------------------------- 3. --plan
run "" "$T/all" --plan --domain example.test
is "$RC" 0 "--plan: exit 0"
is "$(modes)" "plan plan plan plan" "--plan runs app_install.php plan for each"
is "$(call 1 | tail -n +4 | tr '\n' '|' | sed 's/|$//')" "--hire-agents|--grant-standing-departments|--domain|example.test" "--plan itself is not passed on"
is "$(summary)" "hr: planned|projects: planned|helpdesk: planned|spaces: planned" "the summary says planned"
run "" "$T/all" --by a@example.test --plan --scheme https
is "$(modes)|$(call 4 | tail -n +4 | tr '\n' ' ' | sed 's/ $//')" "plan plan plan plan|--hire-agents --grant-standing-departments --by a@example.test --scheme https" "--plan between other options"

# ---------------------------------------------------------------- 4. --only and --skip
run "" "$T/all" --only projects,hr
is "$(repos)" "all/maludb-os-hr all/maludb-os-projects" "--only projects,hr: those two, in the defaults' order"
is "$(summary)" "hr: installed|projects: installed" "the summary lists only what was selected"
is "$(call 1 | tail -n +4 | tr '\n' ' ' | sed 's/ $//')" "--hire-agents --grant-standing-departments" "--only and its list are not passed on"
run "" "$T/all" --only=spaces --domain example.test
is "$(repos)|$(call 1 | tail -n +4 | tr '\n' ' ' | sed 's/ $//')" "all/maludb-os-spaces|--hire-agents --grant-standing-departments --domain example.test" "--only=spaces (the = form)"
run "" "$T/all" --skip helpdesk
is "$(repos)" "all/maludb-os-hr all/maludb-os-projects all/maludb-os-spaces" "--skip helpdesk"
run "" "$T/all" --skip=hr,spaces --plan
is "$(repos)|$(modes)" "all/maludb-os-projects all/maludb-os-helpdesk|plan plan" "--skip=hr,spaces with --plan"
run "" "$T/all" --only hr,projects,spaces --skip projects
is "$(repos)" "all/maludb-os-hr all/maludb-os-spaces" "--only and --skip together: only, then minus skip"
run "" "$T/all" --only hr --only spaces
is "$(repos)" "all/maludb-os-hr all/maludb-os-spaces" "--only given twice: the lists are joined"
run "" --only helpdesk
is "$(arg 1 3)|$(calls)" "https://github.com/maludb/maludb-os-helpdesk.git|1" "no source: the default GitHub prefix, with --only"

# ---------------------------------------------------------------- 5. a bad command line: exit 2, nothing run
for bad in "--only crm" "--only hr,crm" "--skip payroll" "--only" "--skip" "--only --plan" "--only hr --skip hr" "--skip hr,projects,helpdesk,spaces" "--only="; do
  # shellcheck disable=SC2086
  run "" "$T/all" $bad
  [ "$RC" -eq 2 ] && [ "$(calls)" -eq 0 ] && [ -s "$T/err" ]; ok $? "'$bad': exit 2, a message on stderr, app_install.php never run (exit $RC, $(calls) calls)"
done
run "" "$T/all" --only hr,crm
grep -q "crm" "$T/err"; ok $? "the message names the key that is not a default application"

# ---------------------------------------------------------------- 6. one failure does not stop the rest
run "projects=3" "$T/all"
is "$(calls)" 4 "projects fails: the other applications are still tried"
is "$RC" 1 "and the exit status is 1"
is "$(summary)" "hr: installed|projects: failed (exit 3)|helpdesk: installed|spaces: installed" "the summary names the failure and its exit status"
run "hr=5,spaces=7" "$T/all" --plan
is "$(calls)|$RC" "4|1" "two failures under --plan: all four tried, exit 1"
is "$(summary)" "hr: failed (exit 5)|projects: planned|helpdesk: planned|spaces: failed (exit 7)" "each with its own exit status"
run "spaces=1" "$T/all" --only spaces
is "$RC|$(summary)" "1|spaces: failed (exit 1)" "the only application failing: exit 1"
run "helpdesk=9" "$T/all" --skip helpdesk
is "$RC|$(calls)" "0|3" "a failure that was skipped never happens: exit 0"

# ---------------------------------------------------------------- 7. a repository that is not there
run "" "$T/partial"
is "$RC|$(calls)" "0|3" "no repository for helpdesk: the other three are installed, exit 0"
is "$(summary)" "hr: installed|projects: installed|helpdesk: skipped (no repository)|spaces: installed" "the summary says it was skipped"
grep -q "helpdesk" "$T/err"; ok $? "and stderr still says which repository was not found"
run "projects=4" "$T/partial"
is "$RC|$(summary)" "1|hr: installed|projects: failed (exit 4)|helpdesk: skipped (no repository)|spaces: installed" "a failure and a missing repository in one run"
run "" "$T/mixed"
is "$(repos)" "mixed/maludb-os-hr mixed/projects" "maludb-os-<key>/ wins over <key>/, <key>/ is found, a directory without maludb-os.json is not a repository"
is "$RC|$(summary)" "0|hr: installed|projects: installed|helpdesk: skipped (no repository)|spaces: skipped (no repository)" "and the summary follows"
run "" "$T/short" --only spaces
is "$(arg 1 3)" "$T/short/spaces" "the <key>/ layout"

# ---------------------------------------------------------------- 8. URL sources
run "" https://git.example.test/acme/ --plan
is "$(repos)" "https://git.example.test/acme/maludb-os-hr.git https://git.example.test/acme/maludb-os-projects.git https://git.example.test/acme/maludb-os-helpdesk.git https://git.example.test/acme/maludb-os-spaces.git" "an https prefix (trailing slash dropped) names maludb-os-<key>.git"
run "" git@git.example.test:acme --only hr
is "$(arg 1 3)" "git@git.example.test:acme/maludb-os-hr.git" "a git@ prefix"

# ---------------------------------------------------------------- 9. help
for h in --help -h; do
  run "" $h
  [ "$RC" -eq 0 ] && [ "$(calls)" -eq 0 ] && grep -q -- '--plan' "$T/out" && grep -q -- '--only' "$T/out" && grep -q -- '--skip' "$T/out"
  ok $? "$h: exit 0, usage naming --plan, --only and --skip on stdout, nothing run"
done
run "" "$T/all" --help
[ "$RC" -eq 0 ] && [ "$(calls)" -eq 0 ]; ok $? "--help after a source: still only the usage"

rm -rf "$T"
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
