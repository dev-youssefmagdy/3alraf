import type { AnyTool } from './define.js';
import { departmentTools } from './department.js';
import { embeddingTools } from './embeddings.js';
import { imageDiscoveryTools } from './image-discovery.js';
import { purchaseTools } from './purchases.js';
import { readTools } from './read.js';
import { socialTools } from './social.js';
import { suggestionTools } from './suggestions.js';

export const ALL_TOOLS: AnyTool[] = [...readTools, ...suggestionTools, ...socialTools, ...embeddingTools, ...departmentTools, ...purchaseTools, ...imageDiscoveryTools];
