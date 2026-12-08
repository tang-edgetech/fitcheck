<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public-site analytics: one row per page view or tester run on the public tester.
 * Written by POST /api/public/collect, read by the admin Analytics page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at')->index();
            $table->string('event', 16)->index();            // pageview | test
            $table->string('site_host', 100)->nullable();     // which address of the site was used
            $table->string('path', 300)->nullable()->index();
            $table->string('referrer', 500)->nullable();
            $table->string('referrer_host', 190)->nullable()->index();
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->char('visitor_id', 16)->index();          // same browser on the same IP (no cookies)
            $table->string('session_id', 32)->index();        // one browser tab session
            $table->string('ip', 45)->nullable()->index();
            $table->char('country', 2)->nullable()->index();
            $table->string('region', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('device_type', 16)->index();       // mobile | tablet | desktop | tv | bot
            $table->string('browser', 40)->nullable();
            $table->string('browser_version', 20)->nullable();
            $table->string('os', 40)->nullable();
            $table->string('os_version', 20)->nullable();
            $table->string('screen', 11)->nullable();         // e.g. 1920x1080
            $table->string('viewport', 11)->nullable();
            $table->string('language', 16)->nullable();
            $table->string('tested_host', 190)->nullable()->index();
            $table->string('tested_group', 100)->nullable();
            $table->string('tested_view', 10)->nullable();
            $table->string('tested_size', 10)->nullable();
            $table->boolean('is_bot')->default(false)->index();
            $table->string('user_agent', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visits');
    }
};
