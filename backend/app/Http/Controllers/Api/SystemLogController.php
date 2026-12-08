<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SystemLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemLogController extends Controller
{
    /** Levels that count as failures: these can be given a remark such as "Fixed" */
    public const FAILED = ['emergency', 'alert', 'critical', 'error'];

    private const COLUMNS = ['id', 'created_at', 'level', 'channel', 'message', 'url', 'ip', 'user_id', 'request_id', 'context', 'remark', 'remark_by', 'remark_at'];

    public function index(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->with('remarkUser:id,username')->orderByDesc('id')
            ->paginate(min(200, max(10, (int) $request->query('per_page', 50))));

        return response()->json([
            'data' => collect($page->items())->map(fn (SystemLog $l) => $l->toArray() + ['remark_username' => $l->remarkUser?->username])->all(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'counts' => SystemLog::query()->where('created_at', '>=', now()->subDay())->selectRaw('level, count(*) as n')->groupBy('level')->pluck('n', 'level'),
            'open_failed' => SystemLog::query()->whereIn('level', self::FAILED)->whereNull('remark')->count(),
        ]);
    }

    /** Selected rows (ids), or every row matching the filters (all=1), as JSON or CSV. Same as the audit log export. */
    public function export(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'format' => ['required', Rule::in(['json', 'csv'])],
            'ids' => ['nullable', 'array', 'max:10000'],
            'ids.*' => ['integer'],
            'all' => ['sometimes', 'boolean'],
        ]);
        abort_if(empty($data['ids']) && ! $request->boolean('all'), 422, 'Select rows to export, or choose to export all matching rows.');
        $q = ! empty($data['ids']) ? SystemLog::query()->whereIn('id', $data['ids']) : $this->filtered($request);
        $q->orderByDesc('id')->select(self::COLUMNS);
        $count = (clone $q)->count();
        $name = 'fitcheck-system-log-'.now()->format('Ymd-His').'.'.$data['format'];
        $request->attributes->set('audit', ['action' => 'systemlogs.export', 'target' => ['type' => 'system_log', 'label' => "{$count} rows"],
            'meta' => ['format' => $data['format'], 'count' => $count, 'ids' => $data['ids'] ?? null, 'filters' => $request->only(['q', 'level', 'remarked', 'from', 'to'])]]);

        return response()->streamDownload(function () use ($q, $data) {
            $out = fopen('php://output', 'w');
            if ($data['format'] === 'csv') {
                fwrite($out, "\xEF\xBB\xBF"); // so Excel opens UTF-8 correctly
                fputcsv($out, self::COLUMNS);
                foreach ($q->lazyById(500, 'id') as $row) {
                    $vals = array_map(fn ($c) => $c === 'context' ? json_encode($row->context) : (string) ($row->{$c} instanceof \DateTimeInterface ? $row->{$c}->toIso8601String() : $row->{$c}), self::COLUMNS);
                    fputcsv($out, array_map(fn ($v) => preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $vals)); // no spreadsheet formulas
                }
            } else {
                fwrite($out, '[');
                $first = true;
                foreach ($q->lazyById(500, 'id') as $row) {
                    fwrite($out, ($first ? '' : ',')."\n".json_encode($row->only(self::COLUMNS), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    $first = false;
                }
                fwrite($out, "\n]\n");
            }
            fclose($out);
        }, $name, ['Content-Type' => $data['format'] === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json']);
    }

    /** Sets (or clears, with an empty remark) the remark on one or more failed entries. */
    public function remark(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['integer'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);
        $remark = trim((string) ($data['remark'] ?? '')) ?: null;
        $n = SystemLog::query()->whereIn('id', $data['ids'])->whereIn('level', self::FAILED)->update([
            'remark' => $remark,
            'remark_by' => $remark ? $request->user()->id : null,
            'remark_at' => $remark ? now() : null,
        ]);
        $request->attributes->set('audit', ['action' => $remark ? 'systemlogs.remark' : 'systemlogs.remark_clear',
            'target' => ['type' => 'system_log', 'label' => "{$n} entries"], 'meta' => ['ids' => $data['ids'], 'remark' => $remark]]);

        return response()->json(['updated' => $n]);
    }

    private function filtered(Request $request): Builder
    {
        $q = SystemLog::query();
        if ($lv = $request->input('level')) {
            $q->whereIn('level', (array) $lv);
        }
        if ($s = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('message', 'like', "%{$s}%")->orWhere('url', 'like', "%{$s}%")->orWhere('remark', 'like', "%{$s}%"));
        }
        // Entries written by Monitor (app/Support) start with a tag, e.g. "[security]", and end with " (local test)" when from localhost
        if (in_array($c = $request->input('category'), ['security', 'collect', 'device-view'], true)) {
            $q->where('message', 'like', '['.$c.']%');
        }
        if (($l = $request->input('local')) === 'hide') {
            $q->where('message', 'not like', '% (local test)');
        } elseif ($l === 'only') {
            $q->where('message', 'like', '% (local test)');
        }
        // "open": failed entries nobody has remarked on yet; "done": entries with a remark
        if (($r = $request->input('remarked')) === 'open') {
            $q->whereIn('level', self::FAILED)->whereNull('remark');
        } elseif ($r === 'done') {
            $q->whereNotNull('remark');
        }
        if ($from = $request->input('from')) {
            $q->where('created_at', '>=', $from);
        }
        if ($to = $request->input('to')) {
            $q->where('created_at', '<=', $to);
        }

        return $q;
    }
}
