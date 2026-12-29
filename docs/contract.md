# HTTP contract

[↑ README](../README.md)

The browser polls one endpoint. Every visitor works in a private shop, so one visitor's faults never touch another's.

| Method | Path | Body | Answer |
|---|---|---|---|
| POST | `/api/shops` | none or `{"stock": 1}` (1 to 20, default 20) | 201, `Snapshot` |
| GET | `/api/shops/{id}?after={cursor}` | none | 200, `Snapshot`; 404 when the shop expired |
| POST | `/api/shops/{id}/orders` | `{"quantity": 1}` (1 to 3) | 202, `{"orderId": "…"}` |
| POST | `/api/shops/{id}/bursts` | `{"size": 10, "quantity": 1}` (size 2 to 10, quantity 1 to 3) | 202, `Burst` |
| PUT | `/api/shops/{id}/faults` | full `Faults` object | 200, `Faults` |
| GET | `/api/shops/{id}/orders/{orderId}` | none | 200, `Trace`; 404 `order_not_found` |
| POST | `/api/shops/{id}/parked/{messageId}` | `{"action": "retry"}` or `{"action": "discard"}` | 202, `{"messageId": "…"}`; 404 `message_not_found`; 503 `broker_unreachable` |

Errors are `{"error": "<code>"}`: `shop_not_found`, `order_not_found` and `message_not_found` 404, `invalid_input` 422, `too_many_requests` 429 with `Retry-After` in seconds (both `GET` paths are limited per client address), `shop_busy` 429 with `Retry-After` when admission control turns an order away, `order_limit` 429 without `Retry-After` when the shop already holds 60 orders. A full shop never takes another order, so open a new one; reading it and changing its faults still work. A burst answers 202 even when some or all of its orders were turned away by admission control, and `order_limit` when the shop was already full.

## Snapshot

```ts
type Service = 'ordering' | 'inventory' | 'payment' | 'shipping';

interface Faults {
  down: { inventory: boolean; payment: boolean; shipping: boolean };
  bankTimeout: boolean;
  duplicates: boolean;
  slow: boolean;
  crash: boolean;
  deduplication: boolean;
  atomicStock: boolean;
  breaker: boolean;
  admission: boolean;
  parking: boolean;
  outbox: boolean;
  consumers: 1 | 3;
}

type OrderStatus =
  | 'placed' | 'stock_reserved' | 'paid'
  | 'completed' | 'compensating' | 'cancelled';

interface Order {
  id: string;
  number: number;
  quantity: number;
  totalCents: number;
  status: OrderStatus;
  reason: 'out_of_stock' | 'inventory_down' | 'payment_down' | 'shipping_down' | null;
  chargedCents: number;
  refundedCents: number;
  createdAt: string;
}

type EventKind =
  | 'published' | 'delivered' | 'handled'
  | 'duplicate_ignored' | 'duplicate_applied'
  | 'failed' | 'retry_scheduled' | 'gave_up' | 'parked'
  | 'worker_died' | 'order_status';

interface TimelineEvent {
  seq: number;
  at: string;
  kind: EventKind;
  service: Service;
  target: Service | null;
  message: string;
  messageId: string | null;
  orderId: string | null;
  orderNumber: number | null;
  attempt: number | null;
  delayMs: number | null;
  status: OrderStatus | null;
}

interface Snapshot {
  id: string;
  faults: Faults;
  product: { priceCents: number; currency: 'PLN' };
  stock: { initial: number; available: number; reserved: number; sold: number; oversold: number };
  ledger: { chargedCents: number; refundedCents: number; expectedCents: number };
  consistent: boolean;
  settled: boolean;
  orders: Order[];
  events: TimelineEvent[];
  cursor: number;
  metrics: Record<Service, ServiceMetrics>;
  bank: { state: 'closed' | 'open' | 'half_open'; calls: number; rejected: number; lostMs: number };
  bursts: Burst[];
  parked: ParkedMessage[];
}

interface ServiceMetrics {
  queued: number;
  delayed: number;
  running: number;
  finished: number;
  failed: number;
  waitP50Ms: number | null;
  waitP95Ms: number | null;
}

interface Burst {
  id: string;
  size: number;
  accepted: number;
  consumers: 1 | 3;
  breaker: boolean;
  durationMs: number | null;
}

type DeliveryError = 'service_down' | 'bank_timeout' | 'breaker_open' | 'unexpected';

interface ParkedMessage {
  messageId: string;
  service: Service;
  message: string;
  orderId: string;
  orderNumber: number;
  attempts: number;
  error: DeliveryError;
  parkedAt: string;
}
```

- `message` is the short message name: `ReserveStock`, `StockReserved`, `StockRejected`, `ChargePayment`, `PaymentCharged`, `CreateShipment`, `ShipmentCreated`, `RefundPayment`, `PaymentRefunded`, `ReleaseStock`, `StockReleased`, `StepFailed`.
- `events` holds only entries with `seq` above `after`, oldest first, at most 200. `cursor` is the value for the next `after`.
- `orders` is always the full list, newest first.
- `settled` is true when no order is in progress. `consistent` compares money and stock with the orders and means something only when `settled` is true.
- `deduplication: false` switches the inbox off. Together with `duplicates: true` it charges customers twice, and `consistent` turns false.
- A new shop starts with every service up and every fault off. `deduplication`, `atomicStock`, `breaker` and `outbox` are on, `admission` and `parking` are off, `consumers` is 1.
- `metrics` counts this shop's own deliveries. `queued` waits for a consumer, `delayed` waits for a retry or a slow queue, `running` is in a handler. `finished`, `failed` and the waiting times cover the last 60 seconds. Waiting is the time from being available to being picked up, so a planned delay does not count.
- `bank` is the circuit breaker in the payment service. `lostMs` is the time workers spent waiting for a bank that did not answer.
- `bursts` holds the last five, newest first. `durationMs` is null until every accepted order is final.
- `parked` lists messages that ran out of retries while `parking` was on. Their orders wait, so `settled` stays false. `retry` sends the message again; `discard` gives up and lets the saga undo the order. With `outbox: false` nobody would send that decision later, so when RabbitMQ cannot be reached `discard` answers 503 `broker_unreachable` and the message stays parked.
- `crash: true` with `outbox: false` leaves a paid order in `stock_reserved` for good, so `settled` stays false. With `outbox: true` the payment worker sends the stored reply within a few seconds and the order goes on.
- `crash: true` with `deduplication: false` and a second delivery of `ChargePayment`, for example from `duplicates: true`, charges the customer twice. The outbox does not prevent that, the inbox does.
- `PUT /faults` takes the full object, but a missing `crash` counts as false and a missing `outbox` as true, so a page loaded before they existed still works.
- `worker_died` is about the message the worker was handling. Its effect is saved, its reply is not sent.
- `oversold` is the number of pieces promised above the stock. Any oversold piece makes `consistent` false.

## Switches

| Field | Kind | Effect |
|---|---|---|
| `down.*` | fault | The service refuses every message |
| `bankTimeout` | fault | Every call to the bank fails after hanging for 400 ms; past 20 hung calls in 10 minutes, counted across all workers, a shop's calls fail at once |
| `duplicates` | fault | Every message is sent twice |
| `slow` | fault | Every message waits 2.5 s before delivery |
| `crash` | fault | The payment worker charges the customer and dies before it sends `PaymentCharged`. No other message is affected |
| `deduplication` | protection | A message with a known id is not applied again |
| `atomicStock` | protection | Checking and reserving stock is one statement; off, it is a read, a pause and a write |
| `breaker` | protection | After 3 failed bank calls in a row the next ones are refused at once for 4 s, then one trial call decides |
| `admission` | protection | At most 5 orders in progress; the rest are turned away at the door |
| `parking` | protection | A message that ran out of retries is parked for a person instead of cancelling the order |
| `outbox` | protection | Every message a service sends in answer to another, `StepFailed` included, is stored in the same transaction as its effect, and a sweep every 3 s sends what was left; off, it is only sent. A new order and a parked message sent again are always stored |
| `consumers` | scale | 1 or 3 consumers for inventory and payment |

## Trace

```ts
interface Trace { order: Order; spans: Span[]; saga: SagaStep[]; }

interface Span {
  id: string;
  messageId: string;
  causationId: string | null;
  service: Service;
  message: string;
  attempt: number;
  consumer: string | null;
  queuedAt: number;
  availableAt: number;
  startedAt: number | null;
  finishedAt: number | null;
  outcome: 'handled' | 'duplicate_ignored' | 'duplicate_applied' | 'failed' | null;
  error: DeliveryError | null;
}

interface SagaStep {
  at: number;
  trigger: string;
  from: OrderStatus | null;
  to: OrderStatus;
  commands: string[];
}
```

- Times are Unix milliseconds. `spans` are sorted by `queuedAt`; one span is one delivery, so a duplicate or a retry is a span of its own.
- `causationId` is the `messageId` whose handler sent this message; null for the first one.
- `trigger` is the message that moved the order, `PlaceOrder` for the first step.
