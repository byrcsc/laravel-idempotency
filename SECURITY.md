# Security policy

## Supported versions

Security fixes are released for the latest version only. Upgrade to the newest
release before reporting an issue.

## Reporting a vulnerability

Do not open a public issue. Report vulnerabilities through [GitHub private
vulnerability reporting][private-reporting].
Include a reproduction, affected versions, impact, and any suggested fix. The
report will be acknowledged and handled privately before a coordinated release.

## Trust boundary

Idempotency records can contain response data and must never cross an actor's
authorization boundary. The package's scoping and stored-response controls are
security features. Their precise guarantees are documented as those features
are implemented.

[private-reporting]: https://github.com/byrcsc/laravel-idempotency/security/advisories/new
