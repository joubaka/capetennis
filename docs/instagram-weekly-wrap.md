# Verify the Weekly Wrap Instagram connection

## Check accented names in new graphics

If a ranking shows a box in place of ë, compare the input spelling with a
fresh local JPEG. The bundled KaTeX Sans Serif font lacks that glyph.
Normalize to NFC before measuring and drawing non-ASCII text with DejaVu Sans
in `app/Services/Marketing/InstagramWrapGraphic.php`. With isolated SQLite
(`DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`), run
`php vendor/bin/phpunit tests/Unit/InstagramWrapGraphicTest.php` to check
weekly and monthly output. This is a rendering check only. Leave saved
names and archived graphics unchanged.

## Connection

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

Monthly gainers require an eligible saved snapshot for the reporting Sunday.
The target baseline is one calendar month earlier, using the previous month’s
last day if needed. When that target cannot be used, the Instagram wrap chooses
the nearest saved date before the reporting Sunday whose latest build passes
the publication checks and matches the reporting model and policy. If two
dates are equally close, the earlier date takes precedence. The caption and
movers slides show the actual comparison dates, and the private review link
opens that exact range. Each boys’ or girls’ division with at least six eligible gainers
shows its five biggest increases. Red and Orange are grouped by ball pool.
Green/Yellow CTR uses the wrap’s U9–U13 divisions. If no division qualifies,
the wrap uses saved rankings as of the reporting Sunday or earlier, subject
to archive publication checks. The ratings slide shows the actual snapshot date.

Green/Yellow saved-rating lists retain comparable ratings and exclude suggested
ratings. The rankings caption and the public Instagram bio page explain why
there is no fixed event count and how recent, recorded singles results can help
players qualify.

Red and Orange saved-rating slides place eligible low-confidence suggestions in
score order within the same ball pool and boys’ or girls’ list. Each suggestion
is marked **(low confidence)** in its ranking row. Refresh an existing draft to
generate this layout from all eligible saved scores. The confidence marker
qualifies the suggestion wherever the slide is read, and the movers calculation
continues to require comparable ratings.

The private **21–27 December 2026** draft offers **View full Red and Orange
rankings** in a sidebar. Its paged boys’ and girls’ lists use the same score
ordering and confidence labels as the carousel and read the exact eligible
27 December snapshot. A failed eligibility check withholds the rankings.
Opening the sidebar does not edit or approve the draft.

### 14–20 December 2026 recalculation

If saved ratings cannot supply the wrap, the exact 20 December retrospective
artifact can supply a separately labelled set of rankings. After production
execution is authorized, prepare and validate it with the existing
`php artisan player-ratings:reconstruct 2026-12-20 --save` command. The saved
artifact lives privately and the original rating archives retain their identity.
Super Admin can open the historical draft and refresh its preview. The caption
and graphics show **Recalculated ratings as of 20 December**. This cutoff
recalculation only supplies rankings for the cutoff date.

The reference to the private artifact is checked again when serving graphics
and at approval. If the artifact or its publication evidence becomes
ineligible, generate a fresh review only after resolving the evidence issue.
Historical approval applies to this wrap only and excludes live entry promotions.

The local `WeeklyInstagramWrapTest` suite covers refresh feedback, the
rankings fallback and the publication checks. Live behavior requires
verification after deployment.

[Meta Unified Login documentation](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/)
