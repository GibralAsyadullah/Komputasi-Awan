<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Services\ReportService;

/** Laporan admin: data grafik untuk halaman Laporan. */
final class ReportController
{
    /** GET /reports/overview?months=12 (admin) */
    public function overview(Request $request): Response
    {
        return Response::json(['data' => (new ReportService(Database::connection()))->overview((int) ($request->query['months'] ?? 12))]);
    }
}
