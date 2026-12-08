<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin > Analytics: public-site visits (written by CollectController).
 * Every endpoint takes the same filters: from, to, bots (exclude | include | only), q, f[dimension][] (only
 * these values) and x[dimension][] (all but these values). "(none)" stands for "not known".
 */
class AnalyticsController extends Controller
{
    /** Dimension name (as the page uses it) => column */
    public const DIMS = [
        'country' => 'country', 'region' => 'region', 'city' => 'city', 'device' => 'device_type',
        'browser' => 'browser', 'os' => 'os', 'screen' => 'screen', 'viewport' => 'viewport', 'language' => 'language',
        'referrer' => 'referrer_host', 'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign',
        'page' => 'path', 'site' => 'site_host', 'tested' => 'tested_host', 'group' => 'tested_group', 'view' => 'tested_view',
        'size' => 'tested_size', 'event' => 'event', 'ip' => 'ip',
    ];

    public const NONE = '(none)';

    /** Columns of the visit list and the CSV export, in order */
    private const COLUMNS = ['id', 'created_at', 'event', 'ip', 'country', 'region', 'city', 'device_type', 'browser', 'browser_version',
        'os', 'os_version', 'screen', 'viewport', 'language', 'site_host', 'path', 'referrer_host', 'referrer', 'utm_source', 'utm_medium',
        'utm_campaign', 'tested_host', 'tested_group', 'tested_view', 'tested_size', 'visitor_id', 'session_id', 'is_bot', 'user_agent'];

    /** KPIs (with the period before for comparison), visits over time and the top values of each dimension asked for */
    public function report(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $prevFrom = $from->subSeconds((int) abs($from->diffInSeconds($to)));
        $hourly = $from->diffInHours($to) <= 48;
        $dims = array_values(array_intersect(explode(',', (string) $request->query('dims', 'country,device,browser,os,referrer,page,tested')), array_keys(self::DIMS)));

        return response()->json([
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'interval' => $hourly ? 'hour' : 'day'],
            'kpis' => $this->kpis($this->filtered($request, $from, $to)),
            'previous' => $this->kpis($this->filtered($request, $prevFrom, $from)),
            // Right now: anyone seen in the last 5 minutes (ignores the dates picked)
            'live' => Visit::query()->where('created_at', '>=', now()->subMinutes(5))->where('is_bot', false)->distinct()->count('visitor_id'),
            'series' => $this->series($this->filtered($request, $from, $to), $from, $to, $hourly, $this->tz($request)),
            'breakdowns' => collect($dims)->mapWithKeys(fn ($d) => [$d => $this->breakdown($this->filtered($request, $from, $to), $d, 10)])->all(),
        ]);
    }

    /** All values of one dimension (for "Show all" and its export) */
    public function breakdownIndex(Request $request): JsonResponse
    {
        $request->validate([
            'dim' => ['required', Rule::in(array_keys(self::DIMS))],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'sort' => ['nullable', Rule::in(['visitors', 'sessions', 'pageviews', 'tests'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        [$from, $to] = $this->range($request);
        $q = $this->filtered($request, $from, $to);
        if ($s = trim((string) $request->query('search'))) {
            $q->where(self::DIMS[$request->query('dim')], 'like', '%'.addcslashes($s, '%_\\').'%');
        }
        $rows = $this->breakdown($q, $request->query('dim'), (int) $request->query('limit', 200), $request->query('sort', 'visitors'));

        // sums: totals for the same filters, so each card's share adds up to its own scope
        $sums = (clone $q)->toBase()->selectRaw("count(distinct visitor_id) as visitors, count(distinct session_id) as sessions,
            sum(case when event = 'pageview' then 1 else 0 end) as pageviews, sum(case when event = 'test' then 1 else 0 end) as tests")->first();

        return response()->json([
            'data' => $rows,
            'total' => $this->breakdownCount($q, $request->query('dim')),
            'sums' => array_map('intval', (array) $sums),
        ]);
    }

    /** The visits themselves: paged, sortable by any column */
    public function visits(Request $request): JsonResponse
    {
        $request->validate([
            'sort' => ['nullable', Rule::in(self::COLUMNS)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:200'],
        ]);
        [$from, $to] = $this->range($request);
        $sort = $request->query('sort', 'created_at');
        $page = $this->filtered($request, $from, $to)
            ->orderBy($sort, $request->query('dir', 'desc'))->orderBy('id', $request->query('dir', 'desc'))
            ->paginate((int) $request->query('per_page', 50));

        return response()->json(['data' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }

    /** Values seen for a dimension in the period, most common first (for the filter pickers) */
    public function values(Request $request): JsonResponse
    {
        $request->validate(['dim' => ['required', Rule::in(array_keys(self::DIMS))], 'search' => ['nullable', 'string', 'max:100']]);
        [$from, $to] = $this->range($request);
        $col = self::DIMS[$request->query('dim')];
        $q = Visit::query()->whereBetween('created_at', [$from, $to]);
        if ($s = trim((string) $request->query('search'))) {
            $q->where($col, 'like', '%'.addcslashes($s, '%_\\').'%');
        }
        $rows = $q->selectRaw("{$col} as value, count(*) as n")->groupBy($col)->orderByDesc('n')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($r) => ['value' => $r->value ?? self::NONE, 'n' => (int) $r->n])]);
    }

    /** CSV: selected visits (ids), every visit matching the filters (all), or one dimension's breakdown (dim) */
    public function export(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['visits', 'breakdown'])],
            'dim' => ['required_if:kind,breakdown', 'nullable', Rule::in(array_keys(self::DIMS))],
            'ids' => ['nullable', 'array', 'max:10000'],
            'ids.*' => ['integer'],
            'all' => ['sometimes', 'boolean'],
        ]);
        [$from, $to] = $this->range($request);
        $stamp = now()->format('Ymd-His');

        if ($data['kind'] === 'breakdown') {
            $rows = $this->breakdown($this->filtered($request, $from, $to), $data['dim'], 5000);
            $request->attributes->set('audit', ['action' => 'analytics.export', 'target' => ['type' => 'analytics', 'label' => count($rows).' '.$data['dim'].' rows'],
                'meta' => ['kind' => 'breakdown', 'dim' => $data['dim'], 'from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]]);

            return $this->csv("fitcheck-analytics-{$data['dim']}-{$stamp}.csv", array_keys($rows[0] ?? ['value' => 1, 'visitors' => 1, 'sessions' => 1, 'pageviews' => 1, 'tests' => 1]),
                (function () use ($rows) {
                    yield from $rows;
                })());
        }

        abort_if(empty($data['ids']) && ! $request->boolean('all'), 422, 'Select visits to export, or choose to export all matching visits.');
        $q = ! empty($data['ids']) ? Visit::query()->whereIn('id', $data['ids']) : $this->filtered($request, $from, $to);
        $q->select(self::COLUMNS);
        $count = (clone $q)->count();
        $request->attributes->set('audit', ['action' => 'analytics.export', 'target' => ['type' => 'analytics', 'label' => "{$count} visits"],
            'meta' => ['kind' => 'visits', 'count' => $count, 'ids' => $data['ids'] ?? null, 'from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]]);

        return $this->csv("fitcheck-visits-{$stamp}.csv", self::COLUMNS, (function () use ($q) {
            foreach ($q->lazyById(1000, 'id') as $v) {
                $row = $v->only(self::COLUMNS);
                $row['created_at'] = $v->created_at?->toIso8601String();
                $row['is_bot'] = $v->is_bot ? 'yes' : 'no';
                yield $row;
            }
        })());
    }

    /* ---------------------------------------------------------------- */

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'bots' => ['nullable', Rule::in(['exclude', 'include', 'only'])],
            'tz' => ['nullable', 'integer', 'between:-840,840'], 'q' => ['nullable', 'string', 'max:200'], 'f' => ['nullable', 'array'], 'x' => ['nullable', 'array']]);
        $to = $request->input('to') ? CarbonImmutable::parse($request->input('to'))->utc() : CarbonImmutable::now('UTC');
        $from = $request->input('from') ? CarbonImmutable::parse($request->input('from'))->utc() : $to->subDays(30);
        if ($from->greaterThanOrEqualTo($to)) {
            $from = $to->subDay();
        }
        if ($from->diffInDays($to) > 800) { // keeps one request from scanning years of rows
            $from = $to->subDays(800);
        }

        return [$from, $to];
    }

    /** Minutes to add to UTC for the viewer's clock (so "today" and hours match theirs) */
    private function tz(Request $request): int
    {
        return max(-840, min(840, (int) $request->input('tz', 0)));
    }

    private function filtered(Request $request, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $q = Visit::query()->where('created_at', '>=', $from)->where('created_at', '<', $to);
        match ($request->input('bots', 'exclude')) {
            'only' => $q->where('is_bot', true),
            'include' => null,
            default => $q->where('is_bot', false),
        };
        foreach (['f' => true, 'x' => false] as $key => $keep) {
            foreach ((array) $request->input($key, []) as $dim => $values) {
                if (! isset(self::DIMS[$dim]) || ! is_array($values) || ! $values) {
                    continue;
                }
                $col = self::DIMS[$dim];
                $vals = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 300) : null, $values), fn ($v) => $v !== null && $v !== self::NONE));
                $none = in_array(self::NONE, $values, true);
                if ($keep) {
                    $q->where(function ($w) use ($col, $vals, $none) {
                        if ($vals) {
                            $w->whereIn($col, $vals);
                        }
                        if ($none) {
                            $w->orWhereNull($col);
                        }
                    });
                } else {
                    if ($vals) {
                        $q->where(fn ($w) => $w->whereNotIn($col, $vals)->orWhereNull($col));
                    }
                    if ($none) {
                        $q->whereNotNull($col);
                    }
                }
            }
        }
        if ($s = trim((string) $request->input('q'))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('ip', 'like', $like)->orWhere('path', 'like', $like)->orWhere('tested_host', 'like', $like)
                ->orWhere('referrer', 'like', $like)->orWhere('city', 'like', $like)->orWhere('user_agent', 'like', $like));
        }

        return $q;
    }

    /** @return array<string, float|int> */
    private function kpis(Builder $q): array
    {
        $t = (clone $q)->toBase()->selectRaw("count(distinct visitor_id) as visitors, count(distinct session_id) as sessions,
            sum(case when event = 'pageview' then 1 else 0 end) as pageviews, sum(case when event = 'test' then 1 else 0 end) as tests")->first();
        $s = DB::query()->fromSub((clone $q)->toBase()->select('session_id')->selectRaw('count(*) as c')->groupBy('session_id'), 's')
            ->selectRaw('count(*) as total, sum(case when c = 1 then 1 else 0 end) as single')->first();
        $sessions = (int) ($t->sessions ?? 0);

        return [
            'visitors' => (int) ($t->visitors ?? 0),
            'sessions' => $sessions,
            'pageviews' => (int) ($t->pageviews ?? 0),
            'tests' => (int) ($t->tests ?? 0),
            // A session with one event only: opened the tester and left without testing anything
            'bounce_rate' => $sessions ? round(100 * (int) $s->single / $sessions, 1) : 0,
            'tests_per_session' => $sessions ? round((int) ($t->tests ?? 0) / $sessions, 2) : 0,
        ];
    }

    /** @return list<array{t: string, visitors: int, pageviews: int, tests: int}> */
    private function series(Builder $q, CarbonImmutable $from, CarbonImmutable $to, bool $hourly, int $tz): array
    {
        $fmt = $hourly ? 'Y-m-d H:00' : 'Y-m-d';
        $bucket = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('".($hourly ? '%Y-%m-%d %H:00' : '%Y-%m-%d')."', datetime(created_at, '".($tz >= 0 ? '+' : '').$tz." minutes'))"
            : "DATE_FORMAT(DATE_ADD(created_at, INTERVAL {$tz} MINUTE), '".($hourly ? '%Y-%m-%d %H:00' : '%Y-%m-%d')."')";
        $rows = (clone $q)->toBase()->selectRaw("{$bucket} as t, count(distinct visitor_id) as visitors,
            sum(case when event = 'pageview' then 1 else 0 end) as pageviews, sum(case when event = 'test' then 1 else 0 end) as tests")
            ->groupBy('t')->get()->keyBy('t');

        $out = [];
        $cur = $from->addMinutes($tz);
        $end = $to->addMinutes($tz);
        $cur = $hourly ? $cur->startOfHour() : $cur->startOfDay();
        for ($i = 0; $cur < $end && $i < 1000; $i++, $cur = $hourly ? $cur->addHour() : $cur->addDay()) {
            $k = $cur->format($fmt);
            $r = $rows->get($k);
            $out[] = ['t' => $k, 'visitors' => (int) ($r->visitors ?? 0), 'pageviews' => (int) ($r->pageviews ?? 0), 'tests' => (int) ($r->tests ?? 0)];
        }

        return $out;
    }

    /** @return list<array<string, int|string>> */
    /** How many different values the dimension has (for "showing 10 of 240") */
    private function breakdownCount(Builder $q, string $dim): int
    {
        return (int) (clone $q)->toBase()->distinct()->count(self::DIMS[$dim]) + ((clone $q)->whereNull(self::DIMS[$dim])->exists() ? 1 : 0);
    }

    private function breakdown(Builder $q, string $dim, int $limit, string $sort = 'visitors'): array
    {
        $col = self::DIMS[$dim];
        $withCountry = in_array($dim, ['region', 'city'], true); // "Springfield" alone could be anywhere
        $base = (clone $q)->toBase()->selectRaw("{$col} as value".($withCountry ? ', country' : '').", count(distinct visitor_id) as visitors, count(distinct session_id) as sessions,
            sum(case when event = 'pageview' then 1 else 0 end) as pageviews, sum(case when event = 'test' then 1 else 0 end) as tests")
            ->groupBy($withCountry ? [$col, 'country'] : [$col])->orderByDesc($sort)->orderByDesc('visitors')->limit(max(1, min(5000, $limit)));

        return $base->get()->map(fn ($r) => array_filter([
            'value' => $r->value ?? self::NONE,
            'country' => $withCountry ? $r->country : false,
            'visitors' => (int) $r->visitors, 'sessions' => (int) $r->sessions, 'pageviews' => (int) $r->pageviews, 'tests' => (int) $r->tests,
        ], fn ($v) => $v !== false))->values()->all();
    }

    /** Streams rows as CSV that opens cleanly in Excel and can't run spreadsheet formulas */
    private function csv(string $name, array $columns, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($columns, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $columns);
            foreach ($rows as $row) {
                fputcsv($out, array_map(function ($c) use ($row) {
                    $v = (string) ($row[$c] ?? '');

                    return preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
                }, $columns));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
