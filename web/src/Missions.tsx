import { useEffect, useState } from "react";
import type { Snapshot } from "./contract.ts";
import type { Messages } from "./i18n.ts";
import { missions, plan, detect, sources, type Mission, type Run } from "./missions.ts";
import { peak } from "./series.ts";
import { readStored, writeStored } from "./storage.ts";
import type { useShop } from "./useShop.ts";

const key = (id: Mission) => "break-the-shop.done." + id;

export function Menu({ t }: { t: Messages }) {
  return <section className="guides">
    <h2>{t.missions}</h2>
    <p>{t.fresh}</p>
    <div>{missions.map((id, i) =>
      <a key={id} href={"#mission-" + id}>
        <span>{(i + 1).toLocaleString(t.locale)} ↗ {readStored(key(id), true) && <b className="ok" role="img" aria-label={t.done}>✓</b>}</span>
        <strong>{t[`${id}Title`]}</strong>
        <small>{t[`${id}Break`]}</small>
      </a>)}</div>
  </section>;
}

function result(id: Mission, shop: Snapshot, t: Messages, lang: string) {
  const num = (n: number) => n.toLocaleString(lang);
  const money = (n: number) => (n / 100).toLocaleString(lang, { style: "currency", currency: "PLN" });
  const order = shop.orders[0];
  switch (id) {
    case "queue": return shop.bursts[0]?.durationMs == null ? t.running :
      `${t.consumers}: ${num(shop.bursts[0].consumers)} · ${num(shop.bursts[0].durationMs)} ms`;
    case "bank": return `${t.lostMs}: ${num(shop.bank.lostMs)} ms · ${t.rejected}: ${num(shop.bank.rejected)}`;
    case "last-piece": return `${t.sold}: ${num(shop.stock.sold)} · ${t.oversold}: ${num(shop.stock.oversold)}`;
    case "parked": return `${t.parked}: ${num(shop.parked.length)} · ${order ? t[order.status] : t.running}`;
    case "outbox": return order && `${t[order.status]} · ${t.chargedCents}: ${money(order.chargedCents)}`;
    case "twice": return order && `${t.chargedCents}: ${money(order.chargedCents)} / ${money(order.totalCents)}`;
    case "saga": return order && `${t[order.status]} · ${t.refundedCents}: ${money(order.refundedCents)}`;
  }
}

export function Guide({ id, api, t, lang, onStart }: {
  id: Mission; api: ReturnType<typeof useShop>; t: Messages; lang: string; onStart: () => void;
}) {
  const [run, setRun] = useState<Run & { previousPeak: number }>();
  const [pending, setPending] = useState<{ before: Snapshot | undefined }>();
  const [review, setReview] = useState(false);
  const { shop, busy } = api;
  const phase = pending ? "waiting" : run ? detect(id, shop, run) : "start";
  const before = pending ? pending.before : run?.before;
  const high = run && id === "queue" ? peak(api.history, run.start) : 0;
  useEffect(() => {
    if (phase === "done") writeStored(key(id), "1", true);
  }, [phase, id]);

  async function launch(previous?: Snapshot) {
    setPending({ before: previous });
    setReview(false);
    onStart();
    const start = await api.run(plan(id, previous));
    setRun(start && { start, previousPeak: high, ...(previous && { before: previous }) });
    setPending(undefined);
  }

  return <section className="guide">
    <h2>{t[`${id}Title`]}</h2>
    <div role="status">
      <p>{phase === "done" ? t.done : phase === "miss" ? t.miss :
        phase === "waiting" ? t.running : review ? t[`${id}Damage`] : t[`${id}Break`]}</p>
      {shop && phase !== "start" && (before || phase !== "waiting") && <div className="comparison">
        {before && <div><small>{t.before}</small>{result(id, before, t, lang)}
          {id === "queue" && <small>{t.peak} · {run?.previousPeak ? run.previousPeak.toLocaleString(lang) : t.noSample}</small>}</div>}
        <div><small>{before ? t.after : t.before}</small>{phase === "waiting" && (pending || id === "queue" || id === "saga") ? t.running : result(id, shop, t, lang)}
          {id === "queue" && <small>{t.peak} · {high ? high.toLocaleString(lang) : t.noSample}</small>}</div>
      </div>}
      {phase === "done" && <>
        <strong>{t[`${id}Pattern`]}</strong>
        <p>{t[`${id}Done`]}</p>
        <a href={`https://github.com/Tolemak/break-the-shop/blob/main/src/${sources[id]}.php`}>{t.source} ↗</a>
      </>}
    </div>
    <fieldset className="actions" disabled={busy || !shop}>
      {phase === "start" ? <button className="place" onClick={() => launch()}>{t.breakIt}</button> :
        <button onClick={() => launch()}>{t.restart}</button>}
      {phase === "damage" && shop && (review ?
        <button className="place" onClick={() => launch(shop)}>{id === "parked" ? t.retry : t.fix}</button> :
        <button className="place" onClick={() => setReview(true)}>{t.damage}</button>)}
    </fieldset>
  </section>;
}
