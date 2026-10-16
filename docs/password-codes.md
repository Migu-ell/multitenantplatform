# Email codes for tenant password resets

Latest 14 October observation: the operator configured the hosted Gmail sender.
Read-only loaded settings confirm Gmail SMTP/587, credentials present and a valid
From address matching the authenticated account. The user reports a real OTP
arrived in Spam. Delivery is observed; Inbox placement and completed password
change are still unconfirmed. The local graceful-error patch remains undeployed.

14 October hosted diagnosis: password-change code requests fail because the
hosted SMTP host/credentials and From address were left blank. The exception
confirms a missing sender; the local sender setup below did not activate hosted
mail. A safe failure-handling patch is tested locally but not deployed.
See [evidence](audits/2026-10-14-password-code-error/README.md) and
[private-value operator setup](audits/2026-10-14-password-code-error/operator-steps.md).
No coordinator password mutation occurred. The successful delivery observation
above supersedes the initial pending sender setup.

Updated 10 October 2026, Asia/Manila. The implementation uses Laravel Notifications and the configured Laravel mail transport. The MTP Gmail SMTP sender is now active locally and its authenticated connection passed. Inbox delivery has not yet been observed; no test message was sent by this setup task. Hosted mail configuration is unchanged.

10 October activation: after the user saved the App Password privately, local
MAIL_MAILER was changed to smtp and only laravel.test was recreated to load the
new environment. MySQL/Redis and fixtures were retained. A blank MAIL_URL is
normalized to null so Laravel preserves the configured SMTP transport.
check-mail-connection.php authenticated with Gmail and disconnected without
sending a message. No secret was displayed, stored in public docs, or uploaded.

Earlier 10 October sender preparation: the user has created the MTP Gmail account. Its
username/From address and SMTP host/port are prepared in the ignored local
.env.browser file. At that checkpoint MAIL_PASSWORD was empty and the array
mailer was retained. The activation recorded above supersedes that checkpoint.

## Shop workflows

An owner who forgot the password opens Forgot password on the shop login page, enters the registered shop-admin email, then supplies its six-digit code and a new confirmed password. Unknown or staff addresses get the same generic response and no staff code is sent. Old tenant reset-link tokens cannot bypass this code flow.

A signed-in shop admin opens Profile → Change password, confirms the current password to request a code, then verifies the code and new password. Success signs that admin out so the new password is used at the next login.

For staff, open Staff → Edit → Reset password. The code goes only to the signed-in shop admin's persisted email, never to the staff address. Enter it together with the new confirmed staff password. Staff metadata editing no longer accepts a password. Staff accounts ask the shop admin for a reset rather than using self-service recovery.

Changing the shop admin's email requires a separate code sent to the current email, bound to the proposed replacement address. This prevents changing the delivery address first to bypass password-reset verification.

## Code and session behavior

Codes are cryptographically generated six-digit strings, including possible leading zeros. Redis keeps only a keyed digest and bound account state; no plaintext code is returned by the app or saved as old form input. Codes last ten minutes, have five wrong guesses, and are single-use. Resends require 60 seconds and replace the earlier code. Each approver has a rolling ten-send limit per hour across account actions. Routes also limit requests.

Each challenge binds the tenant, target, admin, purpose, email/password/role/active state, and any proposed email. Cache locks and tenant row locks protect verification and consumption. Mail or cache failures cannot change a password. Log mailers, including a failover with a log destination, are refused for security codes.

Password reset rotates remember tokens and causes older authenticated sessions to sign in again. Sessions created before this session check also need one new login. The offline owner key remains tenant/user based, so queued POS sales are preserved. After reset, sign in as the same account with its new password to replay pending sales. Session expiry/reset does not perform explicit device logout cleanup.

No schema migration was required. New accounts can still receive an initial password when created; OTP applies to changing/resetting existing passwords. Super Admin's central broker behavior is unchanged.

## Sender setup and provider changes

[.env.mail.example](../.env.mail.example) contains a blank sender configuration. Do not copy it over an existing environment file. Keep the current array test mailer while the MTP Gmail account is being created; array mail is in-memory and does not deliver to an inbox or provide a persistent development inbox.

When ready, set the local/hosted private mail environment values to SMTP, smtp.gmail.com, port 587, the MTP Gmail sender address, and its Google App Password. Use that same address for the From field. Keep the password only in the private environment file. The browser stack exports .env.browser; its container environment must be refreshed through the existing Compose/Sail workflow after configuration changes. Refresh Laravel configuration and long-running workers too where applicable. Configure and test hosted mail only as part of an explicitly authorized hosted release.

Gmail requires an eligible account with 2-Step Verification and an App Password; organizational accounts may impose different restrictions. [Google setup](https://support.google.com/mail/answer/185833?hl=en), [SMTP settings](https://support.google.com/mail/answer/7104828?hl=en-uk).

The OTP notification uses the default mailer in config/mail.php. Changing SMTP provider normally changes credentials/settings only. Supported API mail drivers may need a transport package, config/services.php entries, and sender/domain verification. Changing provider requires refreshed configuration and a delivery check; it is not an automatic guarantee of inbox delivery. SMS/Twilio would require its own notification channel and recipient policy. [Laravel mail](https://laravel.com/framework/docs/13.x/mail), [Laravel notifications](https://laravel.com/framework/docs/13.x/notifications).

See [verification evidence](audits/2026-10-09-password-codes/README.md). Actual delivery, spam placement and recovery on the shop's designated PC remain unverified until a sender is configured.
