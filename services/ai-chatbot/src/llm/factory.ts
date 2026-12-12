import { config, assertLlmCredentials } from '../config.js';
import type { LLMProvider } from './types.js';
import { ClaudeProvider } from './claudeProvider.js';
import { OpenAiProvider } from './openaiProvider.js';

const DEFAULT_MODELS = {
  anthropic: 'claude-sonnet-5-5',
  openai: 'gpt-5',
} as const;

/**
 * Selects the LLM backend via the LLM_PROVIDER env var. This one switch is
 * the entire "swap provider" story — nothing else in the orchestrator knows
 * or cares which provider is behind the LLMProvider interface.
 *
 * `overrides` lets a caller get a second provider instance on the same
 * provider/credentials/base-url (e.g. a gateway account) but a different
 * model and token budget — see createTopicFilterProvider() below.
 */
export function createLlmProvider(overrides?: { model?: string; maxTokens?: number }): LLMProvider {
  assertLlmCredentials();

  const model = overrides?.model || config.llmModel;
  const maxTokens = overrides?.maxTokens ?? config.maxResponseTokens;

  if (config.llmProvider === 'anthropic') {
    return new ClaudeProvider({
      apiKey: config.anthropicApiKey,
      baseUrl: config.anthropicBaseUrl || undefined,
      model: model || DEFAULT_MODELS.anthropic,
      maxTokens,
    });
  }

  return new OpenAiProvider({
    apiKey: config.openaiApiKey,
    baseUrl: config.openaiBaseUrl || undefined,
    model: model || DEFAULT_MODELS.openai,
    maxTokens,
  });
}

/** Tiny — the classifier only ever needs to emit one word. */
const TOPIC_FILTER_MAX_TOKENS = 20;

/**
 * Builds the cheap classifier provider used to gate messages before they
 * reach the main model + MCP tool loop (see orchestrator/topicFilter.ts).
 * Returns undefined — filter disabled, every message is treated as
 * on-topic — unless TOPIC_FILTER_MODEL is configured. Reuses the main
 * provider's credentials/base URL, since a gateway account (e.g. Beget's AI
 * marketplace) typically covers many models under one key.
 */
export function createTopicFilterProvider(): LLMProvider | undefined {
  if (!config.topicFilterModel) return undefined;
  return createLlmProvider({ model: config.topicFilterModel, maxTokens: TOPIC_FILTER_MAX_TOKENS });
}
