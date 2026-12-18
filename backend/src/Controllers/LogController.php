<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Support\Validator;

final class LogController
{
    /** GET /logs?tenant_id=&action=&status=&page=&per_page= */
    public function index(Request $request): Response
    {
        $where = [];
        $params = [];

        // Customer hanya boleh melihat log layanan miliknya.
        if ($request->user['role'] !== 'admin') {
            $where[] = 'l.tenant_id IN (SELECT id FROM tenants WHERE owner_id = ? OR id = ?)';
            $params[] = (int) $request->user['id'];
            $params[] = (int) ($request->user['tenant_id'] ?? 0);
        } elseif (($request->query['tenant_id'] ?? '') !== '') {
            $where[] = 'l.tenant_id = ?';
            $params[] = Validator::intRange($request->query['tenant_id'], 'tenant_id', 1, PHP_INT_MAX);
        }
        if (($request->query['action'] ?? '') !== '') {
            $where[] = 'l.action = ?';
            $params[] = Validator::string($request->query['action'], 'action', 1, 50);
        }
        if (($request->query['status'] ?? '') !== '') {
            $where[] = 'l.status = ?';
            $params[] = Validator::oneOf($request->query['status'], 'status', ['pending', 'success', 'failed']);
        }

        $page = Validator::intRange($request->query['page'] ?? null, 'page', 1, 100000, 1);
        $perPage = Validator::intRange($request->query['per_page'] ?? null, 'per_page', 1, 100, 20);
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $pdo = Database::connection();
        $count = $pdo->prepare("SELECT COUNT(*) FROM provisioning_logs l $whereSql");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $stmt = $pdo->prepare(
            "SELECT l.id, l.created_at, l.updated_at, l.action, l.target, l.status, l.message,
                    l.tenant_id, t.slug AS tenant_slug, l.user_id, u.username
             FROM provisioning_logs l
             LEFT JOIN tenants t ON t.id = l.tenant_id
             LEFT JOIN users u ON u.id = l.user_id
             $whereSql
             ORDER BY l.id DESC
             LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);

        return Response::json([
            'data' => $stmt->fetchAll(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }
}
