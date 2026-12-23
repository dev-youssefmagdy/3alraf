# Image discovery

Admin → Catalog → **Image discovery** (`/admin/products/image-discovery`, permission `products.edit`). Finds better pictures of the
**same** product on the web, scores them against the current photo, and lets a person compare, preview and apply one. Free: no paid API.

## What it does

1. You pick a product and press **Start discovery** (also reachable from the product form → Images → *Image discovery*).
2. A run goes on the queue. Pictures appear in the gallery as they are scored (the page polls every 3 s).
3. **Compare & preview** opens the current photo and the candidate side by side with the score parts, size, source page and rights flag.
4. **Replace main photo** applies it. **Restore original photo** undoes it.

## Safety rules (enforced in `ImageDiscoveryService`)

| Rule | How |
|---|---|
| Never replaced automatically | The run only writes to `image_discovery_candidates`. Only `apply()` changes a product, and only the admin routes call it. |
| Approval required | Apply happens from the preview dialog; pictures with unknown rights need the "we are allowed to use this picture" checkbox (server-checked). |
| Original kept | The replaced image is detached, its files stay on the media disk, and its rows are stored in `candidates.backup`. `media:prune-orphans` skips them. Restore re-attaches it as the main image and removes the applied one. |
| Rights flagged | Every picture is `unknown`, `restricted` or `trusted`. `restricted` (stock sites in `restricted_domains`, or a watermark seen by the vision model) cannot be applied. `trusted` needs the page's domain in `IMAGE_DISCOVERY_TRUSTED_DOMAINS`. |
| Nothing else touched | Apply adds one image and sets it as main; no other product field changes. Both actions are in the activity log (`image_discovery.applied` / `.restored`) with source, rights flag and confirmation. |

Backups are kept until restored (no expiry). Variants are not covered: the tool replaces the product's main photo only.

## Architecture

Everything reuses existing parts:

| Need | Reused |
|---|---|
| Identify the product from its photo | `ProductAi\ProductIdentifier` (FreeLLMAPI vision): brand, name, model, size, search texts |
| Web image search | `ImagePicker\ImagePickerService::search` (`tools/image-picker`, Bing via `ddgs`) |
| Same-product similarity | `ImageSearch\EmbedderClient` (local `image-embedder`), cosine with the current photo |
| Downloads | `Support\Http\SafeImageFetcher` (SSRF-safe) |
| Import + backup | `ImagePickerService::import`, `ProductService::detachImages / restoreImages / setMainImage` |

New: `config/image_discovery.php`, tables `image_discoveries` + `image_discovery_candidates`, `Services/ImageDiscovery/{ImageDiscoveryService,ImageScorer}`,
`Jobs/DiscoverProductImagesJob`, `Admin\ImageDiscoveryController`, `Api\Marketing\ImageCandidateController`, view `admin/products/image-discovery`.

### The queue

A run is a chain of short jobs on the default queue, one `DiscoverProductImagesJob` per step, so each stays under the worker timeout (60 s)
and `retry_after` (90 s):

`identify` → `search` (one per query, max 3) → `collect` → `score` (one per picture, max 24) → `rank` → `judge` (one per top picture, max 6) → `finish`

A step is never retried. If one dies the run is marked `failed` and the pictures scored so far stay. The default supervisor worker
(`queue:work database`) runs it; no new worker is needed.

### Scoring

Each part is 0–100; the score is the weighted mean (`image_discovery.weights`) of the parts that could be measured.

| Part | Weight | Source |
|---|---|---|
| Same product | 40 | Embedder cosine (mapped like image search), averaged with the vision model's "exact same product" when it answered |
| Colour & material | 15 | Vision model, top 6 pictures only |
| Resolution | 15 | Short side ÷ 1200 px |
| Sharpness | 10 | Edge strength in a centre crop (GD heuristic) |
| Clean background | 10 | Share of near-white / transparent border pixels |
| Photo quality | 10 | Vision model, top 6 pictures only |

Dropped: pictures that cannot be downloaded, are not images, or are under 500 px.

Fails soft: without FreeLLMAPI the search uses the product name and the vision parts are missing; without the embedder the match part is
missing. The run says so in a note, and the card shows "Match not measured". **A high score without a match part says the picture is good,
not that it is the same product.**

## Reverse image search (Google Lens, Bing Visual Search) with Playwright MCP

A queue worker cannot drive Playwright MCP (it is an agent tool), and scraping Lens from the server is fragile and against its terms.
So reverse search is done by an agent session (Claude with the Playwright MCP and the 3alraf MCP), and what it finds goes through the same
scoring and the same gallery:

1. `get_product_images` (3alraf MCP) → the public address of the product's main photo.
2. Playwright MCP: open `https://lens.google.com/uploadbyurl?url=<photo address>` and/or
   `https://www.bing.com/images/search?view=detailv2&iss=sbi&q=imgurl:<photo address>`. If a consent page shows, decline non-essential
   cookies. If a CAPTCHA shows, stop and use the other engine: never try to get past it.
3. Open the result pages that show the **exact** product (same model, colour, material). Take the direct address of the large picture and
   the page address. Skip stock sites, watermarked pictures and marketplaces' user photos.
4. `submit_image_candidates` (3alraf MCP) with `product_id` and up to 24 `{image_url, page_url, title, origin: google_lens | bing_visual}`.
   API: `POST /api/internal/marketing/products/{id}/image-candidates`, scope `suggestions:write:product_update`.
5. Give the owner the returned `review_url`. The agent cannot apply anything.

The local photo must be reachable from the internet for step 2 (production media URLs are; a local dev copy is not).

## Configuration

| Key (`config/image_discovery.php`) | Default | Meaning |
|---|---|---|
| `max_candidates` (`IMAGE_DISCOVERY_MAX_CANDIDATES`) | 24 | Pictures downloaded and scored per run |
| `max_queries` | 3 | Web searches per run |
| `min_side` | 500 | Smaller pictures are dropped |
| `judge_top` (`IMAGE_DISCOVERY_JUDGE_TOP`) | 6 | Pictures the vision model compares (0 = off) |
| `restricted_domains` | stock sites, Pinterest | Never usable |
| `trusted_domains` (`IMAGE_DISCOVERY_TRUSTED_DOMAINS`) | empty | Comma list of brand / supplier sites whose pictures you may use |

Starting a run is throttled with `product-ai` (per admin).

## Deploy

`php artisan migrate` (adds the two tables), `npm run build` (the page uses new Tailwind classes), restart the queue worker, and rebuild
the MCP server (`mcp-server`: `npm run build`) for `submit_image_candidates`.

## Tests

`tests/Feature/ImageDiscoveryTest.php` (search script, downloads, embedder and vision model faked; sync queue) and the MCP server's
`tests/tools.test.ts`.
