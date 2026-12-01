<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 특집 제안 「최종 보내기」(2026-12-01): 담을 때 바로 보내지 않고, 운영자가 다 담은 뒤 한 번에 보낸다.
 * - items.staged: 담았지만 아직 작가에게 보내지 않은 항목(앱 · 작가 화면에 안 보인다)
 * - invites.needs_send: 이미 보낸 제안인데 항목이 늘었거나 「다시 요청」해서 다음 최종 보내기 때 다시 보낼 제안
 *   (처음 보낼 제안은 sent_at 이 비어 있다)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starttoo_feature_items', function (Blueprint $t) {
            $t->boolean('staged')->default(false)->after('note')->comment('담았지만 아직 보내지 않음(최종 보내기 전)');
        });
        Schema::table('starttoo_feature_invites', function (Blueprint $t) {
            $t->boolean('needs_send')->default(false)->after('sent_at')->comment('다음 최종 보내기 때 다시 보냄');
        });
    }

    public function down(): void
    {
        Schema::table('starttoo_feature_items', fn (Blueprint $t) => $t->dropColumn('staged'));
        Schema::table('starttoo_feature_invites', fn (Blueprint $t) => $t->dropColumn('needs_send'));
    }
};
