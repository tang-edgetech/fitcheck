<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Visit;
use App\Support\UserAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Public-site analytics: the collect beacon and the admin Analytics endpoints. */
class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';

    private const WIN_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private function collect(array $body, array $headers = []): TestResponse
    {
        return $this->call('POST', '/api/public/collect', [], [], [], array_merge([
            'HTTP_ORIGIN' => 'http://localhost:3000', 'CONTENT_TYPE' => 'text/plain', 'HTTP_USER_AGENT' => self::IPHONE,
        ], $headers), json_encode($body));
    }

    private function admin(string $role = 'admin'): User
    {
        return User::query()->create(['username' => 'an-'.$role, 'email' => $role.'@example.test', 'display_name' => 'T',
            'password' => 'Secret-pass-1', 'role' => $role, 'is_active' => true, 'must_change_password' => false]);
    }

    public function test_collect_records_a_page_view_and_a_test(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123456', 'h' => 'localhost:3000', 'p' => '/?utm_source=news&url=x', 'r' => 'https://www.google.com/search?q=a', 's' => '390x844', 'v' => '390x664', 'l' => 'en-US'])->assertNoContent();
        $this->collect(['e' => 'test', 'sid' => 'abcDEF123456', 'h' => 'localhost:3000', 'p' => '/', 't' => 'https://www.example.com/page?token=secret', 'g' => 'Samsung', 'view' => 'grid', 'size' => 'true'])->assertNoContent();

        $this->assertSame(2, Visit::query()->count());
        $pv = Visit::query()->where('event', 'pageview')->first();
        $this->assertSame(['google.com', 'news', '/', 'mobile', 'Safari', 'iOS', 'en-us'], [$pv->referrer_host, $pv->utm_source, $pv->path, $pv->device_type, $pv->browser, $pv->os, $pv->language]);
        $t = Visit::query()->where('event', 'test')->first();
        // Only the tested site's host is kept, never its full address
        $this->assertSame(['example.com', 'Samsung', 'grid'], [$t->tested_host, $t->tested_group, $t->tested_view]);
        $this->assertSame($pv->visitor_id, $t->visitor_id);
    }

    public function test_collect_ignores_other_sites_and_junk(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123456'], ['HTTP_ORIGIN' => 'https://evil.example'])->assertNoContent();
        $this->collect(['e' => 'hack', 'sid' => 'abcDEF123456'])->assertNoContent();
        $this->collect(['e' => 'pageview', 'sid' => '<script>'])->assertNoContent();
        $this->call('POST', '/api/public/collect', [], [], [], ['HTTP_ORIGIN' => 'http://localhost:3000', 'CONTENT_TYPE' => 'text/plain'], str_repeat('a', 5000))->assertNoContent();
        $this->assertSame(0, Visit::query()->count());
    }

    public function test_cloudflare_headers_are_only_believed_from_cloudflare(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123456'], ['HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_CF_IPCOUNTRY' => 'MY', 'REMOTE_ADDR' => '127.0.0.1']);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123457'], ['HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_CF_IPCOUNTRY' => 'MY', 'HTTP_CF_IPCITY' => 'Kuala Lumpur', 'REMOTE_ADDR' => '172.64.1.1']);
        [$direct, $viaCf] = Visit::query()->orderBy('id')->get()->all();
        $this->assertSame([null, '127.0.0.1'], [$direct->country, $direct->ip]);
        $this->assertSame(['MY', 'Kuala Lumpur', '203.0.113.9'], [$viaCf->country, $viaCf->city, $viaCf->ip]);

        // cPanel/LiteSpeed already put the visitor's address in REMOTE_ADDR: believed when it matches CF-Connecting-IP and a CF-Ray is present
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123458'], ['HTTP_CF_CONNECTING_IP' => '198.51.100.7', 'HTTP_CF_IPCOUNTRY' => 'SG', 'HTTP_CF_RAY' => 'a1b2-SIN', 'REMOTE_ADDR' => '198.51.100.7']);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123459'], ['HTTP_CF_CONNECTING_IP' => '198.51.100.8', 'HTTP_CF_IPCOUNTRY' => 'SG', 'REMOTE_ADDR' => '198.51.100.7']);
        $this->assertSame(['SG', null], Visit::query()->where('ip', 'like', '198.51.100.%')->orderBy('id')->pluck('country')->all());

        // An earlier visit with no location is filled in when the same address comes back with one
        Visit::query()->where('id', $direct->id)->update(['ip' => '172.70.9.9']);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123460'], ['HTTP_CF_CONNECTING_IP' => '172.70.9.9', 'HTTP_CF_IPCOUNTRY' => 'JP', 'REMOTE_ADDR' => '172.64.1.1']);
        $this->assertSame('JP', $direct->fresh()->country);
    }

    public function test_report_filters_breakdowns_and_export(): void
    {
        $this->actingAs($this->admin());
        $mk = fn (array $a) => Visit::query()->create(array_merge(['created_at' => now()->subHour(), 'event' => 'pageview', 'visitor_id' => 'v1v1v1v1v1v1v1v1',
            'session_id' => 's1', 'device_type' => 'mobile', 'country' => 'MY', 'is_bot' => false], $a));
        $mk([]);
        $mk(['event' => 'test', 'tested_host' => 'example.com']);
        $mk(['visitor_id' => 'v2v2v2v2v2v2v2v2', 'session_id' => 's2', 'device_type' => 'desktop', 'country' => 'SG']);
        $mk(['visitor_id' => 'botbotbotbotbotb', 'session_id' => 's3', 'device_type' => 'bot', 'is_bot' => true, 'path' => '=cmd()']);

        $r = $this->getJson('/api/analytics/report?dims=country,device')->assertOk();
        $r->assertJsonPath('kpis.visitors', 2)->assertJsonPath('kpis.pageviews', 2)->assertJsonPath('kpis.tests', 1)->assertJsonPath('kpis.bounce_rate', 50);
        $this->assertSame('MY', $r->json('breakdowns.country.0.value'));

        $this->getJson('/api/analytics/report?f[country][]=SG')->assertJsonPath('kpis.visitors', 1);
        $this->getJson('/api/analytics/report?x[device][]=mobile')->assertJsonPath('kpis.visitors', 1);
        $this->getJson('/api/analytics/report?bots=only')->assertJsonPath('kpis.visitors', 1);
        $this->getJson('/api/analytics/visits?sort=country&dir=asc&bots=include')->assertOk()->assertJsonPath('total', 4);
        $this->getJson('/api/analytics/visits?sort=password')->assertStatus(422);

        // A breakdown card: sort by a metric, search within the dimension, and how many values there are in all
        $this->getJson('/api/analytics/breakdown?dim=country&sort=tests&limit=10')->assertOk()
            ->assertJsonPath('data.0.value', 'MY')->assertJsonPath('total', 2);
        $this->getJson('/api/analytics/breakdown?dim=country&search=S')->assertJsonPath('data.0.value', 'SG')->assertJsonCount(1, 'data');
        $this->getJson('/api/analytics/breakdown?dim=country&sort=password')->assertStatus(422);
        // A column filter that can't match anything alongside a page filter returns nothing
        $this->getJson('/api/analytics/visits?f[country][]=__no_match__')->assertOk()->assertJsonPath('total', 0);

        $csv = $this->post('/api/analytics/export', ['kind' => 'visits', 'all' => true, 'bots' => 'include'], ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString("'=cmd()", $csv);
        $csv = $this->post('/api/analytics/export', ['kind' => 'breakdown', 'dim' => 'country'], ['Accept' => 'application/json'])->assertOk()->streamedContent();
        $this->assertStringContainsString('MY', $csv);
    }

    public function test_needs_permission(): void
    {
        $this->getJson('/api/analytics/report')->assertStatus(401);
    }

    public function test_user_agent_parsing(): void
    {
        $this->assertSame(['desktop', 'Chrome', 'Windows'], array_values(array_intersect_key(UserAgent::parse(self::WIN_CHROME), array_flip(['device_type', 'browser', 'os']))));
        $this->assertTrue(UserAgent::parse('Googlebot/2.1 (+http://www.google.com/bot.html)')['is_bot']);
        $this->assertSame('tablet', UserAgent::parse('Mozilla/5.0 (Linux; Android 14; SM-X910) AppleWebKit/537.36 Chrome/131 Safari/537.36')['device_type']);
    }

    public function test_abnormal_requests_are_written_to_the_system_log(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $logged = [];
        Log::listen(function ($e) use (&$logged) {
            $logged[] = [$e->level, $e->message, $e->context['event'] ?? null];
        });
        $remote = ['REMOTE_ADDR' => '8.8.8.8'];

        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123456'], ['HTTP_ORIGIN' => 'https://evil.example'] + $remote);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123456'], ['HTTP_ORIGIN' => 'https://evil.example'] + $remote); // repeat: grouped, not logged again
        $this->collect(['e' => 'hack', 'sid' => 'abcDEF123456'], $remote);
        $this->collect(['e' => 'pageview', 'sid' => 'abcDEF123456'], $remote); // saved, but not via Cloudflare
        $this->call('GET', '/api/.env', [], [], [], $remote)->assertNotFound();
        $this->collect(['e' => 'hack', 'sid' => 'abcDEF123456']); // from localhost: info, marked as a local test

        $events = array_column($logged, 2);
        $this->assertSame(1, count(array_keys($events, 'collect.wrong_origin')));
        $this->assertContains('collect.invalid', $events);
        $this->assertContains('collect.no_cloudflare', $events);
        $this->assertContains('security.probe', $events);
        $local = collect($logged)->last(fn ($l) => $l[2] === 'collect.invalid');
        $this->assertSame(['info', true], [$local[0], str_ends_with($local[1], '(local test)')]);
        $this->assertSame('warning', collect($logged)->firstWhere(2, 'collect.wrong_origin')[0]);
        $this->assertSame(1, Visit::query()->count());
    }
}
