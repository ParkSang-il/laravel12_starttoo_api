<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;

/**
 * 1-24 자주 묻는 질문. 앱 MY 「자주 묻는 질문」은 게시 중인 것만 읽고(조회 수 안 셈),
 * 운영 콘솔 「공지 · 배너 · FAQ」 → FAQ 탭에서 쓰고 · 고치고 · 숨기고 · 지운다.
 * 분류는 1:1 문의와 같은 상수 하나(Inquiries::CATEGORIES)를 쓴다.
 */
class Faqs
{
    public const QUESTION_MAX = 200;
    public const ANSWER_MAX = 4000;

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** 분류 순서(1:1 문의 분류 순) → 순서 → 번호. 표가 작아 정렬은 한 번 읽은 뒤 여기서 한다 */
    private function sorted($rows)
    {
        $order = array_flip(array_keys(Inquiries::CATEGORIES));
        return $rows->sortBy([
            fn ($a, $b) => ($order[$a->category] ?? 99) <=> ($order[$b->category] ?? 99),
            fn ($a, $b) => (int) $a->sort <=> (int) $b->sort,
            fn ($a, $b) => (int) $a->id <=> (int) $b->id,
        ])->values();
    }

    /** 앱: 게시 중인 질문 전부 + 질문이 있는 분류만(칩) */
    public function published(): array
    {
        $rows = $this->sorted($this->db()->table('starttoo_faqs')->where('active', true)
            ->whereIn('category', array_keys(Inquiries::CATEGORIES))->get(['id', 'category', 'question', 'answer', 'sort']));
        $used = $rows->pluck('category')->unique()->all();
        return [
            'categories' => array_values(array_map(fn ($id) => ['id' => $id, 'label' => Inquiries::CATEGORIES[$id]],
                array_values(array_filter(array_keys(Inquiries::CATEGORIES), fn ($id) => in_array($id, $used, true))))),
            'items' => $rows->map(fn ($f) => ['id' => (int) $f->id, 'category' => $f->category,
                'category_label' => Inquiries::CATEGORIES[$f->category], 'question' => $f->question, 'answer' => $f->answer])->all(),
        ];
    }

    /** 콘솔: 숨긴 것까지 전부(같은 정렬) */
    public function all()
    {
        return $this->sorted($this->db()->table('starttoo_faqs')->get());
    }

    public function find(int $id): ?object
    {
        return $this->db()->table('starttoo_faqs')->where('id', $id)->first();
    }

    /** $values: category · question · answer · sort · active */
    public function create(array $values, int $adminId): int
    {
        return (int) $this->db()->table('starttoo_faqs')->insertGetId($this->clean($values) + [
            'admin_id' => $adminId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function update(int $id, array $values, int $adminId): bool
    {
        return $this->db()->table('starttoo_faqs')->where('id', $id)
            ->update($this->clean($values) + ['admin_id' => $adminId, 'updated_at' => now()]) > 0;
    }

    public function setActive(int $id, bool $active, int $adminId): bool
    {
        return $this->db()->table('starttoo_faqs')->where('id', $id)->where('active', !$active)
            ->update(['active' => $active, 'admin_id' => $adminId, 'updated_at' => now()]) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->db()->table('starttoo_faqs')->where('id', $id)->delete() > 0;
    }

    /** 저장할 칸만(질문 · 답 다듬기와 검증은 콘솔 faqInput) */
    private function clean(array $v): array
    {
        return array_intersect_key($v, array_flip(['category', 'question', 'answer', 'sort', 'active']));
    }
}
