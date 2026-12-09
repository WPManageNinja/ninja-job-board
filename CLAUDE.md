# Ninja Job Board

## Coding rules

Use translations consistently: `__('text', 'ninja-job-board')` in PHP and `$t('text')` in Vue. Do not split translatable sentences across multiple `$t()` calls or concatenate a `$t()` result with a value; use placeholders (`$t('Wait until %s', date)`, `$_n('%s ticket', '%s tickets', n)`) and `$_x('Open', 'Ticket status')` when one English word needs different translations in different places. Vue strings reach translators through the generated `includes/Classes/TransStrings.php`: after adding or changing `$t()` / `$_n()` / `$_x()` strings run `npm run translate` (the static test tier fails on a stale map). Put a `<!-- translators: ... -->` or `// translators: ...` comment on the line directly above any string with placeholders; the lint fails on a placeholder string without one, on em/en dashes in UI text, and on keys with leading or trailing whitespace. Long paragraphs go in `reservedWords.json` under a short `Snake_Case_Key` and the template calls `$t('Snake_Case_Key')`. See `docs/js-translations.md`.

## Code Comments
- Do not add inline comments that restate what the code does or describe the edit history (e.g., "updated", "fixed", "now uses").
- Only add a comment when explaining a non-obvious *why* or a constraint that isn't clear from the code, types, or tests.
- Remove unused or leftover comments in lines you touch.
- This rule does not apply to required comments: `translators:` comments for strings with placeholders, and tool directives such as `phpcs:ignore` or `eslint-disable`. Add and keep them.
