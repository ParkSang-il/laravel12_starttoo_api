<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 무빙 자르기를 서버(FFmpeg)에서 한다: 폰은 원본(또는 줄인 원본)을 올리고 자를 구간만 보낸다.
 * (폰 압축 패키지가 iOS 에서 소리 켠 자르기를 무시하거나 내보내기 실패를 성공처럼 돌려주는 문제)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_videos', function (Blueprint $t) {
            $t->unsignedInteger('trim_start_ms')->nullable()->after('cover_ms')->comment('자르기 시작(원본 기준 ms)');
            $t->unsignedInteger('trim_end_ms')->nullable()->after('trim_start_ms')->comment('자르기 끝(원본 기준 ms, null = 끝까지)');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_videos', function (Blueprint $t) {
            $t->dropColumn(['trim_start_ms', 'trim_end_ms']);
        });
    }
};
