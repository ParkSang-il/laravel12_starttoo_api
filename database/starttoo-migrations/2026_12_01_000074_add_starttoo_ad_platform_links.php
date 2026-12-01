<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 광고 기기별 연결 주소(2026-12-01): 아이폰 · 안드로이드에서 각각 다른 주소(앱스토어 · 플레이스토어 · 앱 링크)를 연다.
 * 비워 두면 공통 주소(link · landing_url)를 쓴다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_ads', function (Blueprint $t) {
            $t->string('link_ios', 500)->nullable()->after('link')->comment('아이폰에서 열 주소(비우면 link)');
            $t->string('link_android', 500)->nullable()->after('link_ios')->comment('안드로이드에서 열 주소(비우면 link)');
        });
        foreach (['starttoo_ad_inquiries', 'starttoo_ad_contracts'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('landing_ios', 500)->nullable()->after('landing_url')->comment('아이폰에서 열 주소(비우면 landing_url)');
                $t->string('landing_android', 500)->nullable()->after('landing_ios')->comment('안드로이드에서 열 주소(비우면 landing_url)');
            });
        }
    }

    public function down(): void
    {
        Schema::table('starttoo_ads', fn (Blueprint $t) => $t->dropColumn(['link_ios', 'link_android']));
        foreach (['starttoo_ad_inquiries', 'starttoo_ad_contracts'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['landing_ios', 'landing_android']));
        }
    }
};
