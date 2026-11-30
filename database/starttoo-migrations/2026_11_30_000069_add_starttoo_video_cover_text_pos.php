<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 커버 글자 자리(앱 커버 고르기에서 끌어 옮김): 0 = 왼쪽 · 위 끝, 100 = 오른쪽 · 아래 끝(가로 5% · 세로 4% 여백 안)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_videos', function (Blueprint $t) {
            $t->unsignedTinyInteger('cover_text_x')->default(50)->after('cover_text')->comment('커버 글자 가로 자리 0~100');
            $t->unsignedTinyInteger('cover_text_y')->default(72)->after('cover_text_x')->comment('커버 글자 세로 자리 0~100');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_videos', function (Blueprint $t) {
            $t->dropColumn(['cover_text_x', 'cover_text_y']);
        });
    }
};
