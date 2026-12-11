<?php

namespace App\Services\Starttoo;

/** 포트원 API 오류(type 은 포트원 에러 코드) */
class PortoneException extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message)
    {
        parent::__construct($type.' — '.$message);
    }
}
