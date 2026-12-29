import { useEffect, useRef, useState } from "react";
import type { Snapshot, Trace } from "./contract.ts";
import { MESSAGES, type Lang } from "./i18n.ts";
import { waterfall } from "./trace.ts";
import type { useShop } from "./useShop.ts";

type Api = ReturnType<typeof useShop>;

export function TraceView({ api, selected, pick, lang }: {
  api: Api; selected: string | undefined; pick: (id: string) => void; lang: Lang;
}) {
  const orders = api.shop!.orders;
  const order = orders.find(item => item.id === selected) ?? orders[0];
  const t = MESSAGES[lang];
  return <section>
    <h2>{t.trace}</h2>
    {!order ? t.empty : <>
      <label>{t.order}
        <select value={order.id} onChange={event => pick(event.target.value)}>
          {orders.map(item => <option key={item.id} value={item.id}>#{item.number.toLocaleString(lang)} · {t[item.status]}</option>)}
        </select>
      </label>
      <Details key={order.id} id={order.id} load={api.trace} refresh={api.shop!} lang={lang} />
    </>}
  </section>;
}

function Details({ id, load, refresh, lang }: {
  id: string; load: Api["trace"]; refresh: Snapshot; lang: Lang;
}) {
  const [data, setData] = useState<(Trace & { receivedAt: number }) | null>();
  const request = useRef<() => void>(() => {});
  const complete = useRef(false);
  const cursor = useRef(-1);
  const t = MESSAGES[lang];
  useEffect(() => {
    let cancel: (() => void) | undefined;
    let queued = false;
    function fail() {
      complete.current = false;
      setData(null);
    }
    function fetchTrace() {
      if (cancel) {
        queued = true;
        return;
      }
      queued = false;
      const controller = new AbortController();
      const { signal } = controller;
      function finish() {
        clearTimeout(timer);
        cancel = undefined;
        if (queued) fetchTrace();
      }
      const timer = setTimeout(() => {
        controller.abort();
        fail();
        finish();
      }, 10_000);
      cancel = () => {
        clearTimeout(timer);
        controller.abort();
      };
      load(id, signal).then(value => {
        if (signal.aborted) return;
        complete.current = (value.order.status === "completed" || value.order.status === "cancelled") &&
          value.spans.every(span => span.finishedAt !== null);
        setData({ ...value, receivedAt: Date.now() });
      }).catch(() => {
        if (!signal.aborted) fail();
      }).finally(() => {
        if (!signal.aborted) finish();
      });
    }
    complete.current = false;
    request.current = fetchTrace;
    return () => cancel?.();
  }, [id, load]);
  useEffect(() => {
    // A delivery ends before its next messages are published, so a finished trace can still grow.
    // The cursor also shows work that started and ended between two reads.
    const working = Object.values(refresh.metrics).some(({ queued, running }) => queued + running > 0);
    if (!complete.current || working || cursor.current !== refresh.cursor) request.current();
    cursor.current = refresh.cursor;
  }, [id, load, refresh]);
  if (!data) return <p role="status">{data === null ? t.traceError : t.loading}</p>;
  const num = (n: number) => n.toLocaleString(lang);
  return <>
    <p>{t.wait} ░ / {t.work} ▰</p>
    <div className="scroll" tabIndex={0}>
      {waterfall(data.spans, data.receivedAt).map(({ span, level, wait, work, duration, offset }) =>
        <div className="span" key={span.id}>
          <div style={{ paddingInlineStart: Math.min(level, 6) * 10 }}>
            <strong>{span.message}</strong> · {t[span.service]}
            <small>{t.attempt} {num(span.attempt)} · {span.consumer ?? t.waiting}</small>
          </div>
          <div className="track">
            <div style={{ marginLeft: `min(${offset * 100}%, 100% - 3px)` }}>
              <span style={{ width: wait / duration * 100 + "%" }} />
              <b style={{ width: work / duration * 100 + "%" }} />
            </div>
            <small>{t.wait} {num(wait)} ms · {t.work} {num(work)} ms</small>
          </div>
          <strong className={span.outcome === "failed" || span.outcome === "duplicate_applied" ? "bad" : span.outcome === "handled" ? "ok" : ""}>
            {span.outcome ? t[span.outcome] : span.startedAt === null ? t.waiting : t.work}
            {span.error && " · " + t[span.error]}
          </strong>
        </div>)}
    </div>
    <h3>{t.journal}</h3>
    {data.saga.map(step => <article key={`${step.at}:${step.trigger}:${step.from}:${step.to}`}>
      {new Date(step.at).toLocaleTimeString(lang)} · {step.trigger} · {step.from && t[step.from]} → {t[step.to]}
      <small>{t.commands} · {step.commands.join(", ") || "∅"}</small>
    </article>)}
  </>;
}
