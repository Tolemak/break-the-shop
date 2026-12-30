import { useEffect, useState, type ReactNode } from "react";
import type { Snapshot } from "./contract.ts";
import type { Messages } from "./i18n.ts";
import { missions, plan, detect, sources, type Mission, type Phase, type Run } from "./missions.ts";
import { peak, stalled } from "./series.ts";
import { readStored, writeStored } from "./storage.ts";
import type { useShop } from "./useShop.ts";

type Api = ReturnType<typeof useShop>;
type Attempt = Run & { peak: number; previousPeak: number };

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
    case "twice": return order && `${t.chargedCents}: ${money(order.chargedCents)} / ${money(order.totalCents)}`;
    case "saga": return order && `${t[order.status]} · ${t.refundedCents}: ${money(order.refundedCents)}`;
  }
}

function highest(id: Mission, run: Attempt | undefined, history: Api["history"]) {
  return run && id === "queue" ? Math.max(run.peak, peak(history, run.start)) : 0;
}

function useMission(id: Mission, api: Api, onStart: () => void) {
  const [run, setRun] = useState<Attempt>();
  const [pending, setPending] = useState<{ before: Snapshot | undefined }>();
  const { shop } = api;
  const phase: Phase = pending ? "waiting" : run ? detect(id, shop, run) : "start";
  const high = highest(id, run, api.history);
  if (run && high > run.peak) setRun({ ...run, peak: high });
  const previousPeak = run?.before ? run.previousPeak : high;
  const unrepaired = phase === "damage" ? run?.before : undefined;
  const before = pending ? pending.before : unrepaired ? undefined : run?.before;

  useEffect(() => {
    if (phase === "done") writeStored(key(id), "1", true);
  }, [phase, id]);

  async function launch(previous?: Snapshot) {
    setPending({ before: previous });
    onStart();
    const reply = await api.run(plan(id, previous, !!unrepaired));
    setPending(undefined);
    if (!reply) return;
    const { start: from, sent } = reply;
    if (!sent && !previous && from.id === shop?.id) return;
    setRun({ start: from, unconfirmed: !sent, peak: 0, previousPeak, ...(previous && { before: previous }) });
  }

  return {
    phase, before, previousPeak, launch, sending: !!pending,
    shown: unrepaired ?? shop, high: phase === "damage" ? previousPeak : high,
  };
}

function message(id: Mission, phase: Phase, review: boolean, stuck: boolean, t: Messages) {
  switch (phase) {
    case "done": return t.done;
    case "miss": return t.miss;
    case "alone": return t.alone;
    case "slower": return t.slower;
    case "waiting": return stuck ? t.noWorkers : t.running;
    default: return review ? t[`${id}Damage`] : t[`${id}Break`];
  }
}

function Side({ label, high, t, children }: { label: string; high: number | null; t: Messages; children: ReactNode }) {
  return <div><small>{label}</small>{children}
    {high !== null && <small>{t.peak} · {high ? high.toLocaleString(t.locale) : t.noSample}</small>}</div>;
}

function Comparison({ id, mission, t, lang }: {
  id: Mission; mission: ReturnType<typeof useMission>; t: Messages; lang: string;
}) {
  const { phase, before, shown, sending } = mission;
  if (!shown || phase === "start" || (!before && phase === "waiting")) return null;
  const queue = id === "queue";
  const running = phase === "waiting" && (sending || queue || id === "saga");
  return <div className="comparison">
    {before && <Side label={t.before} high={queue ? mission.previousPeak : null} t={t}>{result(id, before, t, lang)}</Side>}
    <Side label={before ? t.after : t.before} high={queue ? mission.high : null} t={t}>
      {running ? t.running : result(id, shown, t, lang)}</Side>
  </div>;
}

export function Guide({ id, api, t, lang, onStart }: {
  id: Mission; api: Api; t: Messages; lang: string; onStart: () => void;
}) {
  const [review, setReview] = useState(false);
  const mission = useMission(id, api, onStart);
  const { phase, shown, launch } = mission;

  function restart() {
    setReview(false);
    launch();
  }

  return <section className="guide">
    <h2>{t[`${id}Title`]}</h2>
    <div role="status">
      <p>{message(id, phase, review, stalled(api.history), t)}</p>
      <Comparison id={id} mission={mission} t={t} lang={lang} />
      {phase === "done" && <>
        <strong>{t[`${id}Pattern`]}</strong>
        <p>{t[`${id}Done`]}</p>
        <a href={`https://github.com/Tolemak/break-the-shop/blob/main/src/${sources[id]}.php`}>{t.source} ↗</a>
      </>}
    </div>
    <fieldset className="actions" disabled={api.busy || !api.shop}>
      {phase === "start" ? <button className="place" onClick={restart}>{t.breakIt}</button> :
        <button onClick={restart}>{t.restart}</button>}
      {phase === "damage" && shown && (review ?
        <button className="place" onClick={() => launch(shown)}>{id === "parked" ? t.retry : t.fix}</button> :
        <button className="place" onClick={() => setReview(true)}>{t.damage}</button>)}
    </fieldset>
  </section>;
}
