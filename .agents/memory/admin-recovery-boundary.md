---
name: Administrator recovery trust boundary
description: Why complete administrator recovery requires a verified operator rather than public email delivery.
---
Keep complete administrator recovery behind a trusted server operator who verifies
identity through an independent organizational channel. Do not turn possession of
an email address into recovery authorization.

**Why:** No verified outbound recovery-delivery channel or organizational identity
provider was available when MFA was introduced. A public reset mechanism would
invent a trust relationship the product has not established.

**How to apply:** Any future self-service recovery feature must first establish
verified delivery and identity proofing, retain session/factor revocation, and avoid
weakening the operator recovery boundary merely for convenience.
