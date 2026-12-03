<?php

namespace Tests\Feature;

use App\Models\SystemLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** System log: export of selected or matching rows, and remarks on failed entries. */
class SystemLogTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::query()->create(['username' => 'tester', 'email' => 'tester@example.test', 'display_name' => 'Tester',
            'password' => 'Secret-pass-1', 'role' => 'developer', 'is_active' => true, 'must_change_password' => false]);
    }

    private function log(string $level, string $message): SystemLog
    {
        return SystemLog::query()->create(['level' => $level, 'channel' => 'test', 'message' => $message]);
    }

    public function test_remarks_only_apply_to_failed_entries_and_can_be_cleared(): void
    {
        $user = $this->admin();
        $this->actingAs($user);
        $err = $this->log('error', 'Boom');
        $info = $this->log('info', 'Hello');

        $this->postJson('/api/system-logs/remark', ['ids' => [$err->id, $info->id], 'remark' => 'Fixed'])->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame('Fixed', $err->fresh()->remark);
        $this->assertSame($user->id, $err->fresh()->remark_by);
        $this->assertNull($info->fresh()->remark);

        $this->getJson('/api/system-logs?remarked=done')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.remark_username', 'tester');
        $this->getJson('/api/system-logs')->assertJsonPath('open_failed', 0);

        $this->postJson('/api/system-logs/remark', ['ids' => [$err->id], 'remark' => ''])->assertOk();
        $this->assertNull($err->fresh()->remark);
        $this->getJson('/api/system-logs?remarked=open')->assertJsonPath('total', 1);
    }

    public function test_export_selected_rows_as_csv_and_all_as_json(): void
    {
        $this->actingAs($this->admin());
        $a = $this->log('error', '=SUM(1)');
        $this->log('warning', 'Careful');

        $csv = $this->post('/api/system-logs/export', ['format' => 'csv', 'ids' => [$a->id]], ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString("'=SUM(1)", $csv);
        $this->assertStringNotContainsString('Careful', $csv);

        $json = json_decode($this->post('/api/system-logs/export', ['format' => 'json', 'all' => true, 'level' => ['warning']], ['Accept' => 'application/json'])->assertOk()->streamedContent(), true);
        $this->assertSame(['Careful'], array_column($json, 'message'));

        $this->postJson('/api/system-logs/export', ['format' => 'json'])->assertStatus(422);
    }
}
