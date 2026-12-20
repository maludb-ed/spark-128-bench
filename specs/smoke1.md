# Task: canned-response chips for removed tags and CCs; tidier first line

Repository: Help Desk (vanilla PHP 8.3, `declare(strict_types=1)`, plain functions, no framework).

## Files
- EDIT `app/features/canned/present.php` (the only application file you may change)
- CREATE `tests/unit/canned_present_test.php`

Do not touch any other file. You may run shell commands (php, psql) to check your work.

## Changes to `app/features/canned/present.php`

1. `side_effect_words(array $se): array` — keep the existing chips and their order (status, priority, assign, add_tags), then append:
   - one chip `-<tag>` for each entry of `$se['remove_tags']` (after all `+<tag>` chips);
   - one chip `cc <email>` for each entry of `$se['cc']` (after the `-<tag>` chips). Skip entries that are not non-empty strings.
   Missing keys mean no chips.

2. `canned_first_line(string $body): string` — return the first line that has visible text:
   - skip leading blank or whitespace-only lines; treat `\r\n` and `\r` as line breaks;
   - strip a leading Markdown heading marker (one to six `#` followed by spaces) from that line;
   - collapse any run of whitespace inside the line to a single space, and trim;
   - keep the existing truncation rule exactly: longer than 120 characters becomes the first 117 characters plus `…` (multibyte-safe);
   - an empty or whitespace-only body returns `''`.

Do not change `present_canned`.

## Test file `tests/unit/canned_present_test.php`
A standalone PHP CLI script, no database and no framework: `require` the file under test by a path relative to `__DIR__`,
run assertions for both functions (at least 10 in total, covering every rule above), print `N passed, M failed`,
and exit with status 1 if anything failed, else 0.

## Done when
Both files are written and the test would pass under `php tests/unit/canned_present_test.php`. Finish with a three-line summary of what you changed.
