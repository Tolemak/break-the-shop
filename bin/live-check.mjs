const base = process.argv[2] ?? "http://127.0.0.1:8000";
const none = {
  down: { inventory: false, payment: false, shipping: false },
  bankTimeout: false, duplicates: false, slow: false, crash: false,
  deduplication: true, atomicStock: true, breaker: true, admission: false, parking: false, outbox: true,
  consumers: 1,
};

async function call(method, path, body) {
  const response = await fetch(`${base}/api/shops${path}`, { method, body: body && JSON.stringify(body) });
  if (!response.ok) throw new Error(`${method} ${path}: ${response.status}`);
  return response.json();
}

async function scenario(name, faults, expected, orders = 1, stock = 20) {
  const started = Date.now();
  const { id } = await call("POST", "", { stock });
  await call("PUT", `/${id}/faults`, { ...none, ...faults, down: { ...none.down, ...faults.down } });
  await (orders > 1
    ? call("POST", `/${id}/bursts`, { size: orders, quantity: 1 })
    : call("POST", `/${id}/orders`, { quantity: 1 }));
  let snapshot;
  let working;
  do {
    await new Promise((resolve) => setTimeout(resolve, 700));
    snapshot = await call("GET", `/${id}`);
    working = Object.values(snapshot.metrics).some(({ queued, running }) => queued + running > 0);
  } while ((!snapshot.settled || working) && Date.now() - started < 45_000);
  const actual = {
    status: [...new Set(snapshot.orders.map((order) => order.status))].join(),
    charged: snapshot.ledger.chargedCents,
    refunded: snapshot.ledger.refundedCents,
    available: snapshot.stock.available,
    oversold: snapshot.stock.oversold > 0,
    refused: snapshot.bank.rejected > 0,
    consistent: snapshot.consistent,
  };
  const passed = Object.entries(expected).every(([key, value]) => actual[key] === value);
  console.log(`${passed ? "ok  " : "FAIL"} ${name} ${Date.now() - started} ms ${JSON.stringify(actual)}`);
  return passed;
}

async function parked() {
  const { id } = await call("POST", "");
  const down = { ...none.down, payment: true };
  await call("PUT", `/${id}/faults`, { ...none, down, parking: true });
  const { orderId } = await call("POST", `/${id}/orders`, { quantity: 1 });
  let snapshot;
  for (let turn = 0; turn < 60 && !snapshot?.parked.length; ++turn) {
    await new Promise((resolve) => setTimeout(resolve, 300));
    snapshot = await call("GET", `/${id}`);
  }
  await call("PUT", `/${id}/faults`, { ...none, parking: true });
  await call("POST", `/${id}/parked/${snapshot.parked[0].messageId}`, { action: "retry" });
  for (let turn = 0; turn < 60 && !snapshot.settled; ++turn) {
    await new Promise((resolve) => setTimeout(resolve, 300));
    snapshot = await call("GET", `/${id}`);
  }
  const trace = await call("GET", `/${id}/orders/${orderId}`);
  const passed = snapshot.orders[0].status === "completed" && snapshot.consistent
    && trace.spans.filter((span) => span.message === "ChargePayment").length === 5;
  console.log(`${passed ? "ok  " : "FAIL"} parked and retried`);
  return passed;
}

async function workerDies(outbox) {
  const { id } = await call("POST", "");
  await call("PUT", `/${id}/faults`, { ...none, crash: true, outbox });
  await call("POST", `/${id}/orders`, { quantity: 1 });
  let snapshot;
  let died = 0;
  let deadline = Date.now() + 45_000;
  do {
    await new Promise((resolve) => setTimeout(resolve, 700));
    snapshot = await call("GET", `/${id}`);
    if (!died && snapshot.events.some(({ kind }) => kind === "worker_died")) {
      died = Date.now();
      if (!outbox) deadline = died + 10_000;
    }
  } while (!snapshot.settled && Date.now() < deadline);
  const [{ status, chargedCents }] = snapshot.orders;
  const passed = died > 0 && chargedCents === 4900
    && (outbox ? status === "completed" && snapshot.consistent : status === "stock_reserved" && !snapshot.settled);
  console.log(`${passed ? "ok  " : "FAIL"} worker dies, ${outbox ? "outbox" : "no outbox"} ${JSON.stringify({ status, charged: chargedCents, died: died > 0 })}`);
  return passed;
}

// The races need all three consumers free, so they run before the rest.
const races = [
  await scenario("last piece, atomic", { consumers: 3 }, { charged: 4900, oversold: false, consistent: true }, 3, 1),
  await scenario("last piece, check then act", { consumers: 3, atomicStock: false }, { oversold: true, consistent: false }, 3, 1),
];
const results = await Promise.all([
  scenario("healthy", {}, { status: "completed", charged: 4900, available: 19, consistent: true }),
  scenario("ten orders", {}, { status: "completed", charged: 49000, available: 10, consistent: true }, 10),
  scenario("inventory down", { down: { inventory: true } }, { status: "cancelled", charged: 0, available: 20, consistent: true }),
  scenario("payment down", { down: { payment: true } }, { status: "cancelled", charged: 0, available: 20, consistent: true }),
  scenario("shipping down", { down: { shipping: true } }, { status: "cancelled", charged: 4900, refunded: 4900, available: 20, consistent: true }),
  scenario("duplicates, protected", { duplicates: true }, { status: "completed", charged: 4900, available: 19, consistent: true }),
  scenario("duplicates, unprotected", { duplicates: true, deduplication: false }, { status: "completed", charged: 9800, consistent: false }),
  scenario("slow queue", { slow: true }, { status: "completed", charged: 4900, consistent: true }),
  scenario("dead bank, breaker", { bankTimeout: true }, { status: "cancelled", refused: true, consistent: true }, 5),
  scenario("dead bank, no breaker", { bankTimeout: true, breaker: false }, { status: "cancelled", refused: false, consistent: true }, 5),
  parked(),
  workerDies(false),
  workerDies(true),
]);
process.exit([...races, ...results].every(Boolean) ? 0 : 1);
