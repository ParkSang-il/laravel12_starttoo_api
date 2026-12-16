<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Support\Carbon;

/**
 * 운영 콘솔 감사 로그. 접속 · 실패 · 모든 처리를 남긴다.
 * 구분: 접속 · 심사 · 제재 · 콘텐츠 · 설정. 비밀값(비밀번호 · 인증 코드 · 토큰)은 절대 넣지 않는다.
 */
class AdminAudit
{
    public const CATEGORIES = ['접속', '심사', '제재', '콘텐츠', '설정', '결제', '정산'];

    private function db() { return app(ProjectDatabase::class)->database(); }

    public function record(?object $admin, string $category, string $action, string $target = '-', ?string $ip = null, ?array $changes = null): void
    {
        $this->db()->table('starttoo_admin_audit_logs')->insert([
            'admin_id' => $admin?->id, 'admin_name' => mb_substr($admin?->name ?? '알 수 없음', 0, 50),
            'category' => in_array($category, self::CATEGORIES, true) ? $category : '설정',
            'action' => mb_substr($action, 0, 100), 'target' => mb_substr($target === '' ? '-' : $target, 0, 200),
            'ip' => $ip ?? request()->ip(),
            'changes' => $changes === null ? null : json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /** 목록(최신 순). category = null 이면 전체 */
    public function query(?string $category)
    {
        return $this->db()->table('starttoo_admin_audit_logs')
            ->when($category, fn ($q) => $q->where('category', $category))
            ->orderByDesc('id');
    }

    public function row(object $l): array
    {
        // 1:1 문의 답변은 대상이 「Q-번호」로 저장돼 왔다(견적 Q- 와 겹침) → 표시할 때만 문의(I)로 읽는다
        $target = $l->action === '1:1 문의 답변' ? preg_replace('/^Q-(\d+)/', 'I-$1', (string) $l->target) : $l->target;
        return [
            't' => Carbon::parse($l->created_at)->timezone('Asia/Seoul')->format('m.d H:i:s'),
            'who' => $l->admin_name, 'cat' => $l->category, 'what' => \App\Support\AdminUi::refText(self::term((string) $l->action)), 'target' => \App\Support\AdminUi::refText($target), 'ip' => $l->ip ?? '-',
        ];
    }

    /**
     * 2026-12-16 결정: 예전 기록의 동작 이름도 화면에서는 새 용어로(저장된 원본은 그대로, 표시할 때만).
     * 긴 말부터 바꾼다(「노쇼 · 분쟁 판정」이 「노쇼 이의」보다 먼저).
     */
    private const TERMS = [
        '노쇼 · 분쟁 판정' => '노쇼 판정 · 시술 완료 확인',
        '시술 완료 분쟁' => '시술 완료 확인',
        '시술 확인 분쟁' => '시술 완료 확인',
        '노쇼 이의' => '노쇼 판정',
        '노쇼 확인' => '노쇼 판정',
        '신고 반려' => '신고 조치 없음',
        '아티스트' => '작가',
        '게시물 · 작품' => '콘텐츠',
        '상담방' => '상담 채팅',
        '대체됨' => '새 제재로 바뀜',
    ];

    public static function term(string $action): string
    {
        return strtr($action, self::TERMS);
    }
}
