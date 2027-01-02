<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

/** The API's own error, without stack traces, and what the AI can do about it. */
final class ApiError
{
    private const MAX_TEXT = 1000;
    private const FIELDS = ['error', 'message', 'detail', 'description', 'violations', 'errors', 'hydra:description'];

    public static function explain(int $status, mixed $body): string
    {
        $error = is_array($body) ? array_intersect_key($body, array_flip(self::FIELDS)) : [];
        if ($error === [] && is_string($body) && !str_contains($body, '<')) {
            $error = ['message' => mb_substr($body, 0, self::MAX_TEXT)];
        }

        return (string) json_encode(array_filter([
            'status' => $status,
            'api_error' => $error,
            'hint' => match (true) {
                $status === 401 => 'The integration used by this operation is not connected, or its connection expired: the user must connect it in the system.',
                $status === 403 => 'The user has no permission for this, or the company is not one of GET /my-companies. Do not retry.',
                $status === 404 => 'Not found: check the id with a listing.',
                $status === 429 => 'Too many calls: wait before trying again.',
                $status >= 500 => 'The system failed. A write may have been applied: read before trying it again.',
                default => 'Check params and body with action=describe.',
            },
        ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
