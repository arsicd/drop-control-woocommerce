<?php

declare(strict_types=1);

namespace DropControl\Woo\Http;

final class CurlTransport implements Transport
{
    public function __construct(private readonly string $userAgent = 'drop-control-woocommerce')
    {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $handle = curl_init();

        if ($handle === false) {
            return HttpResponse::networkError('curl initialization failed');
        }

        curl_setopt_array($handle, [
            CURLOPT_URL => $request->url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $request->timeoutSeconds),
            CURLOPT_TIMEOUT => $request->timeoutSeconds,
            CURLOPT_HTTPHEADER => $request->headers,
            CURLOPT_USERAGENT => $this->userAgent,
        ]);

        if ($request->method === 'GET') {
            curl_setopt($handle, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $request->method);
        }

        if ($request->body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request->body);
        }

        $body = curl_exec($handle);

        if ($body === false) {
            $error = curl_error($handle);
            curl_close($handle);

            return HttpResponse::networkError($error !== '' ? $error : 'network error');
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return new HttpResponse($status, (string) $body);
    }
}
