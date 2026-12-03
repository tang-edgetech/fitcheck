"use client";

import { useState } from "react";
import { Alert, App, Button, Card, Descriptions, Popconfirm, Radio, Space, Upload } from "antd";
import type { UploadFile } from "antd";
import { CloudDownloadOutlined, CloudUploadOutlined, EyeOutlined, InboxOutlined } from "@ant-design/icons";
import { api, ApiError, download } from "@/lib/api";
import { useAdmin } from "@/components/admin/AdminProvider";
import { NoAccess } from "@/components/admin/AdminShell";

type Mode = "merge" | "replace";
interface Counts { added: number; updated: number; unchanged: number; removed: number }
interface Result { preview: boolean; counts: { devices: Counts; groups: Counts }; removed: { devices: string[]; groups: string[] } }

const line = (c: Counts) => [c.added && `${c.added} new`, c.updated && `${c.updated} changed`, c.unchanged && `${c.unchanged} unchanged`, c.removed && `${c.removed} removed`]
  .filter(Boolean).join(" · ") || "nothing";

/** Settings > Data: export every menu group and device to a file, and import such a file (e.g. from localhost to the live site). */
export default function DataSettingsPage() {
  const { can } = useAdmin();
  const { message } = App.useApp();
  const [exporting, setExporting] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [mode, setMode] = useState<Mode>("merge");
  const [busy, setBusy] = useState<"" | "preview" | "import">("");
  const [result, setResult] = useState<Result | null>(null);
  const [error, setError] = useState<string[] | null>(null);
  if (!can("screenviews.manage") || !can("families.manage")) return <NoAccess />;

  const exportAll = async () => {
    setExporting(true);
    try { await download("/settings/devices/export", undefined, "fitcheck-devices.json"); }
    catch (e) { message.error(e instanceof ApiError ? e.message : "Could not export."); }
    finally { setExporting(false); }
  };

  const send = async (preview: boolean) => {
    if (!file) return;
    setBusy(preview ? "preview" : "import"); setError(null);
    const body = new FormData();
    body.append("file", file); body.append("mode", mode); body.append("preview", preview ? "1" : "0");
    try {
      const r = await api<Result>("/settings/devices/import", { method: "POST", body });
      setResult(r);
      if (!preview) message.success("Imported. The tester shows the new menu groups and devices on its next load.");
    } catch (e) {
      setResult(null);
      if (e instanceof ApiError && e.status === 422) setError(Object.values((e.data.errors ?? {}) as Record<string, string[]>).flat().slice(0, 12));
      else message.error(e instanceof ApiError ? e.message : "Could not import.");
    } finally { setBusy(""); }
  };

  const pick = (f: File | null) => { setFile(f); setResult(null); setError(null); };
  const removes = result ? result.counts.devices.removed + result.counts.groups.removed : 0;
  const fileList: UploadFile[] = file ? [{ uid: "file", name: file.name, size: file.size, status: "done" }] : [];

  return (
    <>
      <Card className="settings-card settings-card--data-export" title="Export menu groups and devices">
        <p className="settings-card-text mt-0">Downloads one file with every device (size, frame, brand, on or off) and every menu group with its devices in order.
          Import it on another Fitcheck site, e.g. from localhost to the live site.</p>
        <Button className="data-export-btn" type="primary" icon={<CloudDownloadOutlined />} loading={exporting} onClick={exportAll}>Export</Button>
      </Card>

      <Card className="settings-card settings-card--data-import" title="Import menu groups and devices">
        <Upload.Dragger className="data-import-file" accept=".json,application/json" maxCount={1} fileList={fileList}
          beforeUpload={(f) => { pick(f); return false; }} onRemove={() => { pick(null); return true; }}>
          <p className="ant-upload-drag-icon"><InboxOutlined /></p>
          <p className="ant-upload-text">Click or drop a Fitcheck export file (.json) here</p>
        </Upload.Dragger>

        <Radio.Group className="data-import-mode mt-4 grid gap-2" value={mode} onChange={(e) => { setMode(e.target.value); setResult(null); }}>
          <Radio className="data-import-mode--merge" value="merge"><b>Add and update</b>: new devices and groups are added, ones with the same slug are updated. Nothing is removed.</Radio>
          <Radio className="data-import-mode--replace" value="replace"><b>Match the file exactly</b>: also removes devices and menu groups that are not in the file.</Radio>
        </Radio.Group>

        {error && <Alert className="data-import-error mt-4" type="error" showIcon title="The file can't be imported"
          description={<ul className="m-0 pl-4">{error.map((m, i) => <li key={i}>{m}</li>)}</ul>} />}

        {result && (
          <Descriptions className="data-import-summary mt-4" size="small" column={1} bordered
            title={result.preview ? "What the import will do" : "Imported"}>
            <Descriptions.Item label="Devices">{line(result.counts.devices)}</Descriptions.Item>
            <Descriptions.Item label="Menu groups">{line(result.counts.groups)}</Descriptions.Item>
            {result.removed.groups.length > 0 && <Descriptions.Item label="Groups removed"><code>{result.removed.groups.join(", ")}</code></Descriptions.Item>}
            {result.removed.devices.length > 0 && <Descriptions.Item label="Devices removed"><code className="break-all">{result.removed.devices.slice(0, 60).join(", ")}{result.removed.devices.length > 60 ? ` and ${result.removed.devices.length - 60} more` : ""}</code></Descriptions.Item>}
          </Descriptions>
        )}

        <Space className="data-import-actions mt-4" wrap>
          <Button className="data-import-preview" icon={<EyeOutlined />} disabled={!file} loading={busy === "preview"} onClick={() => send(true)}>Check the file</Button>
          {result?.preview && (
            removes > 0 ? (
              <Popconfirm className="data-import-confirm" title={`Remove ${removes} item${removes === 1 ? "" : "s"} not in the file?`} description="Removed devices and groups can't be brought back, except by importing a file that has them."
                okText="Import" okButtonProps={{ danger: true }} onConfirm={() => send(false)}>
                <Button className="data-import-apply" type="primary" danger icon={<CloudUploadOutlined />} loading={busy === "import"}>Import</Button>
              </Popconfirm>
            ) : <Button className="data-import-apply" type="primary" icon={<CloudUploadOutlined />} loading={busy === "import"} onClick={() => send(false)}>Import</Button>
          )}
        </Space>
        <p className="data-import-hint mb-0 mt-3 text-[12px] text-[#5c6978]">Check the file first: it shows what will change without changing anything. Every import is recorded in the audit log.</p>
      </Card>
    </>
  );
}
