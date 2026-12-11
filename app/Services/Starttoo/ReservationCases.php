<?php

namespace App\Services\Starttoo;

use App\Services\ProjectDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;

/**
 * 노쇼 · 분쟁 판정(M-NS-01, 디자인 AdminCases). 이의 · 신고는 7영업일 안에 판정, 그동안 관련 정산 보류.
 * 판정마다 운영 조치(admin_actions)를 남기고, 상태 변경은 운영 전이(조치 ID 필수)로 한다.
 */
class ReservationCases
{
    /** kind => [판정 코드 => [라벨, 효과 설명]] */
    public const VERDICTS = [
        'noshow' => [
            'accept_refund' => ['인정 · 전액 환불', '노쇼를 취소하고 예약금을 전액 환불해요. 작가 노쇼로 보고 작가 취소 집계에 넣어요(서비스 제29조 제4항).'],
            'accept_reschedule' => ['인정 · 일정 재조정', '노쇼를 취소하고 예약 확정으로 되돌려요. 양쪽에 새 일정을 잡도록 안내해요(정산은 새 시술 완료까지 보류).'],
            'reject' => ['기각 · 노쇼 확정', '노쇼를 확정하고 예약금을 위약금으로 작가에게 정산해요. 고객 노쇼 집계에 들어가요.'],
        ],
        'artist_absent' => [
            'accept_refund' => ['인정 · 작가 취소', '작가 사유 취소로 처리하고 예약금을 전액 환불해요(서비스 제29조 제4항).'],
            'reject' => ['기각', '신고를 기각하고 예약은 그대로 둬요. 양쪽에 결과를 알려요.'],
        ],
        'balance_dispute' => [
            'accept_customer' => ['고객 의견 인정', '원래 잔금으로 끝내요. 작가의 증액분은 받지 않아요.'],
            'accept_artist' => ['작가 의견 인정', '증액이 정당하다고 보고 차액은 정산 조정(Phase 4 수동 조정)으로 처리해요.'],
        ],
        // 타임제 작업 시간 이의(약관 제7조 제2항): 판정까지 잔금 기한이 멈추고, 판정 뒤 남은 기한이 다시 흐른다
        'time_dispute' => [
            'reject' => ['작가 입력 유지', '작가가 입력한 시간대로 잔금을 청구하고, 멈췄던 잔금 기한을 다시 흐르게 해요.'],
            'accept_adjust' => ['고객 주장 인정 · 시간 조정', '아래 「인정 시간」으로 잔금을 다시 계산하고, 남은 기한을 다시 흐르게 해요.'],
        ],
        // 박스페이 회차 완료 · 작품 완성 이의(약관 제22조 제3항)
        'box_session' => [
            'reject' => ['회차 확정', '작가의 회차 완료를 인정하고 회차분을 정산해요.'],
            'accept_refund' => ['이의 인정 · 회차 미확정', '이 회차를 확정하지 않아요(정산하지 않음). 필요하면 작품 중단 · 환불로 이어서 처리해요.'],
        ],
        'box_finish' => [
            'reject' => ['작품 완성 확정', '작품 완성을 인정하고 남은 작품 금액을 마지막 회차에 정산해요.'],
            'accept_refund' => ['이의 인정 · 작품 계속', '작품 완성을 되돌리고 회차를 이어서 진행하게 해요.'],
        ],
        // 시술 불만(서비스 약관 제30조 제2항 · 제39조, 기획 F04): 접수 때 정산 보류. 판정 근거가 양쪽에 보내는 조정 의견(구속력 없음)이 된다
        'service_complaint' => [
            'accept_mediate' => ['조정 의견 전달', '판정 근거를 조정 의견으로 양쪽 채팅에 보내고 정산 보류를 풀어요. 합의한 환불은 「결제 · 환불」에서 따로 처리해요. 합의가 안 되면 한국소비자원 등 분쟁조정 기관을 안내해요.'],
            'reject' => ['불만 기각', '신고 내용이 시술 문제로 보기 어려워 기각하고 정산 보류를 풀어요. 판정 근거를 양쪽에 알려요.'],
        ],
        // 우회 방지 기록(진행 중 박스페이 고객에게 새 박스페이 견적)
        'box_overlap' => [
            'accept_customer' => ['문제없음', '별도 작품으로 확인했어요. 기록만 닫아요.'],
            'reject' => ['우회로 판단', '작가에게 경고를 남겨요(제재 집계는 Phase 5).'],
        ],
    ];

    private function db() { return app(ProjectDatabase::class)->database(); }

    /** @param  array{minutes?: int}  $extra  타임제 시간 조정 때 인정 시간(분) */
    public function decide(int $appealId, string $verdict, string $memo, object $admin, array $extra = []): array
    {
        if (mb_strlen(trim($memo)) < 2) $this->fail('판정 근거를 적어주세요.');
        $orderToCancel = null;
        $result = $this->db()->transaction(function () use ($appealId, $verdict, $memo, $admin, $extra, &$orderToCancel) {
            $a = $this->db()->table('starttoo_rsv_appeals')->where('id', $appealId)->lockForUpdate()->first();
            if (!$a) $this->fail('이의 건을 찾을 수 없어요.');
            if ($a->status !== 'pending') $this->fail('이미 판정한 건이에요.');
            $label = self::VERDICTS[$a->kind][$verdict][0] ?? $this->fail('판정을 골라주세요.');
            $r = $this->db()->table('starttoo_rsv_reservations')->where('id', $a->reservation_id)->lockForUpdate()->first();
            $actionId = (int) $this->db()->table('starttoo_admin_actions')->insertGetId([
                'admin_id' => $admin->id, 'kind' => 'appeal_decision', 'reason_code' => $a->kind . '.' . $verdict,
                'memo' => mb_substr(trim($memo), 0, 2000), 'before' => json_encode(['status' => $r->status]),
                'after' => json_encode(['verdict' => $verdict]), 'created_at' => now(),
            ]);
            $by = ['actor_type' => 'admin', 'actor_id' => (int) $admin->id, 'action_id' => $actionId];
            $states = app(ReservationStates::class);
            $actions = app(ReservationActions::class);
            $message = null;
            switch ($a->kind . '.' . $verdict) {
                case 'noshow.accept_refund':
                    $states->transition((int) $r->id, 'cancelled_artist', 'admin.appeal', $by, ['appeal' => $a->id],
                        function ($fresh) use ($actions, &$orderToCancel, $actionId) {
                            $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)->update(['cancel_reason' => '노쇼 이의 인정(작가 노쇼)', 'cancel_tier' => 'full']);
                            $actions->refundAll($fresh, 'noshow_appeal', $orderToCancel, $actionId);
                        });
                    $message = '노쇼 이의가 인정돼 예약금을 전액 환불해요.';
                    break;
                case 'noshow.accept_reschedule':
                    $states->transition((int) $r->id, 'confirmed', 'admin.appeal', $by, ['appeal' => $a->id]);
                    app(Timers::class)->cancel('noshow_appeal', 'reservation', (int) $r->id);
                    $message = '노쇼 이의가 인정돼 예약을 다시 확정했어요. 채팅으로 새 일정을 정하고 「일정 변경」으로 바꿔주세요.';
                    break;
                case 'noshow.reject':
                    $states->transition((int) $r->id, 'no_show', 'admin.appeal', $by, ['appeal' => $a->id],
                        fn ($fresh) => $actions->settleNoShow($fresh, $actionId));
                    app(Timers::class)->cancel('noshow_appeal', 'reservation', (int) $r->id);
                    $message = '노쇼 이의가 기각돼 노쇼가 확정됐어요.';
                    break;
                case 'artist_absent.accept_refund':
                    if ($r->status !== 'confirmed') $this->fail('지금 상태에서는 작가 취소로 바꿀 수 없어요.');
                    $states->transition((int) $r->id, 'cancelled_artist', 'admin.appeal', $by, ['appeal' => $a->id],
                        function ($fresh) use ($actions, &$orderToCancel, $actionId) {
                            $this->db()->table('starttoo_rsv_reservations')->where('id', $fresh->id)->update(['cancel_reason' => '작가 부재 신고 인정', 'cancel_tier' => 'full']);
                            $actions->refundAll($fresh, 'artist_absent', $orderToCancel, $actionId);
                        });
                    $message = '「작가가 없어요」 신고가 인정돼 작가 취소로 처리하고 예약금을 전액 환불해요.';
                    break;
                case 'artist_absent.reject':
                    $message = '「작가가 없어요」 신고는 확인 결과 기각됐어요.';
                    break;
                case 'time_dispute.reject':
                    app(ReservationProjects::class)->resumeBalance($r, null);
                    $message = '작업 시간 이의는 작가 입력대로 확인됐어요. 잔금 결제 기한이 다시 흘러요.';
                    break;
                case 'time_dispute.accept_adjust':
                    $minutes = (int) ($extra['minutes'] ?? 0);
                    if ($minutes <= 0) $this->fail('인정 시간(분)을 넣어주세요.');
                    app(ReservationProjects::class)->resumeBalance($r, $minutes);
                    $message = '작업 시간 이의가 인정돼 인정 시간을 ' . $minutes . '분으로 고쳤어요. 잔금 결제 기한이 다시 흘러요.';
                    break;
                case 'box_session.reject':
                    app(ReservationProjects::class)->confirmSession((int) $r->id, 'admin');
                    $message = '회차 완료 이의를 확인한 결과 회차가 확정됐어요.';
                    break;
                case 'box_session.accept_refund':
                    $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->update(['session_status' => 'rejected', 'updated_at' => now()]);
                    $message = '회차 완료 이의가 인정돼 이 회차는 확정하지 않아요.';
                    break;
                case 'box_finish.reject':
                    $p = $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->lockForUpdate()->first();
                    if ($p && $p->status === 'active') app(ReservationProjects::class)->finalize($p, 'admin');
                    $message = '작품 완성 이의를 확인한 결과 작품 완성이 확정됐어요.';
                    break;
                case 'box_finish.accept_refund':
                    $this->db()->table('starttoo_rsv_projects')->where('id', $r->project_id)->update(['finish_requested_at' => null, 'updated_at' => now()]);
                    $message = '작품 완성 이의가 인정돼 작품을 이어서 진행해요. 다음 회차를 예약해주세요.';
                    break;
                case 'box_overlap.reject':
                    app(Sanctions::class)->apply((int) $r->artist_id, '경고', '박스페이 우회 견적(진행 중 작품을 새 견적으로)', null, (int) $admin->id);
                    $message = null;
                    break;
                case 'box_overlap.accept_customer':
                    $message = null;
                    break;
                case 'service_complaint.accept_mediate':
                case 'service_complaint.reject':
                    // 판정을 먼저 저장해야 보류를 풀 수 있다(판정 전 신고가 남아 있으면 풀지 않는다)
                    $this->db()->table('starttoo_rsv_appeals')->where('id', $a->id)->update(['status' => $verdict === 'reject' ? 'rejected' : 'accepted']);
                    app(SettlementLedger::class)->releaseComplaint($r, (int) $a->id);
                    $message = ($verdict === 'reject' ? '시술 불만 신고는 기각됐어요. ' : '시술 불만 신고에 대한 조정 의견이에요. ')
                        . mb_substr(trim($memo), 0, 300)
                        . ($verdict === 'reject' ? '' : ' (조정 의견은 구속력이 없어요. 합의가 어려우면 한국소비자원 등 분쟁조정 기관에 신청할 수 있어요.)');
                    break;
                default:
                    $message = '잔금 증액 분쟁을 판정했어요: ' . $label . '.';
            }
            $this->db()->table('starttoo_rsv_appeals')->where('id', $a->id)->update([
                'status' => str_starts_with($verdict, 'accept') ? 'accepted' : 'rejected', 'decision' => $verdict,
                'decision_memo' => mb_substr(trim($memo), 0, 500), 'decided_by' => $admin->id, 'decided_at' => now(), 'updated_at' => now(),
            ]);
            $room = $this->db()->table('starttoo_quotes')->where('id', $r->quote_id)->value('consultation_id');
            if ($room && $message) {
                // 채팅 판정 카드(3-03C · 3-03D): 이의 번호와, 잔금 증액 분쟁이면 작가 요청액 → 판정 잔금을 함께 남긴다
                $amounts = $a->kind === 'balance_dispute'
                    ? ['from' => (int) ($r->balance_proposed ?? $r->balance), 'to' => (int) $this->db()->table('starttoo_rsv_reservations')->where('id', $r->id)->value('balance')]
                    : [];
                app(Consultations::class)->systemMessage((int) $room, (int) $r->customer_id, '운영 판정 · ' . $message,
                    ['event' => 'rsv_appeal_decided', 'reservation_id' => (int) $r->id, 'appeal_id' => (int) $a->id] + $amounts);
            }
            return ['label' => $label, 'reservation_id' => (int) $r->id];
        }, 3);
        if ($orderToCancel) {
            try { app(PaymentGateway::class)->cancelVirtualAccount($orderToCancel); } catch (\Throwable $e) { report($e); }
        }
        app(AdminAudit::class)->record($admin, '결제', '노쇼 · 분쟁 판정', "R-{$result['reservation_id']} · {$result['label']}", changes: ['appeal' => $appealId, 'verdict' => $verdict]);
        return $result;
    }

    /** 판정 기한 7영업일 연장 */
    public function extend(int $appealId, object $admin): Carbon
    {
        $a = $this->db()->table('starttoo_rsv_appeals')->where('id', $appealId)->first();
        if (!$a || $a->status !== 'pending') $this->fail('연장할 수 없는 건이에요.');
        $due = app(BusinessDays::class)->addServiceDays(Carbon::parse($a->decide_by ?? now()), app(RuleValues::class)->int('ops.report_decide_days'));
        $this->db()->table('starttoo_rsv_appeals')->where('id', $appealId)->update(['decide_by' => $due, 'updated_at' => now()]);
        app(AdminAudit::class)->record($admin, '결제', '판정 기한 연장', "이의 #{$appealId} → " . $due->format('m.d'));
        return $due;
    }

    private function fail(string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => 'CASE_INVALID', 'message' => $message], 422));
    }
}
