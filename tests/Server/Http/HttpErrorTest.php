<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Server\Http\HttpError;
use PHPUnit\Framework\TestCase;

final class HttpErrorTest extends TestCase
{
    public function testNamedConstructors(): void
    {
        $cause = new \RuntimeException('cause');
        $errors = [
            HttpError::badRequest('bad', $cause),
            HttpError::badJson('json', $cause),
            HttpError::unauthorized('who'),
            HttpError::forbidden('no'),
            HttpError::notFound('where'),
            HttpError::methodNotAllowed('PUT', '/x', ['GET', 'POST']),
        ];
        self::assertSame([
            [400, 'bad_request', 'bad', [], $cause],
            [400, 'bad_json', 'json', [], $cause],
            [401, 'unauthorized', 'who', ['WWW-Authenticate' => 'Bearer'], null],
            [403, 'forbidden', 'no', [], null],
            [404, 'not_found', 'where', [], null],
            [405, 'method_not_allowed', 'PUT is not allowed on /x', ['Allow' => 'GET, POST'], null],
        ], array_map(static fn(HttpError $e) => [$e->status, $e->error, $e->getMessage(), $e->headers, $e->getPrevious()], $errors));
    }
}
