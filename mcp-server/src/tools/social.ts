import { z } from 'zod';
import { dataField, defineTool, reviewUrl, type AnyTool } from './define.js';
import * as s from './schemas.js';
import { LaravelError } from '../laravel-client.js';

/** One platform's post inside create_social_posts (the shared fields of the call fill what a post leaves out). */
const platformPost = s.socialContentPayload.partial({ format: true }).extend({
  title: z.string().min(3).max(200).optional().describe('Reviewer title; default "<call title> — <Platform>".'),
});

const DEFAULT_FORMAT = { instagram: 'post', facebook: 'post', tiktok: 'video' } as const;

export const socialTools: AnyTool[] = [
  defineTool({
    name: 'get_social_accounts',
    title: 'Social accounts',
    description: 'Which social platforms (instagram, facebook, tiktok) are connected for publishing, the formats each accepts and whether media is required. Check it before drafting posts.',
    kind: 'read',
    input: {},
    run: (_args, ctx) => ctx.laravel.get('social/accounts'),
  }),
  defineTool({
    name: 'create_social_posts',
    title: 'Draft social posts',
    description:
      'Generate social media posts for one platform or several at once (instagram, facebook, tiktok) and send them to the marketer for approval. ' +
      'Write each post for its platform: Instagram = visual-first caption with up to 30 hashtags; Facebook = conversational text, optional link; ' +
      'TikTok = short hook-style text with a video or photos. Each post becomes its own suggestion; when a person approves it, it is PUBLISHED to that ' +
      'platform (at suggested_publish_at if given). Claude cannot approve or publish. Use real product image / video URLs (get_product_images) as media.',
    kind: 'write',
    input: {
      title: s.suggestionCommon.title,
      reasoning: s.suggestionCommon.reasoning,
      priority: s.suggestionCommon.priority,
      product_id: s.id.optional().describe('The product the posts promote (optional).'),
      media: s.socialMedia.optional().describe('Shared media for posts that do not set their own.'),
      campaign: z.string().max(120).optional(),
      suggested_publish_at: s.dateTime.optional(),
      posts: z
        .array(platformPost)
        .min(1)
        .max(3)
        .refine((p) => new Set(p.map((x) => x.platform)).size === p.length, 'One post per platform.')
        .describe('One entry per chosen platform.'),
      source_meta: s.suggestionCommon.source_meta,
    },
    run: async ({ posts, title, product_id, media, campaign, suggested_publish_at, source_meta, ...common }, ctx) => {
      const created: Record<string, unknown>[] = [];
      for (const { title: own, ...post } of posts) {
        const payload = {
          ...post,
          format: post.format ?? DEFAULT_FORMAT[post.platform],
          media: post.media ?? media,
          campaign: post.campaign ?? campaign,
          suggested_publish_at: post.suggested_publish_at ?? suggested_publish_at,
        };
        try {
          const result = await ctx.laravel.post('suggestions/social_content', {
            ...common,
            title: own ?? `${title} — ${post.platform[0]!.toUpperCase()}${post.platform.slice(1)}`.slice(0, 200),
            ...(product_id ? { target_entity_type: 'product', target_entity_id: product_id } : {}),
            payload: JSON.parse(JSON.stringify(payload)),
            source: 'mcp',
            source_meta: { ...(source_meta ?? {}), tool: 'create_social_posts' },
          });
          const id = dataField(result, 'id');
          created.push({ platform: post.platform, id, review_url: reviewUrl(ctx, `/marketer/suggestions/${String(id)}`, dataField(result, 'review_url')), warnings: result.warnings });
        } catch (err) {
          if (!(err instanceof LaravelError)) throw err;
          created.push({ platform: post.platform, error: err.toToolPayload() });
        }
      }
      const ok = created.filter((c) => !('error' in c)).length;
      return {
        result: { status: 201, data: created, meta: { created: ok, failed: created.length - ok }, warnings: [] },
        notes: [
          `${ok} of ${created.length} post(s) saved for review at ${ctx.panelUrl}/marketer/suggestions/social. ` +
            'A person approves each one there; approval publishes it. Claude cannot approve or publish. Give the owner these links.',
        ],
      };
    },
  }),
];
