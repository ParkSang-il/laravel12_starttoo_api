<?php

namespace App\Http\Controllers;

use App\Services\Starttoo\Faqs;

/** MY 「자주 묻는 질문」. 공개 정보라 로그인 없이도 읽을 수 있다. */
class StarttooFaqController extends Controller
{
    public function index(Faqs $faqs)
    {
        return response()->json(['data' => $faqs->published()])->header('Cache-Control', 'no-store');
    }
}
