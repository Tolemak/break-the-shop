import type { Span } from "./contract.ts";

export function waterfall(spans: Span[], now: number) {
  const start = spans[0]?.queuedAt ?? now;
  const end = spans.reduce((latest, s) => Math.max(latest, s.finishedAt ?? now, s.startedAt ?? s.queuedAt), start);
  const duration = Math.max(1, end - start);
  const depths = new Map<string, number>();
  return spans.map(span => {
    const level = span.causationId ? (depths.get(span.causationId) ?? -1) + 1 : 0;
    depths.set(span.messageId, level);
    const begin = Math.max(span.queuedAt, span.startedAt ?? now);
    const wait = begin - span.queuedAt;
    const work = Math.max(0, (span.finishedAt ?? now) - begin);
    return { span, level, wait, work, offset: (span.queuedAt - start) / duration, duration };
  });
}
