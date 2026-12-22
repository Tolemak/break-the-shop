import type { Snapshot } from "./contract.ts";
import { MESSAGES, type Lang } from "./i18n.ts";
import { services, depth, type Sample } from "./series.ts";

export function Traffic({ shop, history, lang }: { shop: Snapshot; history: Sample[]; lang: Lang }) {
  const t = MESSAGES[lang];
  const num = (n: number) => n.toLocaleString(lang);
  const ms = (n: number | null) => n === null ? "∅" : num(n) + " ms";
  const end = history.at(-1)?.at ?? 0;
  const max = Math.max(1, ...history.flatMap(point => services.map(service => depth(point.metrics[service]))));
  const bank = shop.bank;
  return <section>
    <h2>{t.traffic}</h2>
    <p>{t.history} · {num(0)} … {num(max)}</p>
    <div className="charts">{services.map(service =>
      <div key={service}>
        <strong>{t[service]} · {num(depth(shop.metrics[service]))}</strong>
        <svg viewBox="0 0 300 90" role="img" aria-label={t[service] + " · " + t.history}>
          <polyline points={history.map(point =>
            `${300 - (end - point.at) / 200},${86 - 82 * depth(point.metrics[service]) / max}`).join(" ")} />
          <circle cx="297" cy={86 - 82 * depth(shop.metrics[service]) / max} r="3" />
        </svg>
        <small className="axis"><span>−{num(60)} s</span><span>{t.now}</span></small>
      </div>)}</div>
    <table>
      <thead><tr><th>{t.service}</th><th>{t.wait} p50</th><th>{t.wait} p95</th><th>{t.failures}</th></tr></thead>
      <tbody>{services.map(service => {
        const metrics = shop.metrics[service];
        return <tr key={service}><th>{t[service]}</th><td>{ms(metrics.waitP50Ms)}</td>
          <td>{ms(metrics.waitP95Ms)}</td><td>{num(metrics.failed)}</td></tr>;
      })}</tbody>
    </table>
    <h3>{t.breaker} · {t[bank.state]}</h3>
    <p>{t.calls} {num(bank.calls)} · {t.rejected} {num(bank.rejected)} · {t.lostMs} {ms(bank.lostMs)}</p>
    <h3>{t.bursts}</h3>
    <table>
      <thead><tr><th>{t.accepted}</th><th>{t.consumers}</th><th>{t.breaker}</th><th>{t.duration}</th></tr></thead>
      <tbody>{shop.bursts.map(burst => <tr key={burst.id}>
        <td>{num(burst.accepted)} / {num(burst.size)}</td><td>{num(burst.consumers)}</td>
        <td>{burst.breaker ? "✓" : "×"}</td><td>{burst.durationMs === null ? t.running : ms(burst.durationMs)}</td>
      </tr>)}</tbody>
    </table>
  </section>;
}
