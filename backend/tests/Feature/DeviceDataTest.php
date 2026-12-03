<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\ScreenView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Settings > Data: export and import of menu groups and devices. */
class DeviceDataTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::query()->create(['username' => 'tester', 'email' => 'tester@example.test', 'display_name' => 'Tester',
            'password' => 'Secret-pass-1', 'role' => 'admin', 'is_active' => true, 'must_change_password' => false]);
    }

    private function file(array $data): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('devices.json', json_encode($data));
    }

    private function sample(): array
    {
        return ['format' => 'fitcheck.devices', 'version' => 1,
            'devices' => [
                ['slug' => 'ph1', 'name' => 'Phone One', 'brand' => 'Acme', 'type' => 'Mobile', 'width' => 390, 'height' => 844, 'frame' => 'notch'],
                ['slug' => 'tab1', 'name' => 'Tab One', 'brand' => 'Acme', 'type' => 'Tablet', 'width' => 800, 'height' => 1280, 'frame' => 'tablet'],
            ],
            'groups' => [['slug' => 'acme', 'name' => 'Acme', 'is_default' => true, 'devices' => ['tab1', 'ph1']]]];
    }

    public function test_preview_changes_nothing_and_import_adds_everything(): void
    {
        $this->actingAs($this->admin());
        $r = $this->post('/api/settings/devices/import', ['file' => $this->file($this->sample()), 'mode' => 'merge', 'preview' => 1], ['Accept' => 'application/json']);
        $r->assertOk()->assertJsonPath('preview', true)->assertJsonPath('counts.devices.added', 2)->assertJsonPath('counts.groups.added', 1);
        $this->assertSame(0, ScreenView::query()->count());

        $this->post('/api/settings/devices/import', ['file' => $this->file($this->sample()), 'mode' => 'merge'], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(['tab1', 'ph1'], Family::query()->where('slug', 'acme')->first()->screenViews->pluck('slug')->all());
        $this->assertTrue(Family::query()->where('slug', 'acme')->value('is_default'));
    }

    public function test_export_then_replace_import_round_trips(): void
    {
        $this->actingAs($this->admin());
        $this->post('/api/settings/devices/import', ['file' => $this->file($this->sample()), 'mode' => 'merge'], ['Accept' => 'application/json'])->assertOk();
        ScreenView::query()->create(['slug' => 'extra', 'name' => 'Extra', 'brand' => 'X', 'type' => 'Mobile', 'width' => 360, 'height' => 800, 'frame' => 'hole']);

        $export = $this->get('/api/settings/devices/export', ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertCount(3, $export['devices']);

        // Replace with the original sample: "extra" is removed, the rest is unchanged
        $r = $this->post('/api/settings/devices/import', ['file' => $this->file($this->sample()), 'mode' => 'replace'], ['Accept' => 'application/json']);
        $r->assertOk()->assertJsonPath('counts.devices.removed', 1)->assertJsonPath('counts.devices.unchanged', 2);
        $this->assertFalse(ScreenView::query()->where('slug', 'extra')->exists());
    }

    public function test_bad_files_are_refused_with_the_reason(): void
    {
        $this->actingAs($this->admin());
        $this->post('/api/settings/devices/import', ['file' => $this->file(['hello' => 1]), 'mode' => 'merge'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $bad = $this->sample();
        $bad['devices'][0]['width'] = 50;
        $bad['groups'][0]['devices'][] = 'nope';
        $this->post('/api/settings/devices/import', ['file' => $this->file($bad), 'mode' => 'merge'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['devices.0.width', 'groups.0.devices']);
        $this->assertSame(0, ScreenView::query()->count());
    }

    public function test_needs_sign_in(): void
    {
        $this->get('/api/settings/devices/export', ['Accept' => 'application/json'])->assertStatus(401);
    }
}
