<?php
declare(strict_types=1);
/**
 * Lumora Gallery — Database Unavailable Response
 *
 * Builds the answer sent when the database can't be reached: a 503 that asks
 * the caller to retry. Loaded before anything that needs the database.
 *
 * @package    LumoraGallery
 * @subpackage Services
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.24.0
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

/**
 * The failure is temporary and may come from a full connection limit, so the
 * response must never be cached or indexed (a thumbnail address would
 * otherwise keep serving the error), and says nothing about the database.
 */
class DatabaseUnavailableResponse
{
    public const STATUS = 503;

    private const RETRY_AFTER_SECONDS = 60;

    private const MESSAGE = 'The gallery is busy or temporarily unavailable. Please try again shortly.';

    /**
     * @param array<string, mixed> $server The $_SERVER array.
     * @return array{headers: array<int, string>, body: string}
     */
    public static function build(array $server): array
    {
        $json = self::wantsJson($server);

        return [
            'headers' => [
                'Content-Type: ' . ($json ? 'application/json' : 'text/html; charset=utf-8'),
                'Retry-After: ' . self::RETRY_AFTER_SECONDS,
                'Cache-Control: no-store',
                'X-LiteSpeed-Cache-Control: no-cache',
                'X-Robots-Tag: noindex',
            ],
            // Admin scripts read either "error" or "message", with "success" or "ok".
            'body' => $json
                ? (string) json_encode(['success' => false, 'ok' => false, 'error' => self::MESSAGE, 'message' => self::MESSAGE])
                : self::page(),
        ];
    }

    /** Send the response and stop. */
    public static function send(): never
    {
        $response = self::build($_SERVER);

        if (!headers_sent()) {
            http_response_code(self::STATUS);

            foreach ($response['headers'] as $header) {
                header($header);
            }
        }

        echo $response['body'];
        exit;
    }

    /**
     * Background requests expect JSON. Not every script sets a header of its
     * own, but browsers mark every fetch()/XHR request with an "empty"
     * destination.
     *
     * @param array<string, mixed> $server
     */
    private static function wantsJson(array $server): bool
    {
        return ($server['HTTP_X_REQUESTED_WITH'] ?? '') !== ''
            || ($server['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty'
            || str_contains((string) ($server['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    private static function page(): string
    {
        $message = self::MESSAGE;

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>Temporarily unavailable</title>
            </head>
            <body>
                <h1>Temporarily unavailable</h1>
                <p>{$message}</p>
            </body>
            </html>
            HTML;
    }
}
