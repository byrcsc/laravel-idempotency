# Contributing

Contributions are welcome when they fit the package scope described in the
README. Discuss substantial changes before investing in an implementation.

## Setup

Fork and clone the repository, then install its dependencies:

```bash
composer install
```

## Checks

Run all three checks before opening a pull request:

```bash
composer test
composer analyse
composer format
```

Pull requests should stay focused, include tests for changed behaviour, and
update documentation whenever the public API changes. Bug reports must include
a minimal reproduction. Usage questions and feature proposals belong in
[Discussions](https://github.com/byrcsc/laravel-idempotency/discussions).
