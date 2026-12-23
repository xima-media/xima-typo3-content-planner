# Contributing

Thank you for considering contributing to this project! Every contribution is welcome and helps improve the quality of the project. To ensure a smooth process and maintain high code quality, please follow the steps below.

## Requirements

- [DDEV](https://ddev.readthedocs.io/en/stable/)

## Preparation

```bash
# Clone repository
git clone https://github.com/xima-media/xima-typo3-content-planner.git
cd xima-typo3-content-planner

# Start the project with DDEV
ddev start

# Install dependencies
ddev composer install
```

## Run linters

```bash
# All linters
ddev composer cgl lint

# Specific linters
ddev composer cgl lint:composer
ddev composer cgl lint:editorconfig
ddev composer cgl lint:language
ddev composer cgl lint:php

# Fix all CGL issues
ddev composer cgl fix

# Fix specific CGL issues
ddev composer cgl fix:composer
ddev composer cgl fix:editorconfig
ddev composer cgl fix:php
```

## Run static code analysis

```bash
# All static code analyzers
ddev composer cgl sca

# Specific static code analyzers
ddev composer cgl sca:php
ddev composer cgl sca:php:v14

# Composer dependency analysis
ddev composer cgl analyze
```

## Run migrations

```bash
# Rector, dry run first
ddev composer cgl migration:rector -- --dry-run
ddev composer cgl migration
```

## Run tests

```bash
# All tests
ddev composer test

# Unit or functional tests only
ddev composer test:unit
ddev composer test:functional

# Full suite with code coverage (pcov)
ddev composer test:coverage
```

Coverage uses pcov, which `.ddev/config.yaml` installs through `webimage_extra_packages`. Without pcov, enable Xdebug and run `ddev exec "XDEBUG_MODE=coverage composer test:coverage"`, because `ddev composer` always runs with `XDEBUG_MODE=off`.

The functional tests run on SQLite by default. Tests that need MySQL or MariaDB skip themselves there and run in CI.

## Check translations

CI runs `composer lint:translations` and installs the validator itself. To run it locally, install it temporarily and do not commit the change to `composer.json` and `composer.lock`:

```bash
ddev composer config allow-plugins.move-elevator/composer-translation-validator true
ddev composer require --dev move-elevator/typo3-translation-validator
ddev composer lint:translations
```

## TYPO3 Setup

For testing the extension, you need to set up the TYPO3 instances.

```bash
# Install all TYPO3 versions, which are supported by the extension
ddev install all

# Or install specific TYPO3 versions
ddev install 13
ddev install 14

# Open the overview page
ddev launch

# Run TYPO3 specific commands
ddev 13 composer install
ddev 14 composer install
ddev all typo3 database:updateschema
```

## Submit a pull request

After completing your work, **open a pull request** and provide a description of your changes. Ideally, your PR should reference an issue that explains the problem you are addressing.

All mentioned code quality tools will run automatically on every pull request. For more details, see the relevant [workflows][1].

[1]: .github/workflows
