<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/** Panel calls by the names in Rights (Channel; a stand-in in the tests). */
interface Calls
{
    /**
     * @param array<string,string> $params
     * @return array<mixed>
     * @throws ApiException with the panel's reason
     */
    public function call(string $call, array $params = []): array;
}
