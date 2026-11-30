<?php

namespace App\Http\Controllers;

use App\Services\Starttoo\AuthSessions;
use App\Services\Starttoo\Features;
use App\Services\Starttoo\Studios;
use Illuminate\Http\Request;

/** 특집(큐레이션): FEAT-01 목록 · FEAT-02 상세 · 저장 · 기록, 2-14 작가 특집 제안. */
class StarttooFeatureController extends Controller
{
    public function index(Request $request, Features $features, AuthSessions $sessions)
    {
        return $this->json($features->listing($this->viewer($request, $sessions), $request->query()));
    }

    public function show(Request $request, string $slug, Features $features, AuthSessions $sessions)
    {
        return $this->json($features->detail($slug, $this->viewer($request, $sessions)));
    }

    public function save(Request $request, string $slug, Features $features, AuthSessions $sessions)
    {
        $user = (int) $sessions->authenticate((string) $request->bearerToken(), true)['account']['id'];
        return $this->json($features->save($slug, $user, $request->boolean('saved')));
    }

    public function events(Request $request, string $slug, Features $features, AuthSessions $sessions)
    {
        $viewer = $request->bearerToken() ? (int) $sessions->authenticate($request->bearerToken(), true)['account']['id'] : null;
        return $this->json($features->events($slug, $viewer, $request->ip().'|'.$request->userAgent(), $request->all()));
    }

    public function invites(Request $request, Features $features, AuthSessions $sessions, Studios $studios)
    {
        return $this->json($features->invites($this->artist($request, $sessions, $studios)));
    }

    public function respond(Request $request, int $invite, Features $features, AuthSessions $sessions, Studios $studios)
    {
        return $this->json($features->respond($this->artist($request, $sessions, $studios), $invite, $request->all()));
    }

    private function viewer(Request $request, AuthSessions $sessions): ?int
    {
        if ($request->bearerToken()) return (int) $sessions->authenticate($request->bearerToken(), true)['account']['id'];
        if (!config('starttoo.guest_browsing_enabled')) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'code' => 'GUEST_BROWSING_DISABLED', 'message' => '로그인 후 이용해주세요.',
            ], 503));
        }
        return null;
    }

    private function artist(Request $request, AuthSessions $sessions, Studios $studios): int
    {
        $userId = (int) $sessions->authenticate((string) $request->bearerToken(), true)['account']['id'];
        $studios->shop($userId); // 아티스트 승인 확인
        return $userId;
    }

    private function json(array $data)
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }
}
