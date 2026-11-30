<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 무빙 올리기 디자인(자르기 · 맞춤 / 커버 고르기):
 * - fit: fill = 9:16 로 잘라 채우기(서버 FFmpeg crop) · original = 원본 비율 그대로(피드에서 위아래 · 양옆 여백)
 * - crop_pos: 잘라 낼 때 남길 위치(0 위 · 왼쪽 ~ 50 가운데 ~ 100 아래 · 오른쪽)
 * - cover_text: 커버(포스터)에 얹는 글자
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_videos', function (Blueprint $t) {
            // 이전 영상 · 이전 앱은 자르지 않았다 → 기본은 원본 비율
            $t->string('fit', 10)->default('original')->after('muted')->comment('fill 9:16 채우기 · original 원본 비율');
            $t->unsignedTinyInteger('crop_pos')->default(50)->after('fit')->comment('채우기 위치 0~100');
            $t->string('cover_text', 40)->nullable()->after('cover_ms')->comment('커버에 얹는 글자');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_videos', function (Blueprint $t) {
            $t->dropColumn(['fit', 'crop_pos', 'cover_text']);
        });
    }
};
