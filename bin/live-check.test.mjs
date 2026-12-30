import assert from "node:assert/strict";
import { test } from "node:test";

const answer = {
  id: "shop", orderId: "order", orders: [], parked: [], spans: [], metrics: {},
  settled: true, consistent: true,
  ledger: { chargedCents: 0, refundedCents: 0 },
  stock: { available: 20, oversold: 0 },
  bank: { rejected: 0 },
};

test("when nothing is parked within 45 seconds the check reports a failure instead of throwing", async (t) => {
  let clock = 0;
  const lines = [];
  const codes = [];
  t.mock.method(Date, "now", () => clock);
  t.mock.method(globalThis, "setTimeout", (resolve, ms) => {
    clock += ms;
    queueMicrotask(resolve);
  });
  t.mock.method(globalThis, "fetch", async () => ({ ok: true, json: async () => answer }));
  t.mock.method(console, "log", (line) => lines.push(line));
  t.mock.method(process, "exit", (code) => codes.push(code));

  await import("./live-check.mjs");

  assert.ok(clock >= 45_000);
  assert.ok(lines.includes("FAIL parked and retried: no message was parked within 45 s"));
  assert.deepEqual(codes, [1]);
});
