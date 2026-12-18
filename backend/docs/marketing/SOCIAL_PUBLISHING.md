# Social publishing (Instagram, Facebook, TikTok)

Replaces the private social-media library, the Meta ad drafts and the AI Casting Studio (removed 2026-12-13).

## Flow
1. **Draft**: Claude (MCP) calls `get_social_accounts`, then `create_social_posts` with one post per chosen platform
   (or `create_social_post_suggestion` for one). Each post is a `social_content` suggestion (pending) in
   `/marketer/suggestions/social`.
2. **Review**: a marketer edits it there (caption per locale, hashtags, CTA, link, media URLs, format, publish time).
3. **Approve = publish**: a marketer with `ai_suggestions.approve` + `social.publish` (+ `ai_suggestions.apply`) approves it.
   `SuggestionController@approve` refuses it if the platform is not connected, otherwise approves and applies it.
   Applying creates a `social_posts` row and queues `PublishSocialPostJob` (delayed to `suggested_publish_at` if that is in the future).
4. **Track**: `/marketer/social/posts` shows status, permalink and error, with Retry for failed posts (`social.publish`).
   Reject = never published. There is no rollback: delete a live post on the platform itself.

## Connecting accounts
`/marketer/social/accounts` (`social.connect`), with a step-by-step guide per platform at `/marketer/social/guide/{platform}`
(text in `lang/*` under `marketing.social.guides`).
- **Facebook**: Page ID + a never-expiring System User token. Checked with Meta before saving; the Page token is kept, and the linked Instagram account is detected.
- **Instagram**: uses the Facebook connection (both fields may be left empty).
- **TikTok**: Login Kit OAuth. Client key / secret are saved, the browser goes to TikTok, `GET /marketer/social/tiktok/callback` exchanges the code
  (single-use `state`). Access tokens (24 h) are refreshed automatically from the refresh token.

Credentials live encrypted in `social_accounts.credentials` (`encrypted:array`). They are never rendered, never returned by the API and never logged.

## What each platform accepts (`SocialContentSuggestionType::check`)
| Platform | Formats | Media (public HTTPS URLs the platform downloads) |
|---|---|---|
| Facebook | post, video | none (text / link), photos, or one video |
| Instagram | post, carousel, reel, story | required; images must be JPEG |
| TikTok | video, post (photos) | required; the domain must be verified in the TikTok app |

A video is recognised by its extension (`.mp4`, `.mov`, `.m4v`).

## Code
- `App\Services\Social\SocialConnections`: connect / test / refresh / disconnect, Graph and TikTok HTTP.
- `App\Services\Social\SocialPublisher`: the publish calls per platform (Instagram and TikTok processing is polled, `config/social.php`).
- `App\Jobs\PublishSocialPostJob`: one try, atomic claim, so a post is never sent twice. Failures are stored on the row.
- API: `GET /api/internal/marketing/social/accounts` (`marketing:read`). Writes use `suggestions:write:social_content`.
- Health: `/admin/health/social` reports the last known state of the connected accounts.
- Tests: `tests/Feature/SocialPublishingTest.php`, `mcp-server/tests/tool-calls.test.ts`.
