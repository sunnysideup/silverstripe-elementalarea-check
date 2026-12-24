# Check Elemental Area Records and clean them if needed

[![Build Status](https://travis-ci.org/sunnysideup/silverstripe-elementalarea-check.svg?branch=master)](https://travis-ci.org/sunnysideup/silverstripe-elementalarea-check)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-elementalarea-check/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-elementalarea-check/?branch=master)
[![codecov.io](https://codecov.io/github/sunnysideup/silverstripe-elementalarea-check/coverage.svg?branch=master)](https://codecov.io/github/sunnysideup/silverstripe-elementalarea-check?branch=master)

[![Latest Stable Version](https://poser.pugx.org/sunnysideup/elementalarea-check/version)](https://packagist.org/packages/sunnysideup/elementalarea-check)
[![License](https://poser.pugx.org/sunnysideup/elementalarea-check/license)](https://packagist.org/packages/sunnysideup/elementalarea-check)
[![Monthly Downloads](https://poser.pugx.org/sunnysideup/elementalarea-check/d/monthly)](https://packagist.org/packages/sunnysideup/elementalarea-check)

## TL;DR

Just run:

```shell
vendor/bin/sake dev/tasks/elemental-area-check
```

There are two params you can add:

- `quicktestonly`: just shows you the current situations
- `dryrunonly`: run all, but dont make any real changes

e.g.

```shell
vendor/bin/sake dev/tasks/elemental-area-check quicktestonly=true
```

## Finding lost blocks

```shell
vendor/bin/sake tasks:elemental-lost-blocks
```

Read-only. It lists blocks with no elemental area, using each block's version history to show where it was, and blocks whose area is missing. `--all` also lists the latter when no page with blocks is left for them. `--restore` (command line only) puts blocks with no area back in their last one, if it still exists. It publishes them only when that does not publish other draft changes.

## Requirements

See [composer.json](composer.json) for details.

### Suggested modules

See [composer.json](composer.json) for details.

## Installation

```shell
composer require sunnysideup/elementalarea-check
```

### Configuration

In the `_config` folder you will find the `elementalarea-check.yml.example`
file that shows options for the configuration of this module.

We recommend that you:

1. copy these `elementalarea-check.yml.example` files into your
   `app/_config` folder (where available - otherwise search for `private static $` in the module to see what can be configured)
2. remove the .example extension,
3. delete the lines you do not care about, and
4. adjust the configurations that you would like to use.

## Contributing

We welcome any contributions.
See [CONTRIBUTING.md](CONTRIBUTING.md) for more details.

## Paid assistance

You can pay us to create an improved / adapted version of this module for your own projects.
Please contact us if you like to find out more: [www.sunnysideup.co.nz](https://www.sunnysideup.co.nz).
For example, we can write tests for this module.

## Author

Sunny Side Up Ltd.

## Looking for Silverstripe Modules?

To find other modules, please visit [ssmods.com](https://ssmods.com/).
