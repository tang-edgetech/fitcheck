<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Models\ScreenView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Settings > Data: move the menu groups and devices between sites (e.g. localhost → live) as one JSON file.
 *
 * Export: every device and menu group, with each group's devices in order.
 * Import: matched by slug. "merge" adds and updates; "replace" also removes what the file doesn't have,
 * so the site ends up exactly like the file. Send preview=1 first to see what would change.
 */
class DeviceDataController extends Controller
{
    public const FORMAT = 'fitcheck.devices';
    public const VERSION = 1;

    private const DEVICE_FIELDS = ['slug', 'name', 'brand', 'type', 'width', 'height', 'frame', 'is_active', 'sort_order'];
    private const GROUP_FIELDS = ['slug', 'name', 'description', 'is_active', 'is_default', 'sort_order'];

    public function export(Request $request): JsonResponse
    {
        $data = static::snapshot();
        $request->attributes->set('audit', ['action' => 'devices.export',
            'target' => ['type' => 'screen_view', 'label' => count($data['devices']).' devices, '.count($data['groups']).' menu groups']]);
        $name = 'fitcheck-devices-'.now()->format('Y-m-d-His').'.json';

        return response()->json($data, 200, ['Content-Disposition' => 'attachment; filename="'.$name.'"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function import(Request $request): JsonResponse
    {
        $opts = $request->validate([
            'file' => ['required', 'file', 'max:5120'], // KB
            'mode' => ['required', Rule::in(['merge', 'replace'])],
            'preview' => ['sometimes', 'boolean'],
        ]);
        $json = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        if (! is_array($json) || ($json['format'] ?? null) !== self::FORMAT) {
            throw ValidationException::withMessages(['file' => 'This is not a Fitcheck devices file. Use a file made with Export.']);
        }
        if ((int) ($json['version'] ?? 0) > self::VERSION) {
            throw ValidationException::withMessages(['file' => 'This file was made by a newer version of Fitcheck. Update this site first.']);
        }
        [$devices, $groups] = static::validateFile($json);
        $plan = static::plan($devices, $groups, $opts['mode']);

        if ($request->boolean('preview')) {
            return response()->json(['preview' => true] + static::summary($plan));
        }

        DB::transaction(function () use ($plan, $devices, $groups, $request) {
            $uid = $request->user()->id;
            foreach ($devices as $d) {
                $sv = ScreenView::query()->firstOrNew(['slug' => $d['slug']]);
                $sv->fill($d);
                if (! $sv->exists) {
                    $sv->created_by = $uid;
                }
                if ($sv->isDirty()) {
                    $sv->updated_by = $uid;
                    $sv->save();
                }
            }
            $ids = ScreenView::query()->pluck('id', 'slug');
            foreach ($groups as $g) {
                $family = Family::query()->firstOrNew(['slug' => $g['slug']]);
                $family->fill(collect($g)->only(self::GROUP_FIELDS)->all())->save();
                $family->screenViews()->sync(collect($g['devices'])->values()
                    ->mapWithKeys(fn ($slug, $i) => [$ids[$slug] => ['sort_order' => $i + 1]])->all());
            }
            if ($plan['groups']['removed']) {
                Family::query()->whereIn('slug', $plan['groups']['removed'])->delete();
            }
            if ($plan['devices']['removed']) {
                ScreenView::query()->whereIn('slug', $plan['devices']['removed'])->delete();
            }
            // One default group at most: the last one the file marks as default wins
            $default = collect($groups)->last(fn ($g) => $g['is_default']);
            if ($default) {
                Family::query()->where('slug', '!=', $default['slug'])->update(['is_default' => false]);
            }
        });
        PublicController::bust();
        $summary = static::summary($plan);
        $request->attributes->set('audit', ['action' => 'devices.import',
            'target' => ['type' => 'screen_view', 'label' => count($devices).' devices, '.count($groups).' menu groups'],
            'meta' => ['mode' => $opts['mode'], 'file' => $request->file('file')->getClientOriginalName(), 'counts' => $summary['counts'],
                'removed_devices' => $plan['devices']['removed'], 'removed_groups' => $plan['groups']['removed']]]);

        return response()->json(['preview' => false] + $summary);
    }

    /** Everything as plain arrays, in the order the tester shows it. */
    public static function snapshot(): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'source' => config('app.url'),
            'groups' => Family::query()->with('screenViews:id,slug')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (Family $f) => $f->only(self::GROUP_FIELDS) + ['devices' => $f->screenViews->pluck('slug')->values()->all()])->all(),
            'devices' => ScreenView::query()->orderBy('sort_order')->orderBy('id')->get(self::DEVICE_FIELDS)
                ->map(fn (ScreenView $s) => $s->only(self::DEVICE_FIELDS))->all(),
        ];
    }

    /** Checks every row (the same rules as the admin forms) and fills in defaults. Errors name the row, e.g. "devices.12.width". */
    public static function validateFile(array $json): array
    {
        $v = Validator::make($json, [
            'devices' => ['required', 'array', 'max:5000'],
            'devices.*.slug' => ['required', 'string', 'max:60', 'alpha_dash', 'distinct'],
            'devices.*.name' => ['required', 'string', 'max:100'],
            'devices.*.brand' => ['required', 'string', 'max:60'],
            'devices.*.type' => ['required', Rule::in(config('fitcheck.device_types'))],
            'devices.*.width' => ['required', 'integer', 'between:200,4000'],
            'devices.*.height' => ['required', 'integer', 'between:200,4000'],
            'devices.*.frame' => ['required', Rule::in(config('fitcheck.frames'))],
            'devices.*.is_active' => ['sometimes', 'boolean'],
            'devices.*.sort_order' => ['sometimes', 'integer', 'between:0,1000000'],
            'groups' => ['present', 'array', 'max:200'],
            'groups.*.slug' => ['required', 'string', 'max:60', 'alpha_dash', 'distinct'],
            'groups.*.name' => ['required', 'string', 'max:80'],
            'groups.*.description' => ['nullable', 'string', 'max:255'],
            'groups.*.is_active' => ['sometimes', 'boolean'],
            'groups.*.is_default' => ['sometimes', 'boolean'],
            'groups.*.sort_order' => ['sometimes', 'integer', 'between:0,100000'],
            'groups.*.devices' => ['present', 'array', 'max:5000'],
            'groups.*.devices.*' => ['string', 'max:100'],
        ], [], ['devices.*.slug' => 'device slug', 'groups.*.slug' => 'group slug']);
        $v->after(function ($v) use ($json) {
            $slugs = collect($json['devices'] ?? [])->pluck('slug')->flip();
            foreach ($json['groups'] ?? [] as $i => $g) {
                $missing = collect($g['devices'] ?? [])->reject(fn ($s) => is_string($s) && $slugs->has($s))->values();
                if ($missing->isNotEmpty()) {
                    $v->errors()->add("groups.$i.devices", 'Group "'.($g['name'] ?? $i).'" lists devices that are not in the file: '.$missing->take(5)->implode(', '));
                }
            }
        });
        $v->validate();

        $devices = collect($json['devices'])->values()->map(fn ($d, $i) => [
            'slug' => $d['slug'], 'name' => $d['name'], 'brand' => $d['brand'], 'type' => $d['type'],
            'width' => (int) $d['width'], 'height' => (int) $d['height'], 'frame' => $d['frame'],
            'is_active' => (bool) ($d['is_active'] ?? true), 'sort_order' => (int) ($d['sort_order'] ?? ($i + 1) * 10),
        ])->all();
        $groups = collect($json['groups'])->values()->map(fn ($g, $i) => [
            'slug' => $g['slug'], 'name' => $g['name'], 'description' => $g['description'] ?? null,
            'is_active' => (bool) ($g['is_active'] ?? true), 'is_default' => (bool) ($g['is_default'] ?? false),
            'sort_order' => (int) ($g['sort_order'] ?? $i + 1), 'devices' => array_values(array_unique($g['devices'])),
        ])->all();

        return [$devices, $groups];
    }

    /** What an import would do: slugs to add, update and remove, for devices and for groups. */
    private static function plan(array $devices, array $groups, string $mode): array
    {
        $plan = [];
        $currentDevices = ScreenView::query()->get(self::DEVICE_FIELDS)->keyBy('slug')->map(fn ($s) => $s->only(self::DEVICE_FIELDS));
        $currentGroups = Family::query()->with('screenViews:id,slug')->get()->keyBy('slug')
            ->map(fn ($f) => $f->only(self::GROUP_FIELDS) + ['devices' => $f->screenViews->pluck('slug')->values()->all()]);
        foreach ([['devices', $devices, $currentDevices], ['groups', $groups, $currentGroups]] as [$key, $rows, $current]) {
            $p = ['added' => [], 'updated' => [], 'unchanged' => [], 'removed' => []];
            foreach ($rows as $row) {
                $now = $current->get($row['slug']);
                $p[! $now ? 'added' : (static::same($now, $row) ? 'unchanged' : 'updated')][] = $row['slug'];
            }
            if ($mode === 'replace') {
                $p['removed'] = $current->keys()->diff(collect($rows)->pluck('slug'))->values()->all();
            }
            $plan[$key] = $p;
        }

        return $plan;
    }

    private static function same(array $now, array $row): bool
    {
        foreach ($row as $k => $v) {
            if (($now[$k] ?? null) != $v) {
                return false;
            }
        }

        return true;
    }

    private static function summary(array $plan): array
    {
        $counts = [];
        foreach ($plan as $key => $p) {
            $counts[$key] = array_map('count', $p);
        }

        return ['counts' => $counts, 'removed' => ['devices' => $plan['devices']['removed'], 'groups' => $plan['groups']['removed']]];
    }
}
