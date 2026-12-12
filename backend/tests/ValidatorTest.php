<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Support\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testSlugValid(): void
    {
        self::assertSame('tenant1', Validator::slug('tenant1'));
        self::assertSame('u234421', Validator::slug('u234421'));
    }

    /** @return list<array{mixed}> */
    public static function badSlugs(): array
    {
        return [['../root'], ['Tenant1'], ['ab'], ['1tenant'], ['tenant 1'], ['t;rm -rf /'], [123], [null],
            ['root'], ['sanpanel'], ['namayangterlalupanjang22']];
    }

    #[DataProvider('badSlugs')]
    public function testSlugInvalid(mixed $value): void
    {
        $this->expectException(HttpException::class);
        Validator::slug($value);
    }

    public function testDomain(): void
    {
        self::assertSame('blog.tokokopi.test', Validator::domain(' Blog.TokoKopi.test '));
        $this->expectException(HttpException::class);
        Validator::domain('evil.com;rm -rf /');
    }

    public function testRelativePathRejectsTraversal(): void
    {
        self::assertSame('blog/v2', Validator::relativePath('blog/v2'));
        self::assertSame('', Validator::relativePath(null));
        $this->expectException(HttpException::class);
        Validator::relativePath('../../etc');
    }

    public function testIntRange(): void
    {
        self::assertSame(150, Validator::intRange(null, 'cpu', 10, 400, 150));
        self::assertSame(200, Validator::intRange('200', 'cpu', 10, 400));
        $this->expectException(HttpException::class);
        Validator::intRange(999, 'cpu', 10, 400);
    }

    public function testValidationErrorIs422(): void
    {
        try {
            Validator::oneOf('kill', 'action', ['start', 'stop']);
            self::fail('harus gagal');
        } catch (HttpException $e) {
            self::assertSame(422, $e->status);
            self::assertSame('VALIDATION_ERROR', $e->errorCode);
            self::assertSame(['field' => 'action'], $e->details);
        }
    }
}
