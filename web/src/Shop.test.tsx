import { act } from "react";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { Faults, Snapshot, TimelineEvent, Order, ParkedMessage, Span, Burst } from "./contract.ts";
import { Shop } from "./Shop.tsx";
import { SHOP_KEY } from "./useShop.ts";

import { detect, type Mission } from "./missions.ts";
import { sample, depth, stalled } from "./series.ts";
import { waterfall } from "./trace.ts";

const metrics = { queued: 0, delayed: 0, running: 0, finished: 0, failed: 0, waitP50Ms: null, waitP95Ms: null };

const defaults: Faults = {
  down: { inventory: false, payment: false, shipping: false },
  bankTimeout: false, atomicStock: true, breaker: true, admission: false, parking: false, consumers: 1,
  duplicates: false, slow: false, deduplication: true,
};

function snapshot(changes: Partial<Snapshot> = {}): Snapshot {
  return {
    id: "store", faults: defaults, cursor: 0, events: [], orders: [],
    consistent: true, settled: true,
    product: { currency: "PLN", priceCents: 1500 },
    stock: { initial: 10, available: 10, reserved: 0, sold: 0, oversold: 0 },
    metrics: { ordering: metrics, inventory: metrics, shipping: metrics, payment: metrics },
    bank: { state: "closed", rejected: 0, calls: 0, lostMs: 0 }, bursts: [], parked: [],
    ledger: { chargedCents: 0, refundedCents: 0, expectedCents: 0 },
    ...changes,
  };
}

function event(seq: number, kind: TimelineEvent["kind"]): TimelineEvent {
  return {
    seq, kind, at: "2026-01-01", service: "payment", target: null, message: "ChargePayment",
    messageId: "m", orderId: "o", orderNumber: 1, attempt: 2,
    delayMs: kind === "retry_scheduled" ? 1500 : null, status: null,
  };
}

const api = vi.fn<typeof fetch>();
let host: HTMLDivElement;
let root: Root;

function respond(body: unknown, status = 200) {
  api.mockResolvedValueOnce(new Response(JSON.stringify(body), {
    status, headers: { "Retry-After": "3" },
  }));
}

async function tick(ms: number) {
  await act(async () => { await vi.advanceTimersByTimeAsync(ms); });
}

async function open(data = snapshot()) {
  respond(data, 201);
  act(() => root.render(<Shop lang="en" />));
  await tick(0);
}

function button(name: string) {
  const match = [...host.querySelectorAll("button")].find(node => node.textContent?.startsWith(name) || node.querySelector("strong")?.textContent === name);
  if (!match) throw new Error(name);
  return match;
}

async function click(name: string) {
  await act(async () => { button(name).click(); });
}

function writes() {
  return api.mock.calls.flatMap(([url, options]) => options?.body ?
    [[options.method, url, JSON.parse(String(options.body))]] : []);
}

beforeEach(() => {
  history.replaceState(null, "", "#lab");
  vi.useFakeTimers();
  vi.stubGlobal("IS_REACT_ACT_ENVIRONMENT", true);
  vi.stubGlobal("fetch", api.mockReset());
  host = document.createElement("div");
  document.body.append(host);
  root = createRoot(host);
});

afterEach(() => {
  act(() => root.unmount());
  host.remove();
  sessionStorage.clear();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

it("when the tab returns, polling resumes from the last cursor without reading while hidden", async () => {
  await open(snapshot({ cursor: 17 }));
  expect(sessionStorage.getItem(SHOP_KEY)).toBe("store");
  const hidden = vi.spyOn(document, "hidden", "get").mockReturnValue(true);
  document.dispatchEvent(new Event("visibilitychange"));
  respond(snapshot({ cursor: 31, consistent: false }));
  await tick(3000);
  expect(host.textContent).toContain("Consistent");
  hidden.mockReturnValue(false);
  document.dispatchEvent(new Event("visibilitychange"));
  await tick(0);
  expect(host.textContent).toContain("Inconsistent");
  respond(snapshot());
  await tick(700);
  expect(api.mock.calls.map(([url]) => url)).toEqual([
    "/api/shops", "/api/shops/store?after=17", "/api/shops/store?after=31",
  ]);
});

it("when a saved shop expires, a fresh shop replaces it and accepts orders at the selected quantity", async () => {
  sessionStorage.setItem(SHOP_KEY, "old");
  respond({ error: "shop_not_found" }, 404);
  await open();
  await tick(1);
  expect(sessionStorage.getItem(SHOP_KEY)).toBe("store");
  expect(api.mock.calls.map(([url, options]) => [options?.method, url])).toEqual([
    ["GET", "/api/shops/old?after=0"], ["POST", "/api/shops"],
  ]);
  const select = host.querySelector("select")!;
  act(() => {
    select.value = "3";
    select.dispatchEvent(new Event("change", { bubbles: true }));
  });
  expect(button("Place an order").textContent).toContain("45.00");
  respond({ orderId: "sale" }, 202);
  await click("Place an order");
  expect(writes()).toEqual([["POST", "/api/shops/store/orders", { quantity: 3 }]]);
});

it("when polling is rate limited the shop waits Retry-After seconds before restoring controls", async () => {
  await open();
  respond({ error: "too_many_requests" }, 429);
  respond(snapshot({ consistent: false }));
  await tick(700);
  expect(host.textContent).toContain("Too many requests");
  await tick(2999);
  expect(host.textContent).toContain("Too many requests");
  await tick(1);
  expect(host.textContent).not.toContain("Too many requests");
  expect(host.textContent).toContain("Inconsistent");
});

it("when the network fails polling backs off and returns to 700 ms after recovery", async () => {
  await open();
  api.mockRejectedValueOnce(new TypeError("offline"));
  respond(snapshot({ consistent: false }));
  respond(snapshot());
  await tick(2099);
  expect(host.textContent).toContain("Connection lost");
  expect(host.textContent).toContain("Consistent");
  await tick(1);
  expect(host.textContent).toContain("Inconsistent");
  await tick(700);
  expect(host.textContent).toContain("Consistent");
});

it("when a fault update fails the switch rolls back and the previous outage survives", async () => {
  await open();
  const down = { ...defaults.down, shipping: true };
  respond({ ...defaults, down });
  await click("Shipping down");
  let rejectWrite: (reason: Error) => void = () => {};
  api.mockImplementationOnce(() => new Promise<Response>((_, reject) => { rejectWrite = reject; }));
  act(() => button("Slow queue").click());
  expect(button("Slow queue").getAttribute("aria-checked")).toBe("true");
  await act(async () => { rejectWrite(new TypeError("offline")); });
  expect(button("Slow queue").getAttribute("aria-checked")).toBe("false");
  expect(button("Shipping down").getAttribute("aria-checked")).toBe("true");
  expect(host.textContent).toContain("Couldn’t confirm");
  expect(writes()).toEqual([
    ["PUT", "/api/shops/store/faults", { ...defaults, down }],
    ["PUT", "/api/shops/store/faults", { ...defaults, down, slow: true }],
  ]);
});

it.each([
  ["Payments down", { ...defaults, down: { ...defaults.down, payment: true } }, "cancellation"],
  ["Duplicates with protection", { ...defaults, duplicates: true }, "single charge"],
  ["Duplicates without protection", { ...defaults, duplicates: true, deduplication: false }, "charged twice"],
] satisfies [string, Faults, string][])("when %s starts it replaces old faults before placing one order", async (label, faults, hint) => {
  await open(snapshot({ faults: { ...defaults, slow: true } }));
  respond(faults);
  respond({ orderId: "sale" }, 202);
  await click(label);
  expect(host.querySelector(".selected")?.textContent).toContain(label);
  expect(host.querySelector(".selected")?.textContent).toContain(hint);
  expect(writes()).toEqual([
    ["PUT", "/api/shops/store/faults", faults],
    ["POST", "/api/shops/store/orders", { quantity: 1 }],
  ]);
});

it("when the scenario settings are rejected no customer is charged", async () => {
  await open();
  respond({ error: "invalid_input" }, 422);
  await click("Duplicates without protection");
  expect(writes()).toEqual([["PUT", "/api/shops/store/faults",
    { ...defaults, duplicates: true, deduplication: false }]]);
  expect(button("Duplicate messages").getAttribute("aria-checked")).toBe("false");
});

it("when messages arrive together the map plays sequence order and counts down the retry", async () => {
  const events = [event(2, "delivered"), event(1, "published"), event(3, "retry_scheduled"),
    event(4, "duplicate_ignored"), event(5, "duplicate_applied")];
  await open(snapshot({ events, cursor: 5 }));
  const current = () => host.querySelector(".flow p")?.textContent;
  await tick(1);
  expect(current()).toContain("Published");
  await tick(320);
  expect(current()).toContain("Delivered");
  await tick(320);
  expect(current()).toContain("Retry scheduled");
  expect(host.textContent).toContain("1.5 s");
  respond(snapshot({ cursor: 5 }));
  await tick(320);
  expect(current()).toContain("Duplicate ignored");
  expect(host.textContent).toContain("1.2 s");
  await tick(320);
  expect(current()).toContain("Duplicate applied");
  respond(snapshot({ cursor: 5 }));
  respond(snapshot({ cursor: 5 }));
  await tick(1000);
  expect(host.textContent).not.toContain("1.2 s");
  await click("Event log");
  expect(host.querySelector("ol")?.textContent).toMatch(/Published.*Delivered.*Retry scheduled.*Duplicate ignored.*Duplicate applied/);
});

it("when more than forty messages wait the map skips to the latest but the log keeps the failure", async () => {
  const events = Array.from({ length: 40 }, (_, i) => event(i + 1, "failed"));
  await open(snapshot({ events: [...events, event(41, "gave_up")], cursor: 41 }));
  await tick(1);
  expect(host.querySelector(".flow p")?.textContent).toContain("Retries exhausted");
  await click("Event log");
  expect(host.querySelector("li")?.textContent).toContain("Failed");
});

it("when a double charge settles the verdict appears with the actual and expected balances", async () => {
  const sale = snapshot({
    settled: false, consistent: false,
    orders: [{ id: "sale", number: 7, quantity: 1, totalCents: 1500, status: "cancelled",
      reason: "shipping_down", chargedCents: 3000, refundedCents: 1500, createdAt: "2026-01-01" }],
    ledger: { chargedCents: 3000, refundedCents: 1500, expectedCents: 0 },
  });
  await open(sale);
  expect(host.textContent).not.toMatch(/consistent/i);
  respond({ ...sale, settled: true });
  await tick(700);
  expect(host.textContent).toContain("Inconsistent");
  expect(host.querySelector("article")?.textContent).toMatch(/#7.*Cancelled.*Shipping down.*Charged.*30.00.*Refunded.*15.00/);
  expect(host.textContent).toMatch(/Expected net.*0.00/);
});


const order: Order = {
  id: "one", number: 1, totalCents: 1500, chargedCents: 1500, refundedCents: 0,
  quantity: 1, status: "completed", createdAt: "2026-01-01", reason: null,
};
const parked: ParkedMessage = {
  orderId: order.id, messageId: "pending", service: "payment", message: "ChargePayment",
  orderNumber: 1, attempts: 3, error: "service_down", parkedAt: order.createdAt,
};
const burst: Burst = { id: "first", size: 10, accepted: 10, consumers: 1, breaker: true, durationMs: 950 };
const cancelled: Order = { ...order, status: "cancelled", refundedCents: 1500, reason: "shipping_down" };
const race: Burst = { ...burst, size: 3, accepted: 3, consumers: 3 };
const timeout: Burst = { ...burst, size: 5, accepted: 5, breaker: false };

interface Case {
  mission: Mission;
  broken: Partial<Faults>;
  fixed: Partial<Faults>;
  damage: Partial<Snapshot>;
  repair: Partial<Snapshot>;
  fresh: boolean;
  size?: number;
  comparison: RegExp;
  pattern: string;
}

const cases: Case[] = [
  {
    mission: "saga", broken: { down: { ...defaults.down, shipping: true } }, fixed: {},
    damage: { orders: [cancelled] }, repair: { orders: [{ ...order, id: "second" }, cancelled] },
    fresh: false, comparison: /Cancelled.*15.00.*Completed.*0.00/, pattern: "Saga",
  },
  {
    mission: "twice", broken: { duplicates: true, deduplication: false }, fixed: { duplicates: true },
    damage: { orders: [{ ...order, chargedCents: 3000 }], consistent: false }, repair: { orders: [order] },
    fresh: true, comparison: /30.00.*15.00.*After.*15.00/, pattern: "Inbox",
  },
  {
    mission: "last-piece", broken: { consumers: 3, atomicStock: false }, fixed: { consumers: 3 },
    damage: { bursts: [race], consistent: false, stock: { ...snapshot().stock, initial: 1, oversold: 2, sold: 3 } },
    repair: { bursts: [race], orders: [order], stock: { ...snapshot().stock, initial: 1, sold: 1 } },
    fresh: true, size: 3, comparison: /Oversold: 2.*Oversold: 0/, pattern: "Atomic reservation",
  },
  {
    mission: "queue", broken: {}, fixed: { consumers: 3 },
    damage: { bursts: [burst] }, repair: { bursts: [{ ...burst, id: "second", consumers: 3, durationMs: 410 }, burst] },
    fresh: false, size: 10, comparison: /950 ms.*410 ms/, pattern: "Competing consumers",
  },
  {
    mission: "bank", broken: { bankTimeout: true, breaker: false }, fixed: { bankTimeout: true },
    damage: { bursts: [timeout], bank: { state: "closed", calls: 5, lostMs: 2000, rejected: 0 } },
    repair: { bursts: [{ ...timeout, breaker: true }], bank: { state: "open", calls: 3, lostMs: 1200, rejected: 2 } },
    fresh: true, size: 5, comparison: /2,000 ms.*refused: 0.*1,200 ms.*refused: 2/, pattern: "Circuit breaker",
  },
  {
    mission: "parked", broken: { parking: true, down: { ...defaults.down, payment: true } }, fixed: { parking: true },
    damage: { orders: [{ ...order, status: "stock_reserved" }], parked: [parked], settled: false },
    repair: { orders: [order] }, fresh: false, comparison: /Parked messages: 1.*Parked messages: 0.*Completed/,
    pattern: "Dead letters",
  },
];

it.each(cases)("when $mission is repaired the visitor sees both outcomes and earns a session check mark", async scenario => {
  const { mission, broken, fixed, damage, repair, fresh, size } = scenario;
  history.replaceState(null, "", "#mission-" + mission);
  const stock = mission === "last-piece" ? 1 : 20;
  const faults = { ...defaults, ...broken };
  const safe = { ...defaults, ...fixed };
  const id = fresh ? "repaired" : "broken";
  const send = size ? ["bursts", { quantity: 1, size }] : ["orders", { quantity: 1 }];
  await open(snapshot({ ...damage, cursor: 87, events: [event(87, "failed")] }));
  respond(snapshot({ id: "broken" }), 201);
  respond(faults);
  respond(damage.bursts?.[0] ?? { orderId: order.id }, 202);
  await click("Break it");
  expect(host.textContent).not.toContain("See the damage");
  expect(host.querySelector(".flow p")?.textContent).toBe("Waiting for messages");
  respond(snapshot({ id: "broken", faults, ...damage }));
  await tick(700);
  expect(api.mock.calls.at(-1)?.[0]).toBe("/api/shops/broken?after=0");
  await click("See the damage");
  if (fresh) respond(snapshot({ id }), 201);
  respond(safe);
  respond(mission === "parked" ? { messageId: parked.messageId } : repair.bursts?.[0] ?? { orderId: order.id }, 202);
  await click(mission === "parked" ? "Retry" : "Fix it");
  expect(host.textContent).not.toContain("Mission complete");
  expect(host.textContent).not.toContain("Break it");
  expect(host.querySelector(".comparison")?.textContent).toMatch(/^Before/);
  expect(sessionStorage.getItem(SHOP_KEY)).toBe(id);
  expect(writes()).toEqual([
    ["POST", "/api/shops", { stock }],
    ["PUT", "/api/shops/broken/faults", faults],
    ["POST", "/api/shops/broken/" + send[0], send[1]],
    ...(fresh ? [["POST", "/api/shops", { stock }]] : []),
    ["PUT", "/api/shops/" + id + "/faults", safe],
    mission === "parked" ? ["POST", "/api/shops/broken/parked/pending", { action: "retry" }] :
      ["POST", "/api/shops/" + id + "/" + send[0], send[1]],
  ]);
  respond(snapshot({ id, faults: safe, ...repair }));
  await tick(700);
  expect(host.textContent).toContain("Mission complete");
  expect(host.textContent).toContain(scenario.pattern);
  expect(host.querySelector(".comparison")?.textContent).toMatch(scenario.comparison);
  act(() => {
    history.replaceState(null, "", "#missions");
    window.dispatchEvent(new Event("hashchange"));
  });
  expect(host.querySelector(`a[href="#mission-${mission}"]`)?.textContent).toContain("✓");
});

it.each(cases)("when $mission has no matching settled damage it cannot unlock the fix", ({ mission, damage }) => {
  const start = snapshot();
  const result = snapshot({ orders: [order], bursts: [{ ...burst, accepted: 1 }] });
  expect(detect(mission, snapshot({ ...damage, id: "old" }), { start })).toBe("miss");
  expect(detect(mission, snapshot({ settled: false }), { start })).toBe("waiting");
  expect(detect(mission, result, { start })).toBe("miss");
  expect(detect(mission, snapshot(damage), { start })).toBe("damage");
});


it("when the race is lost without overselling the visitor can start another shop", async () => {
  history.replaceState(null, "", "#mission-last-piece");
  await open();
  respond(snapshot({ id: "race" }), 201);
  respond({ ...defaults, consumers: 3, atomicStock: false });
  respond(race, 202);
  await click("Break it");
  respond(snapshot({ id: "race", bursts: [race] }));
  await tick(700);
  expect(host.textContent).toContain("fewer than two workers were free");
  respond(snapshot({ id: "again" }), 201);
  respond({ ...defaults, consumers: 3, atomicStock: false });
  respond(race, 202);
  await click("Restart");
  expect(sessionStorage.getItem(SHOP_KEY)).toBe("again");
  expect(host.textContent).toContain("Watching the shop");
});

it("when no worker takes the orders the visitor learns why the mission waits and it goes on later", async () => {
  history.replaceState(null, "", "#mission-last-piece");
  await open();
  respond(snapshot({ id: "race" }), 201);
  respond({ ...defaults, consumers: 3, atomicStock: false });
  respond(race, 202);
  await click("Break it");
  let shop = snapshot({ id: "race", settled: false, bursts: [{ ...race, durationMs: null }],
    metrics: { ...snapshot().metrics, inventory: { ...metrics, queued: 3 } } });
  api.mockImplementation(async () => Response.json(shop));
  await tick(2100);
  expect(host.textContent).toContain("Watching the shop");
  await tick(4200);
  expect(host.textContent).toContain("No worker is free");
  shop = snapshot({ id: "race", bursts: [race], stock: { ...snapshot().stock, initial: 1, oversold: 1, sold: 2 } });
  await tick(700);
  expect(host.textContent).not.toContain("No worker is free");
  expect(host.textContent).toContain("See the damage");
});

it("when admission refuses an order polling and subsequent purchases still work", async () => {
  await open();
  respond({ error: "shop_busy" }, 429);
  await click("Place an order");
  expect(host.textContent).toContain("Five orders");
  respond(snapshot({ orders: [order] }));
  await tick(700);
  expect(host.querySelector("article")?.textContent).toContain("Completed");
  respond({ orderId: "another" }, 202);
  await click("Place an order");
  expect(host.textContent).not.toContain("Five orders");
  expect(writes().at(-1)).toEqual(["POST", "/api/shops/store/orders", { quantity: 1 }]);
});

it.each([
  ["en", "Place an order", "This shop is full"],
  ["en", "Send burst", "This shop is full"],
  ["pl", "Złóż zamówienie", "Ten sklep jest pełny"],
] as const)("when a full shop answers in %s to %s running orders keep updating and the controls still work", async (lang, action, message) => {
  await open(snapshot({ orders: [{ ...order, status: "placed" }], settled: false }));
  act(() => root.render(<Shop lang={lang} />));
  respond({ error: "order_limit" }, 429);
  await click(action);
  expect(host.querySelector('[role="alert"]')?.textContent).toContain(message);
  expect(host.querySelectorAll("button:disabled, select:disabled")).toHaveLength(0);
  respond(snapshot({ orders: [order] }));
  await tick(700);
  expect(host.querySelector("article")?.textContent).toContain(lang === "en" ? "Completed" : "Zrealizowane");
  expect(host.querySelector('[role="alert"]')?.textContent).toContain(message);
  respond({ ...defaults, slow: true });
  await click(lang === "en" ? "Slow queue" : "Wolna kolejka");
  expect(writes().at(-1)).toEqual(["PUT", "/api/shops/store/faults", { ...defaults, slow: true }]);
  expect(host.querySelector('[role="alert"]')).toBeNull();
});

it.each(["Retry", "Discard"])("when an operator chooses %s the parked message leaves the list", async label => {
  await open(snapshot({ parked: [parked], settled: false }));
  await click("Parked messages (1)");
  expect(host.textContent).toContain("ChargePayment");
  respond({ messageId: parked.messageId }, 202);
  await click(label);
  expect(writes()).toEqual([["POST", "/api/shops/store/parked/pending", { action: label.toLowerCase() }]]);
  respond(snapshot({ orders: [label === "Retry" ? order : cancelled] }));
  await tick(700);
  expect(host.textContent).toContain("Parked messages (0)");
  expect(host.textContent).not.toContain("ChargePayment");
  await click("Orders");
  expect(host.querySelector("article")?.textContent).toContain(label === "Retry" ? "Completed" : "Cancelled");
});

it("when another operator already retried the message a missing message does not replace the shop", async () => {
  await open(snapshot({ parked: [parked], cursor: 15 }));
  await click("Parked messages");
  respond({ error: "message_not_found" }, 404);
  await click("Retry");
  respond(snapshot());
  await tick(1400);
  expect(api.mock.calls.at(-1)?.[0]).toBe("/api/shops/store?after=15");
  expect(host.textContent).toContain("Parked messages (0)");
});

const first: Span = {
  id: "s1", messageId: "m", causationId: null, service: "inventory", message: "ReserveStock",
  attempt: 1, consumer: "inventory-1", queuedAt: 10, availableAt: 10, startedAt: 15,
  finishedAt: 20, outcome: "handled", error: null,
};
const child: Span = {
  ...first, id: "s2", messageId: "n", causationId: "m", message: "StockReserved", service: "ordering",
  queuedAt: 20, startedAt: 25, finishedAt: 30, outcome: "failed", error: "unexpected",
};

it("when a delivery retries the waterfall keeps its parent depth and separates waiting from work", () => {
  const rows = waterfall([first, child,
    { ...child, id: "s3", attempt: 2, queuedAt: 30, startedAt: 35, finishedAt: null },
    { ...child, id: "s4", queuedAt: 40, startedAt: null, finishedAt: null }], 50);
  expect(rows.map(row => [row.level, row.offset, row.wait, row.work, row.duration])).toEqual([
    [0, 0, 5, 5, 40], [1, .25, 5, 5, 40], [1, .5, 5, 15, 40], [1, .75, 10, 0, 40],
  ]);
});

it("shows a slow trace and keeps refreshing while the order is active", async () => {
  const pending: Order = { ...order, status: "placed" };
  const shop = snapshot({ orders: [pending], settled: false });
  await open(shop);
  let requests = 0;
  api.mockImplementation(async url => {
    if (!String(url).includes("/orders/")) return Response.json(shop);
    const attempt = ++requests;
    await new Promise(resolve => setTimeout(resolve, 1000));
    return Response.json({ order: pending, spans: [{ ...first, attempt }], saga: [] });
  });
  await click("#1");
  await tick(700);
  await tick(300);
  expect(host.textContent).toContain("inventory-1");
  expect(requests).toBe(2);
  await tick(400);
  expect(requests).toBe(2);
  await tick(600);
  expect(host.textContent).toContain("Attempt 2");
});

it("aborts a replaced trace and ignores its late response", async () => {
  await open(snapshot({ orders: [order, { ...order, id: "two", number: 2 }] }));
  api.mockImplementationOnce(async () => {
    await new Promise(resolve => setTimeout(resolve, 1000));
    return Response.json({ order, spans: [first], saga: [] });
  });
  await click("Trace");
  const signal = api.mock.calls.at(-1)?.[1]?.signal;
  respond({ order, spans: [{ ...first, consumer: "inventory-2" }], saga: [] });
  const select = host.querySelector("section select") as HTMLSelectElement;
  await act(async () => {
    select.value = "two";
    select.dispatchEvent(new Event("change", { bubbles: true }));
  });
  expect(signal?.aborted).toBe(true);
  expect(host.textContent).toContain("inventory-2");
  await tick(1000);
  expect(host.textContent).toContain("inventory-2");
  expect(host.textContent).not.toContain("inventory-1");
});

it("times out a hanging trace and runs the queued final refresh", async () => {
  await open(snapshot({ orders: [{ ...order, status: "placed" }], settled: false }));
  api.mockImplementationOnce(() => new Promise<Response>(() => {}));
  await click("#1");
  const signal = api.mock.calls.at(-1)?.[1]?.signal;
  const done = snapshot({ orders: [order] });
  api.mockImplementation(async url => {
    if (!String(url).includes("/orders/")) return Response.json(done);
    await new Promise(resolve => setTimeout(resolve, 100));
    return Response.json({ order, spans: [first], saga: [] });
  });
  await tick(700);
  await tick(9299);
  expect(signal?.aborted).toBe(false);
  await tick(1);
  expect(host.textContent).toContain("Couldn’t load the trace");
  expect(signal?.aborted).toBe(true);
  await tick(100);
  expect(host.textContent).toContain("inventory-1");
  expect(host.textContent).not.toContain("Couldn’t load the trace");
});

it("retries a failed trace and aborts the retry on unmount", async () => {
  const shop = snapshot({ orders: [{ ...order, status: "placed" }], settled: false });
  await open(shop);
  respond({}, 500);
  await click("#1");
  expect(host.textContent).toContain("Couldn’t load the trace");
  respond(shop);
  api.mockImplementationOnce(() => new Promise<Response>(() => {}));
  await tick(700);
  const signal = api.mock.calls.at(-1)?.[1]?.signal;
  expect(api.mock.calls.at(-1)?.[0]).toBe("/api/shops/store/orders/one");
  expect(signal?.aborted).toBe(false);
  act(() => root.render(null));
  expect(signal?.aborted).toBe(true);
  expect(vi.getTimerCount()).toBe(0);
});

it("when a selected order completes the trace shows both deliveries and stops refreshing", async () => {
  const pending: Order = { ...order, status: "placed" };
  const saga = [{ at: 10, from: null, to: "placed", trigger: "PlaceOrder", commands: ["ReserveStock"] }];
  await open(snapshot({ orders: [pending], settled: false }));
  respond({ order: pending, spans: [first, child], saga });
  await click("#1");
  expect(host.textContent).toContain("Failed · Unexpected error");
  expect(host.textContent).toContain("Wait 5 ms · Work 5 ms");
  expect(host.textContent).toMatch(/PlaceOrder.*Placed.*Commands.*ReserveStock/);
  respond(snapshot({ orders: [order] }));
  respond({ order, spans: [first, child, { ...child, id: "s3", attempt: 2, error: null, outcome: "handled" }], saga });
  await tick(700);
  expect(host.textContent).toMatch(/Failed.*Attempt 2.*Processed/);
  respond(snapshot({ orders: [order] }));
  await tick(700);
  expect(api.mock.calls.map(([url]) => url)).toEqual([
    "/api/shops", "/api/shops/store/orders/one", "/api/shops/store?after=0",
    "/api/shops/store/orders/one", "/api/shops/store?after=0",
  ]);
});

it("retries the trace of a finished order until it loads and every delivery ends", async () => {
  const shop = snapshot({ orders: [order] });
  await open(shop);
  const traces = () => api.mock.calls.filter(([url]) => String(url).includes("/orders/")).length;
  respond({}, 500);
  await click("Trace");
  expect(host.textContent).toContain("Couldn’t load the trace");
  respond(shop);
  respond({ order, spans: [{ ...first, finishedAt: null, outcome: null }], saga: [] });
  await tick(700);
  expect(traces()).toBe(2);
  respond(shop);
  respond({ order, spans: [{ ...first, outcome: "duplicate_ignored" }], saga: [] });
  await tick(700);
  expect(host.textContent).toContain("Duplicate ignored");
  respond(shop);
  await tick(700);
  expect(traces()).toBe(3);
});

it("refreshes the trace of a finished order while the shop works and when new work appears", async () => {
  const idle = snapshot({ orders: [order], cursor: 5 });
  const busy = (work: object) => ({ ...idle, metrics: { ...idle.metrics, ordering: { ...metrics, ...work } } });
  let shop: Snapshot = busy({ running: 1 });
  let spans = [first];
  let requests = 0;
  let broken = false;
  await open(shop);
  api.mockImplementation(async url => {
    if (!String(url).includes("/orders/")) return Response.json(shop);
    ++requests;
    return broken ? Response.json({}, { status: 500 }) : Response.json({ order, spans, saga: [] });
  });
  await click("Trace");
  expect(requests).toBe(1);
  await tick(700);
  expect(requests).toBe(2);
  shop = idle;
  await tick(2100);
  expect(requests).toBe(2);

  shop = busy({ queued: 1 });
  spans = [first, child];
  await tick(700);
  expect(requests).toBe(3);
  expect(host.textContent).toContain("StockReserved");
  shop = idle;
  await tick(1400);
  expect(requests).toBe(3);

  // The work started and ended between two reads, so only the cursor shows it.
  shop = { ...idle, cursor: 9 };
  broken = true;
  await tick(700);
  expect(requests).toBe(4);
  broken = false;
  spans = [first, child, { ...child, id: "s3", message: "PaymentCharged" }];
  await tick(700);
  expect(requests).toBe(5);
  expect(host.textContent).toContain("PaymentCharged");
  await tick(1400);
  expect(requests).toBe(5);
});

it("when a payment copy is still queued, running or waiting for a retry the double charge mission keeps waiting", () => {
  const start = snapshot();
  const done = snapshot({ orders: [order], consistent: true });
  for (const busy of [{ queued: 1 }, { running: 1 }, { delayed: 1 }]) {
    const shop = { ...done, metrics: { ...done.metrics, payment: { ...metrics, ...busy } } };
    expect(detect("twice", shop, { start })).toBe("waiting");
  }
  expect(detect("twice", done, { start })).toBe("miss");
});

it("when the selected trace is missing another order remains available in the shop", async () => {
  await open(snapshot({ orders: [order, { ...order, id: "two", number: 2 }] }));
  respond({ error: "order_not_found" }, 404);
  await click("Trace");
  expect(host.textContent).toContain("Couldn’t load the trace");
  respond({ order, spans: [first], saga: [] });
  const select = host.querySelector("section select")!;
  await act(async () => {
    (select as HTMLSelectElement).value = "two";
    select.dispatchEvent(new Event("change", { bubbles: true }));
  });
  expect(api.mock.calls.at(-1)?.[0]).toBe("/api/shops/store/orders/two");
  expect(host.textContent).toContain("inventory-1");
});

it("when traffic ages past one minute only recent waiting and active work contributes to the chart", () => {
  const data = snapshot().metrics;
  const payment = { ...metrics, queued: 2, running: 3, delayed: 5, finished: 6, failed: 1 };
  const history = sample([{ at: 1, metrics: data }, { at: 2, metrics: data }],
    { at: 60002, metrics: { ...data, payment } });
  expect(history.map(point => [point.at, depth(point.metrics.payment)])).toEqual([[2, 0], [60002, 10]]);
});

const noon = Date.UTC(2026, 0, 1, 12);

function waiting(ms: number, changes: Partial<Snapshot["metrics"]> = {}) {
  return { at: noon + ms, metrics: { ...snapshot().metrics, inventory: { ...metrics, queued: 3 }, ...changes } };
}

function polls(changes: (index: number) => Partial<Snapshot["metrics"]> = () => ({})) {
  return Array.from({ length: 12 }, (_, index) => waiting(index * 700, changes(index)));
}

it("when a long pause leaves one sample the standstill starts with it", () => {
  const history = sample([waiting(0)], waiting(61000));
  expect(history).toHaveLength(1);
  expect(stalled(history)).toBe(false);
  expect(stalled(sample(history, waiting(65999)))).toBe(false);
  expect(stalled(sample(history, waiting(66000)))).toBe(true);
});

it("when samples are far apart only a gap without progress counts as a standstill", () => {
  const payment = { ...metrics, finished: 1 };
  expect(stalled([waiting(0), waiting(50000)])).toBe(true);
  expect(stalled([waiting(0), waiting(50000, { payment })])).toBe(false);
  expect(stalled([{ at: noon, metrics: snapshot().metrics }, waiting(50000)])).toBe(false);
});

it("when nothing moves for five seconds the shop is stalled", () => {
  expect(stalled([])).toBe(false);
  expect(stalled(polls().slice(0, 8))).toBe(false);
  expect(stalled(polls().slice(0, 9))).toBe(true);
});

it.each(["finished", "failed"] as const)("when only the %s counter shows progress the shop is not stalled", counter => {
  expect(stalled(polls(index => ({ inventory: { ...metrics, queued: 3, [counter]: index } })))).toBe(false);
});

it("when one service moves while another waits the shop is not stalled", () => {
  expect(stalled(polls(() => ({ payment: { ...metrics, running: 1 } })))).toBe(false);
  expect(stalled(polls(index => ({ payment: { ...metrics, finished: index } })))).toBe(false);
});

it("when old deliveries leave the counters the shop stays stalled", () => {
  expect(stalled(polls(index => ({ payment: { ...metrics, finished: 20 - index } })))).toBe(true);
});

it("when a new shop resets the counters the standstill starts again", () => {
  const history = polls(index => index < 6 ? { payment: { ...metrics, finished: 4, failed: 1 } } : {});
  expect(stalled(history)).toBe(false);
  expect(stalled([...history, waiting(6 * 700 + 5000)])).toBe(true);
});

it("when the operator scales up and submits a burst traffic shows actual acceptance and bank delays", async () => {
  await open();
  const faults = { ...defaults, consumers: 3 as const };
  respond(faults);
  await click("Workers");
  expect(host.querySelector(".flow")?.textContent).toContain("Workers × 3");
  const select = host.querySelectorAll("select")[1];
  act(() => {
    select.value = "10";
    select.dispatchEvent(new Event("change", { bubbles: true }));
  });
  respond(burst, 202);
  await click("Send burst");
  expect(writes()).toEqual([
    ["PUT", "/api/shops/store/faults", faults],
    ["POST", "/api/shops/store/bursts", { quantity: 1, size: 10 }],
  ]);
  await click("Traffic");
  respond(snapshot({ faults, bursts: [{ ...burst, accepted: 8, consumers: 3 }, { ...burst, id: "old", durationMs: null, breaker: false }],
    bank: { state: "open", calls: 5, rejected: 2, lostMs: 800 },
    metrics: { ...snapshot().metrics, payment: { ...metrics, running: 2, queued: 3, waitP95Ms: 320 } } }));
  await tick(700);
  expect(host.querySelector(".charts")?.textContent).toContain("Payment · 5");
  expect(host.textContent).toMatch(/320 ms.*Circuit breaker · Open.*Calls refused 2.*800 ms.*8 \/ 10.*950 ms/);
});


it("when a fresh mission opens the lab drops previous bank losses, queue samples and log entries", async () => {
  history.replaceState(null, "", "#mission-queue");
  await open(snapshot({
    bank: { state: "open", calls: 5, rejected: 2, lostMs: 850 },
    events: [event(1, "failed")], cursor: 1,
    metrics: { ...snapshot().metrics, payment: { ...metrics, queued: 12 } },
  }));
  respond(snapshot({ id: "fresh" }), 201);
  respond(defaults);
  respond({ ...burst, durationMs: null }, 202);
  await click("Break it");
  respond(snapshot({ id: "fresh", bursts: [{ ...burst, durationMs: null }], settled: false,
    metrics: { ...snapshot().metrics, payment: { ...metrics, queued: 6 } } }));
  await tick(700);
  expect(host.textContent).toContain("Watching the shop…");
  expect(host.querySelector(".comparison")).toBeNull();
  expect(host.textContent).not.toContain("See the damage");
  respond(snapshot({ id: "fresh", bursts: [burst] }));
  await tick(700);
  await click("See the damage");
  expect(host.textContent).toContain("Peak queue depth · 6");
  act(() => {
    history.replaceState(null, "", "#lab");
    window.dispatchEvent(new Event("hashchange"));
  });
  await click("Traffic");
  expect(host.textContent).toContain("Bank calls 0 · Calls refused 0 · Time lost 0 ms");
  expect(host.textContent).toContain("last minute · 0 … 6");
  await click("Event log");
  expect(host.textContent).toContain("Event log (0)");
});

it("when a completed burst has not appeared yet the first duration cannot finish the comparison", () => {
  const start = snapshot({ bursts: [burst] });
  expect(detect("queue", snapshot({ bursts: [burst] }), { start, before: start })).toBe("waiting");
  const pending = { ...burst, id: "next", consumers: 3 as const, durationMs: null };
  expect(detect("queue", snapshot({ bursts: [pending, burst] }), { start, before: start })).toBe("waiting");
  expect(detect("queue", snapshot({ bursts: [{ ...pending, durationMs: 700 }, burst] }),
    { start, before: start })).toBe("done");
});

it("when nothing is left in stock a scenario card opens a full shop before placing its order", async () => {
  await open(snapshot({ stock: { ...snapshot().stock, available: 0 } }));
  const faults = { ...defaults, down: { ...defaults.down, payment: true } };
  respond(snapshot({ id: "fresh" }), 201);
  respond(faults);
  respond({ orderId: "sale" }, 202);
  await click("Payments down");
  expect(writes()).toEqual([
    ["POST", "/api/shops", { stock: 20 }],
    ["PUT", "/api/shops/fresh/faults", faults],
    ["POST", "/api/shops/fresh/orders", { quantity: 1 }],
  ]);
  expect(host.querySelector(".selected")?.textContent).toContain("Payments down");
});

it("when the visitor asks for a new shop manual orders go to a full one", async () => {
  await open(snapshot({ stock: { ...snapshot().stock, available: 0 } }));
  respond(snapshot({ id: "fresh" }), 201);
  await click("New shop");
  respond({ orderId: "sale" }, 202);
  await click("Place an order");
  expect(writes()).toEqual([
    ["POST", "/api/shops", { stock: 20 }],
    ["POST", "/api/shops/fresh/orders", { quantity: 1 }],
  ]);
});

it("when the repaired burst is quick only because its orders were cancelled the mission is not complete", () => {
  const start = snapshot({ bursts: [burst] });
  const quick = { ...burst, id: "second", consumers: 3 as const, durationMs: 100 };
  const orders = Array.from({ length: 10 }, (_, i) => ({ ...cancelled, id: "new" + i }));
  expect(detect("queue", snapshot({ orders, bursts: [quick, burst] }), { start, before: start })).toBe("miss");
});

it("when the rescued message is parked again the visitor can retry instead of waiting forever", () => {
  const held = { orders: [{ ...order, status: "stock_reserved" as const }], parked: [parked], settled: false };
  const start = snapshot(held);
  expect(detect("parked", snapshot(held), { start, before: start })).toBe("damage");
});

async function reachDamage(mission: Mission) {
  const scenario = cases.find(item => item.mission === mission)!;
  history.replaceState(null, "", "#mission-" + mission);
  await open();
  respond(snapshot({ id: "broken" }), 201);
  respond({ ...defaults, ...scenario.broken });
  respond({}, 202);
  await click("Break it");
  respond(snapshot({ id: "broken", ...scenario.damage }));
  await tick(700);
  await click("See the damage");
  return scenario;
}

it.each([950, 1200])("when three workers need %i ms after one needed 950 ms the mission is not complete", async durationMs => {
  await reachDamage("queue");
  respond({ ...defaults, consumers: 3 });
  respond({}, 202);
  await click("Fix it");
  respond(snapshot({ id: "broken", bursts: [{ ...burst, id: "second", consumers: 3, durationMs }, burst] }));
  await tick(700);
  expect(host.textContent).toContain("It wasn’t faster this time");
  expect(host.textContent).not.toContain("Mission complete");
  expect(sessionStorage.getItem("break-the-shop.done.queue")).toBeNull();
  act(() => root.render(<Shop lang="pl" />));
  expect(host.textContent).toContain("Tym razem nie było szybciej");
});

it("when a burst runs longer than a minute the longest queue stays in the result", async () => {
  history.replaceState(null, "", "#mission-queue");
  await open();
  respond(snapshot({ id: "long" }), 201);
  respond(defaults);
  respond({}, 202);
  await click("Break it");
  const running = snapshot({ id: "long", settled: false, bursts: [{ ...burst, durationMs: null }] });
  respond({ ...running, metrics: { ...running.metrics, payment: { ...metrics, queued: 6 } } });
  await tick(700);
  let shop = running;
  api.mockImplementation(async () => Response.json(shop));
  await tick(63000);
  shop = snapshot({ id: "long", bursts: [burst] });
  await tick(700);
  await click("See the damage");
  expect(host.textContent).toContain("Peak queue depth · 6");
});

it.each(cases)("when the repair of $mission never reaches the server the visitor can repeat it", async ({ mission }) => {
  const { fixed, damage, repair, fresh, comparison } = await reachDamage(mission);
  const label = mission === "parked" ? "Retry" : "Fix it";
  const safe = { ...defaults, ...fixed };
  if (fresh) respond(snapshot({ id: "lost" }), 201);
  respond(safe);
  api.mockRejectedValueOnce(new TypeError("offline"));
  await click(label);
  expect(host.textContent).toContain("Couldn’t confirm");
  expect(() => button(label)).toThrow(label);
  respond(snapshot(fresh ? { id: "lost" } : { id: "broken", ...damage }));
  await tick(1400);

  const id = mission === "parked" ? "broken" : "again";
  if (id === "again") respond(snapshot({ id }), 201);
  respond(safe);
  respond({}, 202);
  await click(label);
  respond(snapshot({ id, ...repair }));
  await tick(700);
  expect(host.textContent).toContain("Mission complete");
  expect(host.querySelector(".comparison")?.textContent).toMatch(comparison);
});

it.each([["saga", "orders"], ["queue", "bursts"]] as const)("when the repair of %s is repeated a late first request cannot add its %s to the same shop", async (mission, path) => {
  const { fixed, damage } = await reachDamage(mission);
  respond({ ...defaults, ...fixed });
  api.mockRejectedValueOnce(new TypeError("offline"));
  await click("Fix it");
  respond(snapshot({ id: "broken", ...damage }));
  await tick(1400);
  respond(snapshot({ id: "again" }), 201);
  respond({ ...defaults, ...fixed });
  respond({}, 202);
  await click("Fix it");
  expect(writes().map(([, url]) => String(url)).filter(url => url.endsWith(path)).slice(-2)).toEqual([
    `/api/shops/broken/${path}`, `/api/shops/again/${path}`,
  ]);
});

it.each(["saga", "parked"] as const)("when only the answer to the repair of %s is lost the shop completes it without a second request", async mission => {
  const { fixed, repair } = await reachDamage(mission);
  respond({ ...defaults, ...fixed });
  api.mockRejectedValueOnce(new TypeError("offline"));
  await click(mission === "parked" ? "Retry" : "Fix it");
  const sent = writes().length;
  respond(snapshot({ id: "broken", ...repair }));
  await tick(1400);
  expect(host.textContent).toContain("Mission complete");
  expect(writes()).toHaveLength(sent);
});

it("when the new shop for a repair cannot open the damaged one stays", async () => {
  const { damage } = await reachDamage("twice");
  api.mockRejectedValueOnce(new TypeError("offline"));
  await click("Fix it");
  respond(snapshot({ id: "broken", ...damage }));
  await tick(1400);
  expect(sessionStorage.getItem(SHOP_KEY)).toBe("broken");
  expect(api.mock.calls.at(-1)?.[0]).toBe("/api/shops/broken?after=0");
  expect(button("Fix it").matches(":disabled")).toBe(false);
});

it("when the Polish visitor opens the default page all missions lead to the matching instructions", async () => {
  history.replaceState(null, "", "#missions");
  respond(snapshot(), 201);
  act(() => root.render(<Shop lang="pl" />));
  await tick(0);
  expect([...host.querySelectorAll(".guides a")].map(link => link.getAttribute("href"))).toEqual([
    "#mission-saga", "#mission-twice", "#mission-last-piece", "#mission-queue", "#mission-bank", "#mission-parked",
  ]);
  act(() => {
    history.replaceState(null, "", "#mission-bank");
    window.dispatchEvent(new Event("hashchange"));
  });
  expect(host.textContent).toContain("Wyślij pięć zamówień, gdy bank nie odpowiada.");
});
