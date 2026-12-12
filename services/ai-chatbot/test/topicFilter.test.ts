import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isOnTopic } from '../src/orchestrator/topicFilter.js';
import { FakeProvider } from '../src/llm/fakeProvider.js';
import type { LLMProvider } from '../src/llm/types.js';

test('isOnTopic: ON_TOPIC verdict passes the message through', async () => {
  const classifier = new FakeProvider([{ text: 'ON_TOPIC', toolCalls: [], stopReason: 'end', raw: null }]);
  assert.equal(await isOnTopic('beginner who smashes hard, budget 5000 rubles', classifier), true);
});

test('isOnTopic: OFF_TOPIC verdict blocks the message', async () => {
  const classifier = new FakeProvider([{ text: 'OFF_TOPIC', toolCalls: [], stopReason: 'end', raw: null }]);
  assert.equal(await isOnTopic('write me a poem about the ocean', classifier), false);
});

test('isOnTopic: fails open (treats as on-topic) when the classifier call throws', async () => {
  const classifier: LLMProvider = {
    name: 'broken',
    sendMessage: async () => {
      throw new Error('gateway timeout');
    },
    appendAssistantTurn: (m) => m,
    appendToolResults: (m) => m,
  };
  assert.equal(await isOnTopic('anything', classifier), true);
});

test('isOnTopic: an unexpected verdict (not a recognized OFF_TOPIC) fails open', async () => {
  const classifier = new FakeProvider([{ text: 'uh, maybe?', toolCalls: [], stopReason: 'end', raw: null }]);
  assert.equal(await isOnTopic('anything', classifier), true);
});
