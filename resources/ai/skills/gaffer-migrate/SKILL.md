---
name: gaffer-migrate
description: Change what's stored in a Gaffer site's content (rename or remove an ACF block or field, change a field's type, move a field group from the ACF UI to fields.php or fields/) and compare rendered pages before and after a change or a move to new code (render:snapshot, render:diff). Use before any of those.
---

# Gaffer content migrations and render comparison

## Changing a field's type

ACF stores values without their type, and nothing converts them:

- **In place** only when the stored value still means the same: text →
  textarea or wysiwyg, select → radio or button group, image → file (both an
  ID); text → number in `fields/` once `doctor --wp` names no stored value that
  isn't a number. Check how the block's PHP reads it.
- **Values that need correcting** (`1,06` → `1.06`, `288 stuks` → `288`, on a
  post type or taxonomy in `fields/`): compute a plan and let
  `migrate:apply <plan.json>` write it (below). Never a script that writes
  meta itself: it has no backup, read-back or rollback.
- **Otherwise add a field with a new name** and stop reading the old one.
  `doctor --wp` then lists the pages that still store the old field: editors
  fill in the new one, then `migrate:remove-field` deletes the old values.

## Renaming or removing a block or field

Change the code first, then migrate the stored content:

```
php gaffer migrate:rename-field acf/content-faq titel kop             # rename a field
php gaffer migrate:rename-field acf/content-faq vragen.vraag vraag_tekst # rename a sub field (repeater/group)
php gaffer migrate:rename-block acf/content-faq acf/faq               # rename a block (after its directory and block.json)
php gaffer migrate:remove-field acf/content-faq vragen.bron           # delete a removed field's values
php gaffer migrate:remove-field acf/content,acf/content-faq achtergrond # the same field in several blocks (a spread helper): one run, one rollback
php gaffer migrate:remove-block acf/content-team                      # delete a removed block from all content
php gaffer migrate:adopt-fields [acf/content-faq|post_type/review]    # after moving a field group from the ACF UI/JSON to fields.php or fields/
php gaffer migrate:remove-leftovers acf/content-faq                   # delete values of other blocks'/field groups' fields fields.php doesn't have
php gaffer migrate:adopt-fields post_type/product --run --delete-groups # a fields/ target: move, check values, then delete the UI groups
php gaffer migrate:remove-leftovers post_type/product                 # a fields/ target: references under an old name, with their values
php gaffer migrate:remove-field post_type/product excluton_3d_sku     # a fields/ target: every value and reference of a removed field
php gaffer migrate:set acf/product-offers autos '[17, 23]' --post=12  # set a block field's value (JSON, as Blocks::markup() takes it)
php gaffer migrate:apply plan.json                                    # write values computed per post or term to a fields/ target
php gaffer migrate:backups                                            # list the backups --run saved, with their outcome
php gaffer migrate:rollback <backup>                                  # undo one (dry run; then --run)
```

- `migrate:set` replaces the field's stored value (a repeater's rows too) in
  every block of that name, or with `--post` in one post; everything else in
  the content stays as it is. `null` empties a field (a link, an image, posts).
  Re-running it with the same value changes nothing. For a value on a post, term or options page (`fields/`), edit it
  in the admin, or for many: `migrate:apply`.

- `migrate:apply` reads `{"target": "post_type/product", "rows": [{"id": 12,
  "field": "stuks_per_pak", "old": "288 stuks", "new": "288"}, …]}`: make it
  with a read-only `wp eval-file` script from the stored values (`get_post_meta()`,
  `old` exactly as stored), and keep the script's rules in the plan's commit or
  notes. A row whose stored value isn't `old` (or that has none) refuses the
  whole run: make the plan again. Top-level fields of post types and taxonomies
  only; options pages in the admin.

- Moving fields out of the ACF UI/JSON: `migrate:adopt-fields` first. Renames and
  removals refuse while a block still stores data under its old field keys.
- A field moved from one `fields/` file to another with the same storage (one
  options page to another: keys are derived from the target, so its stored
  values keep the old key; `doctor --wp` warns): `migrate:adopt-fields
  <new target>` points them at the new key.
- For `fields/` (options pages, post types, taxonomies), `migrate:adopt-fields`
  rewrites the `_name` rows next to the values from the UI group's keys to the
  derived ones, only where they're the target's own: on that post type (and
  its revisions), that taxonomy, or that options page (its `post_id`, per
  language), stored under the name of the field the key belongs to
  (`vragen_0_vraag` for a repeater's sub field). It stops on fields the file
  doesn't have or has with another type, naming where the values are. It
  repairs references under a field's name whose key no field has (a broken
  import) to that field's key, and reports and leaves alone references
  outside the target (a post type the group once also targeted) and
  references under another name (an old field name).
- The order for a `fields/` target: `migrate:adopt-fields` (dry run, `--run`), then
  `migrate:remove-leftovers {target}` for the old names it reported (it knows
  them by the UI groups' keys), then `migrate:adopt-fields {target} --run
  --delete-groups` deletes the UI groups (refused while old-name references
  remain). `migrate:rollback` restores references and values, not deleted
  groups: their JSON is in git.
- `migrate:remove-field {target} {field}` deletes every row stored under the
  field's name in the target (values and references, posts and their
  revisions, terms, options in every language), by row ID, once the field is
  gone from the file and from the target's UI groups. A repeater or group
  goes with everything below it (its rows' sub fields); a sub field alone:
  `vragen.bron`. It also works after the whole file is deleted (one command
  per top-level field; `doctor --wp` lists the fields of a deleted file that
  still have values). Never delete meta by hand (`delete_post_meta()` on a
  revision deletes the parent's).
- The dry run prints one line per field (old key → new key, how many, which
  kinds); `-v` lists every location. `--run` also reads every changed field
  through ACF (`get_field()`, formatted) before writing and after the
  read-back: any difference (a missed sub field, another return format) ends
  the run as `verify_failed` with the rollback command.
- `migrate:rename-field`, `migrate:rename-block` and `migrate:remove-block` are for blocks
  only (renaming a field of a `fields/` target: not yet).
- A block can keep values of fields that aren't its own (transformed or
  copied from another block, an old field group). The commands refuse them;
  `migrate:remove-leftovers` deletes the ones fields.php has no field for
  (by name), and leaves the rest to `migrate:adopt-fields`.
- One field per run: removing or renaming several fields of a block is one
  run each, in any order.
- Exit codes: 0 done (or a dry run), 1 refused or aborted (nothing written),
  2 written but the read-back or the value check failed (roll back).
- Dry run by default; `--run` writes. It refuses (and writes nothing) when
  anything looks off: the code isn't changed yet, content WordPress doesn't
  reproduce exactly, data in an unexpected shape, a name that already exists,
  a page open in the editor, a block to remove that contains other blocks.
- `migrate:remove-block` reports pages and widgets left empty; deleting those
  is a person's decision.
- `--run` saves the old content to `uploads/gaffer/gaffer/backups/migrate/` (never
  committed), writes everything in one transaction and reads it back.
  Rollback only restores content nobody has edited since.
- Every `--run` is logged in `uploads/gaffer/gaffer/logs/migrate.log` (one JSON line:
  outcome `written`/`aborted`/`verify_failed`, reason, backup, the backup it
  `undoes`, user, theme commit, locations with checksums, or their count per kind
  above 200: the backup lists each one). Check it before
  assuming what state the content is in; `migrate:backups` lists the
  backups with their outcome.
- Check the result the same way every time: `php gaffer render:snapshot`
  before changing code or content, `php gaffer render:diff` afterwards (see
  below). When moving a site to new code, snapshot the live site with
  `--from=<url>` and diff this copy against it. On a site without staging,
  change the live theme in small committed steps: snapshot, change, diff,
  and `git revert` a step that differs where it shouldn't. No throwaway
  compare scripts. A redesign changes every page, so the diff says nothing
  there: compare `render:screenshot` before and after instead.
- `--run`'s own backup covers what it changes (`migrate:rollback`): a dev
  site needs no database dump. On a live site make one first anyway, and run it right after
  deploying the code (until then a renamed field shows empty).
- Page caches: the write bypasses `wp_update_post()`, so only cache plugins
  that purge on `clean_post_cache` (WP Rocket does) see it, and a purge can
  fail (e.g. cache files owned by the web server user). `--run` lists the
  changed URLs: check them, purge by hand if they're stale. Changed block
  widgets mean every page.
- Covers posts of every type and status and block widgets, not revisions.

## Comparing rendered pages

`render:snapshot [name] [--block=] [--page=] [--no-sample] [--user=] [--cart=] [--session=] [--from=]` /
`render:diff [name] [--select=] [--ignore=] [--lines=] [--views=] [--blocks=] [--json]`

- **`render:snapshot`** saves the HTML of doctor's URL sample, every published
  post (any public type) using an ACF block (or only `--block`), and each
  `--page` (product pages, checkout, filters) to `storage/snapshots/` (never
  committed). A snapshot taken by an older Gaffer is refused: take it again.
  - As a visitor, or `--user=<id>` and WooCommerce `--cart=<product>[:<qty>]`
    (nothing is written: no session, saved carts untouched), or
    `--session=<name>` (an `ajax:call` session's cookies).
    `render:diff` renders as the same visitor.
  - `--from=<site>`: fetched over HTTP (the live site on the old code).
- **`render:diff`** renders the same pages the same way again and shows the
  differences: entities and whitespace normalized, each distinct change once
  with the pages it's on, most widespread first (`--json`: every change with
  its pages and lines; always one JSON object, an error too). Exit code: 0
  the same, 1 different, 2 trouble (no snapshot, a page that couldn't be
  rendered).
  - `--select`: a CSS selector. `--ignore`: a regex for time-based or random
    content, matched against the page as rendered (mind single and double
    quotes). Gravity Forms' per-request tokens and honeypot label and WPML's cookie
    timestamp are ignored already.
  - What changes on every render finds itself: `render:snapshot` takes each page
    twice (the noisy ones four times), and `render:diff` leaves out changes on
    lines that changed between those takes (random ids, timers, random lists),
    counted as "left out where the page changes by itself" (`--show-noise`
    shows them; `render:snapshot --once` skips the extra takes). What changes
    between days rather than requests (dates around midnight, signed image URLs
    that expire) still goes in `console.render_ignore`.
  - `render:snapshot --no-sample --page=/a/ --page=/b/`: only those pages (with
    `--block`, the pages with that block), not doctor's sample and every page with a
    block: seconds instead of minutes for a change you know the reach of.
  - `--views=<folder>`: templates there are used before `views/` (same paths:
    `staged/product/card.twig` stands for `views/product/card.twig`), for this run only.
    On a site without staging: snapshot, then `render:diff --views=staged` shows what
    the staged templates change before they're copied in (`render:page --views=` for
    one page).
  - `--blocks=<folder>`: the same for block templates (`staged-blocks/hero/hero.twig`
    stands for `@block/hero/hero.twig`); both options together for a change across them.
  - Changes that only reorder lines (random suggestions, items with equal
    counts) are marked "(reorder only)"; `--hide-reorders` leaves them out (a
    page with nothing else counts as the same). A long line that changed is
    shown as the part that differs; `--json` has the full lines.
- Renders leave out the page cache and WP Rocket optimization; a `--from`
  snapshot of a live WP Rocket site still has Rocket's markup, so compare a
  content region with `--select`.
