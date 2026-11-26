# Signup OTP reliability

The user requested Claude terminal debugging and clearer signup OTP behavior. A read-only Claude review uses sanitized copies. Live investigation found successful signup queue submissions, including an end-to-end request to Kenneth's registered number; recent user attempts include a different last digit. Provider completion does not establish handset receipt.

Preserve the current iProgSMS transport, app-generated codes, verified-ID gate, and per-attempt/per-phone session isolation. Require an existing, unexpired six-digit OTP at signup. Keep code validity at 300 seconds and use a separate 60-second resend cooldown. Display the exact destination prominently, distinguish queue acceptance from delivery, render errors as text, prevent simultaneous sends, and ignore stale responses after the phone or signup attempt changes. Keep the existing visual style with accessible inline feedback.

1. Add failing HTTP signup-gate and Node OTP UI tests without real sends or database writes.
2. Correct backend verification and timing, then update recipient display and OTP feedback. Keep the attempt across reloads, reject GET sends, cap wrong-code attempts, and preserve verification for codes that arrive after an unconfirmed send.
3. Run OTP, signup-ID, provider-client and message-format regressions, and incorporate Claude's findings.
4. Push the reviewed change to GitHub and deploy the exact commit on Railway. Verify the running files, signup rejection without OTP, and public page. A real signup OTP test has already been queued to the authorized registered number; check its provider status without sending repeatedly.
