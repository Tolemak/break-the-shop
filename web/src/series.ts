import type { ServiceMetrics, Snapshot } from "./contract.ts";

export const services = ["ordering", "inventory", "payment", "shipping"] as const;
export type Sample = { at: number; metrics: Snapshot["metrics"] };

export function depth(metrics: ServiceMetrics) {
  return metrics.queued + metrics.delayed + metrics.running;
}

export function sample(history: Sample[], next: Sample) {
  return [...history.filter(point => next.at - point.at <= 60000), next];
}

function starved({ metrics }: Sample) {
  return services.some(service => metrics[service].queued > 0)
    && services.every(service => metrics[service].running === 0);
}

/** The counters cover a sliding window, so a partial fall is only old work leaving it; all at zero is a new shop */
function progressed({ metrics: before }: Sample, { metrics: after }: Sample) {
  const idle = (metrics: Sample["metrics"]) =>
    services.every(service => metrics[service].finished + metrics[service].failed === 0);
  return services.some(service => after[service].finished > before[service].finished
    || after[service].failed > before[service].failed) || (idle(after) && !idle(before));
}

/** For five seconds of samples messages have waited and no worker has taken any */
export function stalled(history: Sample[]) {
  const last = history.at(-1);
  const start = history.findLast((point, index) => {
    const previous = history[index - 1];
    return !previous || !starved(previous) || !starved(point) || progressed(previous, point);
  });
  return !!last && !!start && last.at - start.at >= 5000;
}

export function peak(history: Sample[], start: Snapshot) {
  const index = history.findIndex(point => point.metrics === start.metrics);
  return Math.max(0, ...history.slice(Math.max(index, 0)).flatMap(point =>
    services.map(service => depth(point.metrics[service]))));
}
