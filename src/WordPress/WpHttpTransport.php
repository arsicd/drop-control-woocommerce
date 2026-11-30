<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

use DropControl\Woo\Http\HttpRequest;
use DropControl\Woo\Http\HttpResponse;
use DropControl\Woo\Http\Transport;

final class WpHttpTransport implements Transport
{
    public function send(HttpRequest $request): HttpResponse
    {
        $args = [
            'method' => $request->method,
            'timeout' => $request->timeoutSeconds,
            'redirection' => 0,
            'headers' => self::headerMap($request->headers),
            'user-agent' => 'drop-control-woocommerce',
        ];

        if ($request->body !== null) {
            $args['body'] = $request->body;
        }

        $response = wp_remote_request($request->url, $args);

        if (is_wp_error($response)) {
            return HttpResponse::networkError($response->get_error_message());
        }

        return new HttpResponse(
            (int) wp_remote_retrieve_response_code($response),
            (string) wp_remote_retrieve_body($response),
        );
    }

    /**
     * @param list<string> $headers
     * @return array<string, string>
     */
    private static function headerMap(array $headers): array
    {
        $map = [];

        foreach ($headers as $header) {
            $parts = explode(':', $header, 2);

            if (count($parts) === 2) {
                $map[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $map;
    }
}
