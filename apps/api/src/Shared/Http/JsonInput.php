<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class JsonInput
{
    private const int BODY_LIMIT = 65_536;

    /** @return array<array-key, mixed> */
    public static function read(Request $request): array
    {
        return get_object_vars(self::decodeObject(self::readRaw($request)));
    }

    public static function readRaw(Request $request): string
    {
        $stream = $request->getContent(true);
        try {
            $body = stream_get_contents($stream, self::BODY_LIMIT + 1);
        } finally {
            fclose($stream);
        }
        if (false === $body) {
            throw new BadRequestHttpException();
        }
        if (\strlen($body) > self::BODY_LIMIT) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if ('application/json' !== strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]))) {
            throw new HttpException(Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        return $body;
    }

    public static function decodeObject(#[\SensitiveParameter] string $body): \stdClass
    {
        try {
            $value = json_decode($body, false, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException();
        }

        return $value instanceof \stdClass ? $value : throw new BadRequestHttpException();
    }
}
