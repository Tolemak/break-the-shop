import { useEffect, useState } from "react";
import { Flow } from "./Flow.tsx";
import { MESSAGES, type Lang } from "./i18n.ts";
import { useShop } from "./useShop.ts";
import { Guide, Menu } from "./Missions.tsx";
import { defaults, missions, type Mission } from "./missions.ts";
import { Lab, Controls, Checkout, type Choice } from "./Lab.tsx";

export function Shop({ lang }: { lang: Lang }) {
  const t = MESSAGES[lang];
  const api = useShop();
  const { shop, error } = api;
  const [hash, setHash] = useState(location.hash);
  const [started, setStarted] = useState<Mission>();
  const [choice, choose] = useState<Choice>();
  useEffect(() => {
    const change = () => setHash(location.hash);
    window.addEventListener("hashchange", change);
    return () => window.removeEventListener("hashchange", change);
  }, []);
  const lab = hash === "#lab";
  const mission = missions.find(id => hash === "#mission-" + id);
  const idle = !!mission && started !== mission;
  return (
    <main>
      <nav className="actions">
        <a href="#missions" aria-current={!lab ? "page" : undefined}>{t.missions}</a>
        <a href="#lab" aria-current={lab ? "page" : undefined}>{t.lab}</a>
      </nav>
      <header>
        <div>
          <h1>{t.title}</h1>
          <p>{t.intro}</p>
        </div>
        {lab && shop && <Checkout api={api} lang={lang} />}
      </header>
      {error ? <p role="alert">{t[error]}</p> : !shop && <p role="status">{t.connecting}</p>}
      <div className="console">
        {shop && <Flow key={shop.id + idle} shop={idle ? { ...shop, events: [], faults: defaults } : shop} t={t} />}
        {lab ? shop && <Controls api={api} t={t} /> :
          mission ? <Guide key={mission} id={mission} api={api} t={t} lang={lang} onStart={() => setStarted(mission)} /> : <Menu t={t} />}
      </div>
      {lab && shop && <Lab key={shop.id} api={api} lang={lang} choice={choice} choose={choose} />}
    </main>
  );
}
