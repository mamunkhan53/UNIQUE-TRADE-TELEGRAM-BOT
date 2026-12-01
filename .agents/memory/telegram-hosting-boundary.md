---
name: Telegram hosting boundary
description: Why webhook-driven message processing is used on Autoscale and how acknowledgement affects retries.
---
Keep Telegram reply processing inside authenticated webhook requests on Autoscale; do not depend on a detached process surviving after the HTTP response or an idle background loop receiving CPU.

**Why:** A configured token and webhook URL did not register the webhook or run the queue worker. Registration and actual message processing are separate activation steps, and the current hosting model is request-driven.

**How to apply:** Preserve the durable inbox/outbox and bounded worker processing. Pending work must retain a retry path. Never automatically resend an ambiguous Telegram send: Telegram has no application-supplied send idempotency key. Terminal failed or uncertain outcomes need operator review. A scheduler is a separate infrastructure decision, not something implicitly provided by publishing the web service.
