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
authorization boundary. The default scope is the authenticated user ID, or the
session ID for a guest. Guest routes must therefore use session middleware. A
guest request without a session fails closed instead of falling back to a
shared scope.

Custom scope resolvers are security controls. Never return a global scope unless
every caller in that scope is authorized to receive every other caller's stored
response. Reusing a key in a global scope can otherwise disclose another
caller's status, headers, and response body.

[private-reporting]: https://github.com/byrcsc/laravel-idempotency/security/advisories/new
