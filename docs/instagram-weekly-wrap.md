# Verify the Weekly Wrap Instagram connection

Unified Login uses `graph.facebook.com`. Keep the account access token in the
deployment environment. Cape Tennis verifies the business portfolio, the
assigned Instagram ID and username, and access to the publishing limit before
it uploads media.

Set these deployment environment variables for the dedicated Instagram account:

- `INSTAGRAM_WRAP_LOGIN_MODE=unified`
- `INSTAGRAM_WRAP_BUSINESS_ID` to the expected Meta portfolio ID
- `INSTAGRAM_WRAP_ACCOUNT_ID` to the assigned professional account ID
- `INSTAGRAM_WRAP_USERNAME` to its Instagram username without `@`
- `INSTAGRAM_WRAP_API_VERSION` to the approved Graph API version
- `INSTAGRAM_WRAP_ACCESS_TOKEN` to the server-side Unified Login access token

After refreshing the application configuration, run
`php artisan marketing:instagram-verify`. It uses read-only Meta requests.
A successful check confirms account identity and publishing access. The
weekly job still creates drafts only, and publication requires approval of
the current draft in Super Admin.

## Refresh a draft and review quiet-week ratings

Use **Refresh draft** on the current Weekly Wrap. The page returns to the
draft controls and confirms whether the eligible content changed. If the
graphic looks identical, check the inline confirmation before trying again.

When there are no eligible gainers or the exact weekly snapshots cannot be
compared, the wrap uses saved rankings as of the reporting Sunday or earlier,
subject to the archive publication checks. The rating slide shows the actual
snapshot date. Red, Orange and Green/Yellow CTR use separate pools.

The local `WeeklyInstagramWrapTest` suite covers refresh feedback, the
rankings fallback and the publication checks. Live behavior requires
verification after deployment.

[Meta Unified Login documentation](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/)
