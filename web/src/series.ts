import type { ServiceMetrics, Snapshot } from "./contract.ts";

export const services = ["ordering", "inventory", "payment", "shipping"] as const;
export type Sample = { at: number; metrics: Snapshot["metrics"] };

export function depth(metrics: ServiceMetrics) {
  return metrics.queued + metrics.delayed + metrics.running;
}

export function sample(history: Sample[], next: Sample) {
  return [...history.filter(point => next.at - point.at <= 60000), next];
}


export function peak(history: Sample[], start: Snapshot) {
  const index = history.findIndex(point => point.metrics === start.metrics);
  return Math.max(0, ...history.slice(Math.max(index, 0)).flatMap(point =>
    services.map(service => depth(point.metrics[service]))));
}
