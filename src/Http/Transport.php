<?php

declare(strict_types=1);

namespace DropControl\Woo\Http;

interface Transport
{
    public function send(HttpRequest $request): HttpResponse;
}
