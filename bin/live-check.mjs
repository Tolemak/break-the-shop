const base = process.argv[2] ?? "http://127.0.0.1:8000";
const none = {
  down: { inventory: false, payment: false, shipping: false },
  bankTimeout: false, duplicates: false, slow: false,
  deduplication: true, atomicStock: true, breaker: true, admission: false, parking: false,
  consumers: 1,
};

async function call(method, path, body) {
  const response = await fetch(`${base}/api/shops${path}`, { method, body: body && JSON.stringify(body), signal: AbortSignal.timeout(10_000) });
  if (!response.ok) throw new Error(`${method} ${path}: ${response.status}`);
  return response.json();
}

/** Reads the shop until it is done or 45 seconds pass, and returns the last snapshot */
async function follow(id, done) {
  const started = Date.now();
  let snapshot;
  do {
    await new Promise((resolve) => setTimeout(resolve, 700));
    snapshot = await call("GET", `/${id}`);
  } while (!done(snapshot) && Date.now() - started < 45_000);
  return snapshot;
}

const idle = ({ settled, metrics }) => settled && Object.values(metrics).every(({ queued, running }) => queued + running === 0);

async function scenario(name, faults, expected, orders = 1, stock = 20) {
  const started = Date.now();
  const { id } = await call("POST", "", { stock });
  await call("PUT", `/${id}/faults`, { ...none, ...faults, down: { ...none.down, ...faults.down } });
  await (orders > 1
    ? call("POST", `/${id}/bursts`, { size: orders, quantity: 1 })
    : call("POST", `/${id}/orders`, { quantity: 1 }));
  const snapshot = await follow(id, idle);
  const actual = {
    status: [...new Set(snapshot.orders.map((order) => order.status))].join(),
    charged: snapshot.ledger.chargedCents,
    refunded: snapshot.ledger.refundedCents,
    available: snapshot.stock.available,
    oversold: snapshot.stock.oversold > 0,
    refused: snapshot.bank.rejected > 0,
    consistent: snapshot.consistent,
  };
  const passed = idle(snapshot) && Object.entries(expected).every(([key, value]) => actual[key] === value);
  console.log(`${passed ? "ok  " : "FAIL"} ${name} ${Date.now() - started} ms ${JSON.stringify(actual)}`);
  return passed;
}

async function parked() {
  const { id } = await call("POST", "");
  const down = { ...none.down, payment: true };
  await call("PUT", `/${id}/faults`, { ...none, down, parking: true });
  const { orderId } = await call("POST", `/${id}/orders`, { quantity: 1 });
  const { parked: [message] } = await follow(id, (snapshot) => snapshot.parked.length > 0);
  if (!message) {
    console.log("FAIL parked and retried: no message was parked within 45 s");
    return false;
  }
  await call("PUT", `/${id}/faults`, { ...none, parking: true });
  await call("POST", `/${id}/parked/${message.messageId}`, { action: "retry" });
  const snapshot = await follow(id, ({ settled }) => settled);
  const trace = await call("GET", `/${id}/orders/${orderId}`);
  const passed = snapshot.orders[0].status === "completed" && snapshot.consistent
    && trace.spans.filter((span) => span.message === "ChargePayment").length === 5;
  console.log(`${passed ? "ok  " : "FAIL"} parked and retried`);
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
]);
process.exit([...races, ...results].every(Boolean) ? 0 : 1);
