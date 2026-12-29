export type Service = "ordering" | "inventory" | "payment" | "shipping";

export interface Faults {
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

export type OrderStatus =
  | "placed" | "stock_reserved" | "paid"
  | "completed" | "compensating" | "cancelled";

export interface Order {
  id: string;
  number: number;
  quantity: number;
  totalCents: number;
  status: OrderStatus;
  reason: "out_of_stock" | "inventory_down" | "payment_down" | "shipping_down" | null;
  chargedCents: number;
  refundedCents: number;
  createdAt: string;
}

export type EventKind =
  | "published" | "delivered" | "handled"
  | "duplicate_ignored" | "duplicate_applied"
  | "failed" | "retry_scheduled" | "gave_up" | "parked"
  | "worker_died" | "order_status";

export interface TimelineEvent {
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

export interface Snapshot {
  id: string;
  faults: Faults;
  product: { priceCents: number; currency: "PLN" };
  stock: { initial: number; available: number; reserved: number; sold: number; oversold: number };
  ledger: { chargedCents: number; refundedCents: number; expectedCents: number };
  consistent: boolean;
  settled: boolean;
  orders: Order[];
  events: TimelineEvent[];
  cursor: number;
  metrics: Record<Service, ServiceMetrics>;
  bank: { state: "closed" | "open" | "half_open"; calls: number; rejected: number; lostMs: number };
  bursts: Burst[];
  parked: ParkedMessage[];
}

export interface ServiceMetrics {
  queued: number;
  delayed: number;
  running: number;
  finished: number;
  failed: number;
  waitP50Ms: number | null;
  waitP95Ms: number | null;
}

export interface Burst {
  id: string;
  size: number;
  accepted: number;
  consumers: 1 | 3;
  breaker: boolean;
  durationMs: number | null;
}

export type DeliveryError = "service_down" | "bank_timeout" | "breaker_open" | "unexpected";

export interface ParkedMessage {
  messageId: string;
  service: Service;
  message: string;
  orderId: string;
  orderNumber: number;
  attempts: number;
  error: DeliveryError;
  parkedAt: string;
}

export interface Trace { order: Order; spans: Span[]; saga: SagaStep[]; }

export interface Span {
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
  outcome: "handled" | "duplicate_ignored" | "duplicate_applied" | "failed" | null;
  error: DeliveryError | null;
}

export interface SagaStep {
  at: number;
  trigger: string;
  from: OrderStatus | null;
  to: OrderStatus;
  commands: string[];
}
