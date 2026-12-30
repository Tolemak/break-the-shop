import type { Faults, Snapshot } from "./contract.ts";
import { depth } from "./series.ts";
import type { Action } from "./useShop.ts";

export const missions = ["saga", "twice", "last-piece", "queue", "bank", "parked"] as const;
export type Mission = typeof missions[number];

export const sources = {
  saga: "Ordering/Order",
  twice: "Runtime/MessageRunner",
  "last-piece": "Inventory/Stock",
  queue: "Runtime/Outbox",
  bank: "Payment/Breaker",
  parked: "Runtime/Parking",
};

export const defaults: Faults = {
  down: { inventory: false, payment: false, shipping: false },
  duplicates: false, bankTimeout: false, slow: false, deduplication: true,
  breaker: true, atomicStock: true, admission: false, parking: false, consumers: 1,
};

export const FULL_STOCK = 20;

/** A repeated repair gets a new shop, because its first request may still reach the old one */
export function plan(id: Mission, before?: Snapshot, repeated = false): Action {
  const fix = !!before;
  const action: Action = fix && !repeated ? {} : { stock: FULL_STOCK };
  const faults = { ...defaults, down: { ...defaults.down } };
  switch (id) {
    case "saga":
      faults.down.shipping = !fix;
      break;
    case "twice":
      action.stock = FULL_STOCK;
      faults.duplicates = true;
      faults.deduplication = fix;
      break;
    case "last-piece":
      action.stock = 1;
      action.size = 3;
      faults.consumers = 3;
      faults.atomicStock = fix;
      break;
    case "queue":
      action.size = 10;
      faults.consumers = fix ? 3 : 1;
      break;
    case "bank":
      action.stock = FULL_STOCK;
      action.size = 5;
      faults.bankTimeout = true;
      faults.breaker = fix;
      break;
    case "parked":
      faults.parking = true;
      faults.down.payment = !fix;
      if (before) return { faults, parked: { messageId: before.parked[0].messageId, action: "retry" } };
  }
  return { ...action, faults, quantity: 1 };
}

export interface Run {
  start: Snapshot;
  before?: Snapshot;
  /** The request failed, so only a later snapshot shows whether the server carried it out */
  unconfirmed?: boolean;
}

export type Phase = "start" | "waiting" | "damage" | "miss" | "alone" | "slower" | "done";

const broken: Record<Mission, (shop: Snapshot) => boolean> = {
  saga: ({ consistent, orders: [order] }) => consistent && order.status === "cancelled" && order.refundedCents > 0,
  twice: ({ consistent, orders: [order] }) => !consistent && order.chargedCents > order.totalCents,
  "last-piece": ({ stock }) => stock.oversold > 0,
  queue: ({ bursts: [burst] }) => burst.accepted === 10 && burst.consumers === 1,
  bank: ({ bank }) => bank.lostMs > 0,
  parked: () => false,
};

const repaired: Record<Mission, (shop: Snapshot, before: Snapshot) => boolean> = {
  saga: ({ consistent, orders: [order] }) => consistent && order.status === "completed",
  twice: ({ consistent, orders: [order] }) =>
    consistent && order.status === "completed" && order.chargedCents === order.totalCents,
  "last-piece": ({ stock, orders }) =>
    stock.oversold === 0 && orders.filter(order => order.status === "completed").length === 1,
  queue: ({ bursts: [burst], orders }) => burst.accepted === 10 && burst.consumers === 3
    && orders.slice(0, burst.accepted).every(order => order.status === "completed"),
  bank: ({ bank }) => bank.rejected > 0,
  parked: ({ orders: [order] }, before) => order.status === "completed" && order.id === before.parked[0].orderId,
};

function arrived(id: Mission, shop: Snapshot, { start, before }: Run): boolean {
  if (id === "parked" && before) return shop.parked.every(item => item.messageId !== before.parked[0].messageId);
  return shop.orders[0]?.id !== start.orders[0]?.id;
}

/** A second copy of the payment may still be on its way after the order is done */
function copyOnItsWay(id: Mission, { metrics: { payment } }: Snapshot): boolean {
  return id === "twice" && depth(payment) > 0;
}

function inProgress(id: Mission, shop: Snapshot, start: Snapshot): boolean {
  if (!shop.settled || copyOnItsWay(id, shop)) return true;
  if (id === "queue" || id === "bank" || id === "last-piece") {
    const burst = shop.bursts[0];
    return !burst || burst.id === start.bursts[0]?.id || burst.durationMs === null;
  }
  const order = shop.orders[0];
  return !order || (id !== "parked" && order.id === start.orders[0]?.id);
}

function faster(shop: Snapshot, before: Snapshot): boolean {
  return (shop.bursts[0].durationMs ?? Infinity) < (before.bursts[0]?.durationMs ?? 0);
}

function verdict(id: Mission, shop: Snapshot, before?: Snapshot): Phase {
  if (!before) {
    if (broken[id](shop)) return "damage";
    return id === "last-piece" && shop.bursts[0].accepted > 1 ? "alone" : "miss";
  }
  if (!repaired[id](shop, before)) return "miss";
  return id === "queue" && !faster(shop, before) ? "slower" : "done";
}

export function detect(id: Mission, shop: Snapshot | null, run: Run): Phase {
  const { start, before } = run;
  if (!shop || shop === start) return "waiting";
  if (shop.id !== start.id) return "miss";
  if (run.unconfirmed && !arrived(id, shop, run)) return before ? "damage" : "start";
  if (id === "parked" && shop.parked.length) return "damage";
  return inProgress(id, shop, start) ? "waiting" : verdict(id, shop, before);
}
