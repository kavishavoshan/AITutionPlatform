<?php

namespace App\Support\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class RequestId
{
    public static function get(Request $request): string
    {
        $requestId = $request->attributes->get('request_id');

        if (is_string($requestId) && $requestId !== '') {
            return $requestId;
        }

        $requestId = (string) Str::ulid();

        $request->attributes->set('request_id', $requestId);

        return $requestId;
    }
}
