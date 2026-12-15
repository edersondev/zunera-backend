<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/** Require the session token even when the browser reports a same-origin request. */
final class RequireCsrfToken extends PreventRequestForgery
{
    protected function hasValidOrigin($request)
    {
        return false;
    }
}
