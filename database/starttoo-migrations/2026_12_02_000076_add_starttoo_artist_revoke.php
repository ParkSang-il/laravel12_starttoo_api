<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 운영 콘솔 아티스트 자격 철회: 철회로 숨긴 작품 · 도안 표시(다시 승인하면 이 표시가 있는 것만 다시 공개)
        Schema::table('starttoo_artworks', function (Blueprint $t) {
            $t->boolean('revoked_hidden')->default(false)->comment('아티스트 자격 철회로 숨김(재승인 시 공개로 되돌림)');
        });
        Schema::table('starttoo_users', function (Blueprint $t) {
            $t->timestamp('artist_revoked_at')->nullable()->comment('아티스트 자격 철회 시각(artist_status = revoked)');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_users', fn (Blueprint $t) => $t->dropColumn('artist_revoked_at'));
        Schema::table('starttoo_artworks', fn (Blueprint $t) => $t->dropColumn('revoked_hidden'));
    }
};
