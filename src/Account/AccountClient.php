<?php

declare(strict_types=1);

namespace DropControl\Woo\Account;

use DropControl\Woo\Config\PartnerConfig;
use DropControl\Woo\Http\CurlTransport;
use DropControl\Woo\Http\HttpRequest;
use DropControl\Woo\Http\Transport;

final class AccountClient
{
    public function __construct(
        private readonly PartnerConfig $config,
        private readonly Transport $transport = new CurlTransport(),
    ) {
    }

    public function getAccount(): AccountResult
    {
        $response = $this->transport->send(HttpRequest::get(
            $this->config->adminOrigin . '/admin/account',
            ['Authorization: Bearer ' . $this->config->adminCredential()],
        ));

        if ($response->isNetworkError()) {
            return new AccountResult(false, null, AccountResult::UNREACHABLE, 0, 'drop-control admin origin could not be reached');
        }

        if ($response->status === 401) {
            return new AccountResult(false, null, AccountResult::UNAUTHENTICATED, 401, 'pairing credential was refused');
        }

        if (in_array($response->status, [502, 503, 504], true)) {
            return new AccountResult(false, null, AccountResult::UNAVAILABLE, $response->status, 'drop-control admin origin is temporarily unavailable');
        }

        if ($response->status !== 200) {
            return new AccountResult(false, null, AccountResult::UNEXPECTED, $response->status, 'unexpected status ' . $response->status . ' from /admin/account');
        }

        $body = $response->json();
        $account = is_array($body) ? ($body['account'] ?? null) : null;

        if (!is_array($body) || ($body['ok'] ?? null) !== true || !is_array($account)) {
            return new AccountResult(false, null, AccountResult::UNEXPECTED, 200, 'malformed /admin/account response body');
        }

        return new AccountResult(true, $account, null, 200, null);
    }
}
