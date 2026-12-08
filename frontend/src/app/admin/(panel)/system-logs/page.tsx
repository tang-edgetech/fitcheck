"use client";

import { useCallback, useEffect, useState } from "react";
import { App, AutoComplete, Button, DatePicker, Dropdown, Input, Modal, Select, Table, Tag, Tooltip } from "antd";
import type { TableProps } from "antd";
import { CheckCircleOutlined, DownloadOutlined, EditOutlined } from "@ant-design/icons";
import type { Dayjs } from "dayjs";
import { api, ApiError, download } from "@/lib/api";
import { fmtTime } from "@/lib/format";
import type { SystemLog } from "@/lib/types";
import { useAdmin } from "@/components/admin/AdminProvider";
import { NoAccess, PageHead } from "@/components/admin/AdminShell";

const LEVELS = ["emergency", "alert", "critical", "error", "warning", "notice", "info", "debug"];
const COLOR: Record<string, string> = { emergency: "magenta", alert: "magenta", critical: "red", error: "red", warning: "orange", notice: "blue", info: "default", debug: "default" };
/** Failed entries: the ones that can get a remark such as "Fixed" */
const FAILED = ["emergency", "alert", "critical", "error"];
const REMARKS = ["Fixed", "Known issue", "Ignored: not a bug", "Investigating"];

type Filters = { q?: string; level?: string[]; remarked?: string; from?: string; to?: string; category?: string; local?: string };
interface Resp { data: SystemLog[]; total: number; counts: Record<string, number>; open_failed: number }

export default function SystemLogPage() {
  const { can } = useAdmin();
  const { message } = App.useApp();
  const [rows, setRows] = useState<SystemLog[]>([]);
  const [total, setTotal] = useState(0);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [openFailed, setOpenFailed] = useState(0);
  const [loading, setLoading] = useState(true);
  const [filters, setFilters] = useState<Filters>({});
  const [page, setPage] = useState({ current: 1, pageSize: 50 });
  const [selected, setSelected] = useState<number[]>([]);
  /** Remark dialog: the entries it applies to and the text being typed */
  const [editing, setEditing] = useState<{ ids: number[]; text: string } | null>(null);
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const r = await api<Resp>("/system-logs", { query: { ...filters, page: page.current, per_page: page.pageSize } });
      setRows(r.data); setTotal(r.total); setCounts(r.counts); setOpenFailed(r.open_failed);
    } catch (e) { message.error(e instanceof ApiError ? e.message : "Could not load the system log."); }
    finally { setLoading(false); }
  }, [filters, page, message]);
  // eslint-disable-next-line react-hooks/set-state-in-effect -- fetch from the API when the page opens or its filters change
  useEffect(() => { if (can("systemlogs.view")) load(); }, [load, can]);
  if (!can("systemlogs.view")) return <NoAccess />;

  const setF = (p: Partial<Filters>) => { setFilters((f) => ({ ...f, ...p })); setPage((x) => ({ ...x, current: 1 })); };
  const exportRows = async (format: "json" | "csv", all: boolean) => {
    try {
      await download("/system-logs/export", all ? { format, all: true, ...filters } : { format, ids: selected }, `fitcheck-system-log.${format}`);
      message.success(all ? `Exported all ${total} matching entries as ${format.toUpperCase()}.` : `Exported ${selected.length} entries as ${format.toUpperCase()}.`);
    } catch (e) { message.error(e instanceof ApiError ? e.message : "Export failed."); }
  };
  const failedIds = (ids: number[]) => ids.filter((id) => FAILED.includes(rows.find((r) => r.id === id)?.level ?? "") || !rows.some((r) => r.id === id));
  const saveRemark = async (ids: number[], text: string) => {
    setSaving(true);
    try {
      const r = await api<{ updated: number }>("/system-logs/remark", { method: "POST", body: { ids, remark: text } });
      message.success(text.trim() ? `Marked ${r.updated} ${r.updated === 1 ? "entry" : "entries"} as “${text.trim()}”.` : `Cleared the remark on ${r.updated} ${r.updated === 1 ? "entry" : "entries"}.`);
      setEditing(null);
      load();
    } catch (e) { message.error(e instanceof ApiError ? e.message : "Could not save the remark."); }
    finally { setSaving(false); }
  };
  const selectedFailed = failedIds(selected);

  const columns: TableProps<SystemLog>["columns"] = [
    { title: "Time", dataIndex: "created_at", width: 190, className: "syslog-col-time", render: (v) => <span className="syslog-time whitespace-nowrap text-[13px]">{fmtTime(v)}</span> },
    { title: "Level", dataIndex: "level", width: 100, className: "syslog-col-level", render: (v) => <Tag className={`log-level log-level--${v}`} color={COLOR[v]}>{v}</Tag> },
    { title: "Message", dataIndex: "message", className: "syslog-col-message", render: (v) => <span className="syslog-message line-clamp-2 break-words">{v}</span> },
    { title: "Where", dataIndex: "url", responsive: ["xl"], width: 240, className: "syslog-col-url", render: (v) => <span className="syslog-url line-clamp-1 font-mono text-[12px] text-[#5c6978]">{v}</span> },
    { title: "Remark", dataIndex: "remark", width: 200, className: "syslog-col-remark", render: (_, r) => !FAILED.includes(r.level) ? null : r.remark ? (
      <Tooltip title={`${r.remark_username ?? "Someone"}, ${r.remark_at ? fmtTime(r.remark_at) : ""}`}>
        <button type="button" className="syslog-remark syslog-remark--set inline-flex max-w-full cursor-pointer items-center gap-1 border-0 bg-transparent p-0 text-left text-[13px] text-[#2e7d4f]"
          onClick={(e) => { e.stopPropagation(); setEditing({ ids: [r.id], text: r.remark ?? "" }); }}>
          <CheckCircleOutlined /><span className="truncate">{r.remark}</span></button>
      </Tooltip>
    ) : (
      <Button className="syslog-remark syslog-remark--add" size="small" type="dashed" icon={<EditOutlined />} onClick={(e) => { e.stopPropagation(); setEditing({ ids: [r.id], text: "" }); }}>Add remark</Button>
    ) },
  ];

  return (
    <div className="page page-system-logs">
      <PageHead title="System log" sub="Application errors, warnings and notable events written by the server. Mark failed entries with a remark such as “Fixed”."
        extra={<>
          <div className="syslog-summary flex flex-wrap items-center gap-1.5 text-[13px] text-[#5c6978]">Last 24 h:{Object.keys(counts).length ? Object.entries(counts).map(([l, n]) => <Tag key={l} className={`syslog-summary-count log-level log-level--${l}`} color={COLOR[l]}>{l} {n}</Tag>) : " nothing logged"}</div>
          <Dropdown menu={{ items: [
            { key: "j", label: `All ${total} matching entries as JSON`, onClick: () => exportRows("json", true) },
            { key: "c", label: `All ${total} matching entries as CSV`, onClick: () => exportRows("csv", true) },
          ] }}><Button className="syslog-export-all-btn" icon={<DownloadOutlined />}>Export all matching</Button></Dropdown>
        </>} />

      <div className="filter-bar mb-3 flex flex-wrap gap-2">
        <Input.Search allowClear placeholder="Search message, URL or remark" className="filter-bar-search w-72" onSearch={(q) => setF({ q })} />
        <Select mode="multiple" allowClear placeholder="Level" className="filter-bar-level min-w-48" options={LEVELS.map((l) => ({ value: l, label: l }))} onChange={(level) => setF({ level })} />
        <Select allowClear placeholder="Category" className="filter-bar-category w-52" onChange={(category) => setF({ category })} options={[
          { value: "security", label: "Security (abnormal activity)" },
          { value: "collect", label: "Data collection (analytics)" },
          { value: "device-view", label: "Device view" },
        ]} />
        <Select allowClear placeholder="Local tests" className="filter-bar-local w-44" onChange={(local) => setF({ local })} options={[
          { value: "hide", label: "Hide local tests" },
          { value: "only", label: "Only local tests" },
        ]} />
        <Select allowClear placeholder="Remark" className="filter-bar-remark w-52" onChange={(remarked) => setF({ remarked })} options={[
          { value: "open", label: `Failed, no remark yet (${openFailed})` },
          { value: "done", label: "Has a remark" },
        ]} />
        <DatePicker.RangePicker className="filter-bar-dates" showTime onChange={(v) => setF({ from: (v?.[0] as Dayjs | null)?.toISOString(), to: (v?.[1] as Dayjs | null)?.toISOString() })} />
      </div>

      {selected.length > 0 && (
        <div className="bulk-bar mb-3 flex flex-wrap items-center gap-2 rounded-lg bg-[#e6ecfd] px-4 py-2.5">
          <b className="bulk-bar-count">{selected.length} selected</b><span className="flex-1" />
          <Tooltip title={selectedFailed.length ? undefined : "Remarks are for failed entries (error and above)"}>
            <Button className="bulk-bar-btn bulk-bar-btn--remark" size="small" icon={<EditOutlined />} disabled={!selectedFailed.length}
              onClick={() => setEditing({ ids: selectedFailed, text: "" })}>Set remark{selectedFailed.length && selectedFailed.length < selected.length ? ` (${selectedFailed.length} failed)` : ""}</Button>
          </Tooltip>
          <Button className="bulk-bar-btn bulk-bar-btn--json" size="small" icon={<DownloadOutlined />} onClick={() => exportRows("json", false)}>Export JSON</Button>
          <Button className="bulk-bar-btn bulk-bar-btn--csv" size="small" icon={<DownloadOutlined />} onClick={() => exportRows("csv", false)}>Export CSV</Button>
          <Button className="bulk-bar-btn bulk-bar-btn--clear" size="small" type="text" onClick={() => setSelected([])}>Clear</Button>
        </div>
      )}

      <Table<SystemLog>
        className="data-table data-table--system-logs" rowKey="id" size="middle" columns={columns} dataSource={rows} loading={loading} scroll={{ x: 820 }}
        rowSelection={{ selectedRowKeys: selected, onChange: (k) => setSelected(k as number[]), preserveSelectedRowKeys: true }}
        rowClassName={(r) => `data-table-row syslog-row--${r.level}${FAILED.includes(r.level) && !r.remark ? " syslog-row--open bg-[#fff8f8]" : ""}`}
        pagination={{ ...page, total, showSizeChanger: true, pageSizeOptions: [25, 50, 100, 200], showTotal: (t) => `${t} entries` }}
        onChange={(p) => setPage({ current: p.current ?? 1, pageSize: p.pageSize ?? 50 })}
        expandable={{ expandedRowRender: (r) => (
          <div className="syslog-details grid gap-2 text-[13px]">
            <div className="syslog-details-message"><b className="syslog-details-label">Message:</b> <span className="syslog-details-value whitespace-pre-wrap">{r.message}</span></div>
            <div className="syslog-details-meta"><b className="syslog-details-label">URL:</b> <code className="syslog-details-url">{r.url}</code> · <b className="syslog-details-label">IP:</b> {r.ip ?? "—"} · <b className="syslog-details-label">User id:</b> {r.user_id ?? "—"} · <b className="syslog-details-label">Channel:</b> {r.channel}</div>
            {r.remark && <div className="syslog-details-remark"><b className="syslog-details-label">Remark:</b> {r.remark} <span className="text-[#5c6978]">({r.remark_username ?? "someone"}, {r.remark_at ? fmtTime(r.remark_at) : ""})</span></div>}
            {r.context && <pre className="syslog-details-context m-0 max-h-96 overflow-auto whitespace-pre-wrap rounded bg-[#f7f9fb] p-3 text-[12px]">{JSON.stringify(r.context, null, 2)}</pre>}
          </div>
        ) }}
      />

      <Modal className="syslog-remark-modal" open={!!editing} onCancel={() => setEditing(null)} destroyOnHidden
        title={editing && editing.ids.length > 1 ? `Remark for ${editing.ids.length} failed entries` : "Remark"}
        footer={editing && <>
          {rows.some((r) => editing.ids.includes(r.id) && r.remark) && <Button className="syslog-remark-clear float-left" danger type="text" loading={saving} onClick={() => saveRemark(editing.ids, "")}>Clear remark</Button>}
          <Button className="syslog-remark-cancel" onClick={() => setEditing(null)}>Cancel</Button>
          <Button className="syslog-remark-save" type="primary" disabled={!editing.text.trim()} loading={saving} onClick={() => saveRemark(editing.ids, editing.text)}>Save</Button>
        </>}>
        {editing && <>
          <AutoComplete className="syslog-remark-input w-full" autoFocus value={editing.text} maxLength={500} placeholder="e.g. Fixed"
            options={REMARKS.map((value) => ({ value }))} onChange={(text) => setEditing({ ...editing, text })} />
          <p className="mb-0 mt-2 text-[12px] text-[#5c6978]">Pick a common remark or type your own. Your name and the time are saved with it, and the change is in the audit log.</p>
        </>}
      </Modal>
    </div>
  );
}
