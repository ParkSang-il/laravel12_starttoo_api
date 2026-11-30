<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 홈 피드에서 연 상세 화면 체류 시간(docs/feed-ranking.md).
 * 원본은 starttoo_feed_events 에 event = detail, ms = 상세에 머문 시간(백그라운드 제외, 최대 10분)으로 쌓인다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_feed_stats', function (Blueprint $t) {
            $t->unsignedBigInteger('detail_ms')->default(0)->after('opens')->comment('상세 화면 체류 시간 합');
            $t->unsignedInteger('reads')->default(0)->after('detail_ms')->comment('상세에 10초 넘게 머문 횟수');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_feed_stats', function (Blueprint $t) {
            $t->dropColumn(['detail_ms', 'reads']);
        });
    }
};
