import { z } from 'zod';
import { dataField, defineTool, type AnyTool } from './define.js';
import { id, paging, range, search } from './schemas.js';

/**
 * AI department: agent profiles, run history and business memory (Laravel config/ai_department.php).
 * These tools store notes and history only. They change no store content and cannot approve, apply or publish anything.
 */
const agent = z
  .enum(['orchestrator', 'market_intelligence', 'marketing_strategist', 'creative_director', 'sales_offers', 'customer_insights'])
  .describe('Agent key from list_ai_agents.');

const kind = z
  .enum(['brand_guideline', 'owner_preference', 'campaign_feedback', 'promotion_history', 'market_report', 'content_calendar', 'asset_note', 'note'])
  .describe('What the note is about.');

type Query = Record<string, string | number | boolean | undefined>;

export const departmentTools: AnyTool[] = [
  defineTool({
    name: 'list_ai_agents',
    title: 'AI department agents',
    description:
      'The agents of the 3alraf AI department (orchestrator, market intelligence, marketing strategist, creative director, sales & offers, ' +
      'customer insights): whether each is switched on, its tool list, daily run limit and runs today. Call it first to choose the agent for a request.',
    kind: 'read',
    input: {},
    run: (_a, ctx) => ctx.laravel.get('agents'),
  }),
  defineTool({
    name: 'start_agent_run',
    title: 'Start an agent run',
    description:
      'Start working as one AI department agent. Returns the run id, the instructions the owner wrote for that agent, its tool list, and the brand ' +
      'guidelines and owner preferences from business memory. Call it before doing the work of a request, and finish_agent_run when done. ' +
      'Refused when the agent is switched off or reached its daily limit.',
    kind: 'write',
    input: {
      agent,
      request: z.string().min(3).max(500).describe('The owner request this run answers, in one or two sentences.'),
    },
    run: async (args, ctx) => {
      const result = await ctx.laravel.post('agent-runs', args);
      const profile = dataField(result, 'agent') as { instructions?: unknown; tools?: unknown } | undefined;
      const tools = Array.isArray(profile?.tools) ? profile.tools.join(', ') : '';
      return {
        result,
        // The instructions are written by the store owner in the marketer panel, so they are delivered as server text, not as store data.
        notes: [
          `Agent instructions set by the store owner for "${args.agent}":\n${typeof profile?.instructions === 'string' ? profile.instructions : ''}`,
          `Tools this agent should use: ${tools}. Call finish_agent_run with run_id ${String(dataField(result, 'run_id'))} when the work ends, also when it fails.`,
        ],
      };
    },
  }),
  defineTool({
    name: 'finish_agent_run',
    title: 'Finish an agent run',
    description: 'Close a run opened with start_agent_run: how it ended, a short summary for the owner, the tools used and the error if it failed. It appears in the panel under AI department → Activity.',
    kind: 'write',
    input: {
      run_id: id,
      status: z.enum(['succeeded', 'failed']),
      summary: z.string().max(5000).optional().describe('What was done and what the owner should look at.'),
      tools: z.array(z.string().max(80)).max(60).optional().describe('Names of the tools the run called.'),
      error: z.string().max(500).optional().describe('Why it failed.'),
    },
    run: ({ run_id, ...body }, ctx) => ctx.laravel.post(`agent-runs/${run_id}/finish`, body),
  }),
  defineTool({
    name: 'get_agent_run_history',
    title: 'Agent run history',
    description: 'Past AI department runs, newest first: agent, request, status, summary, tools and error. Filter by agent, status and date.',
    kind: 'read',
    input: { agent: agent.optional(), status: z.enum(['started', 'succeeded', 'failed']).optional(), ...range, ...paging },
    run: (args, ctx) => ctx.laravel.get('agent-runs', args as Query),
  }),
  defineTool({
    name: 'search_business_memory',
    title: 'Search business memory',
    description:
      'What the business already decided and learned, kept between conversations: brand guidelines, owner preferences, feedback on approved and ' +
      'rejected campaigns, promotion history, market reports, content calendar notes and asset notes. Filter by kind, date and text. ' +
      'Check it before proposing a campaign or an offer.',
    kind: 'read',
    input: { kind: kind.optional(), search: search.optional().describe('Text in the title or body.'), ...range, ...paging },
    run: (args, ctx) => ctx.laravel.get('memory', args as Query),
  }),
  defineTool({
    name: 'save_business_memory',
    title: 'Save to business memory',
    description:
      'Save a lasting note to business memory so later conversations can find it: an owner preference or feedback, a finished market report ' +
      '(put the source links in `data.sources`), a promotion result, a calendar decision. It is a note only and changes nothing in the store.',
    kind: 'write',
    input: {
      kind,
      title: z.string().min(3).max(200),
      body: z.string().min(1).max(20000).describe('The note itself. For a market report: findings, confidence, implications, recommended actions, limitations.'),
      data: z.record(z.string(), z.unknown()).optional().describe('Structured extras, e.g. { "sources": ["https://..."], "confidence": "medium" }.'),
      occurred_on: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'must be YYYY-MM-DD').optional().describe('The date the note is about. Default: today.'),
    },
    run: (args, ctx) => ctx.laravel.post('memory', args),
  }),
];
