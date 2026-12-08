"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { App, Button, Checkbox, DatePicker, Dropdown, Empty, Input, Modal, Popover, Segmented, Select, Skeleton, Table, Tag, Tooltip } from "antd";
import type { TableProps } from "antd";
import { ArrowDownOutlined, ArrowUpOutlined, DownloadOutlined, FilterOutlined, PlusOutlined, ReloadOutlined, SettingOutlined } from "@ant-design/icons";
import type { Dayjs } from "dayjs";
import { api, ApiError, download } from "@/lib/api";
import { dayjs, fmtTime } from "@/lib/format";
import type { Visit } from "@/lib/types";
import { useAdmin } from "@/components/admin/AdminProvider";
import { NoAccess, PageHead } from "@/components/admin/AdminShell";

/* ---------- Dimensions (same names as the API) ---------- */
const DIMS: Record<string, string> = {
  country: "Country", region: "Region", city: "City", device: "Device type", browser: "Browser", os: "Operating system",
  screen: "Screen size", viewport: "Window size", language: "Language", referrer: "Referrer", utm_source: "UTM source",
  utm_medium: "UTM medium", utm_campaign: "UTM campaign", page: "Page", site: "Site address", tested: "Tested website",
  group: "Device group", view: "Tester view", size: "Tester size", event: "Event", ip: "IP address",
};
const NONE = "(none)";
const PRESETS: { key: string; label: string; days?: number; hours?: number }[] = [
  { key: "24h", label: "Last 24 hours", hours: 24 }, { key: "7d", label: "Last 7 days", days: 7 }, { key: "30d", label: "Last 30 days", days: 30 },
  { key: "90d", label: "Last 90 days", days: 90 }, { key: "12m", label: "Last 12 months", days: 365 }, { key: "custom", label: "Custom range" },
];
const METRICS = [
  { key: "visitors", label: "Visitors" }, { key: "pageviews", label: "Page views" }, { key: "tests", label: "Tests run" },
] as const;
type Metric = (typeof METRICS)[number]["key"];

interface Kpis { visitors: number; sessions: number; pageviews: number; tests: number; bounce_rate: number; tests_per_session: number }
interface Row { value: string; country?: string | null; visitors: number; sessions: number; pageviews: number; tests: number }
interface Report {
  range: { from: string; to: string; interval: "hour" | "day" }; kpis: Kpis; previous: Kpis; live: number;
  series: { t: string; visitors: number; pageviews: number; tests: number }[]; breakdowns: Record<string, Row[]>;
}
interface Filter { dim: string; not: boolean; values: string[] }

/* ---------- Display helpers ---------- */
const regionNames = typeof Intl !== "undefined" && "DisplayNames" in Intl ? new Intl.DisplayNames(["en"], { type: "region" }) : null;
const flag = (cc?: string | null) => (cc && /^[A-Z]{2}$/.test(cc) ? String.fromCodePoint(...[...cc].map((c) => 0x1f1a5 + c.charCodeAt(0))) : "");
function countryName(cc?: string | null) {
  if (!cc || cc === NONE) return "Unknown";
  try { return regionNames?.of(cc) ?? cc; } catch { return cc; }
}
const DEVICE: Record<string, string> = { mobile: "Mobile", tablet: "Tablet", desktop: "Desktop", tv: "TV", bot: "Bot" };
function label(dim: string, v: string, country?: string | null) {
  if (v === NONE) return dim === "referrer" ? "Direct / none" : "Unknown";
  if (dim === "country") return `${flag(v)} ${countryName(v)}`;
  if (dim === "city" || dim === "region") return `${flag(country)} ${v}`;
  if (dim === "device") return DEVICE[v] ?? v;
  if (dim === "event") return v === "test" ? "Tester run" : "Page view";
  if (dim === "size") return v === "fill" ? "Same height" : "Same scale";
  return v;
}
const num = (n: number) => n.toLocaleString();
function change(cur: number, prev: number) {
  if (!prev) return cur ? null : 0;
  return Math.round(((cur - prev) / prev) * 1000) / 10;
}

export default function AnalyticsPage() {
  const { can } = useAdmin();
  const { message } = App.useApp();
  const [preset, setPreset] = useState("30d");
  const [custom, setCustom] = useState<[Dayjs, Dayjs] | null>(null);
  const [bots, setBots] = useState<"exclude" | "include" | "only">("exclude");
  const [q, setQ] = useState("");
  const [filters, setFilters] = useState<Filter[]>([]);
  const [report, setReport] = useState<Report | null>(null);
  const [loading, setLoading] = useState(true);
  const [metric, setMetric] = useState<Metric>("visitors");
  const [tick, setTick] = useState(0);

  /** The filters as the API wants them (same for every request on the page) */
  const query = useMemo(() => {
    const p = PRESETS.find((x) => x.key === preset);
    const now = dayjs();
    const from = preset === "custom" && custom ? custom[0].startOf("day") : p?.hours ? now.subtract(p.hours, "hour") : now.subtract(p?.days ?? 30, "day").startOf("day");
    const to = preset === "custom" && custom ? custom[1].endOf("day") : now;
    const out: Record<string, string | number | string[]> = { from: from.toISOString(), to: to.toISOString(), tz: -new Date().getTimezoneOffset(), bots };
    if (q.trim()) out.q = q.trim();
    for (const f of filters) out[`${f.not ? "x" : "f"}[${f.dim}]`] = f.values;
    return out;
    // tick: "Refresh" moves "now" forward
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [preset, custom, bots, q, filters, tick]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setReport(await api<Report>("/analytics/report", { query: { ...query, dims: "none" } }));
    } catch (e) { message.error(e instanceof ApiError ? e.message : "Could not load analytics."); }
    finally { setLoading(false); }
  }, [query, message]);
  // eslint-disable-next-line react-hooks/set-state-in-effect -- fetch when the page opens or its filters change
  useEffect(() => { if (can("analytics.view")) load(); }, [load, can]);
  if (!can("analytics.view")) return <NoAccess />;

  const addFilter = (f: Filter) => setFilters((list) => {
    const rest = list.filter((x) => !(x.dim === f.dim && x.not === f.not));
    const same = list.find((x) => x.dim === f.dim && x.not === f.not);
    const values = Array.from(new Set([...(same?.values ?? []), ...f.values]));
    return values.length ? [...rest, { ...f, values }] : rest;
  });
  const removeFilter = (i: number) => setFilters((list) => list.filter((_, j) => j !== i));

  return (
    <div className="page page-analytics">
      <PageHead title="Analytics" sub="Who visits the public tester, from where, on what, and which websites they test."
        extra={report && (
          <Tooltip title="Visitors seen in the last 5 minutes">
            <span className="analytics-live inline-flex items-center gap-2 rounded-full bg-[#e8f6ee] px-3 py-1 text-[13px] font-semibold text-[#2e7d4f]">
              <span className="relative flex size-2"><span className="absolute inline-flex size-full animate-ping rounded-full bg-[#3fb27f] opacity-60" /><span className="relative inline-flex size-2 rounded-full bg-[#2e9d67]" /></span>
              {report.live} online now
            </span>
          </Tooltip>
        )} />

      {/* Controls */}
      <div className="analytics-controls mb-3 flex flex-wrap items-center gap-2">
        <Select className="analytics-range w-44" value={preset} onChange={setPreset} options={PRESETS.map((p) => ({ value: p.key, label: p.label }))} />
        {preset === "custom" && (
          <DatePicker.RangePicker className="analytics-custom" value={custom} onChange={(v) => setCustom(v && v[0] && v[1] ? [v[0], v[1]] : null)}
            disabledDate={(d) => d.isAfter(dayjs())} />
        )}
        <Select className="analytics-bots w-44" value={bots} onChange={setBots} options={[
          { value: "exclude", label: "People only" }, { value: "include", label: "People and bots" }, { value: "only", label: "Bots only" },
        ]} />
        <Input.Search className="analytics-search w-64" allowClear placeholder="Search IP, page, website, city…" onSearch={setQ} />
        <AddFilter query={query} onAdd={addFilter} />
        <span className="flex-1" />
        <Button className="analytics-refresh" icon={<ReloadOutlined />} onClick={() => setTick((t) => t + 1)} loading={loading}>Refresh</Button>
      </div>
      {filters.length > 0 && (
        <div className="analytics-filters mb-4 flex flex-wrap items-center gap-1.5">
          {filters.map((f, i) => (
            <Tag key={`${f.dim}-${f.not}`} closable onClose={(e) => { e.preventDefault(); removeFilter(i); }} className="analytics-filter m-0 rounded-full px-3 py-1 text-[13px]" color={f.not ? "volcano" : "blue"}>
              {DIMS[f.dim]} {f.not ? "is not" : "is"} <b>{f.values.map((v) => label(f.dim, v)).join(", ")}</b>
            </Tag>
          ))}
          <Button className="analytics-filters-clear" size="small" type="link" onClick={() => setFilters([])}>Clear all</Button>
        </div>
      )}

      {/* KPIs */}
      <div className="analytics-kpis mb-4 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
        {([
          ["visitors", "Visitors", false], ["sessions", "Visits", false], ["pageviews", "Page views", false],
          ["tests", "Tests run", false], ["tests_per_session", "Tests per visit", false], ["bounce_rate", "Left without testing", true],
        ] as const).map(([k, title, lowerIsBetter]) => {
          const cur = report?.kpis[k] ?? 0;
          const ch = report ? change(cur, report.previous[k]) : 0;
          const good = ch !== null && ch !== 0 && (ch > 0) !== lowerIsBetter;
          return (
            <div key={k} className={`analytics-kpi analytics-kpi--${k} rounded-xl border border-solid border-[#e6ebf1] bg-white px-4 py-3`}>
              <div className="text-[13px] text-[#5c6978]">{title}</div>
              {report ? <div className="mt-1 text-[20px] font-medium leading-7 text-[#1f2937]">{k === "bounce_rate" ? `${cur}%` : num(cur)}</div> : <Skeleton.Input active size="small" />}
              {report && (
                <div className={`text-[12px] ${ch === null || ch === 0 ? "text-[#8a96a3]" : good ? "text-[#2e7d4f]" : "text-[#c2410c]"}`}>
                  {ch === null ? "new" : ch === 0 ? "no change" : <>{ch > 0 ? <ArrowUpOutlined /> : <ArrowDownOutlined />} {Math.abs(ch)}%</>} <span className="text-[#8a96a3]">vs period before</span>
                </div>
              )}
            </div>
          );
        })}
      </div>

      {/* Over time */}
      <div className="analytics-chart-card mb-4 rounded-xl border border-solid border-[#e6ebf1] bg-white p-4">
        <div className="mb-3 flex flex-wrap items-center gap-2">
          <b className="flex-1 text-[15px]">Over time</b>
          <Segmented<Metric> className="analytics-metric" value={metric} onChange={setMetric} options={METRICS.map((m) => ({ value: m.key, label: m.label }))} />
        </div>
        {report ? <Chart series={report.series} metric={metric} hourly={report.range.interval === "hour"} /> : <Skeleton active />}
      </div>

      <Breakdowns query={query} onPick={(dim, v, not) => addFilter({ dim, not, values: [v] })} />

      <Visits query={query} />
    </div>
  );
}

/* ---------- Add a filter: dimension, is / is not, values ---------- */
function AddFilter({ query, onAdd }: { query: Record<string, unknown>; onAdd: (f: Filter) => void }) {
  const [open, setOpen] = useState(false);
  const [dim, setDim] = useState("country");
  const [not, setNot] = useState(false);
  const [values, setValues] = useState<string[]>([]);
  const [options, setOptions] = useState<{ value: string; n: number }[]>([]);
  const [search, setSearch] = useState("");
  useEffect(() => {
    if (!open) return;
    const t = setTimeout(() => {
      api<{ data: { value: string; n: number }[] }>("/analytics/values", { query: { from: query.from as string, to: query.to as string, dim, search } })
        .then((r) => setOptions(r.data)).catch(() => setOptions([]));
    }, 250);
    return () => clearTimeout(t);
  }, [open, dim, search, query.from, query.to]);
  return (
    <Popover open={open} onOpenChange={setOpen} trigger="click" placement="bottomLeft" content={(
      <div className="analytics-add-filter grid w-80 gap-2">
        <Select className="w-full" value={dim} onChange={(d) => { setDim(d); setValues([]); setSearch(""); }} showSearch optionFilterProp="label"
          options={Object.entries(DIMS).map(([value, l]) => ({ value, label: l }))} />
        <Segmented block value={not ? "not" : "is"} onChange={(v) => setNot(v === "not")} options={[{ value: "is", label: "is" }, { value: "not", label: "is not" }]} />
        <Select mode="multiple" className="w-full" placeholder="Pick one or more values" value={values} onChange={setValues} showSearch
          filterOption={false} onSearch={setSearch} maxTagCount="responsive"
          options={options.map((o) => ({ value: o.value, label: <span className="flex justify-between gap-2"><span className="truncate">{label(dim, o.value)}</span><small className="text-[#8a96a3]">{num(o.n)}</small></span> }))} />
        <Button type="primary" disabled={!values.length} onClick={() => { onAdd({ dim, not, values }); setValues([]); setOpen(false); }}>Add filter</Button>
      </div>
    )}>
      <Button className="analytics-add-filter-btn" icon={<FilterOutlined />}>Add filter</Button>
    </Popover>
  );
}

/* ---------- Line graph (plain SVG, drawn at the real pixel width so text stays small) ---------- */
function Chart({ series, metric, hourly }: { series: Report["series"]; metric: Metric; hourly: boolean }) {
  const [hover, setHover] = useState<number | null>(null);
  const [W, setW] = useState(0);
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const el = box.current;
    if (!el) return;
    const ro = new ResizeObserver(([e]) => setW(Math.round(e.contentRect.width)));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  if (!series.length) return <Empty description="No data in this period" />;

  const H = 200, left = 36, right = 8, top = 8, bottom = 24;
  const ih = H - top - bottom, iw = Math.max(1, W - left - right);
  const values = series.map((s) => s[metric]);
  const max = Math.max(1, ...values);
  // About 4 gridlines at whole, round steps (1, 2, 5, 10, 20, 50…)
  const mag = Math.pow(10, Math.floor(Math.log10(max / 4 || 1)));
  const step = Math.max(1, [1, 2, 5, 10].map((m) => m * mag).find((x) => x >= max / 4) ?? 10 * mag);
  const yMax = Math.ceil(max / step) * step;
  const ticks = Array.from({ length: Math.round(yMax / step) + 1 }, (_, i) => i * step);
  const x = (i: number) => left + (series.length === 1 ? iw / 2 : (i / (series.length - 1)) * iw);
  const y = (v: number) => top + ih - (v / yMax) * ih;
  const line = values.map((v, i) => `${i ? "L" : "M"}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join("");
  const area = `${line}L${x(series.length - 1).toFixed(1)},${top + ih}L${x(0).toFixed(1)},${top + ih}Z`;
  const labels = Math.max(1, Math.ceil(series.length / Math.max(2, Math.floor(iw / 90))));
  const fmt = (t: string) => (hourly ? dayjs(t).format("D MMM, HH:00") : dayjs(t).format("ddd, D MMM YYYY"));
  const unit = METRICS.find((m) => m.key === metric)?.label.toLowerCase() ?? metric;
  const pick = (clientX: number, rect: DOMRect) => {
    const px = clientX - rect.left - left;
    setHover(Math.min(series.length - 1, Math.max(0, Math.round((px / iw) * (series.length - 1)))));
  };
  const h = hover !== null ? series[hover] : null;

  return (
    <div ref={box} className="analytics-chart relative" style={{ height: H }}>
      {W > 0 && (
        <svg width={W} height={H} className="block" role="img" aria-label={`${unit} over time`}
          onMouseMove={(e) => pick(e.clientX, e.currentTarget.getBoundingClientRect())} onMouseLeave={() => setHover(null)}>
          <defs>
            <linearGradient id="analytics-fill" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor="#e0532b" stopOpacity="0.16" />
              <stop offset="100%" stopColor="#e0532b" stopOpacity="0" />
            </linearGradient>
          </defs>
          {ticks.map((t) => (
            <g key={t}>
              <line x1={left} x2={W - right} y1={y(t)} y2={y(t)} stroke="#f0f2f5" strokeDasharray={t ? "3 3" : undefined} />
              <text x={left - 8} y={y(t) + 3.5} textAnchor="end" fontSize="10.5" fill="#9aa5b1">{num(t)}</text>
            </g>
          ))}
          {series.map((s, i) => i % labels === 0 && (
            <text key={s.t} x={x(i)} y={H - 6} textAnchor={x(i) < left + 24 ? "start" : x(i) > W - right - 24 ? "end" : "middle"} fontSize="10.5" fill="#9aa5b1">{hourly ? dayjs(s.t).format("HH:00") : dayjs(s.t).format("D MMM")}</text>
          ))}
          <path d={area} fill="url(#analytics-fill)" />
          <path d={line} fill="none" stroke="#e0532b" strokeWidth="1.75" strokeLinejoin="round" strokeLinecap="round" />
          {series.length <= 40 && values.map((v, i) => <circle key={i} cx={x(i)} cy={y(v)} r="2" fill="#fff" stroke="#e0532b" strokeWidth="1.25" />)}
          {h && hover !== null && (
            <g pointerEvents="none">
              <line x1={x(hover)} x2={x(hover)} y1={top} y2={top + ih} stroke="#c9d1da" strokeDasharray="3 3" />
              <circle cx={x(hover)} cy={y(values[hover])} r="4" fill="#e0532b" stroke="#fff" strokeWidth="2" />
            </g>
          )}
        </svg>
      )}
      {h && hover !== null && (
        <div className="pointer-events-none absolute top-1 z-10 whitespace-nowrap rounded-lg border border-solid border-[#e6ebf1] bg-white/95 px-2.5 py-1.5 text-[12px] leading-5 shadow-sm"
          style={x(hover) > W / 2 ? { right: W - x(hover) + 10 } : { left: x(hover) + 10 }}>
          <div className="text-[#5c6978]">{fmt(h.t)}</div>
          <div><span className="text-[#1f2937]">{num(h[metric])}</span> <span className="text-[#8a96a3]">{unit}</span></div>
        </div>
      )}
    </div>
  );
}

/* ---------- Breakdowns: grouped cards, each with tabs, its own search and sort; show/hide cards ---------- */
const GROUPS: { key: string; title: string; dims: string[]; tests?: boolean }[] = [
  { key: "location", title: "Location", dims: ["country", "region", "city"] },
  { key: "devices", title: "Devices", dims: ["device", "browser", "os", "screen", "viewport", "language"] },
  { key: "sources", title: "Traffic sources", dims: ["referrer", "utm_source", "utm_medium", "utm_campaign"] },
  { key: "tester", title: "Tester use", dims: ["tested", "group", "view", "size"], tests: true }, // counts tester runs only
  { key: "pages", title: "Pages", dims: ["page", "site", "event"] },
];
const SHORT: Record<string, string> = {
  device: "Type", os: "OS", screen: "Screen", viewport: "Window", utm_source: "UTM source", utm_medium: "UTM medium",
  utm_campaign: "UTM campaign", tested: "Website", group: "Device group", view: "View", size: "Size", site: "Site",
};
const SORTS = [{ value: "visitors", label: "Visitors" }, { value: "sessions", label: "Visits" }, { value: "pageviews", label: "Page views" }, { value: "tests", label: "Tests" }] as const;
type SortKey = (typeof SORTS)[number]["value"];
const CARDS_KEY = "fitcheck-analytics-cards";
type Pick = (dim: string, v: string, not: boolean) => void;

function Breakdowns({ query, onPick }: { query: Record<string, unknown>; onPick: Pick }) {
  const [shown, setShown] = useState<string[]>(() => {
    try { const s = JSON.parse(localStorage.getItem(CARDS_KEY) || "null"); if (Array.isArray(s)) return s; } catch { /* default */ }
    return GROUPS.map((g) => g.key);
  });
  const pick = (keys: string[]) => { setShown(keys); try { localStorage.setItem(CARDS_KEY, JSON.stringify(keys)); } catch { /* fine */ } };
  return (
    <div className="analytics-breakdowns-section mb-4">
      <div className="mb-2 flex items-center gap-2">
        <b className="flex-1 text-[15px]">Breakdowns</b>
        <Popover trigger="click" placement="bottomRight" title="Cards" content={(
          <div className="grid gap-2">
            <Checkbox.Group className="grid gap-1" value={shown} onChange={(v) => pick(v as string[])} options={GROUPS.map((g) => ({ value: g.key, label: g.title }))} />
            <div className="flex gap-2 border-0 border-t border-solid border-[#eef1f5] pt-2">
              <Button size="small" onClick={() => pick(GROUPS.map((g) => g.key))}>Show all</Button>
              <Button size="small" onClick={() => pick([])}>Hide all</Button>
            </div>
          </div>
        )}>
          <Button className="analytics-cards-btn" icon={<SettingOutlined />}>Cards</Button>
        </Popover>
      </div>
      {shown.length === 0 ? (
        <p className="m-0 rounded-xl border border-dashed border-[#dfe5ec] bg-white py-6 text-center text-[13px] text-[#8a96a3]">All cards are hidden. Use Cards to show them.</p>
      ) : (
        <div className="analytics-breakdowns grid gap-4 xl:grid-cols-2">
          {GROUPS.filter((g) => shown.includes(g.key)).map((g) => <GroupCard key={g.key} group={g} query={query} onPick={onPick} />)}
        </div>
      )}
    </div>
  );
}

function GroupCard({ group, query, onPick }: { group: (typeof GROUPS)[number]; query: Record<string, unknown>; onPick: Pick }) {
  const [dim, setDim] = useState(group.dims[0]);
  const [sort, setSort] = useState<SortKey>("visitors");
  const [typed, setTyped] = useState("");
  const [search, setSearch] = useState("");
  const [data, setData] = useState<{ rows: Row[]; total: number; sums: Record<SortKey, number> } | null>(null);
  const [all, setAll] = useState(false);
  // "Tester use" looks at tester runs only (a page view has no tested website)
  const scoped = useMemo(() => (group.tests ? { ...query, "f[event]": ["test"] } : query), [query, group.tests]);
  useEffect(() => { const t = setTimeout(() => setSearch(typed.trim()), 300); return () => clearTimeout(t); }, [typed]);
  useEffect(() => {
    let live = true;
    api<{ data: Row[]; total: number; sums: Record<SortKey, number> }>("/analytics/breakdown", { query: { ...(scoped as Record<string, string>), dim, limit: 10, sort, search } })
      .then((r) => { if (live) setData({ rows: r.data, total: r.total, sums: r.sums }); })
      .catch(() => { if (live) setData({ rows: [], total: 0, sums: { visitors: 0, sessions: 0, pageviews: 0, tests: 0 } }); });
    return () => { live = false; };
  }, [scoped, dim, sort, search]);
  const total = data?.sums[sort] ?? 0;
  return (
    <div className={`analytics-breakdown analytics-breakdown--${group.key} flex flex-col rounded-xl border border-solid border-[#e6ebf1] bg-white p-4`}>
      <div className="mb-2 flex flex-wrap items-center gap-2">
        <b className="text-[14px]">{group.title}</b>
        <span className="flex-1" />
        <Input size="small" allowClear placeholder="Search" className="analytics-breakdown-search w-36" value={typed} onChange={(e) => setTyped(e.target.value)} />
        <Select size="small" className="analytics-breakdown-sort w-28" value={sort} onChange={setSort} options={SORTS.map((s) => ({ value: s.value, label: s.label }))} />
      </div>
      {group.dims.length > 1 && (
        <div className="-mx-1 mb-2 overflow-x-auto px-1 [scrollbar-width:none]">
          <Segmented size="small" value={dim} onChange={(d) => { setDim(d as string); setTyped(""); setSearch(""); }}
            options={group.dims.map((d) => ({ value: d, label: SHORT[d] ?? DIMS[d] }))} />
        </div>
      )}
      <div className="flex items-center gap-2 border-0 border-b border-solid border-[#f0f2f5] px-2 pb-1 text-[11px] uppercase tracking-wide text-[#9aa5b1]">
        <span className="flex-1">{DIMS[dim]}</span><span>{SORTS.find((s) => s.value === sort)?.label}</span><span className="w-11 text-right">Share</span>
      </div>
      {!data ? <Skeleton active paragraph={{ rows: 5 }} title={false} className="pt-2" /> : !data.rows.length ? (
        <p className="m-0 py-6 text-center text-[13px] text-[#8a96a3]">{search ? "Nothing matches" : "No data"}</p>
      ) : (
        <ul className="m-0 grid list-none gap-0.5 p-0 pt-1">
          {data.rows.map((r) => {
            const share = total ? Math.min(100, (r[sort] / total) * 100) : 0;
            return (
              <li key={`${r.value}-${r.country ?? ""}`} className="group relative">
                <button type="button" onClick={() => onPick(dim, r.value, false)} title="Show only this"
                  className="relative flex w-full cursor-pointer items-center gap-2 overflow-hidden rounded-md border-0 bg-transparent px-2 py-1.5 text-left text-[13px] hover:bg-[#f7f9fb]">
                  <span className="absolute inset-y-1 left-0 rounded bg-[#fdf0eb]" style={{ width: `${share}%` }} />
                  <span className="relative min-w-0 flex-1 truncate">{label(dim, r.value, r.country)}</span>
                  <span className="relative tabular-nums text-[#1f2937]">{num(r[sort])}</span>
                  <span className="relative w-11 text-right text-[12px] tabular-nums text-[#8a96a3]">{total ? `${share > 0 && share < 1 ? "<1" : Math.round(share)}%` : ""}</span>
                </button>
                <Tooltip title="Hide this">
                  <button type="button" aria-label="Hide this" onClick={() => onPick(dim, r.value, true)}
                    className="absolute right-[3.25rem] top-1/2 hidden -translate-y-1/2 cursor-pointer rounded border-0 bg-white px-1.5 text-[11px] text-[#8a96a3] shadow-sm hover:text-[#c2410c] group-hover:block">✕</button>
                </Tooltip>
              </li>
            );
          })}
        </ul>
      )}
      <div className="mt-auto flex items-center gap-2 pt-2 text-[12px] text-[#8a96a3]">
        <span className="flex-1">{data && data.rows.length ? `Top ${data.rows.length} of ${num(data.total)}` : ""}</span>
        <Button size="small" type="link" className="px-0" onClick={() => setAll(true)} disabled={!data?.rows.length}>Show all</Button>
      </div>
      {all && <BreakdownAll dim={dim} query={scoped} onClose={() => setAll(false)} onPick={(v) => { setAll(false); onPick(dim, v, false); }} />}
    </div>
  );
}

function BreakdownAll({ dim, query, onClose, onPick }: { dim: string; query: Record<string, unknown>; onClose: () => void; onPick: (v: string) => void }) {
  const { message } = App.useApp();
  const { can } = useAdmin();
  const [rows, setRows] = useState<Row[] | null>(null);
  const [search, setSearch] = useState("");
  useEffect(() => {
    api<{ data: Row[] }>("/analytics/breakdown", { query: { ...(query as Record<string, string>), dim, limit: 1000 } }).then((r) => setRows(r.data)).catch(() => setRows([]));
  }, [dim, query]);
  const shown = (rows ?? []).filter((r) => !search || label(dim, r.value, r.country).toLowerCase().includes(search.toLowerCase()));
  const exportCsv = async () => {
    try { await download("/analytics/export", { ...query, kind: "breakdown", dim }, `fitcheck-analytics-${dim}.csv`); }
    catch (e) { message.error(e instanceof ApiError ? e.message : "Export failed."); }
  };
  const sorter = (k: keyof Row) => (a: Row, b: Row) => Number(a[k]) - Number(b[k]);
  return (
    <Modal open onCancel={onClose} width={760} title={DIMS[dim]} footer={null} className="analytics-breakdown-modal">
      <div className="mb-3 flex gap-2">
        <Input.Search allowClear placeholder={`Find a ${DIMS[dim].toLowerCase()}`} onChange={(e) => setSearch(e.target.value)} />
        {can("analytics.export") && <Button icon={<DownloadOutlined />} onClick={exportCsv}>Export CSV</Button>}
      </div>
      <Table<Row> size="small" rowKey={(r) => `${r.value}-${r.country ?? ""}`} loading={!rows} dataSource={shown} pagination={{ pageSize: 50, showSizeChanger: false }}
        onRow={(r) => ({ onClick: () => onPick(r.value), className: "cursor-pointer" })}
        columns={[
          { title: DIMS[dim], dataIndex: "value", render: (v, r) => label(dim, v, r.country), sorter: (a, b) => label(dim, a.value, a.country).localeCompare(label(dim, b.value, b.country)) },
          { title: "Visitors", dataIndex: "visitors", align: "right", sorter: sorter("visitors"), defaultSortOrder: "descend", render: num },
          { title: "Visits", dataIndex: "sessions", align: "right", sorter: sorter("sessions"), render: num },
          { title: "Page views", dataIndex: "pageviews", align: "right", sorter: sorter("pageviews"), render: num },
          { title: "Tests", dataIndex: "tests", align: "right", sorter: sorter("tests"), render: num },
        ]} />
    </Modal>
  );
}

/* ---------- Every visit: sortable, pick columns, select, export ---------- */
const COLS: { key: keyof Visit; title: string; on?: boolean; width?: number; render?: (v: Visit) => React.ReactNode }[] = [
  { key: "created_at", title: "Time", on: true, width: 170, render: (v) => <span className="whitespace-nowrap">{fmtTime(v.created_at)}</span> },
  { key: "event", title: "Event", on: true, width: 100, render: (v) => <Tag className="m-0" color={v.event === "test" ? "orange" : "default"}>{v.event === "test" ? "Tester run" : "Page view"}</Tag> },
  { key: "ip", title: "IP address", on: true, width: 140, render: (v) => <span className="font-mono text-[12px]">{v.ip ?? "—"}</span> },
  { key: "country", title: "Location", on: true, width: 200, render: (v) => <span>{flag(v.country)} {[v.city, v.region, v.country ? countryName(v.country) : null].filter(Boolean).join(", ") || "Unknown"}</span> },
  { key: "device_type", title: "Device", on: true, width: 95, render: (v) => DEVICE[v.device_type] ?? v.device_type },
  { key: "browser", title: "Browser", on: true, width: 140, render: (v) => [v.browser, v.browser_version].filter(Boolean).join(" ") || "—" },
  { key: "os", title: "OS", on: true, width: 130, render: (v) => [v.os, v.os_version].filter(Boolean).join(" ") || "—" },
  { key: "screen", title: "Screen", on: true, width: 100 },
  { key: "viewport", title: "Window", width: 100 },
  { key: "tested_host", title: "Tested website", on: true, width: 180 },
  { key: "tested_group", title: "Device group", width: 130 },
  { key: "referrer_host", title: "Referrer", on: true, width: 160, render: (v) => v.referrer ? <Tooltip title={v.referrer}><span>{v.referrer_host}</span></Tooltip> : <span className="text-[#8a96a3]">Direct</span> },
  { key: "utm_source", title: "UTM source", width: 120 },
  { key: "utm_medium", title: "UTM medium", width: 120 },
  { key: "utm_campaign", title: "UTM campaign", width: 140 },
  { key: "path", title: "Page", width: 140 },
  { key: "language", title: "Language", width: 100 },
  { key: "site_host", title: "Site address", width: 170 },
  { key: "visitor_id", title: "Visitor", width: 150, render: (v) => <span className="font-mono text-[12px]">{v.visitor_id}</span> },
  { key: "session_id", title: "Visit id", width: 170, render: (v) => <span className="font-mono text-[12px]">{v.session_id}</span> },
  { key: "user_agent", title: "User agent", width: 320, render: (v) => <span className="line-clamp-2 text-[12px] text-[#5c6978]">{v.user_agent}</span> },
];
const COLS_KEY = "fitcheck-analytics-columns";
/** Visits columns that can be filtered, and the API dimension behind each */
const COL_DIM: Partial<Record<keyof Visit, string>> = {
  event: "event", ip: "ip", country: "country", device_type: "device", browser: "browser", os: "os", screen: "screen", viewport: "viewport",
  tested_host: "tested", tested_group: "group", referrer_host: "referrer", utm_source: "utm_source", utm_medium: "utm_medium",
  utm_campaign: "utm_campaign", path: "page", language: "language", site_host: "site",
};
const NO_MATCH = "__no_match__";

/** Header filter for one Visits column: search the values seen in the period, tick any number */
function ColumnFilter({ dim, query, value, onApply, close }: { dim: string; query: Record<string, unknown>; value: string[]; onApply: (v: string[]) => void; close: () => void }) {
  const [search, setSearch] = useState("");
  const [opts, setOpts] = useState<{ value: string; n: number }[] | null>(null);
  const [sel, setSel] = useState<string[]>(value);
  useEffect(() => {
    const t = setTimeout(() => {
      api<{ data: { value: string; n: number }[] }>("/analytics/values", { query: { from: query.from as string, to: query.to as string, dim, search } })
        .then((r) => setOpts(r.data)).catch(() => setOpts([]));
    }, 250);
    return () => clearTimeout(t);
  }, [dim, search, query.from, query.to]);
  return (
    <div className="analytics-col-filter w-64 p-2" onKeyDown={(e) => e.stopPropagation()}>
      <Input size="small" allowClear placeholder={`Search ${DIMS[dim].toLowerCase()}`} value={search} onChange={(e) => setSearch(e.target.value)} />
      <div className="my-2 max-h-56 overflow-y-auto">
        {!opts ? <Skeleton active title={false} paragraph={{ rows: 4 }} /> : !opts.length ? <p className="m-0 py-3 text-center text-[12px] text-[#8a96a3]">No values</p> : (
          <Checkbox.Group className="grid gap-1" value={sel}
            onChange={(v) => setSel([...sel.filter((x) => !opts.some((o) => o.value === x)), ...(v as string[])])}
            options={opts.map((o) => ({ value: o.value, label: <span className="flex w-48 justify-between gap-2 text-[13px]"><span className="truncate">{label(dim, o.value)}</span><small className="text-[#8a96a3]">{num(o.n)}</small></span> }))} />
        )}
      </div>
      <div className="flex items-center justify-between border-0 border-t border-solid border-[#f0f2f5] pt-2">
        <Button size="small" type="link" className="px-0" disabled={!sel.length && !value.length} onClick={() => { setSel([]); onApply([]); close(); }}>Reset</Button>
        <Button size="small" type="primary" onClick={() => { onApply(sel); close(); }}>Apply{sel.length ? ` (${sel.length})` : ""}</Button>
      </div>
    </div>
  );
}

function Visits({ query }: { query: Record<string, unknown> }) {
  const { can } = useAdmin();
  const { message } = App.useApp();
  const [rows, setRows] = useState<Visit[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState({ current: 1, pageSize: 50 });
  const [sort, setSort] = useState<{ field: string; dir: "asc" | "desc" }>({ field: "created_at", dir: "desc" });
  const [selected, setSelected] = useState<number[]>([]);
  const [shown, setShown] = useState<string[]>(() => {
    try { const s = JSON.parse(localStorage.getItem(COLS_KEY) || "null"); if (Array.isArray(s) && s.length) return s; } catch { /* default */ }
    return COLS.filter((c) => c.on).map((c) => c.key);
  });
  const pickCols = (keys: string[]) => { setShown(keys); try { localStorage.setItem(COLS_KEY, JSON.stringify(keys)); } catch { /* fine */ } };
  /** Filters set from the table's column headers; they apply to this table only, on top of the page filters */
  const [colFilters, setColFilters] = useState<Record<string, string[]>>({});
  const vquery = useMemo(() => {
    const out: Record<string, unknown> = { ...query };
    for (const [dim, vals] of Object.entries(colFilters)) {
      if (!vals.length) continue;
      const page = out[`f[${dim}]`] as string[] | undefined;
      const both = page ? vals.filter((v) => page.includes(v)) : vals;
      out[`f[${dim}]`] = both.length ? both : [NO_MATCH];
    }
    return out;
  }, [query, colFilters]);
  const activeCols = Object.entries(colFilters).filter(([, v]) => v.length);

  // A new filter starts again at page 1
  // eslint-disable-next-line react-hooks/set-state-in-effect -- reset paging when the filters change
  useEffect(() => { setPage((p) => ({ ...p, current: 1 })); }, [vquery]);
  useEffect(() => {
    let live = true;
    // eslint-disable-next-line react-hooks/set-state-in-effect -- loading flag for the request below
    setLoading(true);
    api<{ data: Visit[]; total: number }>("/analytics/visits", { query: { ...(vquery as Record<string, string>), page: page.current, per_page: page.pageSize, sort: sort.field, dir: sort.dir } })
      .then((r) => { if (live) { setRows(r.data); setTotal(r.total); } })
      .catch((e) => message.error(e instanceof ApiError ? e.message : "Could not load visits."))
      .finally(() => live && setLoading(false));
    return () => { live = false; };
  }, [vquery, page, sort, message]);

  const exportCsv = async (all: boolean) => {
    try {
      await download("/analytics/export", all ? { ...vquery, kind: "visits", all: true } : { kind: "visits", ids: selected }, "fitcheck-visits.csv");
      message.success(all ? `Exported all ${num(total)} matching visits.` : `Exported ${selected.length} visits.`);
    } catch (e) { message.error(e instanceof ApiError ? e.message : "Export failed."); }
  };

  const columns: TableProps<Visit>["columns"] = COLS.filter((c) => shown.includes(c.key)).map((c) => ({
    key: c.key, dataIndex: c.key, title: c.title, width: c.width, sorter: true,
    sortOrder: sort.field === c.key ? (sort.dir === "asc" ? "ascend" : "descend") : null,
    ...(COL_DIM[c.key] ? {
      filteredValue: colFilters[COL_DIM[c.key]!]?.length ? colFilters[COL_DIM[c.key]!] : null,
      filterIcon: (on: boolean) => <FilterOutlined style={{ color: on ? "#e0532b" : undefined }} />,
      filterDropdown: ({ close }: { close: () => void }) => (
        <ColumnFilter dim={COL_DIM[c.key]!} query={query} value={colFilters[COL_DIM[c.key]!] ?? []}
          onApply={(v) => setColFilters((f) => ({ ...f, [COL_DIM[c.key]!]: v }))} close={close} />
      ),
    } : {}),
    render: c.render ? (_: unknown, v: Visit) => c.render!(v) : (val: unknown) => (val === null || val === "" ? <span className="text-[#8a96a3]">—</span> : String(val)),
  }));

  return (
    <div className="analytics-visits rounded-xl border border-solid border-[#e6ebf1] bg-white p-4">
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <b className="flex-1 text-[15px]">Visits <span className="font-normal text-[#8a96a3]">{num(total)}</span></b>
        <Popover trigger="click" placement="bottomRight" title="Columns" content={(
          <Checkbox.Group className="grid max-h-80 grid-cols-2 gap-1 overflow-y-auto" value={shown} onChange={(v) => v.length && pickCols(v as string[])}
            options={COLS.map((c) => ({ value: c.key, label: c.title }))} />
        )}>
          <Button className="analytics-columns-btn" icon={<SettingOutlined />}>Columns</Button>
        </Popover>
        {can("analytics.export") && (
          <Dropdown menu={{ items: [{ key: "all", label: `All ${num(total)} matching visits`, onClick: () => exportCsv(true) }] }}>
            <Button className="analytics-export-all" icon={<DownloadOutlined />}>Export CSV</Button>
          </Dropdown>
        )}
      </div>
      {activeCols.length > 0 && (
        <div className="analytics-col-filters mb-3 flex flex-wrap items-center gap-1.5 text-[13px]">
          <span className="text-[#8a96a3]">Table filters:</span>
          {activeCols.map(([dim, vals]) => (
            <Tag key={dim} closable className="m-0 rounded-full px-2.5 py-0.5" onClose={(e) => { e.preventDefault(); setColFilters((f) => ({ ...f, [dim]: [] })); }}>
              {DIMS[dim]}: <b>{vals.map((v) => label(dim, v)).join(", ")}</b>
            </Tag>
          ))}
          <Button size="small" type="link" onClick={() => setColFilters({})}>Clear</Button>
        </div>
      )}
      {selected.length > 0 && (
        <div className="bulk-bar mb-3 flex flex-wrap items-center gap-2 rounded-lg bg-[#e6ecfd] px-4 py-2.5">
          <b>{selected.length} selected</b><span className="flex-1" />
          {can("analytics.export") && <Button size="small" icon={<DownloadOutlined />} onClick={() => exportCsv(false)}>Export selected</Button>}
          <Button size="small" type="text" onClick={() => setSelected([])}>Clear</Button>
        </div>
      )}
      <Table<Visit>
        className="data-table data-table--visits" rowKey="id" size="small" columns={columns} dataSource={rows} loading={loading}
        scroll={{ x: "max-content" }} rowSelection={{ selectedRowKeys: selected, onChange: (k) => setSelected(k as number[]), preserveSelectedRowKeys: true }}
        rowClassName={(v) => (v.is_bot ? "opacity-60" : "")}
        pagination={{ ...page, total, showSizeChanger: true, pageSizeOptions: [25, 50, 100, 200], showTotal: (t) => `${num(t)} visits` }}
        onChange={(p, _f, s) => {
          const one = Array.isArray(s) ? s[0] : s;
          setPage({ current: p.current ?? 1, pageSize: p.pageSize ?? 50 });
          setSort(one?.order ? { field: String(one.columnKey ?? one.field), dir: one.order === "ascend" ? "asc" : "desc" } : { field: "created_at", dir: "desc" });
        }}
        expandable={{ expandedRowRender: (v) => (
          <div className="grid gap-1 text-[12px] sm:grid-cols-2">
            {COLS.filter((c) => !c.render || c.key === "referrer_host").map((c) => <div key={c.key}><b>{c.title}:</b> {String(v[c.key] ?? "—")}</div>)}
            <div className="sm:col-span-2"><b>Referrer:</b> {v.referrer ?? "—"}</div>
            <div className="sm:col-span-2"><b>User agent:</b> {v.user_agent ?? "—"}</div>
          </div>
        ) }}
      />
      <p className="mb-0 mt-2 text-[12px] text-[#8a96a3]"><PlusOutlined /> Use the <FilterOutlined /> in a column header to filter this table, or click a row in the cards above to filter the whole page. Bots are faded when shown.</p>
    </div>
  );
}
