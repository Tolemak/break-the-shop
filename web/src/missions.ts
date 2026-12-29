import type { Faults, Snapshot } from "./contract.ts";
import type { Action } from "./useShop.ts";

export const missions = ["saga", "twice", "outbox", "last-piece", "queue", "bank", "parked"] as const;
export type Mission = typeof missions[number];

export const sources = {
  saga: "Ordering/Order",
  twice: "Runtime/MessageRunner",
  outbox: "Runtime/Outbox",
  "last-piece": "Inventory/Stock",
  queue: "Runtime/Service",
  bank: "Payment/Breaker",
  parked: "Runtime/Parking",
};

export const defaults: Faults = {
  down: { inventory: false, payment: false, shipping: false },
  duplicates: false, bankTimeout: false, slow: false, crash: false, deduplication: true,
  breaker: true, atomicStock: true, admission: false, parking: false, outbox: true, consumers: 1,
};

export function plan(id: Mission, before?: Snapshot): Action {
  const fix = !!before;
  const action: Action = fix ? {} : { stock: 20 };
  const faults = { ...defaults, down: { ...defaults.down } };
  switch (id) {
    case "saga":
      faults.down.shipping = !fix;
      break;
    case "twice":
      action.stock = 20;
      faults.duplicates = true;
      faults.deduplication = fix;
      break;
    case "outbox":
      action.stock = 20;
      faults.crash = true;
      faults.outbox = fix;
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
      action.stock = 20;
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
}

function inProgress(id: Mission, { settled, metrics: { payment } }: Snapshot): boolean {
  // A second copy of the payment may still be on its way after the order is done.
  return !settled || (id === "twice" && payment.queued + payment.running > 0);
}

export function detect(id: Mission, shop: Snapshot | null, { start, before }: Run) {
  if (!shop || shop === start) return "waiting";
  if (shop.id !== start.id) return "miss";
  const order = shop.orders[0];
  const burst = shop.bursts[0];
  if (id === "parked" && !before && shop.parked.length) return "damage";
  const died = shop.events.some(event => event.kind === "worker_died");
  if (id === "outbox" && !before && died && order?.status === "stock_reserved" && order.chargedCents > 0) return "damage";
  if (inProgress(id, shop)) return "waiting";
  if (id === "queue" || id === "bank" || id === "last-piece") {
    if (!burst || burst.id === start.bursts[0]?.id || burst.durationMs === null) return "waiting";
  } else if (!order || (id !== "parked" && order.id === start.orders[0]?.id)) return "waiting";

  const completed = order?.status === "completed";
  let matched: boolean;
  switch (id) {
    case "saga":
      matched = shop.consistent && (before ? completed :
        order.status === "cancelled" && order.refundedCents > 0);
      break;
    case "twice":
      matched = before ? completed && order.chargedCents === order.totalCents && shop.consistent :
        order.chargedCents > order.totalCents && !shop.consistent;
      break;
    case "outbox":
      matched = !!before && died && completed && order.chargedCents === order.totalCents;
      break;
    case "last-piece":
      matched = before ? shop.stock.oversold === 0 && shop.orders.filter(o => o.status === "completed").length === 1 :
        shop.stock.oversold > 0;
      break;
    case "queue":
      matched = burst.accepted === 10 && burst.consumers === (before ? 3 : 1);
      break;
    case "bank":
      matched = before ? shop.bank.rejected > 0 : shop.bank.lostMs > 0;
      break;
    case "parked":
      matched = !!before && completed && order.id === before.parked[0].orderId;
  }
  return matched ? before ? "done" : "damage" : "miss";
}
