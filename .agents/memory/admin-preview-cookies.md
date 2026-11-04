---
name: Administrator preview cookies
description: Preview proxy cookie rewriting and why CSRF cannot rely on SameSite alone.
---
The HTTPS preview proxy was observed rewriting the PHP session cookie from
`SameSite=Strict` at the local server to `SameSite=None` at the public preview URL.
Secure and HttpOnly remained present.

**Why:** This environment-specific behavior means application cookie configuration
does not fully describe the cookie a browser receives through preview.

**How to apply:** Keep explicit CSRF checks on every state-changing administrator
request, including login and logout. Verify both direct-server and proxied response
headers when diagnosing cookies; do not weaken CSRF based on configured SameSite.
