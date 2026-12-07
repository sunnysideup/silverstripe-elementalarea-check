# Breaking changes: 5 -> main

Compared: `5` (6eba159) -> `main` (3700757), generated 2026-12-07.

## Summary

The module now targets Silverstripe 6 (framework ^6.3.10, admin ^3, versioned ^3, elemental ^6). Both build tasks were rewritten for the new Symfony-console-based task API, so the way they are invoked and the parameters they take have changed.

## Breaking changes

### PHP

- `ElementalAreaCheck` and `ElementalAreaVerify`: the task URL segment (`private static $segment`) was replaced by `protected static string $commandName`. The names are unchanged (`elemental-area-check`, `elemental-area-verify`), but any config that overrides `segment` no longer has effect. Use `commandName` instead.
- `ElementalAreaCheck`: options are now CLI options (`--dryrunonly=0`, `--allowdelete=1`, `--quicktestonly`; short forms `-d`, `-a`, `-t`) instead of request vars (`?dryrunonly=0`, or `dryrunonly=0` as a sake argument). Old scripts, cron jobs and URLs that use the old syntax will no longer switch off the dry run, so they will silently stay in dry-run mode. Update them to the `--option=value` syntax.
- `ElementalAreaCheck` and `ElementalAreaVerify`: `run($request)` was removed and replaced by `execute(InputInterface $input, PolyOutput $output): int`. Subclasses or callers that use `run()` must be migrated. Output now goes through `PolyOutput` instead of `echo`. The trailing "Done." line is no longer printed.
- `ElementalAreaCheck`: the signatures of these protected methods changed to take a new required `PolyOutput $output` parameter. Subclasses overriding them must be updated:
  - `processStage()`
  - `resolveOwnerPage()`
  - `findParentByScan()`
  - `handleOrphans()`
  - `safelyDeleteArea()`
  - `checkElementalAreasWithoutPages()`
  - `checkPagesWithoutElementalArea()`
- `ElementalAreaCheck::boolFlag()` now takes an `InputInterface` instead of a request.
- `ElementalAreaVerify::report()` now requires a `PolyOutput $output` second parameter.
- `$title` and `$description` are now typed (`protected string $title`, `protected static string $description`). Subclasses redeclaring them untyped or non-static will fail.
- New public method `ElementalAreaCheck::getOptions()`.
- The `STAGE_SUFFIXES` constant is now typed (`const array`), which needs PHP 8.3 or later. The code also uses `new X()->method()` without parentheses, which needs PHP 8.4 or later (unconfirmed).

### Configuration

- Existing config for `ElementalAreaCheck` (`dry_run_only`, `allow_delete`, `quick_test_only`, `include_versions`) is unchanged. A config override of `segment` is no longer used (see PHP).

### Composer

- `silverstripe/framework` is now `^6.3.10` (was `^5.0`).
- `silverstripe/admin` is now `^3.0` (was `^2.0`).
- New requirements: `silverstripe/versioned ^3.0` and `dnadesign/silverstripe-elemental ^6.0`. This module is no longer usable with Elemental 5 or Silverstripe 5.
- Removed dev requirements: `phpunit/phpunit`, `silverleague/ideannotator`, `silverstripe/standards`, `squizlabs/php_codesniffer`, `phpstan/extension-installer` and `sunnysideup/sswebpack_engine_only`. Projects that relied on these via this module must require them directly.
