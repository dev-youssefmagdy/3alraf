# Social publishing (Instagram, Facebook, TikTok)

Replaces the private social-media library, the Meta ad drafts and the AI Casting Studio (removed 2026-12-13).

## Flow
1. **Draft**: Claude (MCP) calls `get_social_accounts`, then `create_social_posts` with one post per chosen platform
   (or `create_social_post_suggestion` for one). Each post is a `social_content` suggestion (pending) in
   `/marketer/suggestions/social`.
2. **Review**: a marketer edits it there (caption per locale, hashtags, CTA, link, media URLs, format, publish time).
3. **Approve = publish**: a marketer with `ai_suggestions.approve` + `social.publish` (+ `ai_suggestions.apply`) approves it.
   `SuggestionController@approve` refuses it if the platform is not connected, otherwise approves and applies it.
   Applying creates a `social_posts` row. Without a future `suggested_publish_at` it queues `PublishSocialPostJob` (publish now);
   with one, the row waits and `social:publish-due` sends it at that time (see Scheduled posts).
4. **Track**: `/marketer/social/posts` shows status, permalink and error, with Retry for failed posts (`social.publish`).
   `?platform=` and `?status=` narrow the list (the two selects above it), e.g. Instagram + failed = the posts to send again once the
   account is connected, or to post by hand from their suggestion page (caption, hashtags and media are there).
   Reject = never published. There is no rollback: delete a live post on the platform itself.

## Scheduled posts and the campaign import
- `social:publish-due` runs every 5 minutes (`routes/console.php`). It sends the `queued` posts whose `scheduled_at` has passed, oldest
  first, 3 per run. A scheduled post lives only in `social_posts`: there is no delayed queue job to lose.
- A post is sent once: `SocialPublisher::attempt` claims it (`queued | failed → publishing` in one UPDATE) before any call to the platform.
- Retries: a clear refusal by the platform (`SocialException` with an HTTP status below 500: nothing was posted) is tried again 15 minutes
  later, 3 tries in all, then `failed`. Any other error (dropped connection, timeout, a 5xx answer) may have posted, so the post is `failed`
  at once and a person checks the platform before Retry.
  A post left `publishing` for 30 minutes by a killed run is marked `failed` with that same advice.
- Guard (`SocialPublisher::blocked`): a post whose target product is not active or has no price, or whose target category is not active,
  is not sent. It stays `queued` (a `failed` post sent again with Retry goes back to `queued` too), the reason shows under its title in
  `/marketer/social/posts`, and it goes out on the first run after the page is live. The target is the suggestion's `target_entity_type`
  (`product` | `category`) + `target_entity_id`.
- `social:import-campaign {file} {--dry-run}`: bulk approval. The file is a JSON list of
  `{key, title, platform, format, caption{ar,en?}, hashtags[]?, cta?, link?, media[]?, media_brief?, campaign?, scheduled_at, product_id? | category_id?}`.
  `scheduled_at` is Cairo time and must be in the future. Each row becomes an applied suggestion + a scheduled post, approved in the name
  of the first active marketer-owner. `key` is the row's stable id: a second run updates the waiting post of that key (new version of the
  suggestion, still applied) and leaves a sent one alone; a post moved to a later time is not sent before it, even by a run that had
  already listed it. One invalid row stops the import before anything is written; nothing is deleted.
  Beyond `check()` it refuses a story / reel on Facebook or TikTok, a reel / video without exactly one video, and a Facebook post with
  media whose `link` is not in the caption (Facebook shows `link` only on posts without media).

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
- `App\Jobs\PublishSocialPostJob`: publish now (approval without a future time, Retry). One try; failures are stored on the row.
- `App\Console\Commands\PublishDueSocialPosts`, `App\Console\Commands\ImportSocialCampaign`: see Scheduled posts.
- API: `GET /api/internal/marketing/social/accounts` (`marketing:read`). Writes use `suggestions:write:social_content`.
- Health: `/admin/health/social` reports the last known state of the connected accounts.
- Tests: `tests/Feature/SocialPublishingTest.php`, `mcp-server/tests/tool-calls.test.ts`.
