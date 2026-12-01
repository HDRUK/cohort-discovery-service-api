# Integrated user identity

In integrated mode, CDS identifies a user only by the external system's user id, stored in `users.external_id`. The email is a profile field copied from the external system and is never used to find a user.

## Rules

1. The integrated JWT must carry a non-empty `user.id`. A token without one is refused.
2. The user is the row whose `external_id` matches. This applies to login (`/auth/callback/finalise`, in `IntegratedAuthenticationService`) and to API requests (the `DecodeJwt` middleware).
3. If no row matches, `finalise` creates the user with their `external_id`, unless another row already holds their email. In that case login is refused. `DecodeJwt` returns 404.
4. `finalise` keeps the stored name and email in step with the external system. An email that differs only in letter case is left alone, and one already held by another row is skipped and logged. API requests never change the email.
5. No code path changes a row's `external_id`.

## Refusals

`finalise` responds 403. A refusal is logged as a warning with local and external ids only, never emails, and needs someone to resolve the rows involved by hand.

## Rows without an external id

Users created before DP-838, or by the `admin-user:import` and `user:import-csv` commands, have no `external_id` and can't log in until one is set. Set it from the external system's user id before those users need access.
