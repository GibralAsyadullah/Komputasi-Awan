<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Router;
use PHPUnit\Framework\TestCase;

final class EchoController
{
    public function show(Request $request): Response
    {
        return Response::json(['id' => $request->param('id')]);
    }
}

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $router = new Router();
        $router->add('GET', '/api/v1/items/{id}', [EchoController::class, 'show'], ['auth' => false]);
        return $router;
    }

    public function testMatchesParameter(): void
    {
        $response = $this->router()->dispatch(new Request('GET', '/api/v1/items/42'));
        self::assertSame(200, $response->status());
        self::assertSame(['id' => '42'], $response->data());
    }

    public function testNotFound(): void
    {
        $this->expectExceptionObject(new HttpException(404, 'NOT_FOUND', 'Endpoint tidak ditemukan'));
        $this->router()->dispatch(new Request('GET', '/api/v1/lain'));
    }

    public function testMethodNotAllowed(): void
    {
        try {
            $this->router()->dispatch(new Request('DELETE', '/api/v1/items/42'));
            self::fail('harus 405');
        } catch (HttpException $e) {
            self::assertSame(405, $e->status);
        }
    }

    public function testOptionsPreflight(): void
    {
        self::assertSame(204, $this->router()->dispatch(new Request('OPTIONS', '/apa/saja'))->status());
    }
}
