import { z } from 'zod';
import { defineTool, type AnyTool } from './define.js';

/**
 * Image discovery (backend/docs/IMAGE_DISCOVERY.md). Pictures found by reverse image search in a browser are only queued for scoring;
 * a person compares them with the current photo and applies one in Admin > Image discovery.
 */
export const imageDiscoveryTools: AnyTool[] = [
  defineTool({
    name: 'submit_image_candidates',
    title: 'Submit product image candidates',
    description:
      'Send pictures of the EXACT same product (same model, colour and material, not merely similar) that you found by reverse image search ' +
      '(Google Lens, Bing Visual Search) for scoring. Give the direct picture address and the page it is on. ' +
      'Nothing changes in the store: the pictures are downloaded, scored against the current photo and shown in Admin > Image discovery, ' +
      'where a person compares, confirms usage rights and applies one. Do not send stock-site or watermarked pictures. Returns the review link.',
    kind: 'write',
    input: {
      product_id: z.number().int().min(1),
      candidates: z
        .array(
          z.object({
            image_url: z.string().url().max(2048).describe('Direct address of the picture file.'),
            page_url: z.string().url().max(2048).optional().describe('The page the picture is on (shown as its source, used for the rights flag).'),
            title: z.string().max(300).optional(),
            origin: z.enum(['google_lens', 'bing_visual', 'other']).optional(),
          }),
        )
        .min(1)
        .max(24),
    },
    run: ({ product_id, candidates }, ctx) => ctx.laravel.post(`products/${product_id}/image-candidates`, { candidates }),
  }),
];
