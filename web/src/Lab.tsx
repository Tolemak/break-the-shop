import { useState } from "react";
import type { Faults, Snapshot } from "./contract.ts";
import { describeEvent } from "./events.ts";
import { defaults, FULL_STOCK } from "./missions.ts";
import { Traffic } from "./Traffic.tsx";
import { TraceView } from "./TraceView.tsx";
import { MESSAGES, type Lang, type Messages } from "./i18n.ts";
import { useShop } from "./useShop.ts";

const switches = {
  faults: ["inventory", "payment", "shipping", "duplicates", "slow", "bankTimeout"],
  protections: ["deduplication", "atomicStock", "breaker", "admission", "parking"],
  scale: ["consumers"],
} as const;
type Api = ReturnType<typeof useShop>;
type Props = { api: Api; lang: Lang };
const scenarios = ["payments", "protected", "unprotected"] as const;
type Scenario = typeof scenarios[number];
type Switch = typeof switches[keyof typeof switches][number];
/** Kept above the lab, which starts over with every new shop */
export type Choice = { name: Scenario; shopId: string };

function scenarioFaults(name: Scenario): Faults {
  return {
    ...defaults,
    down: { inventory: false, payment: name === "payments", shipping: false },
    duplicates: name !== "payments",
    slow: false,
    deduplication: name !== "unprotected",
  };
}

function toggle(faults: Faults, key: Switch): [boolean, Faults] {
  if (key === "inventory" || key === "payment" || key === "shipping") {
    const checked = faults.down[key];
    return [checked, { ...faults, down: { ...faults.down, [key]: !checked } }];
  }
  if (key === "consumers") return [faults.consumers === 3, { ...faults, consumers: faults.consumers === 3 ? 1 : 3 }];
  return [faults[key], { ...faults, [key]: !faults[key] }];
}

export function Checkout({ api, lang }: Props) {
  const t = MESSAGES[lang];
  const [quantity, setQuantity] = useState(1);
  const [size, setSize] = useState(5);
  return <fieldset disabled={api.busy}>
    <label>{t.quantity}
      <select value={quantity} onChange={event => setQuantity(Number(event.target.value))}>
        {[1, 2, 3].map(n => <option key={n} value={n}>{n.toLocaleString(lang)}</option>)}
      </select>
    </label>
    <button className="place" onClick={() => api.run({ quantity })}>
      {t.place}
      <small>{(quantity * api.shop!.product.priceCents / 100).toLocaleString(lang, { style: "currency", currency: "PLN" })}</small>
    </button>
    <label>{t.size}
      <select value={size} onChange={event => setSize(Number(event.target.value))}>
        {Array.from({ length: 9 }, (_, i) => i + 2).map(n => <option key={n} value={n}>{n.toLocaleString(lang)}</option>)}
      </select>
    </label>
    <button onClick={() => api.run({ size, quantity })}>{t.burst}</button>
    <button onClick={() => api.run({ stock: FULL_STOCK })}>{t.newShop}</button>
  </fieldset>;
}

export function Controls({ api, t }: { api: Api; t: Messages }) {
  const faults = api.shop!.faults;
  return <fieldset disabled={api.busy}><section className="controls">
    {(["faults", "protections", "scale"] as const).map(group =>
      <div key={group}><h2>{t[group]}</h2>
        {switches[group].map((key: Switch) => {
          const [checked, next] = toggle(faults, key);
          return <button key={key} role="switch" aria-checked={checked} aria-describedby={key}
            onClick={() => api.run({ faults: next })}>
            <strong>{key in faults.down ? t[`${key as keyof Faults["down"]}_down`] : t[key]}
              {key === "consumers" && " × " + faults.consumers.toLocaleString(t.locale)}</strong>
            <small id={key} aria-hidden="true">{t[`${key}Hint`]}</small>
          </button>;
        })}
      </div>)}
  </section></fieldset>;
}

function Guides({ t, selected, play }: { t: Messages; selected: Scenario | undefined; play: (name: Scenario) => void }) {
  return (
    <section className="guides">
      <h2>{t.scenarios}</h2>
      <div>
        {scenarios.map((name, index) => (
          <button key={name} aria-describedby={name} className={selected === name ? "selected" : ""}
            onClick={() => play(name)}>
            <span aria-hidden="true">{(index + 1).toLocaleString(t.locale, { minimumIntegerDigits: 2 })} ↗</span>
            <strong>{t[name]}</strong>
            <small aria-hidden="true" id={name}>{t[`${name}Watch`]}</small>
          </button>
        ))}
      </div>
    </section>
  );
}

function Records({ shop, t, money, pick, lang }: { pick: (id: string) => void; lang: Lang; shop: Snapshot; t: Messages; money: (cents: number) => string }) {
  return (
    <>
      <div className="records">
        <section>
          <h2>{t.orders}</h2>
          {!shop.orders.length && <p>{t.empty}</p>}
          <div className="scroll" tabIndex={0}>
            {shop.orders.map(order => (
              <article key={order.id}>
                <button onClick={() => pick(order.id)}>#{order.number.toLocaleString(lang)} · {order.quantity.toLocaleString(lang)} × {money(shop.product.priceCents)} · {t.trace} ↗</button>
                <b>{t[order.status]}{order.reason && " · " + t[order.reason]}</b>
                <small>{t.chargedCents} {money(order.chargedCents)} · {t.refundedCents} {money(order.refundedCents)}</small>
              </article>
            ))}
          </div>
        </section>
        <section>
          <h2>{t.stock}</h2>
          <dl>{(["initial", "available", "reserved", "sold", "oversold"] as const).map(key =>
            <div key={key}><dt>{t[key]}</dt><dd>{shop.stock[key].toLocaleString(lang)}</dd></div>)}</dl>
          <h2>{t.ledger}</h2>
          <dl>{(["chargedCents", "refundedCents", "expectedCents"] as const).map(key =>
            <div key={key}><dt>{t[key]}</dt><dd>{money(shop.ledger[key])}</dd></div>)}</dl>
          <div role="status">
            {shop.settled && <strong className={shop.consistent ? "ok" : "bad"}>
              {shop.consistent ? "✓ " + t.consistent : "× " + t.inconsistent}
            </strong>}
          </div>
        </section>
      </div>
    </>
  );
}

export function Lab({ api, lang, choice, choose }: Props & { choice: Choice | undefined; choose: (choice: Choice) => void }) {
  const t = MESSAGES[lang];
  const shop = api.shop!;
  const tabs = ["orders", "traffic", "trace", "parked", "log"] as const;
  const [tab, select] = useState<typeof tabs[number]>("orders");
  const [selected, pick] = useState<string>();
  const format = new Intl.NumberFormat(lang, { style: "currency", currency: "PLN" });

  async function play(name: Scenario) {
    choose({ name, shopId: shop.id });
    const result = await api.run({
      faults: scenarioFaults(name), quantity: 1, ...(shop.stock.available === 0 && { stock: FULL_STOCK }),
    });
    if (result) choose({ name, shopId: result.start.id });
  }

  return <>
    <div className="actions">{tabs.map(name =>
      <button key={name} aria-pressed={tab === name} onClick={() => select(name)}>
        {t[name]}{name === "parked" && <b> ({shop.parked.length.toLocaleString(lang)})</b>}
      </button>)}</div>
    {tab === "orders" && <>
      <Records shop={shop} lang={lang} t={t} money={cents => format.format(cents / 100)}
        pick={id => { pick(id); select("trace"); }} />
      <fieldset disabled={api.busy}><Guides t={t} play={play}
        selected={choice?.shopId === shop.id ? choice.name : undefined} /></fieldset>
    </>}
    {tab === "traffic" && <Traffic shop={shop} history={api.history} lang={lang} />}
    {tab === "trace" && <TraceView api={api} selected={selected} pick={pick} lang={lang} />}
    {tab === "parked" && <section>
      <h2>{t.parked} ({shop.parked.length.toLocaleString(lang)})</h2>
      {!shop.parked.length && <p>{t.noParked}</p>}
      {shop.parked.map(item => <article key={item.messageId}>
        <strong>#{item.orderNumber.toLocaleString(lang)} · {t[item.service]} · {item.message}</strong>
        <small>{new Date(item.parkedAt).toLocaleString(lang)} · {t.attempt} {item.attempts.toLocaleString(lang)} · {t[item.error]}</small>
        <fieldset className="actions" disabled={api.busy}>
          {(["retry", "discard"] as const).map(action => <button key={action}
            onClick={() => api.run({ parked: { messageId: item.messageId, action } })}>{t[action]}</button>)}
        </fieldset>
      </article>)}
    </section>}
    {tab === "log" && <section>
      <h2>{t.log} ({shop.events.length.toLocaleString(lang)})</h2>
      <ol className="scroll" tabIndex={0}>{shop.events.map(event =>
        <li key={event.seq}>{describeEvent(event, t)}</li>)}</ol>
    </section>}
  </>;
}
