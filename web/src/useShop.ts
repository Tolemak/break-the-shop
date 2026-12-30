import { useCallback, useEffect, useRef, useState } from "react";
import type { Faults, Snapshot, Trace, TimelineEvent } from "./contract.ts";
import { readStored, writeStored } from "./storage.ts";

import { sample, type Sample } from "./series.ts";

export interface Action {
  stock?: number;
  faults?: Faults;
  quantity?: number;
  size?: number;
  parked?: { messageId: string; action: "retry" | "discard" };
}

export const SHOP_KEY = "break-the-shop.id";
const base = "/api/shops";
const interval = 700;
const retryAfter = 500;

type Lost = "offline" | "writeError" | "orderError";
type Problem = Lost | "shopBusy" | "orderLimit" | "orderLimited" | "orderRefused" | "limited" | "expired";

const refusals = new Set<Problem>(["shopBusy", "orderLimit", "orderLimited", "orderRefused"]);
const lasting = new Set<Problem>([...refusals, "writeError", "orderError"]);

class HttpError extends Error {
  status: number;
  wait: number;

  constructor(response: Response, code: string) {
    super(code);
    this.status = response.status;
    this.wait = Number(response.headers.get("Retry-After")) * 1000 || 0;
  }
}

async function request<T>(path: string, signal: AbortSignal, method = "GET", data?: object, key?: string): Promise<T> {
  const options: RequestInit = { method, signal };
  if (data) {
    options.headers = { "Content-Type": "application/json", ...(key && { "Idempotency-Key": key }) };
    options.body = JSON.stringify(data);
  }
  const response = await fetch(base + path, options);
  if (!response.ok) {
    const body = await response.json().catch(() => null);
    throw new HttpError(response, body?.error ?? response.statusText);
  }
  return response.json();
}

function shopGone(reason: unknown) {
  return reason instanceof HttpError && reason.status === 404 && reason.message === "shop_not_found";
}

function problemOf(reason: unknown, lost: Lost): Problem {
  if (!(reason instanceof HttpError)) return lost;
  if (reason.message === "shop_busy") return "shopBusy";
  if (reason.message === "order_limit") return "orderLimit";
  const limited = reason.status === 429;
  if (lost === "orderError") return limited ? "orderLimited" : "orderRefused";
  return limited ? "limited" : lost;
}

function freshKey() {
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, "0")).join("");
}

async function placeOrder(path: string, signal: AbortSignal, quantity: number) {
  const key = freshKey();
  const send = () => request(path + "/orders", signal, "POST", { quantity }, key);
  try {
    await send();
  } catch (reason) {
    if (reason instanceof HttpError && reason.status < 500) throw reason;
    await new Promise(resolve => setTimeout(resolve, retryAfter));
    signal.throwIfAborted();
    await send().catch((second: unknown) => {
      throw shopGone(second) ? second : new Error("unconfirmed");
    });
  }
}

export function appendEvents(previous: TimelineEvent[], batch: TimelineEvent[]) {
  const last = previous.at(-1)?.seq ?? -1;
  return previous.concat(batch.filter(event => event.seq > last)).sort((a, b) => a.seq - b.seq).slice(-500);
}

export function useShop() {
  const [shop, setShop] = useState<Snapshot | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<Problem | null>(null);
  const [history, setHistory] = useState<Sample[]>([]);
  const send = useRef<(action: Action) => Promise<Snapshot | undefined>>(async () => undefined);

  useEffect(() => {
    let id = readStored(SHOP_KEY, true);
    let cursor = 0;
    let delay = interval;
    let due = 0;
    let timer: number;
    let writing = false;
    let active: AbortController;
    let confirmed: Snapshot | null = null;

    function schedule(ms: number) {
      due = Date.now() + ms;
      window.clearTimeout(timer);
      if (!document.hidden) timer = window.setTimeout(poll, ms);
    }

    function reset() {
      id = null;
      cursor = 0;
      confirmed = null;
      writeStored(SHOP_KEY, "", true);
      setHistory([]);
      setShop(null);
    }

    function accept(next: Snapshot) {
      id = next.id;
      cursor = next.cursor;
      writeStored(SHOP_KEY, id, true);
      confirmed = { ...next, events: appendEvents(confirmed?.events ?? [], next.events) };
      setShop(confirmed);
      const point = { at: Date.now(), metrics: next.metrics };
      setHistory(old => sample(old, point));
      delay = interval;
    }

    function recover(reason: unknown, lost: Lost = "offline") {
      if (id && shopGone(reason)) {
        reset();
        setError("expired");
        schedule(0);
        return;
      }
      const problem = problemOf(reason, lost);
      setError(old => lost === "offline" && old === "orderError" ? old : problem);
      if (refusals.has(problem)) {
        schedule(interval);
        return;
      }
      delay = Math.min(delay * 2, 14000);
      schedule(problem === "limited" && reason instanceof HttpError && reason.wait > 0 ? reason.wait : delay);
    }

    async function poll() {
      due = -1;
      active = new AbortController();
      const { signal } = active;
      try {
        const next = await request<Snapshot>(id ? `/${encodeURIComponent(id)}?after=${cursor}` : "",
          signal, id ? "GET" : "POST");
        if (signal.aborted) return;
        accept(next);
        setError(old => old && lasting.has(old) ? old : null);
        schedule(interval);
      } catch (reason) {
        if (!signal.aborted) recover(reason);
      }
    }

    send.current = async ({ stock, faults, quantity, size, parked }) => {
      if (!confirmed || writing || !id) return;
      writing = true;
      setBusy(true);
      setError(null);
      window.clearTimeout(timer);
      active.abort();
      active = new AbortController();
      const { signal } = active;
      let lost: Lost = "writeError";
      try {
        if (stock) {
          reset();
          const fresh = await request<Snapshot>("", signal, "POST", { stock });
          if (signal.aborted) return;
          accept(fresh);
        }
        const path = "/" + encodeURIComponent(confirmed.id);
        if (faults) {
          setShop({ ...confirmed, faults });
          const saved = await request<Faults>(path + "/faults", signal, "PUT", faults);
          if (signal.aborted) return;
          confirmed = { ...confirmed, faults: saved };
          setShop(confirmed);
        }
        if (parked) {
          await request(path + "/parked/" + encodeURIComponent(parked.messageId), signal, "POST", { action: parked.action });
        } else if (size) {
          await request(path + "/bursts", signal, "POST", { size, quantity });
        } else if (quantity) {
          lost = "orderError";
          await placeOrder(path, signal, quantity);
        }
        if (signal.aborted) return;
        schedule(interval);
        return confirmed;
      } catch (reason) {
        if (!signal.aborted) {
          setShop(confirmed);
          recover(reason, lost);
        }
      } finally {
        writing = false;
        if (!signal.aborted) setBusy(false);
      }
    };

    function visibility() {
      window.clearTimeout(timer);
      if (!writing && !document.hidden && due !== -1) schedule(Math.max(0, due - Date.now()));
    }

    document.addEventListener("visibilitychange", visibility);
    schedule(0);
    return () => {
      document.removeEventListener("visibilitychange", visibility);
      window.clearTimeout(timer);
      active?.abort();
    };
  }, []);

  return {
    shop, busy: busy || error === "limited", error,
    history,
    run: (action: Action) => send.current(action),
    trace: useCallback((orderId: string, signal: AbortSignal) =>
      request<Trace>(`/${encodeURIComponent(shop?.id ?? "")}/orders/${encodeURIComponent(orderId)}`, signal), [shop?.id]),
  };
}
