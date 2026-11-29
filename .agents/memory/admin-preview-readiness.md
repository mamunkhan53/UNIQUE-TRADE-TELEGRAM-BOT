---
name: Administrator preview readiness
description: Distinguishing a healthy PHP response from failed managed preview readiness.
---
The managed preview has reported startup failure even while the PHP server repeatedly returned HTTP 200 for its `GET /` probes on the configured port. A temporary run of the same command also served the login page through the shared proxy and rendered successfully in a screenshot.

**Why:** Repeated redirect, method, and artifact-environment hypotheses did not resolve the mismatch. Temporary request-status diagnostics established that the managed PHP process itself returned 200.

**How to apply:** Do not assume this particular startup error proves an application exception or missing schema. Inspect actual request status and the managed workflow before changing authentication or database behavior. If the mismatch persists, report the evidence for platform troubleshooting rather than repeatedly restarting or leaving an unmanaged server running. The diagnostic instrumentation was removed.
