import type { TimelineEvent } from "./contract.ts";
import type { Messages } from "./i18n.ts";

export function nextEvent(events: TimelineEvent[], current?: TimelineEvent) {
  const pending = events.filter(event => event.seq > (current?.seq ?? -1));
  return pending.length > 40 ? pending.at(-1) : pending[0];
}

export function describeEvent(event: TimelineEvent, t: Messages) {
  return [
    event.orderNumber && "#" + event.orderNumber.toLocaleString(t.locale),
    t[event.service] + (event.target ? " → " + t[event.target] : ""), event.kind !== "order_status" && event.message, event.kind === "parked" ? t.parkedEvent : t[event.kind],
    event.status && t[event.status], event.attempt && t.attempt + " " + event.attempt.toLocaleString(t.locale),
    event.delayMs && event.delayMs.toLocaleString(t.locale) + " ms",
  ].filter(Boolean).join(" · ");
}
