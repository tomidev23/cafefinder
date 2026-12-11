# Super Admin Two-Factor Authentication

Super Admin accounts require a TOTP authenticator in addition to the account password. The application uses the Pragmarx Google2FA implementation and produces the QR image locally; authenticator secrets are never sent to a third-party QR service.

## First enrollment

1. Provision an administrator with `php artisan cafefinder:provision-admin` and verify the email using the existing email-verification flow.
2. Sign in at `/admin/login` or the regular login page. Admin login always enters a short-lived pending state and does not honor remember-me.
3. Confirm the current password on the setup screen, scan the QR with a standards-compatible TOTP authenticator (or enter the manual key), then submit the current six-digit code and confirm the password again.
4. Save the recovery codes shown once in an approved secure password manager or other controlled offline store. Do not copy them into tickets, chat, logs, or shared storage.

## Normal sign-in and recovery codes

Enter the six-digit authenticator code after the password step. If the authenticator is unavailable, use one recovery code; each recovery code is consumed once. An administrator can regenerate the recovery-code set from Account Security after confirming the current password and a fresh TOTP. Regeneration invalidates all previous codes and prior authenticated sessions. Plaintext recovery codes cannot be retrieved later.

## Lost authenticator and recovery codes

An operator with trusted server access runs `php artisan cafefinder:recover-admin-2fa exact-admin@example.test`, reviews the displayed administrator and verified operating-system identity, and confirms the operation. The command resets the TOTP credential, revokes database-backed sessions and remember-me state, records an audit event with a null platform actor and the verified OS operator identity, then requires password login and fresh enrollment. Never invoke the command on an untrusted host or use an arbitrary actor identity.

## Deployment and backups

- Apply the additive credential migration to the deployment database before enabling the new application code. This repository change has only been exercised against disposable test databases; it has not migrated an active database.
- Protect database backups and `APP_KEY` backups under separate, restricted access controls. The TOTP secret is encrypted using Laravel's application encryption key; losing `APP_KEY` makes existing secrets undecryptable. If the database remains intact, use the server CLI recovery procedure for affected administrators and require reenrollment.
- Test restore procedures with both the database and the matching `APP_KEY`. Treat backup copies of the encrypted secret and recovery hashes as security-sensitive.
- Roll back application code only to a release that retains the mandatory 2FA checks. Do not roll back to pre-2FA authentication code. Dropping `admin_two_factor_credentials` removes secrets, anti-replay state, and recovery hashes and can remove the authentication requirement; never run that down migration in production without a separately approved recovery plan.
- Before production, require the full SQLite and disposable MariaDB suites, concurrency checks, deployment review, operator runbook validation, and a tested recovery exercise.
