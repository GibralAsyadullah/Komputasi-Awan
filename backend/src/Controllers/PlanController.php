<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Support\Plans;

/** GET /plans (publik) — daftar paket untuk form panel dan Web Official / price list. */
final class PlanController
{
    public function index(Request $request): Response
    {
        $data = [];
        foreach (Plans::ALL as $key => $plan) {
            $data[] = ['key' => $key] + $plan;
        }
        return Response::json(['data' => $data]);
    }
}
