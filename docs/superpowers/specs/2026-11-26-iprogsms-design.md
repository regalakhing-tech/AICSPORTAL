# iProgSMS replacement

Replace the three PhilSMS transports (signup OTP, password-reset OTP, and PSWDO notices) with a shared server-side iProgSMS client. The user selected this provider and supplied its endpoint and API token.

The client posts JSON to `https://www.iprogsms.com/api/v1/sms_messages`, using `IPROGSMS_API_TOKEN` and optional route `IPROGSMS_SMS_PROVIDER` (0 by default). Tokens stay in environment variables or the ignored local secrets file. Phone numbers are normalized to Philippine `639XXXXXXXXX` format. No automatic retries or cross-provider fallback are used, since a timeout can follow a successful queue submission.

An HTTP success is insufficient: require the documented API success status and a message ID. Return `queued` rather than claim handset delivery. Reject invalid JSON, missing IDs, transport failures, and provider errors; redact credentials from errors. Store signup OTP attempts only after the provider accepts the message, preserving existing application-generated OTP verification and cooldown rules.

Keep application and scheduling behavior intact. Test payloads and provider responses without live sends, run relevant existing regressions, configure the supplied key on Railway, deploy, and perform one authorized test to John Kenneth Diana's registered number. Shared sender support for Globe/TM and DITO is subject to iProgSMS account verification; Smart/TNT requires an approved custom route.
