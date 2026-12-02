export const ms = (v: number | null | undefined) => (v == null ? '—' : v >= 10_000 ? `${(v / 1000).toFixed(1)} s` : `${Math.round(v)} ms`);
export const num = (v: number | null | undefined, digits = 1) => (v == null ? '—' : v.toFixed(digits));
export const pct = (v: number | null | undefined) => (v == null ? '—' : `${v.toFixed(0)}%`);
export const mib = (v: number | null | undefined) => (v == null ? '—' : v >= 1024 ? `${(v / 1024).toFixed(1)} GiB` : `${Math.round(v)} MiB`);
export const time = (t: number) => new Date(t).toLocaleTimeString();
