<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /** Largest page any list endpoint returns, whatever the client asks for. */
    protected const MAX_PER_PAGE = 100;

    /**
     * Page size from ?per_page, kept between 1 and MAX_PER_PAGE.
     * A missing, zero, negative or non-numeric value gives the endpoint's default.
     */
    protected function perPage(Request $request, int $default = 15): int
    {
        $requested = $request->integer('per_page', $default);

        return $requested < 1 ? $default : min($requested, static::MAX_PER_PAGE);
    }
}
