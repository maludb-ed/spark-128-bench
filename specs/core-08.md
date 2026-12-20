# Task: `bin/install_default_applications.sh` — a plan mode, choosing applications, and carrying on after a failure

Repository: MaluDB Business OS kernel. This task is **shell only** (bash). You are in the repository root.

## Background

`bin/install_default_applications.sh` installs the four default applications beside the kernel — `hr`, `projects`, `helpdesk`, `spaces`,
in that order — by running, for each, `php "$K/bin/app_install.php" apply <repository> --hire-agents --grant-standing-departments "$@"`
(read its header comment; `$K` is the kernel directory, the parent of the script's own directory). Three things hurt in practice:

1. There is no way to see what it *would* do: `app_install.php` has a read-only `plan` mode, but this script always runs `apply`.
2. It is all four or nothing: re-running one application after fixing it means editing the script.
3. `set -euo pipefail` stops the whole run at the first application whose install fails; the ones after it are never tried, and
   nothing says which were done.

## File

- EDIT `bin/install_default_applications.sh` — the only file you may change. Keep it executable, keep `#!/bin/bash`, and bring the
  header comment up to date with the new options.

## Command line

```
bin/install_default_applications.sh [<source>] [--plan] [--only <keys>] [--skip <keys>] [-h|--help] [options for app_install.php …]
```

- `<source>` — unchanged: the **first** argument when it does not start with `-`; default `https://github.com/maludb`.
  Repository resolution is unchanged: a source starting with `http://`, `https://`, `git@` or `ssh://` gives
  `<source without a trailing slash>/maludb-os-<key>.git`; otherwise a directory, where `<source>/maludb-os-<key>/maludb-os.json`
  is looked for first, then `<source>/<key>/maludb-os.json`; neither → today's "no repository … skipped" line on stderr, and on to the next.
- `--plan` — run `app_install.php plan` instead of `apply` for every selected application. Everything else about the call is the same
  (including `--hire-agents --grant-standing-departments`).
- `--only <keys>` / `--only=<keys>` — a comma-separated list of default application keys: only those are handled. May be given more
  than once (the lists are joined). **The order is always the defaults' order** (`hr`, `projects`, `helpdesk`, `spaces`), whatever
  order the list was written in.
- `--skip <keys>` / `--skip=<keys>` — same syntax: those are left out. With both, `--only` selects and `--skip` then removes.
- `-h`, `--help` — print a usage text **on stdout** that names `--plan`, `--only` and `--skip`, exit 0, run nothing — wherever it
  appears on the command line.
- **Every other argument is passed to `app_install.php` exactly as written and in the same order**, after
  `--hire-agents --grant-standing-departments` — as today. An argument containing spaces must arrive as one argument. The options this
  script consumes (`--plan`, `--only`, `--skip` and their values, `--help`) are **not** passed on, wherever they stand among the others.

The call for each application is therefore:
`php "$K/bin/app_install.php" <apply|plan> <repository> --hire-agents --grant-standing-departments <the other arguments…>` —
`php` found on `PATH`, as today (do not hard-code a path to it).

## Bad command lines — exit status 2

Detected **before anything is run** (no `app_install.php` call at all), with a one-line message on stderr:

- a key in `--only` or `--skip` that is not one of the four defaults (the message names the key);
- `--only` or `--skip` with no list: at the end of the command line, followed by another `--option`, or an empty list (`--only=`);
- a selection that leaves nothing to install (`--only hr --skip hr`, or `--skip` naming all four).

## Failures and the summary

- An application whose `app_install.php` exits non-zero **does not stop the run**: say so on stderr and go on to the next one.
- A missing repository is not a failure (as today): it is skipped.
- After the last application, print to stdout, as the **last lines of the output**, a line `== summary` followed by exactly one line
  per selected application, in order, in the form `<key>: <state>` where `<state>` is one of
  - `installed` — `apply` exited 0
  - `planned` — `plan` exited 0
  - `failed (exit N)` — `app_install.php` exited with status N
  - `skipped (no repository)`

  Applications left out by `--only`/`--skip` are not listed. Example:

  ```
  == summary
  hr: installed
  projects: failed (exit 3)
  helpdesk: skipped (no repository)
  spaces: installed
  ```
- Exit status: `0` when no application failed (skipped ones do not count), `1` when at least one failed, `2` for a bad command line.
- The existing `== <key> from <repository>` line before each application and the installer's own output stay as they are.

## Constraints

- Bash, `set -euo pipefail` stays on — which means a failing `php` call, an unset variable or an empty array must be handled
  deliberately (the sandbox has bash 5; `"${arr[@]}"` on an empty array is fine there, but write it so it would not abort).
- No new dependencies: bash built-ins and coreutils/grep/sed only. No network, no database: the script only decides what to run.
- Quote every expansion that can hold a path or a user's value.

## Checking your work

`app_install.php apply` needs root and a real kernel, so test against a stub `php`:

```bash
mkdir -p /tmp/stub /tmp/src/maludb-os-hr /tmp/src/projects && echo '{}' > /tmp/src/maludb-os-hr/maludb-os.json && echo '{}' > /tmp/src/projects/maludb-os.json
printf '#!/bin/bash\nprintf "php"; printf " [%%s]" "$@"; echo\ncase "$3" in *projects*) exit 3;; esac\n' > /tmp/stub/php && chmod +x /tmp/stub/php
PATH=/tmp/stub:$PATH bin/install_default_applications.sh /tmp/src --plan --by "olive owner@example.test"; echo "exit $?"
```

That should show two `php […]` lines with `plan` and the `--by` value as one bracketed argument, a skip notice for `helpdesk` and
`spaces`, the summary (`hr: planned`, `projects: failed (exit 3)`, two `skipped (no repository)`), and `exit 1`. Also try `--only`,
`--skip`, both, the `=` forms, each bad command line, `--help`, a URL source, and `bash -n bin/install_default_applications.sh`.

## Done when

- Without the new options the script makes exactly the calls it makes today (same arguments, same order) — except that a failure no
  longer stops it — and ends with the summary.
- `--plan`, `--only`, `--skip`, `--help`, the exit statuses and the summary behave as specified.

Finish with a three-line summary of what you changed.
