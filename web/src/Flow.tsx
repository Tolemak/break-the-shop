import { useEffect, useState } from "react";
import type { Service, Snapshot, TimelineEvent } from "./contract.ts";
import { describeEvent, nextEvent } from "./events.ts";
import type { Messages } from "./i18n.ts";

import { services, depth } from "./series.ts";
const points = {
  ordering: [88, 52], inventory: [392, 52], payment: [88, 256], shipping: [392, 256],
};
const hub = "240 154";

function route(service: Service) {
  const [x, y] = points[service];
  return `${x} ${y} L${x} 154`;
}

function usePlayback(events: TimelineEvent[]) {
  const [current, setCurrent] = useState<TimelineEvent>();
  const [retry, setRetry] = useState<TimelineEvent>();
  const next = nextEvent(events, current);
  const pace = events.filter(event => event.seq > (current?.seq ?? -1)).length > 6 ? 90 : 320;
  useEffect(() => {
    if (!next) return;
    const timer = window.setTimeout(() => {
      setCurrent(next);
      if (next.kind === "retry_scheduled") setRetry(next);
    }, current ? pace : 0);
    return () => window.clearTimeout(timer);
  }, [next, current, pace]);
  return { current, retry };
}

function seconds(ms: number) {
  return (ms / 1000).toLocaleString(document.documentElement.lang || "en", {
    minimumFractionDigits: 1, maximumFractionDigits: 1,
  });
}

function Countdown({ event }: { event: TimelineEvent }) {
  const [left, setLeft] = useState(event.delayMs ?? 0);
  useEffect(() => {
    const end = Date.now() + (event.delayMs ?? 0);
    const timer = window.setInterval(() => {
      const remaining = end - Date.now();
      setLeft(remaining);
      if (remaining <= 0) window.clearInterval(timer);
    }, 100);
    return () => window.clearInterval(timer);
  }, [event]);
  return left > 0 ? (
    <g className="countdown">
      <circle cx="203" cy="197" r="6" />
      <text x="250" y="203">{seconds(left)} s</text>
    </g>
  ) : null;
}

function startMotion(node: SVGAnimateMotionElement | null) {
  node?.beginElement?.();
}

function Packet({ event }: { event: TimelineEvent }) {
  const { kind, service, target } = event;
  const destination = kind === "delivered" ? target ?? service : service;
  const [x, y] = points[destination];
  const edge = y < 154 ? 87 : 221;
  let path: string;
  if (kind === "published") path = `M${x} ${edge} L${x} 154 L${hub}`;
  else if (kind === "delivered") path = `M${hub} L${x} 154 L${x} ${edge}`;
  else if (kind === "duplicate_ignored") path = `M${x} 154 L${x} ${edge} L${x} 154`;
  else return null;
  return (
    <circle className="packet" r="8">
      <animateMotion begin="indefinite" ref={startMotion} dur="0.3s" path={path} fill="freeze" />
    </circle>
  );
}

export function Flow({ shop, t }: { shop: Snapshot; t: Messages }) {
  const { current, retry } = usePlayback(shop.events);
  return (
    <section className="flow">
      <h2>{t.map}</h2>
      <div className="depth">{services.map(service =>
        <small key={service}>{t[service]} · {t.depth} {depth(shop.metrics[service]).toLocaleString(t.locale)}
          {(service === "inventory" || service === "payment") && shop.faults.consumers === 3 &&
            " · " + t.consumers + " × " + shop.faults.consumers.toLocaleString(t.locale)}</small>)}</div>
      <svg viewBox="0 0 480 308" role="img" aria-label={services.map(service =>
        t[service] + " " + (service !== "ordering" && shop.faults.down[service] ? t.down : t.up)
      ).join(", ") + " · RabbitMQ"}>
        {services.map(service => <path key={service} d={`M${route(service)} L${hub}`} />)}
        {services.map(service => {
          const down = service !== "ordering" && shop.faults.down[service];
          const [x, y] = points[service];
          const kind = current?.service === service ? current.kind : "";
          return (
            <g key={service} transform={`translate(${x} ${y})`} className={down ? "down" : ""}>
              <rect key={kind + (current?.seq ?? "")} className={kind} x="-81" y="-35" width="162" height="70" rx="9" />
              <text y="-4">{t[service]}</text>
              <text className="health" y="21">{down ? "× " + t.down : "● " + t.up}</text>
            </g>
          );
        })}
        {current && <Packet key={`packet-${current.seq}`} event={current} />}
        <g className="broker">
          <rect x="163" y="128" width="154" height="52" rx="26" />
          <text x="240" y="161">RabbitMQ</text>
        </g>
        {retry && <Countdown key={`retry-${retry.seq}`} event={retry} />}
      </svg>
      <p role="status">{current ? describeEvent(current, t) : t.waiting}</p>
    </section>
  );
}
