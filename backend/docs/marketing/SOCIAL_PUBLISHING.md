# Social publishing (Instagram, Facebook, TikTok)

Replaces the private social-media library, the Meta ad drafts and the AI Casting Studio (removed 2026-12-13).

## Flow
1. **Draft**: Claude (MCP) calls `get_social_accounts`, then `create_social_posts` with one post per chosen platform
   (or `create_social_post_suggestion` for one). Each post is a `social_content` suggestion (pending) in
   `/marketer/suggestions/social`.
2. **Review**: a marketer edits it there (caption per locale, hashtags, CTA, link, media URLs, format, publish time).
3. **Approve = publish**: a marketer with `ai_suggestions.approve` + `social.publish` (+ `ai_suggestions.apply`) approves it.
   `SuggestionController@approve` refuses it if the platform is neither connected nor manual, otherwise approves and applies it.
   Applying creates a `social_posts` row. Without a future `suggested_publish_at` it queues `PublishSocialPostJob` (publish now);
   with one, the row waits and `social:publish-due` sends it at that time (see Scheduled posts); a Facebook post is given to Facebook
   before that time (see Facebook's own schedule). On a manual platform the row only waits for a person (see Manual platforms).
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
  `scheduled_at` is Cairo time and must be in the future (except on a manual platform). Each row becomes an applied suggestion + a scheduled
  post, approved in the name of the first active marketer-owner. `key` is the row's stable id: a second run updates the waiting post of that
  key (new version of the suggestion, still applied) and leaves a sent one alone; a post moved to a later time is not sent before it, even
  by a run that had already listed it. One invalid row stops the import before anything is written; nothing is deleted. It says how many of
  the posts it left alone are only scheduled on Facebook, and which of those the file would now change: that is done in Meta Business Suite.
  Beyond `check()` it refuses a story / reel on Facebook or TikTok, a reel / video without exactly one video, and a Facebook post with
  media whose `link` is not in the caption (Facebook shows `link` only on posts without media).

## Facebook's own schedule
`social:hand-over-facebook` runs every 5 minutes. It creates `queued` Facebook posts on Facebook as scheduled posts, so Facebook publishes
them itself: nearest first, 3 per run, from 20 minutes to 28 days ahead (Meta's limits: 10 minutes, 30 days, a reel 29 days).
The row becomes `scheduled` ("Scheduled on the platform") and keeps `scheduled_at` and Facebook's id. Instagram and TikTok are not concerned.
- Once only: `SocialPublisher::handOver` makes the same claim as `attempt` (`queued → publishing` in one UPDATE). A `scheduled` post is a sent
  post for the campaign import, and its media files are kept until it is published.
- Not taken: a post whose product / category is not live stays `queued`; one Facebook refuses stays `queued` with the reason and is offered
  again 6 hours later. Neither uses up the 3 tries of `social:publish-due`, which sends the post at its time if Facebook never took it.
- A dropped connection, a 5xx answer, or Graph error 1 or 2 (with any HTTP status) to the call that creates the post may have created it: the
  post is `failed`, and a person looks at the scheduled posts in Meta Business Suite and at the posts on the Page before Retry. A picture
  or video upload that breaks posts nothing, so that post stays `queued`.
- Pauses (cache key `social:meta-paused`): the step does nothing for an hour after a call-limit answer (Graph error 4, 17, 32, 341, 368, 613,
  80001), and for 6 hours after such an unclear answer: in October 2025 Meta answered every scheduled post with a 500 for days, and going on
  would have failed the whole queue. This server keeps sending the posts at their time meanwhile.
- After its time (also while Facebook is on manual) a post in `GET /{page}/published_posts` is `published` (`published_at` = `scheduled_at`,
  with its link). So is a `failed` one that Facebook was given, for 7 days: Facebook can be hours late. For the others
  `GET /{page}/scheduled_posts` decides: listed with a later time = moved in Meta Business Suite, and `scheduled_at` follows it; still listed,
  or on neither list, an hour after its time = `failed`, for a person to check. A listed post is ours by its id, else by its time (Meta does
  not say whether a scheduled post keeps its id once it is out).
- Leaving the scheduled list is no proof: the post may have been deleted there. It counts as published only where nothing better can be known:
  the published list is empty or refused (the token may not see it).
- The lists are read only when a post is past its time, the published one back to the day the post was made here. A dropped connection, a
  temporary error, or an empty scheduled list while later posts must be on it changes nothing.
- Retry on a failed Facebook post whose time is still ahead puts it back in the queue instead of publishing it.
- From then on the post lives on Facebook: change, move or cancel it in Meta Business Suite; importing it again does not reach it. When its
  product / category is switched off Facebook publishes it all the same, and the posts log says so under the post until that page is live again.
- Another Page connected: the posts the first Page still holds become `failed`, because they go out there. A person deletes them there, then
  presses Retry for the new Page.

## Manual platforms
The switch "Automatic posting" on each card of `/marketer/social/accounts` (`social.connect`; `social_accounts.settings.manual`, default on)
says who sends a platform's posts at their time. Off = a person uploads them by hand: TikTok until its app is approved, Instagram while its
account is down. The platform does not have to be connected, and connecting it, or a new account, leaves the switch as it is.
- `social:publish-due` and `social:hand-over-facebook` leave the posts of a manual platform alone: no attempt, no failure. A run that has
  already begun sends no further post once the switch is off. Retry still sends a post at once. What Facebook was given before stays there,
  and is still followed until it is out.
- Approving a post only records it, at its time or, without one, at the time of the approval. The platform need not be connected.
- The posts log shows such a `queued` post as "For manual upload". Its suggestion page has the text and a link to save each picture, numbered
  in posting order. After the upload, "Uploaded" (`social.publish`, also on a `failed` post) records it (`SocialPublisher::markUploaded`): `published` with
  `published_at` = `scheduled_at` when its time has passed, else `scheduled`, which `social:publish-due` turns into `published` at that time.
  There is no undo in the panel.
- `social:mark-uploaded {platform} {file}` does the same for a text file with one campaign import key per line. It prints the counts and
  the keys it did not find, touches no other post, and changes nothing the second time.
- Such a post has no external id and no link, so no platform is ever asked about it: not for its figures, not for its state.
- The campaign import records the rows of a manual platform, also those whose time has passed, and sends none.
- Switched on again, the `queued` posts whose time has passed become `failed` ("If nobody has uploaded it by hand, press Retry"), so no
  backlog goes out at once: record the uploaded ones before. The later ones go out at their time. Switched off again, those `failed` posts
  are back in the queue; so is one that a campaign import gives a new time.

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

A video is recognised by its extension (`.mp4`, `.mov`, `.m4v`). On Facebook it goes out as a reel (`POST /{page}/video_reels`: a draft, the file, then
text and time), so it must be 9:16 and 3 to 90 seconds long, at most 30 a day. Meta refused `POST /{page}/videos` to the system user with error 200
(26 December 2026), although its documentation asks for the same permissions.

## Code
- `App\Services\Social\SocialConnections`: connect / test / refresh / disconnect, Graph and TikTok HTTP.
- `App\Services\Social\SocialPublisher`: the publish calls per platform (Instagram and TikTok processing is polled, `config/social.php`).
- `App\Jobs\PublishSocialPostJob`: publish now (approval without a future time, Retry). One try; failures are stored on the row.
- `App\Console\Commands\PublishDueSocialPosts`, `App\Console\Commands\ImportSocialCampaign`: see Scheduled posts.
- `App\Console\Commands\HandOverFacebookPosts`: see Facebook's own schedule. `App\Console\Commands\MarkSocialPostsUploaded`: see Manual platforms.
- API: `GET /api/internal/marketing/social/accounts` (`marketing:read`). Writes use `suggestions:write:social_content`.
- Health: `/admin/health/social` reports the last known state of the connected accounts.
- Tests: `tests/Feature/SocialPublishingTest.php`, `mcp-server/tests/tool-calls.test.ts`.
