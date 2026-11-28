# Upgrade to Silverstripe CMS 6

## Requirements

⚠️ BREAKING CHANGE: Update `composer.json` constraints:

| Package | From | To |
|---|---|---|
| `silverstripe/framework` | `^5.0` | `^6.0` |
| `silverstripe/admin` | `^2.0` | `^3.0` |
| `sunnysideup/sswebpack_engine_only` (dev) | `5.x-dev` | `dev-main` |

- `phpunit/phpunit` was removed from `require-dev`. Rely on the version supplied by the framework.

**🚨 CRITICAL REVIEW REQUIRED: `dnadesign/silverstripe-elemental` (^6) and `silverstripe/versioned` are used by the code but are not declared in `composer.json`. Add them if this module should require them.**

**🚨 CRITICAL REVIEW REQUIRED: `sunnysideup/sswebpack_engine_only` now points at `dev-main`, an unstable branch. Pin to a tagged release once one exists.**

## Build tasks (`ElementalAreaCheck`, `ElementalAreaVerify`)

Both tasks are migrated to the SS6 `BuildTask` / PolyExecution API.

### ⚠️ BREAKING CHANGE: class API

- Replace `private static $segment` with `protected static string $commandName`.
- Type the properties: `protected string $title` and `protected static string $description` (now static).
- Replace `run($request)` with `protected function execute(InputInterface $input, PolyOutput $output): int`. Return `Command::SUCCESS` instead of nothing.
- Replace `echo` with `$output->writeln()`. Nothing is echoed any more.
- Subclasses or callers of the protected helpers must update their signatures. Each now takes `PolyOutput $output` as an extra last argument:
  - `ElementalAreaCheck`: `processStage()`, `resolveOwnerPage()`, `findParentByScan()`, `handleOrphans()`, `safelyDeleteArea()`, `checkElementalAreasWithoutPages()`, `checkPagesWithoutElementalArea()`
  - `ElementalAreaVerify`: `report()`
- `ElementalAreaCheck::boolFlag()` takes an `InputInterface` instead of an `HTTPRequest`.

### ⚠️ BREAKING CHANGE: invocation uses CLI options, not query/request vars

Options are now `--name=value` instead of `name=value` or `?name=value`:

```
vendor/bin/sake dev/tasks/elemental-area-check                                   # dry run (default)
vendor/bin/sake dev/tasks/elemental-area-check --dryrunonly=0                    # apply fixes
vendor/bin/sake dev/tasks/elemental-area-check --dryrunonly=0 --allowdelete=1    # apply + delete orphans
```

- New `getOptions()` defines `--dryrunonly` (`-d`), `--allowdelete` (`-a`) and `--quicktestonly` (`-t`), each with an optional value.
- Update any scripts, cron jobs, deploy hooks or docs that use the old `dryrunonly=0` / `?dryrunonly=0` syntax.
- A bare `--flag` counts as true. Only `0`, `false`, `no` and `off` disable it.
- Config defaults (`dry_run_only`, `allow_delete`, `quick_test_only`) behave as before.

**🚨 CRITICAL REVIEW REQUIRED: The old `dryrunonly=0` syntax will no longer enable writes. Behaviour is safe, because dry run stays the default and nothing is written. Check any automation that expected writes or deletions, as it will now silently do nothing.**

**🚨 CRITICAL REVIEW REQUIRED: Shortcut `-d` is `--dryrunonly` with an optional value. A bare `-d` means true (dry run), so use `--dryrunonly=0` explicitly to write. Test the `-a` and `-t` shortcuts before relying on them, because optional-value short options can consume the next argument.**

### Output change

- The "Done." line at the end of `ElementalAreaCheck` was removed.
- Both tasks always return `Command::SUCCESS`, even when inconsistencies or errors are reported. Don't rely on the exit code to detect problems in CI.

## Housekeeping

- `.gitignore` now ignores `.agents/`.
- Added `docs/en/FINAL_REVIEW.md`, an internal review note.
